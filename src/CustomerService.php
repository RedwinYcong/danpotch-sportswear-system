<?php

declare(strict_types=1);

final class CustomerServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class CustomerService
{
    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $statement = Database::connection()->query(
            self::customerSelect()
            . ' GROUP BY c.id, c.name, c.phone, c.email, c.team, c.address, c.notes, '
            . 'c.created_at, c.updated_at ORDER BY c.created_at, c.id'
        );

        return array_map(
            static fn (array $record): array => self::hydrate($record),
            $statement->fetchAll()
        );
    }

    /** @return array<string, mixed> */
    public static function find(mixed $id): array
    {
        $id = self::validateId($id);
        $pdo = Database::connection();
        $record = self::findRecord($pdo, $id);
        if ($record === null) {
            self::notFound();
        }

        $customer = self::hydrate($record);
        $statement = $pdo->prepare(
            "SELECT id, gross_amount AS total_value FROM orders "
            . "WHERE customer_id = :customer_id AND lifecycle = 'active' "
            . 'ORDER BY order_date, id'
        );
        $statement->execute(['customer_id' => $id]);
        $customer['orders'] = array_map(
            static fn (array $order): array => [
                'id' => (string) $order['id'],
                'totalValue' => (string) $order['total_value'],
            ],
            $statement->fetchAll()
        );

        return $customer;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{customer: array<string, mixed>, created: bool}
     */
    public static function save(array $input, array $user): array
    {
        $rawId = $input['id'] ?? null;
        $creating = $rawId === null || $rawId === '';
        $id = $creating ? null : self::validateId($rawId);
        $values = self::validateValues($input);

        if ($creating) {
            $customer = Database::transaction(
                static function (PDO $pdo) use ($values, $user): array {
                    $id = self::nextId($pdo);
                    $statement = $pdo->prepare(
                        'INSERT INTO customers (id, name, phone, email, team, address, notes) '
                        . 'VALUES (:id, :name, :phone, :email, :team, :address, :notes)'
                    );
                    $statement->execute(array_merge(['id' => $id], $values));
                    self::audit($pdo, $user, 'customer.create', $id, null, array_merge(['id' => $id], $values));

                    return self::findRecord($pdo, $id);
                }
            );

            return ['customer' => self::hydrate($customer), 'created' => true];
        }

        $customer = Database::transaction(
            static function (PDO $pdo) use ($id, $values, $user): array {
                $statement = $pdo->prepare(
                    'SELECT id, name, phone, email, team, address, notes '
                    . 'FROM customers WHERE id = :id FOR UPDATE'
                );
                $statement->execute(['id' => $id]);
                $oldRecord = $statement->fetch();
                if (!is_array($oldRecord)) {
                    self::notFound();
                }

                $statement = $pdo->prepare(
                    'UPDATE customers SET name = :name, phone = :phone, email = :email, '
                    . 'team = :team, address = :address, notes = :notes WHERE id = :id'
                );
                $statement->execute(array_merge($values, ['id' => $id]));
                self::audit(
                    $pdo,
                    $user,
                    'customer.update',
                    $id,
                    self::auditValues($oldRecord),
                    array_merge(['id' => $id], $values)
                );

                return self::findRecord($pdo, $id);
            }
        );

        return ['customer' => self::hydrate($customer), 'created' => false];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{id: string}
     */
    public static function remove(array $input, array $user): array
    {
        $id = self::validateId($input['id'] ?? null);

        try {
            Database::transaction(
                static function (PDO $pdo) use ($id, $user): void {
                    $statement = $pdo->prepare(
                        'SELECT id, name, phone, email, team, address, notes '
                        . 'FROM customers WHERE id = :id FOR UPDATE'
                    );
                    $statement->execute(['id' => $id]);
                    $oldRecord = $statement->fetch();
                    if (!is_array($oldRecord)) {
                        self::notFound();
                    }

                    $statement = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE customer_id = :customer_id');
                    $statement->execute(['customer_id' => $id]);
                    if ((int) $statement->fetchColumn() > 0) {
                        throw new CustomerServiceException(
                            'CUSTOMER_HAS_ORDERS',
                            'Cannot delete a customer with existing orders.',
                            409
                        );
                    }

                    $statement = $pdo->prepare('DELETE FROM customers WHERE id = :id');
                    $statement->execute(['id' => $id]);
                    self::audit(
                        $pdo,
                        $user,
                        'customer.delete',
                        $id,
                        self::auditValues($oldRecord),
                        null
                    );
                }
            );
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new CustomerServiceException(
                    'CUSTOMER_HAS_ORDERS',
                    'Cannot delete a customer with existing orders.',
                    409
                );
            }

            throw $exception;
        }

        return ['id' => $id];
    }

    private static function customerSelect(): string
    {
        return 'SELECT c.id, c.name, c.phone, c.email, c.team, c.address, c.notes, '
            . 'c.created_at, c.updated_at, COUNT(o.id) AS order_count, '
            . 'COALESCE(SUM(o.gross_amount), 0.00) AS total_value '
            . 'FROM customers c LEFT JOIN orders o ON o.customer_id = c.id '
            . "AND o.lifecycle = 'active' ";
    }

    /** @return array<string, mixed>|null */
    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(
            self::customerSelect()
            . 'WHERE c.id = :id GROUP BY c.id, c.name, c.phone, c.email, c.team, '
            . 'c.address, c.notes, c.created_at, c.updated_at'
        );
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'name' => (string) $record['name'],
            'phone' => $record['phone'] === null ? null : (string) $record['phone'],
            'email' => $record['email'] === null ? null : (string) $record['email'],
            'team' => $record['team'] === null ? null : (string) $record['team'],
            'address' => $record['address'] === null ? null : (string) $record['address'],
            'notes' => $record['notes'] === null ? null : (string) $record['notes'],
            'orderCount' => (int) $record['order_count'],
            'totalValue' => (string) $record['total_value'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, phone: string, email: ?string, team: ?string, address: ?string, notes: ?string}
     */
    private static function validateValues(array $input): array
    {
        $values = [];
        foreach (['name', 'phone', 'email', 'team', 'address', 'notes'] as $field) {
            $value = $input[$field] ?? '';
            if (!is_string($value)) {
                self::invalidInput('Customer fields must contain text.');
            }
            $values[$field] = trim($value);
        }

        if ($values['name'] === '' || $values['phone'] === '') {
            self::invalidInput('Name and phone number are required.');
        }

        self::validateLength('name', $values['name'], 120);
        self::validateLength('phone', $values['phone'], 40);
        self::validateLength('email', $values['email'], 190);
        self::validateLength('team', $values['team'], 160);
        self::validateLength('address', $values['address'], 255);

        if (strlen($values['notes']) > 65535) {
            self::invalidInput('Notes are too long.');
        }

        if ($values['email'] !== '' && filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
            self::invalidInput('Enter a valid email address.');
        }

        foreach (['email', 'team', 'address', 'notes'] as $field) {
            $values[$field] = $values[$field] === '' ? null : $values[$field];
        }

        return $values;
    }

    private static function validateLength(string $field, string $value, int $maximum): void
    {
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value, $matches);

        if (!is_int($length) || $length > $maximum) {
            self::invalidInput(sprintf('%s must be no more than %d characters.', ucfirst($field), $maximum));
        }
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid customer ID is required.');
        }

        return trim($id);
    }

    private static function nextId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('CUS', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'CUS' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM customers WHERE id REGEXP '^CUS-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The customer ID sequence is invalid.');
        }

        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'CUS'");
        $statement->execute(['next' => $next + 1]);

        return 'CUS-' . $next;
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
        string $customerId,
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
            'entity_type' => 'customer',
            'entity_id' => $customerId,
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

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function auditValues(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'name' => (string) $record['name'],
            'phone' => $record['phone'] === null ? null : (string) $record['phone'],
            'email' => $record['email'] === null ? null : (string) $record['email'],
            'team' => $record['team'] === null ? null : (string) $record['team'],
            'address' => $record['address'] === null ? null : (string) $record['address'],
            'notes' => $record['notes'] === null ? null : (string) $record['notes'],
        ];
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
        throw new CustomerServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new CustomerServiceException('CUSTOMER_NOT_FOUND', 'Customer not found.', 404);
    }
}
