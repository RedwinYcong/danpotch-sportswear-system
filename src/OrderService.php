<?php

declare(strict_types=1);

final class OrderServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class OrderService
{
    private const STATUSES = [
        'Pending',
        'Design Preparation',
        'Design Approved',
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed',
    ];

    private const ALLOWED_SAVE_INPUTS = [
        '_csrf',
        'id',
        'customerId',
        'productId',
        'team',
        'design',
        'sizes',
        'quantity',
        'date',
        'due',
        'notes',
    ];

    /** @return array<int, array<string, mixed>> */
    public static function all(mixed $view = 'active'): array
    {
        if (!is_string($view) || !in_array($view, ['active', 'archived', 'deleted'], true)) {
            self::invalidInput('A valid order view is required.');
        }

        $statement = Database::connection()->prepare(
            self::orderSelect() . 'WHERE o.lifecycle = :lifecycle ORDER BY o.due_date, o.id'
        );
        $statement->execute(['lifecycle' => $view]);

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

        $order = self::hydrate($record);
        $statement = $pdo->prepare(
            'SELECT h.previous_status, h.new_status, h.changed_by, u.full_name AS changed_by_name, '
            . 'h.notes, h.changed_at FROM order_status_history h '
            . 'LEFT JOIN users u ON u.id = h.changed_by WHERE h.order_id = :order_id '
            . 'ORDER BY h.changed_at, h.id'
        );
        $statement->execute(['order_id' => $id]);
        $order['statusHistory'] = array_map(
            static fn (array $entry): array => [
                'previousStatus' => $entry['previous_status'] === null ? null : (string) $entry['previous_status'],
                'newStatus' => (string) $entry['new_status'],
                'changedBy' => $entry['changed_by'] === null ? null : (string) $entry['changed_by'],
                'changedByName' => $entry['changed_by_name'] === null ? null : (string) $entry['changed_by_name'],
                'notes' => $entry['notes'] === null ? null : (string) $entry['notes'],
                'changedAt' => (string) $entry['changed_at'],
            ],
            $statement->fetchAll()
        );

        return $order;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{order: array<string, mixed>, created: bool}
     */
    public static function save(array $input, array $user): array
    {
        self::rejectProtectedInputs($input);
        $rawId = $input['id'] ?? null;
        $creating = $rawId === null || $rawId === '';
        $id = $creating ? null : self::validateId($rawId);
        $values = self::validateValues($input);

        if ($creating) {
            if (!array_key_exists('productId', $input)) {
                self::invalidInput('Select an active product.');
            }
            $productId = self::validateId($input['productId']);

            $order = Database::transaction(
                static function (PDO $pdo) use ($values, $productId, $user): array {
                    self::requireCustomer($pdo, $values['customer_id']);
                    $product = self::lockActiveProduct($pdo, $productId);
                    $financials = self::calculateFinancials(
                        $pdo,
                        $values['quantity'],
                        (string) $product['selling_price'],
                        'NONE',
                        '0.00',
                        [
                            'shorts_cost_snapshot' => (string) $product['shorts_cost'],
                            'upper_jersey_cost_snapshot' => (string) $product['upper_jersey_cost'],
                            'cutting_labor_rate_snapshot' => (string) $product['cutting_labor_rate'],
                            'heat_pressing_labor_rate_snapshot' => (string) $product['heat_pressing_labor_rate'],
                            'printing_labor_rate_snapshot' => (string) $product['printing_labor_rate'],
                        ]
                    );
                    $id = self::nextId($pdo);
                    $status = self::defaultStatus($pdo);

                    $statement = $pdo->prepare(
                        'INSERT INTO orders '
                        . '(id, customer_id, product_id, team, design_description, size_breakdown, quantity, '
                        . 'unit_selling_price, discount_type, discount_value, discount_amount, gross_amount, '
                        . 'total_amount, shorts_cost_snapshot, upper_jersey_cost_snapshot, '
                        . 'cutting_labor_rate_snapshot, heat_pressing_labor_rate_snapshot, '
                        . 'printing_labor_rate_snapshot, estimated_production_cost, estimated_profit, '
                        . 'order_date, due_date, notes, order_status, lifecycle, created_by) '
                        . 'VALUES (:id, :customer_id, :product_id, :team, :design_description, '
                        . ':size_breakdown, :quantity, :unit_selling_price, :discount_type, '
                        . ':discount_value, :discount_amount, :gross_amount, :total_amount, '
                        . ':shorts_cost_snapshot, :upper_jersey_cost_snapshot, '
                        . ':cutting_labor_rate_snapshot, :heat_pressing_labor_rate_snapshot, '
                        . ':printing_labor_rate_snapshot, :estimated_production_cost, :estimated_profit, '
                        . ':order_date, :due_date, :notes, :order_status, :lifecycle, :created_by)'
                    );
                    $statement->execute(array_merge(
                        [
                            'id' => $id,
                            'product_id' => $productId,
                            'unit_selling_price' => (string) $product['selling_price'],
                            'discount_type' => 'NONE',
                            'discount_value' => '0.00',
                            'order_status' => $status,
                            'lifecycle' => 'active',
                            'created_by' => $user['id'],
                        ],
                        $values,
                        $financials,
                        [
                            'shorts_cost_snapshot' => (string) $product['shorts_cost'],
                            'upper_jersey_cost_snapshot' => (string) $product['upper_jersey_cost'],
                            'cutting_labor_rate_snapshot' => (string) $product['cutting_labor_rate'],
                            'heat_pressing_labor_rate_snapshot' => (string) $product['heat_pressing_labor_rate'],
                            'printing_labor_rate_snapshot' => (string) $product['printing_labor_rate'],
                        ]
                    ));

                    self::insertStatusHistory($pdo, $id, null, $status, $user, 'Order created.');
                    $raw = self::rawOrder($pdo, $id, false);
                    self::audit($pdo, $user, 'order.create', $id, null, $raw);

                    return self::findRecord($pdo, $id);
                }
            );

            return ['order' => self::hydrate($order), 'created' => true];
        }

        $order = Database::transaction(
            static function (PDO $pdo) use ($id, $input, $values, $user): array {
                $oldRecord = self::rawOrder($pdo, $id, true);
                if ($oldRecord === null) {
                    self::notFound();
                }
                if ($oldRecord['lifecycle'] !== 'active') {
                    self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before editing it.');
                }
                if (array_key_exists('productId', $input)) {
                    $suppliedProductId = self::validateId($input['productId']);
                    if ($suppliedProductId !== $oldRecord['product_id']) {
                        self::invalidInput('The order product cannot be changed after creation.');
                    }
                }

                self::requireCustomer($pdo, $values['customer_id']);
                $quantityChanged = $values['quantity'] !== (int) $oldRecord['quantity'];
                if ($quantityChanged) {
                    self::preventWorkflowQuantityChange($pdo, $id);
                }

                $financials = self::calculateFinancials(
                    $pdo,
                    $values['quantity'],
                    (string) $oldRecord['unit_selling_price'],
                    (string) $oldRecord['discount_type'],
                    (string) $oldRecord['discount_value'],
                    [
                        'shorts_cost_snapshot' => (string) $oldRecord['shorts_cost_snapshot'],
                        'upper_jersey_cost_snapshot' => (string) $oldRecord['upper_jersey_cost_snapshot'],
                        'cutting_labor_rate_snapshot' => (string) $oldRecord['cutting_labor_rate_snapshot'],
                        'heat_pressing_labor_rate_snapshot' => (string) $oldRecord['heat_pressing_labor_rate_snapshot'],
                        'printing_labor_rate_snapshot' => (string) $oldRecord['printing_labor_rate_snapshot'],
                    ]
                );
                self::preventTotalBelowPayments($pdo, $id, $financials['total_amount']);

                $statement = $pdo->prepare(
                    'UPDATE orders SET customer_id = :customer_id, team = :team, '
                    . 'design_description = :design_description, size_breakdown = :size_breakdown, '
                    . 'quantity = :quantity, discount_amount = :discount_amount, '
                    . 'gross_amount = :gross_amount, total_amount = :total_amount, '
                    . 'estimated_production_cost = :estimated_production_cost, '
                    . 'estimated_profit = :estimated_profit, order_date = :order_date, '
                    . 'due_date = :due_date, notes = :notes WHERE id = :id'
                );
                $statement->execute(array_merge($values, $financials, ['id' => $id]));
                $newRecord = self::rawOrder($pdo, $id, false);
                self::audit($pdo, $user, 'order.update', $id, $oldRecord, $newRecord);

                return self::findRecord($pdo, $id);
            }
        );

        return ['order' => self::hydrate($order), 'created' => false];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function changeStatus(array $input, array $user): array
    {
        $id = self::validateId($input['id'] ?? null);
        $status = $input['status'] ?? null;
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            self::invalidInput('Select a valid order status.');
        }

        return Database::transaction(
            static function (PDO $pdo) use ($id, $status, $user): array {
                $oldRecord = self::rawOrder($pdo, $id, true);
                if ($oldRecord === null) {
                    self::notFound();
                }
                if ($oldRecord['lifecycle'] !== 'active') {
                    self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before changing its status.');
                }
                if ($oldRecord['order_status'] === $status) {
                    return self::findRecord($pdo, $id);
                }

                $statement = $pdo->prepare('UPDATE orders SET order_status = :status WHERE id = :id');
                $statement->execute(['status' => $status, 'id' => $id]);
                self::insertStatusHistory(
                    $pdo,
                    $id,
                    (string) $oldRecord['order_status'],
                    $status,
                    $user,
                    null
                );
                $newRecord = self::rawOrder($pdo, $id, false);
                self::audit($pdo, $user, 'order.status.update', $id, $oldRecord, $newRecord);

                return self::findRecord($pdo, $id);
            }
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function changeLifecycle(array $input, array $user): array
    {
        $id = self::validateId($input['id'] ?? null);
        $action = $input['action'] ?? null;
        if (!is_string($action) || !in_array($action, ['archive', 'delete', 'restore'], true)) {
            self::invalidInput('A valid lifecycle action is required.');
        }
        if ($action === 'delete' && $user['role'] !== 'Owner') {
            self::permissionDenied();
        }

        return Database::transaction(
            static function (PDO $pdo) use ($id, $action, $user): array {
                $oldRecord = self::rawOrder($pdo, $id, true);
                if ($oldRecord === null) {
                    self::notFound();
                }
                $current = (string) $oldRecord['lifecycle'];

                if ($action === 'archive') {
                    if ($current !== 'active') {
                        self::conflict('ORDER_STATE_CONFLICT', 'Only active orders can be archived.');
                    }
                    $newLifecycle = 'archived';
                    $deletedAt = null;
                } elseif ($action === 'delete') {
                    if (!in_array($current, ['active', 'archived'], true)) {
                        self::conflict('ORDER_STATE_CONFLICT', 'The order is already deleted.');
                    }
                    $newLifecycle = 'deleted';
                    $deletedAt = 'NOW()';
                } else {
                    if (!in_array($current, ['archived', 'deleted'], true)) {
                        self::conflict('ORDER_STATE_CONFLICT', 'Only archived or deleted orders can be restored.');
                    }
                    if ($current === 'deleted' && $user['role'] !== 'Owner') {
                        self::permissionDenied();
                    }
                    $newLifecycle = 'active';
                    $deletedAt = null;
                }

                $sql = 'UPDATE orders SET lifecycle = :lifecycle, deleted_at = '
                    . ($deletedAt === 'NOW()' ? 'NOW()' : 'NULL') . ' WHERE id = :id';
                $statement = $pdo->prepare($sql);
                $statement->execute(['lifecycle' => $newLifecycle, 'id' => $id]);
                $newRecord = self::rawOrder($pdo, $id, false);
                self::audit($pdo, $user, 'order.' . $action, $id, $oldRecord, $newRecord);

                return self::findRecord($pdo, $id);
            }
        );
    }

    private static function orderSelect(): string
    {
        $unitCost = '(o.shorts_cost_snapshot + o.upper_jersey_cost_snapshot '
            . '+ o.cutting_labor_rate_snapshot + o.heat_pressing_labor_rate_snapshot '
            . '+ o.printing_labor_rate_snapshot)';

        return 'SELECT o.*, c.name AS customer_name, c.phone AS customer_phone, '
            . 'c.email AS customer_email, p.name AS product_name, p.category AS product_category, '
            . $unitCost . ' AS unit_production_cost, '
            . 'COALESCE(f.payments_received, 0.00) AS payments_received, '
            . 'COALESCE(f.remaining_balance, o.total_amount, 0.00) AS remaining_balance, '
            . "COALESCE(f.payment_status, 'Unpaid') AS payment_status, "
            . 'COALESCE(dp.down_payment, 0.00) AS down_payment, '
            . 'd.days_remaining, d.deadline_priority '
            . 'FROM orders o '
            . 'INNER JOIN customers c ON c.id = o.customer_id '
            . 'INNER JOIN products p ON p.id = o.product_id '
            . 'LEFT JOIN vw_order_financials f ON f.order_id = o.id '
            . 'LEFT JOIN ('
            . "SELECT order_id, SUM(amount) AS down_payment FROM payments "
            . "WHERE payment_type = 'Down Payment' GROUP BY order_id"
            . ') dp ON dp.order_id = o.id '
            . 'LEFT JOIN vw_active_order_deadlines d ON d.order_id = o.id ';
    }

    /** @return array<string, mixed>|null */
    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(self::orderSelect() . 'WHERE o.id = :id');
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed>|null */
    private static function rawOrder(PDO $pdo, string $id, bool $lock): ?array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM orders WHERE id = :id' . ($lock ? ' FOR UPDATE' : '')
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
            'customerId' => (string) $record['customer_id'],
            'customerName' => (string) $record['customer_name'],
            'customerPhone' => $record['customer_phone'] === null ? null : (string) $record['customer_phone'],
            'customerEmail' => $record['customer_email'] === null ? null : (string) $record['customer_email'],
            'productId' => (string) $record['product_id'],
            'productName' => (string) $record['product_name'],
            'productCategory' => (string) $record['product_category'],
            'team' => $record['team'] === null ? null : (string) $record['team'],
            'design' => $record['design_description'] === null ? null : (string) $record['design_description'],
            'sizes' => $record['size_breakdown'] === null ? null : (string) $record['size_breakdown'],
            'quantity' => (int) $record['quantity'],
            'unitSellingPrice' => (string) $record['unit_selling_price'],
            'discountType' => (string) $record['discount_type'],
            'discountValue' => (string) $record['discount_value'],
            'discountAmount' => (string) $record['discount_amount'],
            'grossAmount' => (string) $record['gross_amount'],
            'totalAmount' => (string) $record['total_amount'],
            'shortsCost' => (string) $record['shorts_cost_snapshot'],
            'upperJerseyCost' => (string) $record['upper_jersey_cost_snapshot'],
            'cuttingLaborRate' => (string) $record['cutting_labor_rate_snapshot'],
            'heatPressingLaborRate' => (string) $record['heat_pressing_labor_rate_snapshot'],
            'printingLaborRate' => (string) $record['printing_labor_rate_snapshot'],
            'unitProductionCost' => (string) $record['unit_production_cost'],
            'estimatedProductionCost' => (string) $record['estimated_production_cost'],
            'estimatedProfit' => (string) $record['estimated_profit'],
            'date' => (string) $record['order_date'],
            'due' => (string) $record['due_date'],
            'notes' => $record['notes'] === null ? null : (string) $record['notes'],
            'status' => (string) $record['order_status'],
            'lifecycle' => (string) $record['lifecycle'],
            'deletedAt' => $record['deleted_at'] === null ? null : (string) $record['deleted_at'],
            'paymentsReceived' => (string) $record['payments_received'],
            'downPayment' => (string) $record['down_payment'],
            'remainingBalance' => (string) $record['remaining_balance'],
            'paymentStatus' => (string) $record['payment_status'],
            'daysRemaining' => $record['days_remaining'] === null ? null : (int) $record['days_remaining'],
            'deadlinePriority' => $record['deadline_priority'] === null ? null : (string) $record['deadline_priority'],
            'createdBy' => $record['created_by'] === null ? null : (string) $record['created_by'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function validateValues(array $input): array
    {
        $customerId = self::validateId($input['customerId'] ?? null);
        $quantity = $input['quantity'] ?? null;
        if (!is_string($quantity) || preg_match('/^[1-9]\d*$/', $quantity) !== 1) {
            self::invalidInput('Quantity must be a positive whole number.');
        }
        if (strlen($quantity) > 10 || (int) $quantity > 4294967295) {
            self::invalidInput('Quantity is too large.');
        }
        $quantity = (int) $quantity;

        $date = self::validateDate($input['date'] ?? null, 'Order date');
        $due = self::validateDate($input['due'] ?? null, 'Due date');
        if ($due < $date) {
            self::invalidInput('Due date must not be earlier than the order date.');
        }

        $team = self::optionalText($input['team'] ?? '', 'Team', 160);
        $sizes = self::optionalText($input['sizes'] ?? '', 'Size breakdown', 255);
        $design = self::optionalLongText($input['design'] ?? '', 'Design description');
        $notes = self::optionalLongText($input['notes'] ?? '', 'Notes');

        return [
            'customer_id' => $customerId,
            'team' => $team,
            'design_description' => $design,
            'size_breakdown' => $sizes,
            'quantity' => $quantity,
            'order_date' => $date,
            'due_date' => $due,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $input */
    private static function rejectProtectedInputs(array $input): void
    {
        foreach (array_keys($input) as $field) {
            if (!in_array($field, self::ALLOWED_SAVE_INPUTS, true)) {
                self::invalidInput('Financial snapshots, totals, payments, and workflow state cannot be overridden here.');
            }
        }
    }

    private static function validateId(mixed $id): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid record ID is required.');
        }

        return trim($id);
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

    private static function requireCustomer(PDO $pdo, string $customerId): void
    {
        $statement = $pdo->prepare('SELECT id FROM customers WHERE id = :id');
        $statement->execute(['id' => $customerId]);
        if ($statement->fetchColumn() === false) {
            self::invalidInput('Select an existing customer.');
        }
    }

    /** @return array<string, mixed> */
    private static function lockActiveProduct(PDO $pdo, string $productId): array
    {
        $statement = $pdo->prepare(
            'SELECT id, selling_price, shorts_cost, upper_jersey_cost, cutting_labor_rate, '
            . 'heat_pressing_labor_rate, printing_labor_rate FROM products '
            . 'WHERE id = :id AND is_active = TRUE LOCK IN SHARE MODE'
        );
        $statement->execute(['id' => $productId]);
        $product = $statement->fetch();
        if (!is_array($product)) {
            self::invalidInput('Select an active product.');
        }

        return $product;
    }

    /**
     * @param array<string, string> $snapshots
     * @return array{discount_amount: string, gross_amount: string, total_amount: string, estimated_production_cost: string, estimated_profit: string}
     */
    private static function calculateFinancials(
        PDO $pdo,
        int $quantity,
        string $unitPrice,
        string $discountType,
        string $discountValue,
        array $snapshots
    ): array {
        if (!in_array($discountType, ['NONE', 'PERCENTAGE', 'FIXED'], true)) {
            throw new RuntimeException('The stored order discount type is invalid.');
        }

        $discountExpression = match ($discountType) {
            'NONE' => 'CAST(0.00 AS DECIMAL(15,2))',
            'PERCENTAGE' => 'ROUND(base.gross_amount * CAST(:discount_value AS DECIMAL(13,2)) / 100, 2)',
            'FIXED' => 'CAST(:discount_value AS DECIMAL(15,2))',
        };
        $parameters = [
            'quantity_gross' => $quantity,
            'quantity_cost' => $quantity,
            'unit_price' => $unitPrice,
            'shorts_cost' => $snapshots['shorts_cost_snapshot'],
            'upper_jersey_cost' => $snapshots['upper_jersey_cost_snapshot'],
            'cutting_labor_rate' => $snapshots['cutting_labor_rate_snapshot'],
            'heat_pressing_labor_rate' => $snapshots['heat_pressing_labor_rate_snapshot'],
            'printing_labor_rate' => $snapshots['printing_labor_rate_snapshot'],
        ];
        if ($discountType !== 'NONE') {
            $parameters['discount_value'] = $discountValue;
        }

        $statement = $pdo->prepare(
            'SELECT gross_amount, discount_amount, gross_amount - discount_amount AS total_amount, '
            . 'estimated_production_cost, '
            . 'gross_amount - discount_amount - estimated_production_cost AS estimated_profit '
            . 'FROM (SELECT base.*, ' . $discountExpression . ' AS discount_amount FROM ('
            . 'SELECT ROUND(CAST(:quantity_gross AS UNSIGNED) * CAST(:unit_price AS DECIMAL(13,2)), 2) AS gross_amount, '
            . 'ROUND(CAST(:quantity_cost AS UNSIGNED) * ('
            . 'CAST(:shorts_cost AS DECIMAL(13,2)) + CAST(:upper_jersey_cost AS DECIMAL(13,2)) '
            . '+ CAST(:cutting_labor_rate AS DECIMAL(13,2)) '
            . '+ CAST(:heat_pressing_labor_rate AS DECIMAL(13,2)) '
            . '+ CAST(:printing_labor_rate AS DECIMAL(13,2))), 2) AS estimated_production_cost'
            . ') base) calculations'
        );
        $statement->execute($parameters);
        $financials = $statement->fetch();
        if (!is_array($financials)) {
            throw new RuntimeException('Order financial calculations failed.');
        }

        foreach ($financials as $value) {
            if (preg_match('/^-?\d{1,13}\.\d{2}$/', (string) $value) !== 1) {
                self::invalidInput('The calculated order amount exceeds database limits.');
            }
        }
        if (self::compareMoney((string) $financials['total_amount'], '0.00') < 0) {
            self::conflict('ORDER_TOTAL_INVALID', 'The order total cannot be negative.');
        }

        return [
            'discount_amount' => (string) $financials['discount_amount'],
            'gross_amount' => (string) $financials['gross_amount'],
            'total_amount' => (string) $financials['total_amount'],
            'estimated_production_cost' => (string) $financials['estimated_production_cost'],
            'estimated_profit' => (string) $financials['estimated_profit'],
        ];
    }

    private static function preventWorkflowQuantityChange(PDO $pdo, string $orderId): void
    {
        foreach (['lineup_entries', 'lineup_reviews', 'production_tasks'] as $table) {
            $statement = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE order_id = :order_id");
            $statement->execute(['order_id' => $orderId]);
            if ((int) $statement->fetchColumn() > 0) {
                self::conflict(
                    'ORDER_WORKFLOW_EXISTS',
                    'Quantity cannot change after lineup or production records exist.'
                );
            }
        }
    }

    private static function preventTotalBelowPayments(PDO $pdo, string $orderId, string $total): void
    {
        $statement = $pdo->prepare('SELECT COALESCE(SUM(amount), 0.00) FROM payments WHERE order_id = :order_id');
        $statement->execute(['order_id' => $orderId]);
        $payments = (string) $statement->fetchColumn();
        if (self::compareMoney($total, $payments) < 0) {
            self::conflict(
                'ORDER_TOTAL_BELOW_PAYMENTS',
                'Order total cannot be less than payments already recorded.'
            );
        }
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

    private static function defaultStatus(PDO $pdo): string
    {
        $statement = $pdo->query('SELECT default_order_status FROM settings WHERE id = 1');
        $status = $statement->fetchColumn();

        return is_string($status) && in_array($status, self::STATUSES, true) ? $status : 'Pending';
    }

    /** @param array<string, mixed> $user */
    private static function insertStatusHistory(
        PDO $pdo,
        string $orderId,
        ?string $previous,
        string $new,
        array $user,
        ?string $notes
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO order_status_history '
            . '(order_id, previous_status, new_status, changed_by, notes) '
            . 'VALUES (:order_id, :previous_status, :new_status, :changed_by, :notes)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'previous_status' => $previous,
            'new_status' => $new,
            'changed_by' => $user['id'],
            'notes' => $notes,
        ]);
    }

    private static function nextId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('ORD', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'ORD' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM orders WHERE id REGEXP '^ORD-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The order ID sequence is invalid.');
        }

        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'ORD'");
        $statement->execute(['next' => $next + 1]);

        return 'ORD-' . $next;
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
        string $orderId,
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
            'entity_type' => 'order',
            'entity_id' => $orderId,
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
        throw new OrderServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new OrderServiceException('ORDER_NOT_FOUND', 'Order not found.', 404);
    }

    private static function conflict(string $code, string $message): never
    {
        throw new OrderServiceException($code, $message, 409);
    }

    private static function permissionDenied(): never
    {
        throw new OrderServiceException(
            'PERMISSION_DENIED',
            'You do not have permission to perform this action.',
            403
        );
    }
}
