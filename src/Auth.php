<?php

declare(strict_types=1);

final class Auth
{
    private const SESSION_NAME = 'danpotch_session';
    private const REGENERATION_INTERVAL = 900;
    private const DUMMY_PASSWORD_HASH = '$2y$10$GjsRanUcA2XTDAoe1zEunegAiTUyHRSuLujYsqIdGRxEmbpWffWM.';
    private static bool $started = false;
    private static ?AuthThrottle $throttle = null;

    public static function startSession(): void
    {
        if (self::$started && session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.cookie_httponly', '1');

            session_name(self::SESSION_NAME);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_start();
        }

        self::$started = true;
        $now = time();
        $_SESSION['_created_at'] ??= $now;
        $_SESSION['_regenerated_at'] ??= $now;

        if ($now - (int) $_SESSION['_regenerated_at'] >= self::REGENERATION_INTERVAL) {
            session_regenerate_id(true);
            $_SESSION['_regenerated_at'] = $now;
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();

        if (!isset($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf'];
    }

    public static function verifyCsrf(mixed $bodyToken = null): void
    {
        self::startSession();
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        $provided = is_string($headerToken) && $headerToken !== '' ? $headerToken : $bodyToken;
        $expected = self::csrfToken();

        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            Api::error(403, 'CSRF_FAILED', 'The request could not be verified. Refresh and try again.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function login(string $username, string $password): array
    {
        self::startSession();
        self::enforceThrottle(self::throttle()->loginRetryAfter($username));
        $statement = Database::connection()->prepare(
            'SELECT id, full_name, username, password_hash, role, status, '
            . 'must_change_password, last_login_at FROM users WHERE username = :username LIMIT 1'
        );
        $statement->execute(['username' => trim($username)]);
        $record = $statement->fetch();

        $canAuthenticate = is_array($record)
            && $record['status'] === 'Active'
            && self::isSupportedRole((string) $record['role'])
            && is_string($record['password_hash'])
            && self::isUsablePasswordHash($record['password_hash']);

        $verified = $canAuthenticate
            ? password_verify($password, $record['password_hash'])
            : self::verifyAgainstDummyHash($password);

        if (!$canAuthenticate || !$verified) {
            self::throttle()->recordLoginFailure($username);
            Api::error(401, 'INVALID_CREDENTIALS', 'Invalid username or password.');
        }

        self::throttle()->recordLoginSuccess($username);

        if (password_needs_rehash($record['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $update = Database::connection()->prepare(
                'UPDATE users SET password_hash = :password_hash, last_login_at = NOW() WHERE id = :id'
            );
            $update->execute([
                'password_hash' => $newHash,
                'id' => $record['id'],
            ]);
        } else {
            $update = Database::connection()->prepare(
                'UPDATE users SET last_login_at = NOW() WHERE id = :id'
            );
            $update->execute(['id' => $record['id']]);
        }

        $timestamp = Database::connection()->prepare('SELECT last_login_at FROM users WHERE id = :id');
        $timestamp->execute(['id' => $record['id']]);
        $record['last_login_at'] = $timestamp->fetchColumn();

        self::regenerate();
        $_SESSION['_user_id'] = (string) $record['id'];
        $_SESSION['_authenticated_at'] = time();
        self::rotateCsrf();

        return self::publicUser($record);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function currentUser(): ?array
    {
        $record = self::authenticatedRecord();

        return $record === null ? null : self::publicUser($record);
    }

    /**
     * Require an active authenticated user whose forced password change is complete.
     *
     * @return array<string, mixed>
     */
    public static function requireUser(): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Api::error(401, 'AUTHENTICATION_REQUIRED', 'Authentication is required.');
        }

        if ($user['mustChangePassword'] === true) {
            Api::error(
                403,
                'PASSWORD_CHANGE_REQUIRED',
                'Password change is required before accessing this resource.'
            );
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    public static function requireRole(string ...$roles): array
    {
        $user = self::requireUser();

        foreach ($roles as $role) {
            if (!self::isSupportedRole($role)) {
                throw new InvalidArgumentException('Unsupported application role.');
            }
        }

        if (!in_array($user['role'], $roles, true)) {
            Api::error(403, 'PERMISSION_DENIED', 'You do not have permission to perform this action.');
        }

        return $user;
    }

    /**
     * Change the current user's password. This is also available while a forced
     * password change is pending, but does not permit other protected access.
     */
    public static function changePassword(
        string $currentPassword,
        string $newPassword,
        string $confirmation
    ): void {
        $record = self::authenticatedRecord();
        if ($record === null) {
            Api::error(401, 'AUTHENTICATION_REQUIRED', 'Authentication is required.');
        }

        self::enforceThrottle(self::throttle()->passwordRetryAfter($record['id']));
        if (!password_verify($currentPassword, $record['password_hash'])) {
            self::throttle()->recordPasswordFailure($record['id']);
            Api::error(422, 'CURRENT_PASSWORD_INVALID', 'Current password is incorrect.');
        }

        $policyError = PasswordPolicy::validate($newPassword);
        if ($policyError !== null) {
            Api::error(422, 'PASSWORD_POLICY_FAILED', $policyError);
        }

        if (!hash_equals($newPassword, $confirmation)) {
            Api::error(422, 'PASSWORD_CONFIRMATION_FAILED', 'Password confirmation does not match.');
        }

        if (
            (bool) $record['must_change_password']
            && password_verify($newPassword, $record['password_hash'])
        ) {
            Api::error(
                422,
                'PASSWORD_REUSED',
                'The new password must be different from the current password.'
            );
        }

        self::throttle()->recordPasswordSuccess($record['id']);
        $statement = Database::connection()->prepare(
            "UPDATE users SET password_hash = :password_hash, must_change_password = FALSE "
            . "WHERE id = :id AND status = 'Active'"
        );
        $statement->execute([
            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
            'id' => $record['id'],
        ]);

        if ($statement->rowCount() !== 1) {
            self::resetSession();
            Api::error(401, 'AUTHENTICATION_REQUIRED', 'Authentication is required.');
        }

        self::regenerate();
        self::rotateCsrf();
    }

    public static function logout(): void
    {
        self::startSession();
        $cookie = session_get_cookie_params();
        $_SESSION = [];
        session_destroy();

        setcookie(self::SESSION_NAME, '', [
            'expires' => time() - 42000,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => (bool) $cookie['secure'],
            'httponly' => (bool) $cookie['httponly'],
            'samesite' => 'Strict',
        ]);

        self::$started = false;
        self::startSession();
        self::regenerate();
        self::rotateCsrf();
    }

    public static function isSupportedRole(string $role): bool
    {
        return in_array($role, ['Owner', 'Employee'], true);
    }

    private static function authenticatedRecord(): ?array
    {
        self::startSession();
        if (!isset($_SESSION['_user_id']) || !is_string($_SESSION['_user_id'])) {
            return null;
        }

        $statement = Database::connection()->prepare(
            'SELECT id, full_name, username, password_hash, role, status, '
            . 'must_change_password, last_login_at FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $_SESSION['_user_id']]);
        $record = $statement->fetch();

        if (
            !is_array($record)
            || $record['status'] !== 'Active'
            || !self::isSupportedRole((string) $record['role'])
            || !is_string($record['password_hash'])
            || !self::isUsablePasswordHash($record['password_hash'])
        ) {
            self::resetSession();

            return null;
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function publicUser(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'fullName' => (string) $record['full_name'],
            'username' => (string) $record['username'],
            'role' => (string) $record['role'],
            'status' => 'Active',
            'mustChangePassword' => (bool) $record['must_change_password'],
            'lastLoginAt' => $record['last_login_at'],
        ];
    }

    private static function isUsablePasswordHash(string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        $info = password_get_info($hash);

        return $info['algo'] !== null && $info['algoName'] !== 'unknown';
    }

    private static function verifyAgainstDummyHash(string $password): bool
    {
        return password_verify($password, self::DUMMY_PASSWORD_HASH);
    }

    private static function throttle(): AuthThrottle
    {
        return self::$throttle ??= new AuthThrottle();
    }

    private static function enforceThrottle(int $retryAfter): void
    {
        if ($retryAfter > 0) {
            header('Retry-After: ' . $retryAfter);
            Api::error(429, 'TOO_MANY_ATTEMPTS', 'Too many attempts. Please try again later.');
        }
    }

    private static function regenerate(): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['_regenerated_at'] = time();
    }

    private static function rotateCsrf(): void
    {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    private static function resetSession(): void
    {
        self::startSession();
        $_SESSION = [];
        self::regenerate();
        $_SESSION['_created_at'] = time();
        self::rotateCsrf();
    }

    private static function isHttps(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}
