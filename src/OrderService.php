<?php

declare(strict_types=1);

// The order-creation workflow records its optional initial down payment through
// PaymentService's internal writer. Services are loaded individually by API
// endpoints, so the dependency is declared here rather than in an endpoint.
require_once __DIR__ . '/PaymentService.php';
require_once __DIR__ . '/LineupService.php';
require_once __DIR__ . '/ProductionService.php';
require_once __DIR__ . '/InventoryService.php';
require_once __DIR__ . '/DeadlineService.php';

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

    /** The only permitted order-status transitions: immediate next step. */
    private const STATUS_FLOW = [
        'Pending' => 'Design Preparation',
        'Design Preparation' => 'Design Approved',
        'Design Approved' => 'In Production',
        'In Production' => 'Quality Checking',
        'Quality Checking' => 'Ready for Pickup',
        'Ready for Pickup' => 'Completed',
    ];

    /** @var array<int, string> */
    private const PRODUCTION_AND_LATER_STATUSES = [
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
        'downPayment',
        'downPaymentMethod',
    ];

    private const ALLOWED_PRICE_REQUEST_INPUTS = [
        '_csrf',
        'orderId',
        'proposedUnitPrice',
        'proposedDiscountType',
        'proposedDiscountValue',
        'reason',
    ];

    private const ALLOWED_PRICE_REVIEW_INPUTS = [
        '_csrf',
        'id',
        'action',
        'reviewNotes',
    ];

    /**
     * Master production costs, labor rates, cost snapshots, and estimated
     * profit are Owner-only. Every other viewer receives a restricted view,
     * so an unknown or missing role can never widen access.
     *
     * @var array<int, string>
     */
    private const RESTRICTED_ORDER_FIELDS = [
        'shortsCost',
        'upperJerseyCost',
        'cuttingLaborRate',
        'heatPressingLaborRate',
        'printingLaborRate',
        'unitProductionCost',
        'estimatedProductionCost',
        'estimatedProfit',
    ];

    /** @var array<int, string> */
    private const RESTRICTED_RAW_ORDER_FIELDS = [
        'shorts_cost_snapshot',
        'upper_jersey_cost_snapshot',
        'cutting_labor_rate_snapshot',
        'heat_pressing_labor_rate_snapshot',
        'printing_labor_rate_snapshot',
        'unit_production_cost',
        'estimated_production_cost',
        'estimated_profit',
    ];

    /** @var array<int, string> */
    private const RESTRICTED_PRICE_REQUEST_FIELDS = [
        'originalEstimatedProductionCost',
        'currentEstimatedProductionCost',
        'currentEstimatedProfit',
        'proposedEstimatedProductionCost',
        'proposedEstimatedProfit',
    ];


    /**
     * Remove Owner-only fields from any response that is not explicitly for
     * an Owner. Unknown roles fail closed.
     *
     * @param array<string, mixed> $record
     * @param array<int, string> $restrictedFields
     * @return array<string, mixed>
     */
    private static function forViewer(array $record, string $role, array $restrictedFields): array
    {
        if ($role !== 'Owner') {
            foreach ($restrictedFields as $field) {
                unset($record[$field]);
            }
        }

        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(mixed $view, string $role): array
    {
        if (!is_string($view) || !in_array($view, ['active', 'archived', 'deleted'], true)) {
            self::invalidInput('A valid order view is required.');
        }

        $statement = Database::connection()->prepare(
            self::orderSelect() . 'WHERE o.lifecycle = :lifecycle ORDER BY o.due_date, o.id'
        );
        $statement->execute(['lifecycle' => $view]);

        return array_map(
            static fn (array $record): array => self::hydrate($record, $role),
            $statement->fetchAll()
        );
    }

    /** @return array<string, mixed> */
    public static function find(mixed $id, string $role): array
    {
        $id = self::validateId($id);
        $pdo = Database::connection();
        $record = self::findRecord($pdo, $id);
        if ($record === null) {
            self::notFound();
        }

        $order = self::hydrate($record, $role);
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

        if (!$creating && (
            array_key_exists('downPayment', $input)
            || array_key_exists('downPaymentMethod', $input)
        )) {
            self::invalidInput('An initial down payment can only be recorded when creating an order.');
        }

        $downPayment = null;
        $downPaymentMethod = null;
        if ($creating && array_key_exists('downPayment', $input)) {
            try {
                $downPayment = PaymentService::normalizeInitialDownPayment($input['downPayment']);
            } catch (PaymentServiceException $exception) {
                self::paymentFailure($exception);
            }
            if ($downPayment !== null) {
                $downPaymentMethod = $input['downPaymentMethod'] ?? null;
            }
        }

        if ($creating) {
            if (!array_key_exists('productId', $input)) {
                self::invalidInput('Select an active product.');
            }
            $productId = self::validateId($input['productId']);

            $order = Database::transaction(
                static function (PDO $pdo) use (
                    $values,
                    $productId,
                    $user,
                    $downPayment,
                    $downPaymentMethod
                ): array {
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
                    // The scope is opened before the order row exists and is
                    // consumed by the initial payment writer in this same
                    // request/transaction, proving the payment belongs to this
                    // creation without a schema column or caller-side flag.
                    $scopeToken = PaymentService::openInitialDownPaymentScope($pdo, $id);

                    try {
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

                        if ($downPayment !== null) {
                            try {
                                PaymentService::recordInitialDownPayment(
                                    $pdo,
                                    $scopeToken,
                                    $id,
                                    $downPayment,
                                    $downPaymentMethod,
                                    $user,
                                    $values['order_date']
                                );
                            } catch (PaymentServiceException $exception) {
                                self::paymentFailure($exception);
                            }
                        }

                        $result = self::findRecord($pdo, $id);
                    } finally {
                        PaymentService::closeInitialDownPaymentScope($pdo);
                    }

                    return $result;
                }
            );

            return ['order' => self::hydrate($order, (string) $user['role']), 'created' => true];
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
                self::assertProductionFieldsEditable($oldRecord, $values, $input);

                // These fields are printed on the line-up sheet or covered by
                // its design attestation. Compare normalized incoming values
                // with the locked row so unrelated edits and no-op edits do
                // not invalidate an approved review.
                $lineupRelevantChange =
                    (string) $values['customer_id'] !== (string) $oldRecord['customer_id']
                    || ($values['team'] ?? null) !== ($oldRecord['team'] ?? null)
                    || ($values['design_description'] ?? null) !== ($oldRecord['design_description'] ?? null)
                    || ($values['size_breakdown'] ?? null) !== ($oldRecord['size_breakdown'] ?? null)
                    || $values['quantity'] !== (int) $oldRecord['quantity'];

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

                if ($lineupRelevantChange) {
                    LineupService::resetReviewForOrderChange($pdo, $id, $user);
                }

                return self::findRecord($pdo, $id);
            }
        );

        return ['order' => self::hydrate($order, (string) $user['role']), 'created' => false];
    }

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public static function priceAdjustmentRequests(array $user): array
    {
        $role = $user['role'] ?? null;
        $userId = $user['id'] ?? null;

        if ($role === 'Owner') {
            $statement = Database::connection()->query(
                self::priceAdjustmentSelect()
                . "ORDER BY CASE WHEN r.status = 'Pending' THEN 0 ELSE 1 END, "
                . "r.created_at DESC, r.id DESC"
            );
        } elseif ($role === 'Employee' && is_string($userId) && $userId !== '') {
            $statement = Database::connection()->prepare(
                self::priceAdjustmentSelect()
                . "WHERE r.requested_by = :requested_by "
                . "ORDER BY CASE WHEN r.status = 'Pending' THEN 0 ELSE 1 END, "
                . "r.created_at DESC, r.id DESC"
            );
            $statement->execute(['requested_by' => $userId]);
        } else {
            self::permissionDenied();
        }

        $viewerRole = (string) $role;

        return array_map(
            static fn (array $record): array => self::hydratePriceAdjustment($record, $viewerRole),
            $statement->fetchAll()
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function requestPriceAdjustment(array $input, array $user): array
    {
        self::rejectUnknownAdjustmentInputs($input, self::ALLOWED_PRICE_REQUEST_INPUTS);
        $orderId = self::validateId($input['orderId'] ?? null);
        $proposedUnitPrice = array_key_exists('proposedUnitPrice', $input)
            && $input['proposedUnitPrice'] !== null
                ? self::normalizeAdjustmentMoney($input['proposedUnitPrice'], 'Proposed selling price')
                : null;

        $discountType = $input['proposedDiscountType'] ?? null;
        $discountValue = $input['proposedDiscountValue'] ?? null;
        if ($discountType === null && $discountValue === null) {
            $proposedDiscountType = null;
            $proposedDiscountValue = null;
        } else {
            if (!is_string($discountType) || !in_array($discountType, ['NONE', 'PERCENTAGE', 'FIXED'], true)) {
                self::invalidInput('Select None, Percentage, or Fixed for the proposed discount.');
            }
            if ($discountValue === null) {
                self::invalidInput('Enter a value for the proposed discount.');
            }
            $proposedDiscountType = $discountType;
            $proposedDiscountValue = self::normalizeAdjustmentMoney(
                $discountValue,
                'Proposed discount value'
            );
            if ($discountType === 'NONE') {
                if (self::compareMoney($proposedDiscountValue, '0.00') !== 0) {
                    self::invalidInput('A discount type of None requires a zero discount value.');
                }
            } elseif ($discountType === 'PERCENTAGE'
                && self::compareMoney($proposedDiscountValue, '100.00') > 0
            ) {
                self::invalidInput('Percentage discount cannot exceed 100.');
            }
        }

        if ($proposedUnitPrice === null && $proposedDiscountType === null) {
            self::invalidInput('Propose a selling-price or discount change.');
        }
        $reason = self::optionalLongText($input['reason'] ?? null, 'Reason');
        if ($reason === null) {
            self::invalidInput('A reason for the price adjustment is required.');
        }

        $request = Database::transaction(
            static function (PDO $pdo) use (
                $orderId,
                $proposedUnitPrice,
                $proposedDiscountType,
                $proposedDiscountValue,
                $reason,
                $user
            ): array {
                $order = self::rawOrder($pdo, $orderId, true);
                if ($order === null) {
                    self::notFound();
                }
                if ($order['lifecycle'] !== 'active') {
                    self::conflict('ORDER_NOT_ACTIVE', 'Price adjustments require an active order.');
                }
                if ($order['order_status'] === 'Completed') {
                    self::conflict(
                        'ORDER_COMPLETED',
                        'Completed orders cannot have price adjustments requested.'
                    );
                }

                self::requireActiveAdjustmentUser($pdo, (string) $user['id'], 'Employee');

                $statement = $pdo->prepare(
                    "SELECT id FROM order_price_adjustment_requests "
                    . "WHERE order_id = :order_id AND status = 'Pending' LIMIT 1"
                );
                $statement->execute(['order_id' => $orderId]);
                if ($statement->fetchColumn() !== false) {
                    self::conflict(
                        'PRICE_REQUEST_PENDING',
                        'This order already has a pending price adjustment request.'
                    );
                }

                $effectiveUnitPrice = $proposedUnitPrice ?? (string) $order['unit_selling_price'];
                $effectiveDiscountType = $proposedDiscountType ?? (string) $order['discount_type'];
                $effectiveDiscountValue = $proposedDiscountValue ?? (string) $order['discount_value'];
                $financials = self::calculateFinancials(
                    $pdo,
                    (int) $order['quantity'],
                    $effectiveUnitPrice,
                    $effectiveDiscountType,
                    $effectiveDiscountValue,
                    self::orderSnapshots($order)
                );
                if (!self::priceAdjustmentFinancialsChanged($order, $financials)) {
                    self::invalidInput('The proposal must produce an actual financial change.');
                }

                $id = self::nextPriceAdjustmentId($pdo);
                $statement = $pdo->prepare(
                    'INSERT INTO order_price_adjustment_requests '
                    . '(id, order_id, requested_by, original_unit_price, original_quantity, '
                    . 'original_gross_amount, original_estimated_production_cost, proposed_unit_price, '
                    . 'original_discount_type, original_discount_value, original_discount_amount, '
                    . 'original_total_amount, proposed_discount_type, proposed_discount_value, '
                    . 'proposed_discount_amount, proposed_total_amount, reason, status) '
                    . 'VALUES (:id, :order_id, :requested_by, :original_unit_price, :original_quantity, '
                    . ':original_gross_amount, :original_estimated_production_cost, :proposed_unit_price, '
                    . ':original_discount_type, :original_discount_value, :original_discount_amount, '
                    . ':original_total_amount, :proposed_discount_type, :proposed_discount_value, '
                    . ':proposed_discount_amount, :proposed_total_amount, :reason, :status)'
                );
                $statement->execute([
                    'id' => $id,
                    'order_id' => $orderId,
                    'requested_by' => $user['id'],
                    'original_unit_price' => (string) $order['unit_selling_price'],
                    'original_quantity' => (int) $order['quantity'],
                    'original_gross_amount' => (string) $order['gross_amount'],
                    'original_estimated_production_cost' => (string) $order['estimated_production_cost'],
                    'proposed_unit_price' => $proposedUnitPrice,
                    'original_discount_type' => (string) $order['discount_type'],
                    'original_discount_value' => (string) $order['discount_value'],
                    'original_discount_amount' => (string) $order['discount_amount'],
                    'original_total_amount' => (string) $order['total_amount'],
                    'proposed_discount_type' => $proposedDiscountType,
                    'proposed_discount_value' => $proposedDiscountValue,
                    'proposed_discount_amount' => $financials['discount_amount'],
                    'proposed_total_amount' => $financials['total_amount'],
                    'reason' => $reason,
                    'status' => 'Pending',
                ]);

                $newRequest = self::rawPriceAdjustment($pdo, $id, false);
                self::audit(
                    $pdo,
                    $user,
                    'order.price_adjustment.request',
                    $id,
                    null,
                    $newRequest,
                    'price_adjustment_request'
                );

                return self::findPriceAdjustmentRecord($pdo, $id);
            }
        );

        return self::hydratePriceAdjustment($request, (string) $user['role']);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{request: array<string, mixed>, order: array<string, mixed>}
     */
    public static function reviewPriceAdjustment(array $input, array $user): array
    {
        self::rejectUnknownAdjustmentInputs($input, self::ALLOWED_PRICE_REVIEW_INPUTS);
        $id = self::validateId($input['id'] ?? null);
        $action = $input['action'] ?? null;
        if (!is_string($action) || !in_array($action, ['approve', 'reject'], true)) {
            self::invalidInput('Select approve or reject.');
        }
        $reviewNotes = self::optionalLongText($input['reviewNotes'] ?? '', 'Review notes');

        $statement = Database::connection()->prepare(
            'SELECT order_id FROM order_price_adjustment_requests WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $orderId = $statement->fetchColumn();
        if (!is_string($orderId)) {
            self::priceRequestNotFound();
        }

        $result = Database::transaction(
            static function (PDO $pdo) use ($id, $orderId, $action, $reviewNotes, $user): array {
                $order = self::rawOrder($pdo, $orderId, true);
                if ($order === null) {
                    self::notFound();
                }
                $request = self::rawPriceAdjustment($pdo, $id, true);
                if ($request === null) {
                    self::priceRequestNotFound();
                }
                if ($request['order_id'] !== $orderId) {
                    throw new RuntimeException('The price adjustment request order changed unexpectedly.');
                }
                if ($request['status'] !== 'Pending') {
                    self::conflict(
                        'PRICE_REQUEST_REVIEWED',
                        'This price adjustment request has already been reviewed.'
                    );
                }
                self::requireActiveAdjustmentUser($pdo, (string) $user['id'], 'Owner');

                $status = $action === 'approve' ? 'Approved' : 'Rejected';
                $newOrder = $order;
                if ($action === 'approve') {
                    if ($order['lifecycle'] !== 'active') {
                        self::conflict('ORDER_NOT_ACTIVE', 'Price adjustments require an active order.');
                    }
                    if ($order['order_status'] === 'Completed') {
                        self::conflict(
                            'ORDER_COMPLETED',
                            'Completed orders cannot have price adjustments approved.'
                        );
                    }

                    self::requireActiveAdjustmentUser($pdo, (string) $request['requested_by'], 'Employee');
                    self::assertCurrentPriceAdjustmentSnapshots($request, $order);

                    $financials = self::calculateFinancials(
                        $pdo,
                        (int) $order['quantity'],
                        $request['proposed_unit_price'] === null
                            ? (string) $order['unit_selling_price']
                            : (string) $request['proposed_unit_price'],
                        $request['proposed_discount_type'] === null
                            ? (string) $order['discount_type']
                            : (string) $request['proposed_discount_type'],
                        $request['proposed_discount_value'] === null
                            ? (string) $order['discount_value']
                            : (string) $request['proposed_discount_value'],
                        self::orderSnapshots($order)
                    );
                    self::preventTotalBelowPayments($pdo, $orderId, $financials['total_amount']);

                    $statement = $pdo->prepare(
                        'UPDATE orders SET unit_selling_price = :unit_selling_price, '
                        . 'discount_type = :discount_type, discount_value = :discount_value, '
                        . 'discount_amount = :discount_amount, gross_amount = :gross_amount, '
                        . 'total_amount = :total_amount, estimated_production_cost = :estimated_production_cost, '
                        . 'estimated_profit = :estimated_profit WHERE id = :id'
                    );
                    $statement->execute(array_merge(
                        [
                            'id' => $orderId,
                            'unit_selling_price' => $request['proposed_unit_price'] === null
                                ? (string) $order['unit_selling_price']
                                : (string) $request['proposed_unit_price'],
                            'discount_type' => $request['proposed_discount_type'] === null
                                ? (string) $order['discount_type']
                                : (string) $request['proposed_discount_type'],
                            'discount_value' => $request['proposed_discount_value'] === null
                                ? (string) $order['discount_value']
                                : (string) $request['proposed_discount_value'],
                        ],
                        $financials
                    ));
                    $newOrder = self::rawOrder($pdo, $orderId, false);
                }

                $statement = $pdo->prepare(
                    'UPDATE order_price_adjustment_requests SET status = :status, reviewed_by = :reviewed_by, '
                    . 'reviewed_at = NOW(), review_notes = :review_notes '
                    . "WHERE id = :id AND status = 'Pending'"
                );
                $statement->execute([
                    'status' => $status,
                    'reviewed_by' => $user['id'],
                    'review_notes' => $reviewNotes,
                    'id' => $id,
                ]);
                if ($statement->rowCount() !== 1) {
                    self::conflict(
                        'PRICE_REQUEST_REVIEWED',
                        'This price adjustment request has already been reviewed.'
                    );
                }

                $newRequest = self::rawPriceAdjustment($pdo, $id, false);
                $auditAction = 'order.price_adjustment.' . $action;
                self::audit(
                    $pdo,
                    $user,
                    $auditAction,
                    $id,
                    $request,
                    $newRequest,
                    'price_adjustment_request'
                );
                if ($action === 'approve') {
                    self::audit($pdo, $user, $auditAction, $orderId, $order, $newOrder);
                }

                return [
                    'request' => self::findPriceAdjustmentRecord($pdo, $id),
                    'order' => self::findRecord($pdo, $orderId),
                ];
            }
        );

        return [
            'request' => self::hydratePriceAdjustment($result['request'], (string) $user['role']),
            'order' => self::hydrate($result['order'], (string) $user['role']),
        ];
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
        foreach (array_keys($input) as $field) {
            if (!in_array($field, ['id', 'status', 'usageAcknowledgement'], true)) {
                self::invalidInput('The request contains unsupported fields.');
            }
        }
        $usageAcknowledgement = $input['usageAcknowledgement'] ?? null;
        if ($usageAcknowledgement !== null) {
            if ($status !== 'In Production') {
                self::invalidInput('An acknowledgement is only valid for production release.');
            }
            if (
                !is_string($usageAcknowledgement)
                || preg_match('/^[0-9a-f]{64}$/D', $usageAcknowledgement) !== 1
            ) {
                self::invalidInput('The acknowledgement token is malformed.');
            }
        }

        return Database::transaction(
            static function (PDO $pdo) use ($id, $status, $user, $usageAcknowledgement): array {
                // Parent order is the first and only serialization lock for
                // every transition prerequisite below.
                $oldRecord = self::rawOrder($pdo, $id, true);
                if ($oldRecord === null) {
                    self::notFound();
                }

                $current = (string) $oldRecord['order_status'];
                if ($current === $status) {
                    // Harmless retry: no history, audit, or production write.
                    return self::forViewer(
                        self::findRecord($pdo, $id),
                        (string) $user['role'],
                        self::RESTRICTED_RAW_ORDER_FIELDS
                    );
                }

                if ($oldRecord['lifecycle'] !== 'active') {
                    self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before changing its status.');
                }
                if ($current === 'Completed') {
                    self::conflict('ORDER_COMPLETED', 'Completed orders cannot change status.');
                }
                if (self::allowedNextStatus($current) !== $status) {
                    self::conflict(
                        'INVALID_STATUS_TRANSITION',
                        'Only the immediate next production status is allowed.'
                    );
                }

                // Owner-approved line-up is required before design approval,
                // and is rechecked atomically on production release.
                if ($status === 'Design Approved') {
                    try {
                        LineupService::assertPrintable($pdo, $id);
                    } catch (LineupServiceException $exception) {
                        self::conflict($exception->errorCode, $exception->safeMessage);
                    }
                }

                if ($status === 'In Production') {
                    try {
                        ProductionService::initializeTasksForRelease(
                            $pdo,
                            $id,
                            $user,
                            $usageAcknowledgement
                        );
                    } catch (ProductionServiceException $exception) {
                        self::productionFailure($exception);
                    } catch (InventoryServiceException $exception) {
                        self::productionFailure(new ProductionServiceException(
                            $exception->errorCode,
                            $exception->safeMessage,
                            $exception->httpStatus
                        ));
                    }
                } elseif ($status === 'Quality Checking') {
                    try {
                        ProductionService::assertReadyForQualityChecking($pdo, $id, $user);
                    } catch (ProductionServiceException $exception) {
                        self::productionFailure($exception);
                    }
                } elseif ($status === 'Ready for Pickup' || $status === 'Completed') {
                    try {
                        ProductionService::assertReadyForCompletion($pdo, $id, $user);
                    } catch (ProductionServiceException $exception) {
                        self::productionFailure($exception);
                    }
                }

                // Completion requires full payment. The parent order
                // remains locked by the status transition transaction.
                if ($status === 'Completed') {
                    $paymentStatement = $pdo->prepare(
                        'SELECT COALESCE(SUM(amount), 0.00) '
                        . 'FROM payments WHERE order_id = :order_id'
                    );
                    $paymentStatement->execute(['order_id' => $id]);
                    $paymentsReceived = (string) $paymentStatement->fetchColumn();

                    if (self::compareMoney(
                        $paymentsReceived,
                        (string) $oldRecord['total_amount']
                    ) < 0) {
                        self::conflict(
                            'ORDER_PAYMENT_INCOMPLETE',
                            'Please record the remaining payment before completing this order.'
                        );
                    }
                }

                $statement = $pdo->prepare('UPDATE orders SET order_status = :status WHERE id = :id');
                $statement->execute(['status' => $status, 'id' => $id]);
                self::insertStatusHistory(
                    $pdo,
                    $id,
                    $current,
                    $status,
                    $user,
                    null
                );
                $newRecord = self::rawOrder($pdo, $id, false);
                self::audit($pdo, $user, 'order.status.update', $id, $oldRecord, $newRecord);

                return self::forViewer(
                    self::findRecord($pdo, $id),
                    (string) $user['role'],
                    self::RESTRICTED_RAW_ORDER_FIELDS
                );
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

                return self::forViewer(
                    self::findRecord($pdo, $id),
                    (string) $user['role'],
                    self::RESTRICTED_RAW_ORDER_FIELDS
                );
            }
        );
    }

    /**
     * Owner-only, side-effect-free what-if calculation. This is the single
     * read-only entry point for estimated order financials: it delegates to
     * calculateFinancials() so a quote and a saved order can never diverge.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function quote(array $input, array $user): array
    {
        // Defence in depth: the endpoint also requires an Owner, but a direct
        // service-level caller must fail closed as well.
        $owner = Authorization::requireOwner();
        if ((string) ($user['id'] ?? '') !== (string) $owner['id']
            || ($user['role'] ?? null) !== 'Owner'
        ) {
            self::permissionDenied();
        }

        // Quotation-specific whitelist: keep the price-adjustment helper and
        // its message unchanged for its own callers.
        foreach (array_keys($input) as $field) {
            if (!in_array(
                $field,
                ['_csrf', 'productId', 'quantity', 'discountType', 'discountValue'],
                true
            )) {
                self::invalidInput('The quotation request contains unsupported fields.');
            }
        }

        $productId = self::validateId($input['productId'] ?? null);
        $quantity = $input['quantity'] ?? null;
        if (!is_string($quantity) || preg_match('/^[1-9]\d*$/', $quantity) !== 1) {
            self::invalidInput('Quantity must be a positive whole number.');
        }
        if (strlen($quantity) > 10 || (int) $quantity > 4294967295) {
            self::invalidInput('Quantity is too large.');
        }
        $quantity = (int) $quantity;

        $discountType = $input['discountType'] ?? null;
        if (
            !is_string($discountType)
            || !in_array($discountType, ['NONE', 'PERCENTAGE', 'FIXED'], true)
        ) {
            self::invalidInput('Select None, Percentage, or Fixed for the discount.');
        }
        $discountValue = self::normalizeAdjustmentMoney(
            $input['discountValue'] ?? null,
            'Discount value'
        );
        if ($discountType === 'NONE') {
            if (self::compareMoney($discountValue, '0.00') !== 0) {
                self::invalidInput('A discount type of None requires a zero discount value.');
            }
        } elseif (
            $discountType === 'PERCENTAGE'
            && self::compareMoney($discountValue, '100.00') > 0
        ) {
            self::invalidInput('Percentage discount cannot exceed 100.');
        }

        // Read-only snapshot of current master data. No FOR UPDATE / lock and
        // no transaction: a quote never writes or allocates identifiers.
        $pdo = Database::connection();
        $statement = $pdo->prepare(
            'SELECT id, name, selling_price, shorts_cost, upper_jersey_cost, '
            . 'cutting_labor_rate, heat_pressing_labor_rate, printing_labor_rate, '
            . '(shorts_cost + upper_jersey_cost + cutting_labor_rate '
            . '+ heat_pressing_labor_rate + printing_labor_rate) AS unit_cost '
            . 'FROM products WHERE id = :id AND is_active = TRUE'
        );
        $statement->execute(['id' => $productId]);
        $product = $statement->fetch();
        if (!is_array($product)) {
            self::invalidInput('Select an active product.');
        }

        $snapshots = [
            'shorts_cost_snapshot' => (string) $product['shorts_cost'],
            'upper_jersey_cost_snapshot' => (string) $product['upper_jersey_cost'],
            'cutting_labor_rate_snapshot' => (string) $product['cutting_labor_rate'],
            'heat_pressing_labor_rate_snapshot' => (string) $product['heat_pressing_labor_rate'],
            'printing_labor_rate_snapshot' => (string) $product['printing_labor_rate'],
        ];
        $unitPrice = (string) $product['selling_price'];

        // Obtain gross from the authoritative calculation instead of writing
        // a second gross formula, then apply the saved-order FIXED rule.
        $noDiscount = self::calculateFinancials(
            $pdo,
            $quantity,
            $unitPrice,
            'NONE',
            '0.00',
            $snapshots
        );
        if (
            $discountType === 'FIXED'
            && self::compareMoney($discountValue, $noDiscount['gross_amount']) > 0
        ) {
            self::invalidInput('Fixed discount cannot exceed the gross amount.');
        }

        $financials = self::calculateFinancials(
            $pdo,
            $quantity,
            $unitPrice,
            $discountType,
            $discountValue,
            $snapshots
        );

        // Every monetary response value is checked here as an exact
        // two-decimal string before it leaves this read-only entry point.
        return [
            'productId' => (string) $product['id'],
            'productName' => (string) $product['name'],
            'quantity' => $quantity,
            'unitSellingPrice' => self::quoteMoney($unitPrice, 'Selling price'),
            'unitProductionCost' => self::quoteMoney((string) $product['unit_cost'], 'Production cost'),
            'discountType' => $discountType,
            'discountValue' => self::quoteMoney($discountValue, 'Discount value'),
            'grossAmount' => self::quoteMoney($financials['gross_amount'], 'Gross amount'),
            'discountAmount' => self::quoteMoney($financials['discount_amount'], 'Discount amount'),
            'estimatedRevenue' => self::quoteMoney($financials['total_amount'], 'Estimated revenue'),
            'estimatedProductionCost' => self::quoteMoney(
                $financials['estimated_production_cost'],
                'Estimated production cost'
            ),
            'estimatedProfit' => self::quoteMoney($financials['estimated_profit'], 'Estimated profit'),
            'isEstimate' => true,
        ];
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

    private static function priceAdjustmentSelect(): string
    {
        return 'SELECT r.*, requester.full_name AS requester_name, reviewer.full_name AS reviewer_name, '
            . 'o.quantity AS current_quantity, o.unit_selling_price AS current_unit_price, '
            . 'o.discount_type AS current_discount_type, o.discount_value AS current_discount_value, '
            . 'o.discount_amount AS current_discount_amount, o.gross_amount AS current_gross_amount, '
            . 'o.total_amount AS current_total_amount, '
            . 'o.estimated_production_cost AS current_estimated_production_cost, '
            . 'o.estimated_profit AS current_estimated_profit, o.lifecycle AS order_lifecycle, '
            . 'COALESCE(r.proposed_unit_price, r.original_unit_price) AS effective_unit_price, '
            . 'COALESCE(r.proposed_discount_type, r.original_discount_type) AS effective_discount_type, '
            . 'COALESCE(r.proposed_discount_value, r.original_discount_value) AS effective_discount_value, '
            . 'ROUND(r.original_quantity * COALESCE(r.proposed_unit_price, r.original_unit_price), 2) '
            . 'AS proposed_gross_amount, '
            . 'r.original_estimated_production_cost AS proposed_estimated_production_cost, '
            . 'r.proposed_total_amount - r.original_estimated_production_cost AS proposed_estimated_profit '
            . 'FROM order_price_adjustment_requests r '
            . 'INNER JOIN orders o ON o.id = r.order_id '
            . 'INNER JOIN users requester ON requester.id = r.requested_by '
            . 'LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by ';
    }

    /** @return array<string, mixed>|null */
    private static function findPriceAdjustmentRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare(self::priceAdjustmentSelect() . 'WHERE r.id = :id');
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed>|null */
    private static function rawPriceAdjustment(PDO $pdo, string $id, bool $lock): ?array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM order_price_adjustment_requests WHERE id = :id' . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute(['id' => $id]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydratePriceAdjustment(array $record, string $role): array
    {
        return self::forViewer([
            'id' => (string) $record['id'],
            'orderId' => (string) $record['order_id'],
            'requestedBy' => (string) $record['requested_by'],
            'requesterName' => (string) $record['requester_name'],
            'originalUnitPrice' => (string) $record['original_unit_price'],
            'originalQuantity' => (int) $record['original_quantity'],
            'originalGrossAmount' => (string) $record['original_gross_amount'],
            'originalEstimatedProductionCost' => (string) $record['original_estimated_production_cost'],
            'originalDiscountType' => (string) $record['original_discount_type'],
            'originalDiscountValue' => (string) $record['original_discount_value'],
            'originalDiscountAmount' => (string) $record['original_discount_amount'],
            'originalTotalAmount' => (string) $record['original_total_amount'],
            'currentQuantity' => (int) $record['current_quantity'],
            'currentUnitPrice' => (string) $record['current_unit_price'],
            'currentDiscountType' => (string) $record['current_discount_type'],
            'currentDiscountValue' => (string) $record['current_discount_value'],
            'currentDiscountAmount' => (string) $record['current_discount_amount'],
            'currentGrossAmount' => (string) $record['current_gross_amount'],
            'currentTotalAmount' => (string) $record['current_total_amount'],
            'currentEstimatedProductionCost' => (string) $record['current_estimated_production_cost'],
            'currentEstimatedProfit' => (string) $record['current_estimated_profit'],
            'orderLifecycle' => (string) $record['order_lifecycle'],
            'proposedUnitPrice' => (string) $record['effective_unit_price'],
            'proposedDiscountType' => (string) $record['effective_discount_type'],
            'proposedDiscountValue' => (string) $record['effective_discount_value'],
            'proposedDiscountAmount' => (string) $record['proposed_discount_amount'],
            'proposedGrossAmount' => (string) $record['proposed_gross_amount'],
            'proposedTotalAmount' => (string) $record['proposed_total_amount'],
            'proposedEstimatedProductionCost' => (string) $record['proposed_estimated_production_cost'],
            'proposedEstimatedProfit' => (string) $record['proposed_estimated_profit'],
            'reason' => (string) $record['reason'],
            'status' => (string) $record['status'],
            'reviewedBy' => $record['reviewed_by'] === null ? null : (string) $record['reviewed_by'],
            'reviewerName' => $record['reviewer_name'] === null ? null : (string) $record['reviewer_name'],
            'reviewedAt' => $record['reviewed_at'] === null ? null : (string) $record['reviewed_at'],
            'reviewNotes' => $record['review_notes'] === null ? null : (string) $record['review_notes'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ], $role, self::RESTRICTED_PRICE_REQUEST_FIELDS);
    }

    /** @return array<string, string> */
    private static function orderSnapshots(array $order): array
    {
        return [
            'shorts_cost_snapshot' => (string) $order['shorts_cost_snapshot'],
            'upper_jersey_cost_snapshot' => (string) $order['upper_jersey_cost_snapshot'],
            'cutting_labor_rate_snapshot' => (string) $order['cutting_labor_rate_snapshot'],
            'heat_pressing_labor_rate_snapshot' => (string) $order['heat_pressing_labor_rate_snapshot'],
            'printing_labor_rate_snapshot' => (string) $order['printing_labor_rate_snapshot'],
        ];
    }

    /** @param array<string, string> $financials */
    private static function priceAdjustmentFinancialsChanged(array $order, array $financials): bool
    {
        return self::compareMoney((string) $order['gross_amount'], $financials['gross_amount']) !== 0
            || self::compareMoney((string) $order['discount_amount'], $financials['discount_amount']) !== 0
            || self::compareMoney((string) $order['total_amount'], $financials['total_amount']) !== 0
            || self::compareMoney((string) $order['estimated_profit'], $financials['estimated_profit']) !== 0;
    }

    private static function assertCurrentPriceAdjustmentSnapshots(array $request, array $order): void
    {
        $moneyFields = [
            'original_unit_price' => 'unit_selling_price',
            'original_gross_amount' => 'gross_amount',
            'original_estimated_production_cost' => 'estimated_production_cost',
            'original_discount_value' => 'discount_value',
            'original_discount_amount' => 'discount_amount',
            'original_total_amount' => 'total_amount',
        ];
        $matches = (int) $request['original_quantity'] === (int) $order['quantity']
            && $request['original_discount_type'] === $order['discount_type'];
        foreach ($moneyFields as $requestField => $orderField) {
            $matches = $matches && self::compareMoney(
                (string) $request[$requestField],
                (string) $order[$orderField]
            ) === 0;
        }
        if (!$matches) {
            self::conflict(
                'PRICE_REQUEST_STALE',
                'The order financials changed after this request. Reject it and submit a new request.'
            );
        }
    }

    private static function requireActiveAdjustmentUser(PDO $pdo, string $id, string $role): void
    {
        $statement = $pdo->prepare(
            "SELECT id FROM users WHERE id = :id AND role = :role AND status = 'Active' FOR UPDATE"
        );
        $statement->execute(['id' => $id, 'role' => $role]);
        if ($statement->fetchColumn() === false) {
            self::permissionDenied();
        }
    }

    private static function nextPriceAdjustmentId(PDO $pdo): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = 'PAR-' . bin2hex(random_bytes(16));
            $statement = $pdo->prepare('SELECT id FROM order_price_adjustment_requests WHERE id = :id');
            $statement->execute(['id' => $id]);
            if ($statement->fetchColumn() === false) {
                return $id;
            }
        }

        throw new RuntimeException('Unable to allocate a unique price adjustment request ID.');
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function hydrate(array $record, string $role): array
    {
        // The view only supplies deadline values for active, unfinished orders.
        // Recompute those with the shared Philippine business-date rule so
        // Order Management and the Dashboard can never disagree; keep null for
        // archived/deleted/Completed orders to preserve the response contract.
        $deadlineDays = $record['days_remaining'] === null ? null : (int) $record['days_remaining'];
        $deadlinePriority = $record['deadline_priority'] === null ? null : (string) $record['deadline_priority'];
        if ($deadlineDays !== null && $deadlinePriority !== null) {
            $agreed = DeadlineService::classification((string) $record['due_date']);
            $deadlineDays = $agreed['daysRemaining'];
            $deadlinePriority = $agreed['deadlinePriority'];
        }

        return self::forViewer([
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
            'daysRemaining' => $deadlineDays,
            'deadlinePriority' => $deadlinePriority,
            'createdBy' => $record['created_by'] === null ? null : (string) $record['created_by'],
            'createdAt' => (string) $record['created_at'],
            'updatedAt' => (string) $record['updated_at'],
        ], $role, self::RESTRICTED_ORDER_FIELDS);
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

    /** @param array<int, string> $allowed */
    private static function rejectUnknownAdjustmentInputs(array $input, array $allowed): void
    {
        foreach (array_keys($input) as $field) {
            if (!in_array($field, $allowed, true)) {
                self::invalidInput('The price adjustment request contains unsupported fields.');
            }
        }
    }

    private static function normalizeAdjustmentMoney(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must be a decimal value.');
        }

        $value = trim($value);
        if (preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            self::invalidInput($label . ' must be nonnegative with no more than two decimal places.');
        }
        $whole = ltrim($matches[1], '0') ?: '0';
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        return $whole . '.' . $fraction;
    }

    /**
     * Quote-only response guard: reject any monetary value that is not an
     * exact two-decimal string within DECIMAL(15,2)'s whole-number range.
     * Saved-order calculations are untouched.
     */
    private static function quoteMoney(string $value, string $label): string
    {
        if (preg_match('/^-?\d{1,13}\.\d{2}$/', $value) !== 1) {
            self::invalidInput($label . ' is outside the supported monetary range.');
        }

        return $value;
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

    /**
     * New orders always start at the beginning of the workflow. A stray or
     * manually altered settings.default_order_status must never create an
     * order in an advanced stage and bypass production approval gates.
     */
    private static function defaultStatus(PDO $pdo): string
    {
        return 'Pending';
    }

    private static function allowedNextStatus(string $current): ?string
    {
        return self::STATUS_FLOW[$current] ?? null;
    }

    private static function isProductionOrLaterStatus(string $status): bool
    {
        return in_array($status, self::PRODUCTION_AND_LATER_STATUSES, true);
    }

    /**
     * Production-relevant fields become immutable once an order is released.
     * Notes and due dates remain editable under the existing lifecycle rules.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $values
     * @param array<string, mixed> $input
     */
    private static function productionFieldsChanged(array $old, array $values, array $input): bool
    {
        $productChanged = array_key_exists('productId', $input)
            && self::validateId($input['productId']) !== (string) $old['product_id'];

        return (string) $values['customer_id'] !== (string) $old['customer_id']
            || ($values['team'] ?? null) !== ($old['team'] ?? null)
            || ($values['design_description'] ?? null) !== ($old['design_description'] ?? null)
            || ($values['size_breakdown'] ?? null) !== ($old['size_breakdown'] ?? null)
            || $values['quantity'] !== (int) $old['quantity']
            || $productChanged;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $values
     * @param array<string, mixed> $input
     */
    private static function assertProductionFieldsEditable(array $old, array $values, array $input): void
    {
        if (!self::isProductionOrLaterStatus((string) $old['order_status'])) {
            return;
        }
        if (self::productionFieldsChanged($old, $values, $input)) {
            self::conflict(
                'ORDER_PRODUCTION_LOCKED',
                'Production-relevant order fields cannot change after production release.'
            );
        }
    }

    /** Translate a production failure into the Orders API exception type. */
    private static function productionFailure(ProductionServiceException $exception): never
    {
        throw new OrderServiceException(
            $exception->errorCode,
            $exception->safeMessage,
            $exception->httpStatus
        );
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
        ?array $newValues,
        string $entityType = 'order'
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
            'entity_type' => $entityType,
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

    /**
     * Translate a payment-domain failure into the order API's exception type so
     * the existing Orders endpoints keep returning the correct HTTP status and
     * a safe message without exposing SQL or internal details.
     */
    private static function paymentFailure(PaymentServiceException $exception): never
    {
        throw new OrderServiceException(
            $exception->errorCode,
            $exception->safeMessage,
            $exception->httpStatus
        );
    }

    private static function invalidInput(string $message): never
    {
        throw new OrderServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new OrderServiceException('ORDER_NOT_FOUND', 'Order not found.', 404);
    }

    private static function priceRequestNotFound(): never
    {
        throw new OrderServiceException('PRICE_REQUEST_NOT_FOUND', 'Price adjustment request not found.', 404);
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
