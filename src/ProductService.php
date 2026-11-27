<?php

declare(strict_types=1);

final class ProductServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class ProductService
{
    private const MONEY_FIELDS = [
        'sellingPrice' => 'selling_price',
        'shortsCost' => 'shorts_cost',
        'upperJerseyCost' => 'upper_jersey_cost',
        'cuttingLaborRate' => 'cutting_labor_rate',
        'heatPressingLaborRate' => 'heat_pressing_labor_rate',
        'printingLaborRate' => 'printing_labor_rate',
    ];

    /**
     * Production costs, labor rates, and per-unit profit are Owner-only.
     * Every other viewer receives a restricted view, so an unknown or missing
     * role can never widen access.
     *
     * @var array<int, string>
     */
    private const RESTRICTED_PRODUCT_FIELDS = [
        'shortsCost',
        'upperJerseyCost',
        'cuttingLaborRate',
        'heatPressingLaborRate',
        'printingLaborRate',
        'unitCost',
        'profitPerUnit',
    ];

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function forViewer(array $record, string $role): array
    {
        if ($role !== 'Owner') {
            foreach (self::RESTRICTED_PRODUCT_FIELDS as $field) {
                unset($record[$field]);
            }
        }

        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(string $role): array
    {
        $statement = Database::connection()->query(
            self::productSelect() . ' ORDER BY p.created_at, p.id'
        );

        return array_map(
            static fn (array $record): array => self::hydrate($record, $role),
            $statement->fetchAll()
        );
    }

    /** @return array<string, mixed> */
    public static function find(mixed $id, string $role): array
    {
        $id = self::validateId($id);
        $record = self::findRecord(Database::connection(), $id);
        if ($record === null) {
            self::notFound();
        }

        return self::hydrate($record, $role);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{product: array<string, mixed>, created: bool}
     */
    public static function save(array $input, array $user): array
    {
        $rawId = $input['id'] ?? null;
        $creating = $rawId === null || $rawId === '';
        $id = $creating ? null : self::validateId($rawId);
        $values = self::validateValues($input);

        if ($creating) {
            $product = Database::transaction(
                static function (PDO $pdo) use ($values, $user): array {
                    $id = self::nextId($pdo);
                    $statement = $pdo->prepare(
                        'INSERT INTO products '
                        . '(id, name, category, selling_price, shorts_cost, upper_jersey_cost, '
                        . 'cutting_labor_rate, heat_pressing_labor_rate, printing_labor_rate) '
                        . 'VALUES (:id, :name, :category, :selling_price, :shorts_cost, '
                        . ':upper_jersey_cost, :cutting_labor_rate, :heat_pressing_labor_rate, '
                        . ':printing_labor_rate)'
                    );
                    $statement->execute(array_merge(['id' => $id], $values));
                    self::audit(
                        $pdo,
                        $user,
                        'product.create',
                        $id,
                        null,
                        array_merge(['id' => $id], $values)
                    );

                    return self::findRecord($pdo, $id);
                }
            );

            return ['product' => self::hydrate($product, (string) $user['role']), 'created' => true];
        }

        $product = Database::transaction(
            static function (PDO $pdo) use ($id, $values, $user): array {
                $statement = $pdo->prepare(
                    'SELECT id, name, category, selling_price, shorts_cost, upper_jersey_cost, '
                    . 'cutting_labor_rate, heat_pressing_labor_rate, printing_labor_rate '
                    . 'FROM products WHERE id = :id FOR UPDATE'
                );
                $statement->execute(['id' => $id]);
                $oldRecord = $statement->fetch();
                if (!is_array($oldRecord)) {
                    self::notFound();
                }

                $statement = $pdo->prepare(
                    'UPDATE products SET name = :name, category = :category, '
                    . 'selling_price = :selling_price, shorts_cost = :shorts_cost, '
                    . 'upper_jersey_cost = :upper_jersey_cost, '
                    . 'cutting_labor_rate = :cutting_labor_rate, '
                    . 'heat_pressing_labor_rate = :heat_pressing_labor_rate, '
                    . 'printing_labor_rate = :printing_labor_rate WHERE id = :id'
                );
                $statement->execute(array_merge($values, ['id' => $id]));
                self::audit(
                    $pdo,
                    $user,
                    'product.update',
                    $id,
                    self::auditValues($oldRecord),
                    array_merge(['id' => $id], $values)
                );

                return self::findRecord($pdo, $id);
            }
        );

        return ['product' => self::hydrate($product, (string) $user['role']), 'created' => false];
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
                        'SELECT id, name, category, selling_price, shorts_cost, upper_jersey_cost, '
                        . 'cutting_labor_rate, heat_pressing_labor_rate, printing_labor_rate '
                        . 'FROM products WHERE id = :id FOR UPDATE'
                    );
                    $statement->execute(['id' => $id]);
                    $oldRecord = $statement->fetch();
                    if (!is_array($oldRecord)) {
                        self::notFound();
                    }

                    $statement = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE product_id = :product_id');
                    $statement->execute(['product_id' => $id]);
                    $orderReferences = (int) $statement->fetchColumn();

                    $statement = $pdo->prepare(
                        'SELECT COUNT(*) FROM product_material_usage WHERE product_id = :product_id'
                    );
                    $statement->execute(['product_id' => $id]);
                    $usageReferences = (int) $statement->fetchColumn();

                    if ($orderReferences > 0 || $usageReferences > 0) {
                        self::inUse();
                    }

                    $statement = $pdo->prepare('DELETE FROM products WHERE id = :id');
                    $statement->execute(['id' => $id]);
                    self::audit(
                        $pdo,
                        $user,
                        'product.delete',
                        $id,
                        self::auditValues($oldRecord),
                        null
                    );
                }
            );
        } catch (PDOException $exception) {
            $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : 0;
            if ((string) $exception->getCode() === '23000' && $driverCode === 1451) {
                self::inUse();
            }

            throw $exception;
        }

        return ['id' => $id];
    }

    private static function productSelect(): string
    {
        $costSum = '(p.shorts_cost + p.upper_jersey_cost + p.cutting_labor_rate '
            . '+ p.heat_pressing_labor_rate + p.printing_labor_rate)';

        return 'SELECT p.id, p.name, p.category, p.selling_price, p.shorts_cost, '
            . 'p.upper_jersey_cost, p.cutting_labor_rate, p.heat_pressing_labor_rate, '
            . 'p.printing_labor_rate, p.is_active, p.created_at, p.updated_at, '
            . $costSum . ' AS unit_cost, (p.selling_price - ' . $costSum . ') AS profit_per_unit '
            . 'FROM products p ';
    }

    /** @return array<string, mixed>|null */
    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(self::productSelect() . 'WHERE p.id = :id');
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record, string $role): array
    {
        return self::forViewer([
            'id' => (string) $record['id'],
            'name' => (string) $record['name'],
            'category' => (string) $record['category'],
            'sellingPrice' => (string) $record['selling_price'],
            'shortsCost' => (string) $record['shorts_cost'],
            'upperJerseyCost' => (string) $record['upper_jersey_cost'],
            'cuttingLaborRate' => (string) $record['cutting_labor_rate'],
            'heatPressingLaborRate' => (string) $record['heat_pressing_labor_rate'],
            'printingLaborRate' => (string) $record['printing_labor_rate'],
            'unitCost' => (string) $record['unit_cost'],
            'profitPerUnit' => (string) $record['profit_per_unit'],
            'isActive' => (bool) $record['is_active'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ], $role);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function validateValues(array $input): array
    {
        foreach (['name', 'category'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field])) {
                self::invalidInput('Product name and category are required.');
            }
        }

        $name = trim($input['name']);
        $category = trim($input['category']);
        if ($name === '' || $category === '') {
            self::invalidInput('Product name and category are required.');
        }

        self::validateLength('Product name', $name, 120);
        self::validateLength('Category', $category, 80);

        $values = ['name' => $name, 'category' => $category];
        foreach (self::MONEY_FIELDS as $inputField => $column) {
            $values[$column] = self::normalizeMoney($input[$inputField] ?? null, $inputField);
        }

        if (strcasecmp($category, 'Jersey Top Only') === 0 && $values['shorts_cost'] !== '0.00') {
            self::invalidInput('Shorts cost must be 0.00 for Jersey Top Only products.');
        }

        return $values;
    }

    private static function normalizeMoney(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            self::invalidInput('Prices, costs, and labor rates must be decimal values.');
        }

        $value = trim($value);
        if (preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            self::invalidInput(sprintf(
                '%s must be a nonnegative amount with no more than two decimal places.',
                $field
            ));
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        return $whole . '.' . $fraction;
    }

    private static function validateLength(string $label, string $value, int $maximum): void
    {
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value, $matches);

        if (!is_int($length) || $length > $maximum) {
            self::invalidInput(sprintf('%s must be no more than %d characters.', $label, $maximum));
        }
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid product ID is required.');
        }

        return trim($id);
    }

    private static function nextId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('PRD', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'PRD' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM products WHERE id REGEXP '^PRD-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The product ID sequence is invalid.');
        }

        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'PRD'");
        $statement->execute(['next' => $next + 1]);

        return 'PRD-' . $next;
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
        string $productId,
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
            'entity_type' => 'product',
            'entity_id' => $productId,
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
            'category' => (string) $record['category'],
            'selling_price' => (string) $record['selling_price'],
            'shorts_cost' => (string) $record['shorts_cost'],
            'upper_jersey_cost' => (string) $record['upper_jersey_cost'],
            'cutting_labor_rate' => (string) $record['cutting_labor_rate'],
            'heat_pressing_labor_rate' => (string) $record['heat_pressing_labor_rate'],
            'printing_labor_rate' => (string) $record['printing_labor_rate'],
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
        throw new ProductServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new ProductServiceException('PRODUCT_NOT_FOUND', 'Product not found.', 404);
    }

    private static function inUse(): never
    {
        throw new ProductServiceException(
            'PRODUCT_IN_USE',
            'Cannot delete a product used by orders or material usage rules.',
            409
        );
    }
}
