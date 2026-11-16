<?php

declare(strict_types=1);

final class UserServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class UserService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        $statement = Database::connection()->query(
            'SELECT id, full_name, username, role, status, must_change_password, '
            . 'last_login_at, created_at, updated_at FROM users ORDER BY created_at, id'
        );

        return array_map(
            static fn (array $record): array => self::hydrate($record),
            $statement->fetchAll()
        );
    }

    /**
     * Create or update an account. Passwords are hashed server-side and always
     * force a first-login change when set. The password hash is never returned.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{user: array<string, mixed>, created: bool}
     */
    public static function save(array $input, array $user): array
    {
        $rawId = $input['id'] ?? null;
        $creating = $rawId === null || $rawId === '';
        $id = $creating ? null : self::validateId($rawId);

        $fullName = self::validateFullName($input['fullName'] ?? null);
        $username = self::validateUsername($input['username'] ?? null);
        $role = self::validateRole($input['role'] ?? null);
        $status = self::validateStatus($input['status'] ?? null);

        $password = $input['password'] ?? null;
        $confirmation = $input['passwordConfirmation'] ?? null;
        $resetPassword = is_string($password) && $password !== '';

        if ($creating && !$resetPassword) {
            self::invalidInput('An initial password is required.');
        }

        if ($resetPassword) {
            $policyError = PasswordPolicy::validate($password);
            if ($policyError !== null) {
                self::invalidInput($policyError);
            }
            if (!is_string($confirmation) || !hash_equals($password, $confirmation)) {
                self::invalidInput('Password confirmation does not match.');
            }
        }

        if ($creating) {
            $record = Database::transaction(
                static function (PDO $pdo) use ($fullName, $username, $role, $status, $password, $user): array {
                    self::assertUsernameAvailable($pdo, $username, null);

                    $id = self::generateId($pdo);
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    if ($passwordHash === false) {
                        throw new RuntimeException('Password hashing failed.');
                    }

                    $statement = $pdo->prepare(
                        'INSERT INTO users '
                        . '(id, full_name, username, password_hash, role, status, must_change_password) '
                        . 'VALUES (:id, :full_name, :username, :password_hash, :role, :status, 1)'
                    );

                    try {
                        $statement->execute([
                            'id' => $id,
                            'full_name' => $fullName,
                            'username' => $username,
                            'password_hash' => $passwordHash,
                            'role' => $role,
                            'status' => $status,
                        ]);
                    } catch (PDOException $exception) {
                        if ((string) $exception->getCode() === '23000') {
                            throw new UserServiceException(
                                'USERNAME_TAKEN',
                                'Username already exists.',
                                409
                            );
                        }

                        throw $exception;
                    }

                    $newValues = [
                        'id' => $id,
                        'full_name' => $fullName,
                        'username' => $username,
                        'role' => $role,
                        'status' => $status,
                        'must_change_password' => true,
                    ];
                    self::audit($pdo, $user, 'user.create', $id, null, $newValues);

                    return self::findRecord($pdo, $id);
                }
            );

            return ['user' => self::hydrate($record), 'created' => true];
        }

        $record = Database::transaction(
            static function (PDO $pdo) use ($id, $fullName, $username, $role, $status, $password, $user): array {
                $old = self::lockRecord($pdo, $id);
                self::assertUsernameAvailable($pdo, $username, $id);
                self::assertOwnerProtection($pdo, $old, $role, $status, $user);

                $passwordHash = $old['password_hash'];
                $mustChangePassword = (bool) $old['must_change_password'];

                if (is_string($password) && $password !== '') {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    if ($passwordHash === false) {
                        throw new RuntimeException('Password hashing failed.');
                    }
                    $mustChangePassword = true;
                }

                if ($status === 'Active' && !is_string($passwordHash)) {
                    self::invalidInput('An active account requires a password.');
                }

                $statement = $pdo->prepare(
                    'UPDATE users SET full_name = :full_name, username = :username, '
                    . 'password_hash = :password_hash, role = :role, status = :status, '
                    . 'must_change_password = :must_change_password WHERE id = :id'
                );

                try {
                    $statement->execute([
                        'id' => $id,
                        'full_name' => $fullName,
                        'username' => $username,
                        'password_hash' => $passwordHash,
                        'role' => $role,
                        'status' => $status,
                        'must_change_password' => $mustChangePassword ? 1 : 0,
                    ]);
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') {
                        throw new UserServiceException(
                            'USERNAME_TAKEN',
                            'Username already exists.',
                            409
                        );
                    }

                    throw $exception;
                }

                $newValues = [
                    'id' => $id,
                    'full_name' => $fullName,
                    'username' => $username,
                    'role' => $role,
                    'status' => $status,
                    'must_change_password' => $mustChangePassword,
                ];
                self::audit($pdo, $user, 'user.update', $id, self::auditValues($old), $newValues);

                return self::findRecord($pdo, $id);
            }
        );

        return ['user' => self::hydrate($record), 'created' => false];
    }

    /**
     * Deactivate an account. Users are never permanently deleted.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{id: string, status: string}
     */
    public static function deactivate(array $input, array $user): array
    {
        $id = self::validateId($input['id'] ?? null);

        Database::transaction(static function (PDO $pdo) use ($id, $user): void {
            $old = self::lockRecord($pdo, $id);
            self::assertOwnerProtection($pdo, $old, (string) $old['role'], 'Inactive', $user);

            if ($old['status'] === 'Inactive') {
                return;
            }

            $statement = $pdo->prepare("UPDATE users SET status = 'Inactive' WHERE id = :id");
            $statement->execute(['id' => $id]);

            $newValues = self::auditValues($old);
            $newValues['status'] = 'Inactive';
            self::audit($pdo, $user, 'user.deactivate', $id, self::auditValues($old), $newValues);
        });

        return ['id' => $id, 'status' => 'Inactive'];
    }

    private static function assertUsernameAvailable(PDO $pdo, string $username, ?string $excludeId): void
    {
        $sql = 'SELECT id FROM users WHERE username = :username';
        $params = ['username' => $username];

        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            throw new UserServiceException('USERNAME_TAKEN', 'Username already exists.', 409);
        }
    }

    /**
     * Prevent self-demotion, self-deactivation, and removal of the last active
     * Owner. The authenticated actor is always an active Owner here.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $user
     */
    private static function assertOwnerProtection(
        PDO $pdo,
        array $old,
        string $newRole,
        string $newStatus,
        array $user
    ): void {
        $isSelf = (string) $old['id'] === (string) $user['id'];

        if ($isSelf && $newRole !== (string) $old['role']) {
            throw new UserServiceException('SELF_ROLE_CHANGE', 'You cannot change your own role.', 422);
        }

        if ($isSelf && $old['status'] === 'Active' && $newStatus === 'Inactive') {
            throw new UserServiceException('SELF_DEACTIVATION', 'You cannot deactivate your own account.', 422);
        }

        $roleOrStatusChanged = $newRole !== (string) $old['role']
            || $newStatus !== (string) $old['status'];

        if ($roleOrStatusChanged && $old['role'] === 'Owner' && $old['status'] === 'Active') {
            $statement = $pdo->prepare(
                "SELECT COUNT(*) FROM users WHERE role = 'Owner' AND status = 'Active' AND id <> :id"
            );
            $statement->execute(['id' => $old['id']]);

            if ((int) $statement->fetchColumn() === 0) {
                throw new UserServiceException(
                    'LAST_ACTIVE_OWNER',
                    'At least one active Owner must remain.',
                    422
                );
            }
        }
    }

    private static function validateFullName(mixed $value): string
    {
        if (!is_string($value)) {
            self::invalidInput('Full name is required.');
        }

        $name = trim($value);
        $length = PasswordPolicy::characterLength($name);

        if ($length < 1 || $length > 80) {
            self::invalidInput('Full name must be 1–80 characters.');
        }

        return $name;
    }

    private static function validateUsername(mixed $value): string
    {
        if (!is_string($value)) {
            self::invalidInput('Username is required.');
        }

        $username = trim($value);

        if (preg_match('/^[A-Za-z0-9._-]{3,40}$/', $username) !== 1) {
            self::invalidInput('Username must be 3–40 characters using letters, numbers, dot, underscore, or hyphen.');
        }

        return $username;
    }

    private static function validateRole(mixed $value): string
    {
        if (!is_string($value) || !Auth::isSupportedRole($value)) {
            self::invalidInput('Role must be Owner or Employee.');
        }

        return $value;
    }

    private static function validateStatus(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, ['Active', 'Inactive'], true)) {
            self::invalidInput('Status must be Active or Inactive.');
        }

        return $value;
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid user ID is required.');
        }

        return trim($id);
    }

    private static function generateId(PDO $pdo): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = 'USR-' . bin2hex(random_bytes(16));

            $statement = $pdo->prepare('SELECT id FROM users WHERE id = :id');
            $statement->execute(['id' => $id]);

            if ($statement->fetchColumn() === false) {
                return $id;
            }
        }

        throw new RuntimeException('Unable to allocate a unique user ID.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function lockRecord(PDO $pdo, string $id): array
    {
        $statement = $pdo->prepare(
            'SELECT id, full_name, username, password_hash, role, status, must_change_password, '
            . 'last_login_at, created_at, updated_at FROM users WHERE id = :id FOR UPDATE'
        );
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        if (!is_array($record)) {
            self::notFound();
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private static function findRecord(PDO $pdo, string $id): array
    {
        $statement = $pdo->prepare(
            'SELECT id, full_name, username, role, status, must_change_password, '
            . 'last_login_at, created_at, updated_at FROM users WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        if (!is_array($record)) {
            self::notFound();
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'fullName' => (string) $record['full_name'],
            'username' => (string) $record['username'],
            'role' => (string) $record['role'],
            'status' => (string) $record['status'],
            'mustChangePassword' => (bool) $record['must_change_password'],
            'lastLoginAt' => $record['last_login_at'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function auditValues(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'full_name' => (string) $record['full_name'],
            'username' => (string) $record['username'],
            'role' => (string) $record['role'],
            'status' => (string) $record['status'],
            'must_change_password' => (bool) $record['must_change_password'],
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $newValues
     */
    private static function audit(
        PDO $pdo,
        array $user,
        string $action,
        string $userId,
        ?array $oldValues,
        ?array $newValues
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO audit_log '
            . '(user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . 'VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, '
            . ':ip_address, :user_agent)'
        );
        $statement->execute([
            'user_id' => $user['id'],
            'action' => $action,
            'entity_type' => 'user',
            'entity_id' => $userId,
            'old_values' => self::jsonValues($oldValues),
            'new_values' => self::jsonValues($newValues),
            'ip_address' => self::clientIp(),
            'user_agent' => self::userAgent(),
        ]);
    }

    /** @param array<string, mixed>|null $values */
    private static function jsonValues(?array $values): ?string
    {
        if ($values === null) {
            return null;
        }

        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function clientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private static function userAgent(): ?string
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        if (!is_string($agent) || $agent === '' || preg_match('//u', $agent) !== 1) {
            return null;
        }

        if (strlen($agent) <= 255) {
            return $agent;
        }

        if (function_exists('mb_strcut')) {
            return mb_strcut($agent, 0, 255, 'UTF-8');
        }

        $agent = substr($agent, 0, 255);
        while ($agent !== '' && preg_match('//u', $agent) !== 1) {
            $agent = substr($agent, 0, -1);
        }

        return $agent === '' ? null : $agent;
    }

    private static function invalidInput(string $message): never
    {
        throw new UserServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new UserServiceException('USER_NOT_FOUND', 'User not found.', 404);
    }
}
