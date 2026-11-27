<?php

declare(strict_types=1);

final class PaymentServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class PaymentService
{
    private const ALLOWED_CREATE_INPUTS = [
        '_csrf',
        'orderId',
        'paymentType',
        'date',
        'paymentDate',
        'amount',
        'method',
        'reference',
        'referenceNumber',
        'notes',
    ];

    private const PAYMENT_TYPES = ['Down Payment', 'Additional Payment'];

    /**
     * Request-local scopes keyed by PDO object id. A scope is opened by the
     * order-creation workflow immediately before the order row is inserted and
     * is consumed once by the initial payment writer in the same transaction.
     * This ties the payment to a specific newly allocated order id without a
     * schema column, a new endpoint, or a caller-supplied boolean/timestamp.
     *
     * @var array<int, array{orderId: string, token: string}>
     */
    private static array $initialPaymentScopes = [];

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $statement = Database::connection()->query(
            self::paymentSelect() . ' ORDER BY p.payment_date DESC, p.id DESC'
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
        $record = self::findRecord(Database::connection(), $id);
        if ($record === null) {
            self::notFound();
        }

        return self::hydrate($record);
    }

    /**
     * Create one manual payment. Money is handled only as decimal strings or
     * SQL DECIMAL values; no floating-point arithmetic is used.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function create(array $input, array $user): array
    {
        self::rejectUnknownCreateInputs($input);
        $values = self::validateValues($input);
        $recordedBy = self::authenticatedUserId($user);

        $pdo = Database::connection();
        if ($pdo->inTransaction()) {
            self::conflict(
                'TRANSACTION_CONFLICT',
                'The request could not be completed. Please try again.'
            );
        }

        try {
            $pdo->beginTransaction();

            // Order first: every payment writer takes this lock before the user
            // lock, and the payment sum is read from the locked order snapshot.
            $order = self::lockOrder($pdo, $values['order_id']);
            if ($order === null) {
                self::orderNotFound();
            }
            if (!isset($order['lifecycle'], $order['total_amount'])
                || !is_string($order['lifecycle'])
                || preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', (string) $order['total_amount']) !== 1
            ) {
                throw new RuntimeException('The locked order record is invalid.');
            }
            if ($order['lifecycle'] !== 'active') {
                self::conflict('ORDER_NOT_ACTIVE', 'Payments require an active order.');
            }

            self::requireActiveOwner($pdo, $recordedBy);

            $remaining = self::remainingBalance(
                $pdo,
                $values['order_id'],
                (string) $order['total_amount']
            );
            if (self::compareMoney($values['amount'], $remaining) > 0) {
                self::conflict(
                    'PAYMENT_EXCEEDS_BALANCE',
                    'Payment exceeds the remaining order balance.'
                );
            }

            $id = self::nextPaymentId($pdo);
            $statement = $pdo->prepare(
                'INSERT INTO payments '
                . '(id, order_id, payment_type, payment_date, amount, method, '
                . 'reference_number, notes, recorded_by) '
                . 'VALUES (:id, :order_id, :payment_type, :payment_date, :amount, :method, '
                . ':reference_number, :notes, :recorded_by)'
            );
            $statement->execute([
                'id' => $id,
                'order_id' => $values['order_id'],
                'payment_type' => $values['payment_type'],
                'payment_date' => $values['payment_date'],
                'amount' => $values['amount'],
                'method' => $values['method'],
                'reference_number' => $values['reference_number'],
                'notes' => $values['notes'],
                'recorded_by' => $recordedBy,
            ]);

            $record = self::findRecord($pdo, $id);
            if ($record === null) {
                throw new RuntimeException('The payment record could not be read after insertion.');
            }
            self::audit($pdo, $recordedBy, $id, $record);

            $pdo->commit();

            return self::hydrate($record);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Normalize an optional initial down-payment amount. A blank or omitted
     * value means no payment record. The same decimal rules as the dedicated
     * payment writer are used; no floats are involved.
     */
    public static function normalizeInitialDownPayment(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return self::normalizeMoney($value, 'Initial down payment');
    }

    /**
     * Open a request-local scope for the id allocated to an order that is
     * about to be inserted inside the current transaction.
     */
    public static function openInitialDownPaymentScope(PDO $pdo, string $orderId): string
    {
        if (!$pdo->inTransaction()) {
            self::conflict(
                'TRANSACTION_REQUIRED',
                'An initial down payment requires the order creation transaction.'
            );
        }

        $token = bin2hex(random_bytes(16));
        self::$initialPaymentScopes[spl_object_id($pdo)] = [
            'orderId' => $orderId,
            'token' => $token,
        ];

        return $token;
    }

    public static function closeInitialDownPaymentScope(PDO $pdo): void
    {
        unset(self::$initialPaymentScopes[spl_object_id($pdo)]);
    }

    /**
     * Internal writer for a new order's optional initial down payment.
     *
     * This method is not an API endpoint. It is callable only from the
     * new-order creation workflow, inside that workflow's existing
     * transaction. It never starts, commits, or rolls back a transaction;
     * failures propagate so the outer transaction rolls everything back.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function recordInitialDownPayment(
        PDO $pdo,
        string $scopeToken,
        string $orderId,
        mixed $amount,
        mixed $method,
        array $user,
        string $paymentDate
    ): array {
        if (!$pdo->inTransaction()) {
            self::conflict(
                'TRANSACTION_REQUIRED',
                'An initial down payment requires the order creation transaction.'
            );
        }

        // Consume the one-time scope before any further work. A missing,
        // mismatched, or replayed scope fails closed.
        $scopeKey = spl_object_id($pdo);
        $scope = self::$initialPaymentScopes[$scopeKey] ?? null;
        unset(self::$initialPaymentScopes[$scopeKey]);
        if (
            !is_array($scope)
            || !isset($scope['orderId'], $scope['token'])
            || !is_string($scope['token'])
            || $scope['orderId'] !== $orderId
            || !hash_equals($scope['token'], $scopeToken)
        ) {
            self::conflict(
                'INVALID_CREATION_SCOPE',
                'The initial payment must belong to the current order creation.'
            );
        }

        // Validate the amount here as well as in the caller; this writer never
        // trusts a caller to have normalized or bounded the value.
        $amount = self::normalizeInitialDownPayment($amount);
        if ($amount === null || self::compareMoney($amount, '0.00') <= 0) {
            self::invalidInput('Initial down payment must be a positive decimal amount.');
        }

        $recordedBy = self::authenticatedInitialRecorder($user);

        // Order row first, matching the lock order of PaymentService::create().
        $order = self::lockOrder($pdo, $orderId);
        if ($order === null) {
            self::orderNotFound();
        }
        if (
            !isset($order['lifecycle'], $order['total_amount'], $order['created_by'])
            || !is_string($order['lifecycle'])
            || preg_match('/^\d{1,13}(?:\.\d{1,2})?$/', (string) $order['total_amount']) !== 1
        ) {
            throw new RuntimeException('The locked order record is invalid.');
        }
        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Payments require an active order.');
        }
        if ((string) $order['created_by'] !== $recordedBy) {
            self::permissionDenied();
        }

        $statement = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE order_id = :order_id');
        $statement->execute(['order_id' => $orderId]);
        if ((int) $statement->fetchColumn() > 0) {
            self::conflict('PAYMENT_ALREADY_RECORDED', 'This order already has a recorded payment.');
        }

        // Recorder row second; the PAY sequence is locked afterwards.
        self::requireActiveInitialRecorder($pdo, $recordedBy);

        $remaining = self::remainingBalance($pdo, $orderId, (string) $order['total_amount']);
        if (self::compareMoney($amount, $remaining) > 0) {
            self::conflict(
                'PAYMENT_EXCEEDS_BALANCE',
                'Payment exceeds the remaining order balance.'
            );
        }

        $method = self::requiredText($method, 'Payment method', 40);
        $date = self::validateDate($paymentDate, 'Payment date');

        $id = self::nextPaymentId($pdo);
        $statement = $pdo->prepare(
            'INSERT INTO payments '
            . '(id, order_id, payment_type, payment_date, amount, method, '
            . 'reference_number, notes, recorded_by) '
            . 'VALUES (:id, :order_id, :payment_type, :payment_date, :amount, :method, '
            . ':reference_number, :notes, :recorded_by)'
        );
        $statement->execute([
            'id' => $id,
            'order_id' => $orderId,
            'payment_type' => 'Down Payment',
            'payment_date' => $date,
            'amount' => $amount,
            'method' => $method,
            'reference_number' => null,
            'notes' => null,
            'recorded_by' => $recordedBy,
        ]);

        $record = self::findRecord($pdo, $id);
        if ($record === null) {
            throw new RuntimeException('The payment record could not be read after insertion.');
        }
        self::audit($pdo, $recordedBy, $id, $record);

        return self::hydrate($record);
    }

    /**
     * Authenticated recorder for the order-creation path. Both roles are
     * permitted here; the dedicated Payments API remains Owner-only.
     *
     * @param array<string, mixed> $user
     */
    private static function authenticatedInitialRecorder(array $user): string
    {
        $id = $user['id'] ?? null;
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid authenticated session is required.');
        }
        $role = $user['role'] ?? null;
        if ($role !== 'Owner' && $role !== 'Employee') {
            self::permissionDenied();
        }

        return trim($id);
    }

    private static function requireActiveInitialRecorder(PDO $pdo, string $userId): void
    {
        $statement = $pdo->prepare(
            "SELECT id FROM users WHERE id = :id "
            . "AND role IN ('Owner', 'Employee') AND status = 'Active' FOR UPDATE"
        );
        $statement->execute(['id' => $userId]);
        if ($statement->fetchColumn() === false) {
            self::permissionDenied();
        }
    }

    private static function paymentSelect(): string
    {
        return 'SELECT p.id, p.order_id, p.payment_type, p.payment_date, p.amount, p.method, '
            . 'p.reference_number, p.notes, p.recorded_by, u.full_name AS recorded_by_name, '
            . 'p.created_at, p.updated_at '
            . 'FROM payments p LEFT JOIN users u ON u.id = p.recorded_by ';
    }

    /** @return array<string, mixed>|null */
    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(self::paymentSelect() . 'WHERE p.id = :id');
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed>|null */
    private static function lockOrder(PDO $pdo, string $orderId): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM orders WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $orderId]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    private static function requireActiveOwner(PDO $pdo, string $userId): void
    {
        $statement = $pdo->prepare(
            "SELECT id FROM users WHERE id = :id AND role = 'Owner' AND status = 'Active' FOR UPDATE"
        );
        $statement->execute(['id' => $userId]);
        if ($statement->fetchColumn() === false) {
            self::permissionDenied();
        }
    }

    private static function remainingBalance(PDO $pdo, string $orderId, string $totalAmount): string
    {
        $statement = $pdo->prepare(
            'SELECT CAST(:total_amount AS DECIMAL(20,2)) '
            . '- COALESCE(SUM(amount), CAST(0 AS DECIMAL(20,2))) AS remaining_balance '
            . 'FROM payments WHERE order_id = :order_id'
        );
        $statement->execute([
            'total_amount' => $totalAmount,
            'order_id' => $orderId,
        ]);
        $remaining = $statement->fetchColumn();
        if ($remaining === false || !is_scalar($remaining)) {
            throw new RuntimeException('The remaining balance could not be calculated.');
        }

        return self::normalizeBalance((string) $remaining);
    }

    /**
     * Normalize a DECIMAL balance returned by the database. The sign and
     * two-decimal precision must survive intact; no floats are involved.
     */
    private static function normalizeBalance(string $value): string
    {
        if (preg_match('/^(-?\d{1,20})(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            throw new RuntimeException('The remaining balance could not be calculated.');
        }

        return $matches[1] . '.' . str_pad($matches[2] ?? '', 2, '0');
    }

    private static function nextPaymentId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('PAY', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'PAY' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM payments WHERE id REGEXP '^PAY-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The payment ID sequence is invalid.');
        }

        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'PAY'");
        $statement->execute(['next' => $next + 1]);

        return 'PAY-' . $next;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'orderId' => (string) $record['order_id'],
            'paymentType' => (string) $record['payment_type'],
            'paymentDate' => (string) $record['payment_date'],
            'date' => (string) $record['payment_date'],
            'amount' => (string) $record['amount'],
            'method' => (string) $record['method'],
            'referenceNumber' => $record['reference_number'] === null
                ? null
                : (string) $record['reference_number'],
            'notes' => $record['notes'] === null ? null : (string) $record['notes'],
            'recordedBy' => $record['recorded_by'] === null ? null : (string) $record['recorded_by'],
            'recordedByName' => $record['recorded_by_name'] === null
                ? null
                : (string) $record['recorded_by_name'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ];
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid payment ID is required.');
        }

        return trim($id);
    }

    /** @param array<string, mixed> $input */
    private static function rejectUnknownCreateInputs(array $input): void
    {
        foreach (array_keys($input) as $field) {
            if (!in_array($field, self::ALLOWED_CREATE_INPUTS, true)) {
                self::invalidInput('The payment request contains unsupported fields.');
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function validateValues(array $input): array
    {
        $orderId = $input['orderId'] ?? null;
        if (!is_string($orderId) || trim($orderId) === '' || strlen($orderId) > 40) {
            self::invalidInput('A valid order ID is required.');
        }

        $paymentType = $input['paymentType'] ?? null;
        if (!is_string($paymentType) || !in_array($paymentType, self::PAYMENT_TYPES, true)) {
            self::invalidInput('Select Down Payment or Additional Payment.');
        }

        return [
            'order_id' => trim($orderId),
            'payment_type' => $paymentType,
            'payment_date' => self::resolvePaymentDate($input),
            'amount' => self::normalizeMoney($input['amount'] ?? null, 'Payment amount'),
            'method' => self::requiredText($input['method'] ?? null, 'Payment method', 40),
            'reference_number' => self::resolveReference($input),
            'notes' => self::optionalLongText($input['notes'] ?? '', 'Notes'),
        ];
    }

    /** @param array<string, mixed> $input */
    private static function resolvePaymentDate(array $input): string
    {
        if (array_key_exists('date', $input)) {
            $date = self::validateDate($input['date'], 'Payment date');
            if (array_key_exists('paymentDate', $input)) {
                $alias = self::validateDate($input['paymentDate'], 'Payment date');
                if ($alias !== $date) {
                    self::invalidInput('The payment date fields must match.');
                }
            }

            return $date;
        }

        return self::validateDate($input['paymentDate'] ?? null, 'Payment date');
    }

    /** @param array<string, mixed> $input */
    private static function resolveReference(array $input): ?string
    {
        $reference = array_key_exists('referenceNumber', $input)
            ? self::optionalText($input['referenceNumber'], 'Reference number', 100)
            : null;
        if (array_key_exists('reference', $input)) {
            $alias = self::optionalText($input['reference'], 'Reference number', 100);
            if ($alias !== null && $reference !== null && $alias !== $reference) {
                self::invalidInput('The reference number fields must match.');
            }
            $reference ??= $alias;
        }

        return $reference;
    }

    /** @param array<string, mixed> $user */
    private static function authenticatedUserId(array $user): string
    {
        $id = $user['id'] ?? null;
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid authenticated session is required.');
        }
        if (($user['role'] ?? null) !== 'Owner') {
            self::permissionDenied();
        }

        return trim($id);
    }

    private static function normalizeMoney(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must be a decimal value.');
        }

        $value = trim($value);
        if (preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            self::invalidInput(sprintf(
                '%s must be nonnegative with no more than two decimal places.',
                $label
            ));
        }
        $whole = ltrim($matches[1], '0') ?: '0';
        $normalized = $whole . '.' . str_pad($matches[2] ?? '', 2, '0');
        if (self::compareMoney($normalized, '0.00') <= 0) {
            self::invalidInput($label . ' must be greater than zero.');
        }

        return $normalized;
    }

    private static function compareMoney(string $left, string $right): int
    {
        $leftNegative = str_starts_with($left, '-');
        $rightNegative = str_starts_with($right, '-');
        $left = ltrim($left, '-');
        $right = ltrim($right, '-');

        if ($leftNegative !== $rightNegative) {
            return $leftNegative ? -1 : 1;
        }

        [$leftWhole, $leftFraction] = array_pad(explode('.', $left, 2), 2, '00');
        [$rightWhole, $rightFraction] = array_pad(explode('.', $right, 2), 2, '00');
        $leftWhole = ltrim($leftWhole, '0') ?: '0';
        $rightWhole = ltrim($rightWhole, '0') ?: '0';
        $comparison = strlen($leftWhole) <=> strlen($rightWhole);
        if ($comparison === 0) {
            $comparison = strcmp($leftWhole, $rightWhole) <=> 0;
        }
        if ($comparison === 0) {
            $comparison = strcmp(str_pad($leftFraction, 2, '0'), str_pad($rightFraction, 2, '0')) <=> 0;
        }

        return $leftNegative ? -$comparison : $comparison;
    }

    private static function validateDate(mixed $value, string $label): string
    {
        if (
            !is_string($value)
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
        ) {
            self::invalidInput($label . ' must be a real date in YYYY-MM-DD format.');
        }

        return $value;
    }

    private static function requiredText(mixed $value, string $label, int $maximum): string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must contain text.');
        }
        $value = trim($value);
        if ($value === '') {
            self::invalidInput($label . ' is required.');
        }
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value, $matches);
        if (!is_int($length) || $length > $maximum) {
            self::invalidInput(sprintf('%s must be no more than %d characters.', $label, $maximum));
        }

        return $value;
    }

    private static function optionalText(mixed $value, string $label, int $maximum): ?string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must contain text.');
        }
        $value = trim($value);
        $length = function_exists('mb_strlen')
            ? mb_strlen($value, 'UTF-8')
            : preg_match_all('/./us', $value, $matches);
        if (!is_int($length) || $length > $maximum) {
            self::invalidInput(sprintf('%s must be no more than %d characters.', $label, $maximum));
        }

        return $value === '' ? null : $value;
    }

    private static function optionalLongText(mixed $value, string $label): ?string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must contain text.');
        }
        $value = trim($value);
        if (strlen($value) > 65535) {
            self::invalidInput($label . ' is too long.');
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $record
     * @return string|null
     */
    private static function jsonValues(array $record): ?string
    {
        return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $record */
    private static function audit(PDO $pdo, string $userId, string $paymentId, array $record): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO audit_log '
            . '(user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . 'VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, '
            . ':ip_address, :user_agent)'
        );
        $statement->execute([
            'user_id' => $userId,
            'action' => 'payment.create',
            'entity_type' => 'payment',
            'entity_id' => $paymentId,
            'old_values' => null,
            'new_values' => self::jsonValues($record),
            'ip_address' => self::clientIp(),
            'user_agent' => self::userAgent(),
        ]);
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
        throw new PaymentServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function orderNotFound(): never
    {
        throw new PaymentServiceException('ORDER_NOT_FOUND', 'Order not found.', 404);
    }

    private static function conflict(string $code, string $message): never
    {
        throw new PaymentServiceException($code, $message, 409);
    }

    private static function permissionDenied(): never
    {
        throw new PaymentServiceException(
            'PERMISSION_DENIED',
            'You do not have permission to perform this action.',
            403
        );
    }

    private static function notFound(): never
    {
        throw new PaymentServiceException('PAYMENT_NOT_FOUND', 'Payment not found.', 404);
    }
}
