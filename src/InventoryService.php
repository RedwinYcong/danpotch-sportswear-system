<?php

declare(strict_types=1);

final class InventoryServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

/**
 * Owner-only material master, stock movement, and product usage service.
 *
 * Authoritative quantities are DECIMAL(18,6) strings. All arithmetic is done
 * by MariaDB DECIMAL expressions on the same transaction connection; no PHP
 * floating-point value is used for a stored quantity or cost.
 *
 * Lock protocol for every mutation (future production integration must follow):
 *   1. orders (current locking read of released statuses, by id)
 *   2. products (configuration row, LOCK IN SHARE MODE via lockActiveProduct)
 *   3. materials (the single serialization point, by id; both old and new ids
 *      are locked in ascending order for a usage-rule material change)
 *   4. product_material_usage (unique constraint enforces duplicates; no
 *      dependency-row locking is performed)
 *   5. stock_movements (append-only; no existing-row locking is performed)
 *   6. users (session/actor validation, not a row lock)
 *   7. id_sequences (last; MAT id is allocated before a new material exists)
 *   8. audit_log (append-only insert, no explicit lock)
 * The material row serializes archive, unit changes, stock movements, and
 * usage-rule mutations; no circular product<->order lock is introduced (orders
 * are always locked before the product). Complete deadlock prevention is NOT
 * claimed without runtime verification.
 */
final class InventoryService
{
    private const TASK_TYPES = ['Printing', 'Cutting', 'Heat Pressing'];

    /** Released order statuses that block product configuration changes. */
    private const RELEASED_STATUSES = ['In Production', 'Quality Checking', 'Ready for Pickup'];

    private const MATERIAL_ACTIONS = ['create', 'update', 'archive'];
    private const MOVEMENT_ACTIONS = ['stock_in', 'stock_out', 'adjustment'];
    private const USAGE_ACTIONS = ['create', 'update', 'remove'];

    /** @var array<string, array<int, string>> */
    private const MATERIAL_ALLOWLISTS = [
        'create' => ['_csrf', 'action', 'name', 'category', 'unit', 'unitCost', 'minimumQuantity', 'supplier'],
        'update' => ['_csrf', 'action', 'id', 'name', 'category', 'unit', 'unitCost', 'minimumQuantity', 'supplier'],
        'archive' => ['_csrf', 'action', 'id'],
    ];

    /** @var array<string, array<int, string>> */
    private const MOVEMENT_ALLOWLISTS = [
        'stock_in' => ['_csrf', 'action', 'materialId', 'quantity', 'reason'],
        'stock_out' => ['_csrf', 'action', 'materialId', 'quantity', 'reason'],
        'adjustment' => ['_csrf', 'action', 'materialId', 'correctedQuantity', 'reason'],
    ];

    /** @var array<string, array<int, string>> */
    private const USAGE_ALLOWLISTS = [
        'create' => ['_csrf', 'action', 'productId', 'materialId', 'productionTask', 'quantityPerPiece'],
        'update' => ['_csrf', 'action', 'id', 'productId', 'materialId', 'productionTask', 'quantityPerPiece'],
        'remove' => ['_csrf', 'action', 'id'],
    ];

    /** product_material_usage.id is BIGINT UNSIGNED AUTO_INCREMENT. */
    private const USAGE_ID_MAX = '18446744073709551615';

    private const RELEASE_VALIDATION_AUDIT = 'order.production_release_inventory_validated';
    private const USAGE_ACK_AUDIT = 'order.usage_acknowledgement';
    private const DEDUCTION_AUDIT = 'inventory.deduction.production';
    private const DEDUCTION_REASON = 'Automatic production material deduction';
    private const DEDUCTION_KEY_MAX = 160;

    // DECIMAL(18,6) allows 12 whole digits; DECIMAL(13,2) allows 11.
    private const QTY_WHOLE = 12;
    private const QTY_SCALE = 6;
    private const MONEY_WHOLE = 11;
    private const MONEY_SCALE = 2;

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $statement = Database::connection()->query(
            'SELECT * FROM materials WHERE deleted_at IS NULL ORDER BY name, id'
        );

        return array_map(static fn (array $row): array => self::hydrateMaterial($row), $statement->fetchAll());
    }

    /** @return array<int, array<string, mixed>> */
    public static function lowStock(): array
    {
        $statement = Database::connection()->query(
            'SELECT * FROM materials WHERE deleted_at IS NULL '
            . 'AND CAST(quantity AS DECIMAL(18,6)) <= CAST(minimum_quantity AS DECIMAL(18,6)) '
            . 'ORDER BY name, id'
        );

        return array_map(static fn (array $row): array => self::hydrateMaterial($row), $statement->fetchAll());
    }

    /** @return array<string, mixed> */
    public static function find(mixed $id): array
    {
        $id = self::validateId($id, 'material');
        $row = self::findRecord(Database::connection(), $id);
        if ($row === null) {
            self::notFound('MATERIAL_NOT_FOUND', 'Material not found.');
        }

        return self::hydrateMaterial($row);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{material: array<string, mixed>, created: bool}
     */
    public static function save(array $input, array $user): array
    {
        $action = self::requireAction($input, self::MATERIAL_ACTIONS);
        self::rejectUnknownInputs($input, self::MATERIAL_ALLOWLISTS[$action]);

        if ($action === 'create') {
            $name = self::validateText($input['name'] ?? null, 'Name', 120, true);
            $category = self::validateText($input['category'] ?? null, 'Category', 80, false);
            $unit = self::validateText($input['unit'] ?? null, 'Unit', 30, true);
            $unitCost = self::decimal($input['unitCost'] ?? null, self::MONEY_WHOLE, self::MONEY_SCALE, 'Unit cost');
            $minimum = self::decimal($input['minimumQuantity'] ?? null, self::QTY_WHOLE, self::QTY_SCALE, 'Minimum quantity');
            $supplier = self::validateText($input['supplier'] ?? null, 'Supplier', 160, false);
            self::assertOwnerActor($user);

            $material = Database::transaction(
                static function (PDO $pdo) use ($name, $category, $unit, $unitCost, $minimum, $supplier, $user): array {
                    $id = self::nextMaterialId($pdo);
                    $statement = $pdo->prepare(
                        'INSERT INTO materials '
                        . '(id, name, category, quantity, unit, unit_cost, minimum_quantity, supplier) '
                        . 'VALUES (:id, :name, :category, 0.000000, :unit, :unit_cost, :minimum_quantity, :supplier)'
                    );
                    $statement->execute([
                        'id' => $id,
                        'name' => $name,
                        'category' => $category,
                        'unit' => $unit,
                        'unit_cost' => $unitCost,
                        'minimum_quantity' => $minimum,
                        'supplier' => $supplier,
                    ]);
                    $row = self::findRecord($pdo, $id);
                    $hydrated = self::hydrateMaterial($row);
                    self::audit($pdo, $user, 'inventory.material.create', 'material', $id, null, $hydrated);
                    return $hydrated;
                }
            );

            return ['material' => $material, 'created' => true];
        }

        $id = self::validateId($input['id'] ?? null, 'material');
        $name = self::validateText($input['name'] ?? null, 'Name', 120, true);
        $category = self::validateText($input['category'] ?? null, 'Category', 80, false);
        $unit = self::validateText($input['unit'] ?? null, 'Unit', 30, true);
        $unitCost = self::decimal($input['unitCost'] ?? null, self::MONEY_WHOLE, self::MONEY_SCALE, 'Unit cost');
        $minimum = self::decimal($input['minimumQuantity'] ?? null, self::QTY_WHOLE, self::QTY_SCALE, 'Minimum quantity');
        $supplier = self::validateText($input['supplier'] ?? null, 'Supplier', 160, false);
        self::assertOwnerActor($user);

        $material = Database::transaction(
            static function (PDO $pdo) use ($id, $name, $category, $unit, $unitCost, $minimum, $supplier, $user): array {
                // The material row is the single serialization point; all
                // usage-rule and stock-movement writers lock it before writing.
                $old = self::lockMaterial($pdo, $id);
                if ($old['deleted_at'] !== null) {
                    self::conflict('MATERIAL_ARCHIVED', 'Archived materials cannot be edited.');
                }
                $oldHydrated = self::hydrateMaterial($old);
                $expected = self::hydrateMaterial(array_merge($old, [
                    'name' => $name,
                    'category' => $category,
                    'unit' => $unit,
                    'unit_cost' => $unitCost,
                    'minimum_quantity' => $minimum,
                    'supplier' => $supplier,
                ]));
                if ($expected === $oldHydrated) {
                    // Legitimate no-op: return current values, no write/audit.
                    return $oldHydrated;
                }
                if ($old['unit'] !== $unit) {
                    $dependencies = self::hasMaterialDependencies($pdo, $id);
                    if ($dependencies['usage'] || $dependencies['movements']) {
                        self::conflict(
                            'UNIT_LOCKED',
                            'The unit cannot change after stock movements or usage rules exist.'
                        );
                    }
                }
                $statement = $pdo->prepare(
                    'UPDATE materials SET name = :name, category = :category, unit = :unit, '
                    . 'unit_cost = :unit_cost, minimum_quantity = :minimum_quantity, supplier = :supplier '
                    . 'WHERE id = :id AND deleted_at IS NULL'
                );
                $statement->execute([
                    'id' => $id,
                    'name' => $name,
                    'category' => $category,
                    'unit' => $unit,
                    'unit_cost' => $unitCost,
                    'minimum_quantity' => $minimum,
                    'supplier' => $supplier,
                ]);
                if ($statement->rowCount() !== 1) {
                    self::conflict('MATERIAL_NOT_UPDATED', 'The material could not be updated.');
                }
                $newHydrated = self::hydrateMaterial(self::findRecord($pdo, $id));
                self::audit($pdo, $user, 'inventory.material.update', 'material', $id, $oldHydrated, $newHydrated);
                return $newHydrated;
            }
        );

        return ['material' => $material, 'created' => false];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function archive(array $input, array $user): array
    {
        $action = self::requireAction($input, ['archive']);
        self::rejectUnknownInputs($input, self::MATERIAL_ALLOWLISTS[$action]);
        $id = self::validateId($input['id'] ?? null, 'material');
        self::assertOwnerActor($user);

        return Database::transaction(
            static function (PDO $pdo) use ($id, $user): array {
                $old = self::lockMaterial($pdo, $id);
                if ($old['deleted_at'] !== null) {
                    self::conflict('MATERIAL_ALREADY_ARCHIVED', 'The material is already archived.');
                }
                if (self::compareDecimal((string) $old['quantity'], '0.000000') > 0) {
                    self::conflict('MATERIAL_STOCK_NOT_EMPTY', 'Archive a material only when its stock is zero.');
                }
                if (self::hasMaterialDependencies($pdo, $id)['usage']) {
                    self::conflict('MATERIAL_IN_USE', 'Remove usage rules before archiving this material.');
                }
                $statement = $pdo->prepare(
                    'UPDATE materials SET deleted_at = CURRENT_TIMESTAMP WHERE id = :id AND deleted_at IS NULL'
                );
                $statement->execute(['id' => $id]);
                if ($statement->rowCount() !== 1) {
                    self::conflict('MATERIAL_NOT_ARCHIVED', 'The material could not be archived.');
                }
                $new = self::findRecord($pdo, $id);
                self::audit(
                    $pdo, $user, 'inventory.material.archive', 'material', $id,
                    self::hydrateMaterial($old), self::hydrateMaterial($new)
                );
                return self::hydrateMaterial($new);
            }
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function movements(mixed $materialId): array
    {
        $sql = 'SELECT * FROM stock_movements';
        $params = [];
        if ($materialId !== null && $materialId !== '') {
            $sql .= ' WHERE material_id = :material_id';
            $params['material_id'] = self::validateId($materialId, 'material');
        }
        $sql .= ' ORDER BY occurred_at, id';
        $statement = Database::connection()->prepare($sql);
        $statement->execute($params);

        return array_map(static fn (array $row): array => self::hydrateMovement($row), $statement->fetchAll());
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{movement: array<string, mixed>, material: array<string, mixed>}
     */
    public static function recordMovement(array $input, array $user): array
    {
        $action = self::requireAction($input, self::MOVEMENT_ACTIONS);
        self::rejectUnknownInputs($input, self::MOVEMENT_ALLOWLISTS[$action]);
        $materialId = self::validateId($input['materialId'] ?? null, 'material');
        $reason = self::validateText($input['reason'] ?? null, 'Reason', 255, true);

        $quantity = null;
        $corrected = null;
        if ($action === 'adjustment') {
            $corrected = self::decimal($input['correctedQuantity'] ?? null, self::QTY_WHOLE, self::QTY_SCALE, 'Corrected quantity');
        } else {
            $quantity = self::decimal($input['quantity'] ?? null, self::QTY_WHOLE, self::QTY_SCALE, 'Quantity', true);
        }

        $type = ['stock_in' => 'Stock In', 'stock_out' => 'Stock Out', 'adjustment' => 'Adjustment'][$action];
        self::assertOwnerActor($user);

        return Database::transaction(
            static function (PDO $pdo) use ($materialId, $type, $quantity, $corrected, $reason, $user, $action): array {
                // The material row serializes archive/unit edits and movements.
                $material = self::lockMaterial($pdo, $materialId);
                if ($material['deleted_at'] !== null) {
                    self::conflict('MATERIAL_ARCHIVED', 'Archived materials cannot be changed.');
                }
                $current = (string) $material['quantity'];

                if ($action === 'adjustment') {
                    $delta = self::sqlDecimal(
                        $pdo,
                        'CAST(:corrected AS DECIMAL(30,6)) - CAST(:current AS DECIMAL(30,6))',
                        ['corrected' => $corrected, 'current' => $current]
                    );
                } else {
                    $delta = $action === 'stock_in' ? $quantity : '-' . $quantity;
                }
                if (self::isZeroDecimal($delta)) {
                    self::conflict('NO_STOCK_CHANGE', 'The movement would not change stock.');
                }

                $after = self::sqlDecimal(
                    $pdo,
                    'CAST(:current AS DECIMAL(30,6)) + CAST(:delta AS DECIMAL(30,6))',
                    ['current' => $current, 'delta' => $delta]
                );
                if (str_starts_with($after, '-')) {
                    self::conflict('INSUFFICIENT_STOCK', 'The movement would result in negative stock.');
                }

                $update = $pdo->prepare(
                    'UPDATE materials SET quantity = :after WHERE id = :id AND deleted_at IS NULL'
                );
                $update->execute(['after' => $after, 'id' => $materialId]);
                if ($update->rowCount() !== 1) {
                    self::conflict('MATERIAL_NOT_UPDATED', 'The material stock could not be updated.');
                }

                $insert = $pdo->prepare(
                    'INSERT INTO stock_movements '
                    . '(material_id, movement_type, quantity_delta, quantity_after, reason, recorded_by) '
                    . 'VALUES (:material_id, :movement_type, :delta, :after, :reason, :recorded_by)'
                );
                $insert->execute([
                    'material_id' => $materialId,
                    'movement_type' => $type,
                    'delta' => $delta,
                    'after' => $after,
                    'reason' => $reason,
                    'recorded_by' => (string) $user['id'],
                ]);
                $movementId = (string) $pdo->lastInsertId();
                $movementStatement = $pdo->prepare('SELECT * FROM stock_movements WHERE id = :id');
                $movementStatement->execute(['id' => $movementId]);
                $movement = $movementStatement->fetch();
                $updated = self::findRecord($pdo, $materialId);
                self::audit(
                    $pdo, $user, 'inventory.movement.' . $action, 'stock_movement', $movementId,
                    ['materialId' => $materialId, 'quantity' => $current],
                    [
                        'materialId' => $materialId,
                        'movementType' => $type,
                        'quantityDelta' => $delta,
                        'quantityAfter' => $after,
                        'reason' => $reason,
                    ]
                );

                return [
                    'movement' => self::hydrateMovement($movement),
                    'material' => self::hydrateMaterial($updated),
                ];
            }
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function usageForProduct(mixed $productId): array
    {
        $productId = self::validateId($productId, 'product');
        $statement = Database::connection()->prepare(
            'SELECT u.*, m.name AS material_name, m.unit AS material_unit, m.deleted_at AS material_archived '
            . 'FROM product_material_usage u INNER JOIN materials m ON m.id = u.material_id '
            . 'WHERE u.product_id = :product_id ORDER BY u.production_task, u.id'
        );
        $statement->execute(['product_id' => $productId]);

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'productId' => (string) $row['product_id'],
            'materialId' => (string) $row['material_id'],
            'materialName' => (string) $row['material_name'],
            'materialUnit' => (string) $row['material_unit'],
            'materialArchived' => $row['material_archived'] !== null,
            'productionTask' => (string) $row['production_task'],
            'quantityPerPiece' => (string) $row['quantity_per_piece'],
        ], $statement->fetchAll());
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{usage: array<string, mixed>, created: bool}
     */
    public static function saveUsage(array $input, array $user): array
    {
        $action = self::requireAction($input, self::USAGE_ACTIONS);
        self::rejectUnknownInputs($input, self::USAGE_ALLOWLISTS[$action]);
        if ($action === 'remove') {
            return self::removeUsage($input, $user);
        }
        $productId = self::validateId($input['productId'] ?? null, 'product');
        $materialId = self::validateId($input['materialId'] ?? null, 'material');
        $task = self::validateTask($input['productionTask'] ?? null);
        $quantity = self::decimal($input['quantityPerPiece'] ?? null, self::QTY_WHOLE, self::QTY_SCALE, 'Quantity per piece', true);
        $usageId = $action === 'update' ? self::validateUsageRuleId($input['id'] ?? null) : null;
        self::assertOwnerActor($user);

        $result = Database::transaction(
            static function (PDO $pdo) use ($action, $productId, $materialId, $task, $quantity, $usageId, $user): array {
                // orders -> product -> materials -> usage row (one direction).
                self::assertUsageProductEditable($pdo, $productId);

                $old = null;
                $oldHydrated = null;
                if ($action === 'update') {
                    // Hint read is used only to plan material locks. The
                    // authoritative rule is re-read with a current read after
                    // those locks are held.
                    $hint = $pdo->prepare(
                        'SELECT material_id FROM product_material_usage WHERE id = :id'
                    );
                    $hint->execute(['id' => $usageId]);
                    $hintMaterial = $hint->fetchColumn();
                    if ($hintMaterial === false) {
                        self::notFound('USAGE_NOT_FOUND', 'Usage rule not found.');
                    }
                    $lockIds = [(string) $hintMaterial, $materialId];
                } else {
                    $lockIds = [$materialId];
                }

                // Material rows are locked BEFORE the usage row: this matches
                // archive/unit dependency checks, which lock material first.
                $lockIds = array_values(array_unique($lockIds));
                self::lockMaterialsInOrder($pdo, $lockIds);

                if ($action === 'update') {
                    // Current read under the product and material locks.
                    $existing = $pdo->prepare(
                        'SELECT * FROM product_material_usage WHERE id = :id LOCK IN SHARE MODE'
                    );
                    $existing->execute(['id' => $usageId]);
                    $row = $existing->fetch();
                    if (!is_array($row)) {
                        self::notFound('USAGE_NOT_FOUND', 'Usage rule not found.');
                    }
                    if ((string) $row['product_id'] !== $productId) {
                        self::conflict('USAGE_PRODUCT_MISMATCH', 'The usage rule belongs to another product.');
                    }
                    if (!in_array((string) $row['material_id'], $lockIds, true)) {
                        self::conflict('USAGE_CHANGED', 'The usage rule changed. Reload and retry.');
                    }
                    $old = $row;
                    $oldHydrated = self::hydrateUsage($row);
                }

                if ($action === 'update') {
                    $expected = self::hydrateUsage(array_merge($old, [
                        'material_id' => $materialId,
                        'production_task' => $task,
                        'quantity_per_piece' => $quantity,
                    ]));
                    if ($expected === $oldHydrated) {
                        // Legitimate no-op: return current values, no write/audit.
                        return ['usage' => $oldHydrated, 'created' => false];
                    }
                    $statement = $pdo->prepare(
                        'UPDATE product_material_usage SET material_id = :material_id, '
                        . 'production_task = :task, quantity_per_piece = :quantity WHERE id = :id'
                    );
                } else {
                    $statement = $pdo->prepare(
                        'INSERT INTO product_material_usage '
                        . '(product_id, material_id, production_task, quantity_per_piece) '
                        . 'VALUES (:product_id, :material_id, :task, :quantity)'
                    );
                }

                try {
                    if ($action === 'update') {
                        $statement->execute([
                            'material_id' => $materialId, 'task' => $task,
                            'quantity' => $quantity, 'id' => $usageId,
                        ]);
                        if ($statement->rowCount() !== 1) {
                            self::conflict('USAGE_NOT_UPDATED', 'The usage rule could not be updated.');
                        }
                        $id = $usageId;
                    } else {
                        $statement->execute([
                            'product_id' => $productId, 'material_id' => $materialId,
                            'task' => $task, 'quantity' => $quantity,
                        ]);
                        $id = (string) $pdo->lastInsertId();
                    }
                } catch (PDOException $exception) {
                    $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : 0;
                    if ((string) $exception->getCode() === '23000' && $driverCode === 1062) {
                        self::conflict('USAGE_DUPLICATE', 'A usage rule already exists for this product, material, and task.');
                    }
                    throw $exception;
                }

                $row = $pdo->prepare('SELECT * FROM product_material_usage WHERE id = :id FOR UPDATE');
                $row->execute(['id' => $id]);
                $usage = self::hydrateUsage($row->fetch());
                self::audit(
                    $pdo, $user, 'inventory.usage.' . $action, 'product_material_usage', $id,
                    $oldHydrated, $usage
                );

                return ['usage' => $usage, 'created' => $action === 'create'];
            }
        );

        return $result;
    }

    /** ---------- helpers ---------- */

    /** @param array<string, mixed> $row */
    private static function hydrateMaterial(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'category' => $row['category'] === null ? null : (string) $row['category'],
            'quantity' => (string) $row['quantity'],
            'unit' => (string) $row['unit'],
            'unitCost' => (string) $row['unit_cost'],
            'minimumQuantity' => (string) $row['minimum_quantity'],
            'supplier' => $row['supplier'] === null ? null : (string) $row['supplier'],
            'lowStock' => self::isLowStock((string) $row['quantity'], (string) $row['minimum_quantity']),
            'archived' => $row['deleted_at'] !== null,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function hydrateMovement(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'materialId' => (string) $row['material_id'],
            'orderId' => $row['order_id'] === null ? null : (string) $row['order_id'],
            'productionTaskId' => $row['production_task_id'] === null ? null : (string) $row['production_task_id'],
            'rejectId' => $row['reject_id'] === null ? null : (string) $row['reject_id'],
            'movementType' => (string) $row['movement_type'],
            'quantityDelta' => (string) $row['quantity_delta'],
            'quantityAfter' => (string) $row['quantity_after'],
            'deductionKey' => $row['deduction_key'] === null ? null : (string) $row['deduction_key'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'recordedBy' => $row['recorded_by'] === null ? null : (string) $row['recorded_by'],
            'occurredAt' => (string) $row['occurred_at'],
        ];
    }

    /** @param array<string, mixed> $row */
    private static function hydrateUsage(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'productId' => (string) $row['product_id'],
            'materialId' => (string) $row['material_id'],
            'productionTask' => (string) $row['production_task'],
            'quantityPerPiece' => (string) $row['quantity_per_piece'],
        ];
    }

    private static function isLowStock(string $quantity, string $minimum): bool
    {
        return self::compareDecimal($quantity, $minimum) <= 0;
    }

    private static function compareDecimal(string $a, string $b): int
    {
        $a = self::normalizeDecimal($a, self::QTY_SCALE);
        $b = self::normalizeDecimal($b, self::QTY_SCALE);
        [$aw, $af] = explode('.', $a);
        [$bw, $bf] = explode('.', $b);
        $aw = ltrim($aw, '0') === '' ? '0' : ltrim($aw, '0');
        $bw = ltrim($bw, '0') === '' ? '0' : ltrim($bw, '0');
        if (strlen($aw) !== strlen($bw)) return strlen($aw) <=> strlen($bw);
        if ($aw !== $bw) return strcmp($aw, $bw);
        return strcmp($af, $bf);
    }

    private static function normalizeDecimal(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        if ($negative) $value = substr($value, 1);
        $parts = explode('.', $value);
        $whole = ltrim($parts[0], '0') === '' ? '0' : ltrim($parts[0], '0');
        $fraction = substr(($parts[1] ?? '') . str_repeat('0', $scale), 0, $scale);
        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }

    private static function isZeroDecimal(string $value): bool
    {
        $normalized = self::normalizeDecimal($value, self::QTY_SCALE);
        return ltrim(str_replace(['-', '.'], '', $normalized), '0') === '';
    }

    private static function decimal(mixed $value, int $whole, int $scale, string $label, bool $positive = false): string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must be a decimal string.');
        }
        $value = trim($value);
        $pattern = '/^[0-9]{1,' . $whole . '}(?:\.[0-9]{1,' . $scale . '})?$/D';
        if (preg_match($pattern, $value) !== 1) {
            self::invalidInput($label . ' must be a nonnegative decimal with at most ' . $scale . ' decimal places.');
        }
        $normalized = self::normalizeDecimal($value, $scale);
        if ($positive && self::isZeroDecimal($normalized)) {
            self::invalidInput($label . ' must be greater than zero.');
        }
        return $normalized;
    }

    private static function validateText(mixed $value, string $label, int $maximum, bool $required): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) self::invalidInput($label . ' is required.');
            return null;
        }
        if (!is_string($value)) self::invalidInput($label . ' must be text.');
        if (preg_match('//u', $value) !== 1) self::invalidInput($label . ' must be valid UTF-8.');
        if (preg_match('/[\p{C}]/u', $value) === 1) {
            self::invalidInput($label . ' must not contain control characters.');
        }
        $text = trim($value);
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length > $maximum) self::invalidInput($label . ' is too long.');
        return $text;
    }

    private static function validateId(mixed $value, string $label): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/D', trim($value)) !== 1) {
            self::invalidInput('A valid ' . $label . ' ID is required.');
        }
        return trim($value);
    }

    /** Usage rule IDs are auto-increment unsigned integers, not material IDs. */
    private static function validateUsageRuleId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/D', trim($value)) !== 1) {
            self::invalidInput('A valid usage rule ID is required.');
        }
        $id = trim($value);
        $max = self::USAGE_ID_MAX;
        if (strlen($id) > strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) > 0)) {
            self::invalidInput('A valid usage rule ID is required.');
        }
        return $id;
    }

    private static function validateTask(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::TASK_TYPES, true)) {
            self::invalidInput('Select a valid production task.');
        }
        return $value;
    }

    /** @param array<int, string> $allowed */
    private static function rejectUnknownInputs(array $input, array $allowed): void
    {
        foreach (array_keys($input) as $field) {
            if (!in_array($field, $allowed, true)) {
                self::invalidInput('The request contains unsupported fields.');
            }
        }
    }

    /** @param array<int, string> $allowed */
    private static function requireAction(array $input, array $allowed): string
    {
        $action = $input['action'] ?? null;
        if (!is_string($action) || !in_array($action, $allowed, true)) {
            self::invalidInput('Select a valid action.');
        }
        return $action;
    }

    private static function sqlDecimal(PDO $pdo, string $expression, array $params): string
    {
        $statement = $pdo->prepare('SELECT ' . $expression . ' AS v');
        $statement->execute($params);
        $value = $statement->fetchColumn();
        if (!is_string($value) && !is_int($value)) {
            self::conflict('QUANTITY_CALCULATION_FAILED', 'A stock calculation did not return a decimal value.');
        }
        $value = (string) $value;
        if (preg_match('/^-?[0-9]{1,12}\.[0-9]{6}$/D', $value) !== 1) {
            self::conflict('QUANTITY_OVERFLOW', 'The calculated stock quantity is outside the supported range.');
        }
        return $value;
    }

    private static function findRecord(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM materials WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    private static function lockMaterial(PDO $pdo, string $id): array
    {
        $statement = $pdo->prepare('SELECT * FROM materials WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            self::notFound('MATERIAL_NOT_FOUND', 'Material not found.');
        }
        return $row;
    }

    /**
     * Dependency existence is checked while the material row is already locked.
     * All writers of these rows lock that same material row before inserting,
     * so no dependency-row locking (or gap locking) is necessary.
     *
     * @return array{usage: bool, movements: bool}
     */
    private static function hasMaterialDependencies(PDO $pdo, string $id): array
    {
        // Current reads; the caller already holds the material row lock and
        // all writers of these rows take that same lock before inserting.
        $usage = $pdo->prepare(
            'SELECT 1 FROM product_material_usage WHERE material_id = :id LIMIT 1 LOCK IN SHARE MODE'
        );
        $usage->execute(['id' => $id]);
        $hasUsage = $usage->fetchColumn() !== false;

        $movements = $pdo->prepare(
            'SELECT 1 FROM stock_movements WHERE material_id = :id LIMIT 1 LOCK IN SHARE MODE'
        );
        $movements->execute(['id' => $id]);
        $hasMovements = $movements->fetchColumn() !== false;

        return ['usage' => $hasUsage, 'movements' => $hasMovements];
    }

    /**
     * Product configuration lock. Orders are always locked before the product,
     * so no product<->order circular wait is introduced. Future production
     * release must lock its own order first, then call this helper.
     */
    private static function lockActiveProduct(PDO $pdo, string $productId): void
    {
        $product = $pdo->prepare(
            'SELECT id FROM products WHERE id = :id AND is_active = 1 LOCK IN SHARE MODE'
        );
        $product->execute(['id' => $productId]);
        if ($product->fetchColumn() === false) {
            self::notFound('PRODUCT_NOT_FOUND', 'An active product is required.');
        }
    }

    /**
     * Exclusive product-level serialisation point (orders must be locked first).
     * Deliberately does NOT require an active product: configuration edits and
     * completion of already-released orders must still work after deactivation.
     */
    private static function lockProductSerialization(PDO $pdo, string $productId): void
    {
        $statement = $pdo->prepare('SELECT id FROM products WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $productId]);
        if ($statement->fetchColumn() === false) {
            self::notFound('PRODUCT_NOT_FOUND', 'Product not found.');
        }
    }

    /** Active-product eligibility is required only for a new production release. */
    private static function assertActiveProduct(PDO $pdo, string $productId): void
    {
        $statement = $pdo->prepare(
            'SELECT is_active FROM products WHERE id = :id LOCK IN SHARE MODE'
        );
        $statement->execute(['id' => $productId]);
        if ((int) $statement->fetchColumn() !== 1) {
            self::notFound('PRODUCT_NOT_ACTIVE', 'An active product is required for production release.');
        }
    }

    /** Authoritative current read of a material row; returns the locked row. */
    private static function lockActiveMaterial(PDO $pdo, string $id): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM materials WHERE id = :id AND deleted_at IS NULL FOR UPDATE'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            self::notFound('MATERIAL_NOT_FOUND', 'An active material is required.');
        }
        return $row;
    }

    /**
     * M11: any active or archived order in a released status blocks a product
     * configuration change. Task rows are deliberately NOT required here: a
     * missing or inconsistent task set must also block the change.
     */
    private static function assertUsageProductEditable(PDO $pdo, string $productId): void
    {
        // All order locks are acquired before the product lock (no inversion).
        $allOrders = $pdo->prepare(
            'SELECT id FROM orders WHERE product_id = :product_id '
            . 'AND lifecycle IN (\'active\', \'archived\') ORDER BY id FOR UPDATE'
        );
        $allOrders->execute(['product_id' => $productId]);
        $allOrders->fetchAll();

        // Exclusive product lock serialises usage configuration against
        // release validation; acquired only after order locks.
        self::lockProductSerialization($pdo, $productId);

        // Re-check the released-status guard AFTER product serialisation using
        // a current locking read, so a concurrent release cannot be missed.
        $placeholders = [];
        $parameters = ['product_id' => $productId];
        foreach (self::RELEASED_STATUSES as $index => $status) {
            $placeholders[] = ':status' . $index;
            $parameters['status' . $index] = $status;
        }
        $statement = $pdo->prepare(
            'SELECT id FROM orders WHERE product_id = :product_id '
            . 'AND lifecycle IN (\'active\', \'archived\') '
            . 'AND order_status IN (' . implode(',', $placeholders) . ') '
            . 'ORDER BY id FOR UPDATE'
        );
        $statement->execute($parameters);
        if ($statement->fetchColumn() !== false) {
            self::conflict(
                'USAGE_PRODUCT_IN_PRODUCTION',
                'Usage rules cannot change while a released order for this product is unfinished.'
            );
        }
    }

    /** @return array<int, array<string, mixed>> */
    private static function currentUsageRules(PDO $pdo, string $productId): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM product_material_usage WHERE product_id = :product_id '
            . 'ORDER BY production_task, id'
        );
        $statement->execute(['product_id' => $productId]);
        return $statement->fetchAll();
    }

    /**
     * Authoritative current read for transactional use. The caller must hold
     * the product serialisation lock; FOR UPDATE prevents a stale snapshot.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function lockedUsageRules(PDO $pdo, string $productId): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM product_material_usage WHERE product_id = :product_id '
            . 'ORDER BY production_task, id FOR UPDATE'
        );
        $statement->execute(['product_id' => $productId]);
        return $statement->fetchAll();
    }

    /** @param array<int, array<string, mixed>> $rules */
    private static function usageFingerprint(string $orderId, string $productId, array $rules): string
    {
        $signature = array_map(static fn (array $r): array => [
            (string) $r['id'], (string) $r['material_id'],
            (string) $r['production_task'], (string) $r['quantity_per_piece'],
        ], $rules);
        return hash('sha256', json_encode(
            [$orderId, $productId, $signature], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ));
    }

    /** Read-only acknowledgement contract for a specific order configuration. */
    public static function usageAcknowledgementToken(PDO $pdo, string $orderId, array $user): array
    {
        self::assertOwnerActor($user);
        $orderId = self::validateId($orderId, 'order');
        $statement = $pdo->prepare('SELECT product_id FROM orders WHERE id = :id');
        $statement->execute(['id' => $orderId]);
        $productId = $statement->fetchColumn();
        if ($productId === false) {
            self::notFound('ORDER_NOT_FOUND', 'Order not found.');
        }
        $productId = (string) $productId;
        $rules = self::currentUsageRules($pdo, $productId);
        $configured = array_column($rules, 'production_task');
        $missing = array_values(array_diff(self::TASK_TYPES, $configured));
        return [
            'orderId' => $orderId,
            'productId' => $productId,
            'requiresAcknowledgement' => count($missing) > 0,
            'missingTasks' => $missing,
            'token' => self::usageFingerprint($orderId, $productId, $rules),
        ];
    }

    private static function decimalMultiply(PDO $pdo, string $a, string $b): string
    {
        return self::sqlDecimal(
            $pdo,
            'ROUND(CAST(:a AS DECIMAL(30,6)) * CAST(:b AS DECIMAL(30,6)), 6)',
            ['a' => $a, 'b' => $b]
        );
    }

    private static function decimalAdd(PDO $pdo, string $a, string $b): string
    {
        return self::sqlDecimal(
            $pdo,
            'CAST(:a AS DECIMAL(30,6)) + CAST(:b AS DECIMAL(30,6))',
            ['a' => $a, 'b' => $b]
        );
    }

    /** @return array<string, string> material id => required quantity */
    private static function aggregateRequirements(PDO $pdo, int $pieces, array $rules): array
    {
        $totals = [];
        foreach ($rules as $rule) {
            $materialId = (string) $rule['material_id'];
            $need = self::decimalMultiply($pdo, (string) $pieces, (string) $rule['quantity_per_piece']);
            $totals[$materialId] = isset($totals[$materialId])
                ? self::decimalAdd($pdo, $totals[$materialId], $need) : $need;
        }
        return $totals;
    }

    /**
     * @param array<int, string> $materialIds
     * @return array<string, array<string, mixed>> material id => authoritative locked row
     */
    private static function lockMaterialsInOrder(PDO $pdo, array $materialIds): array
    {
        $materialIds = array_values(array_unique($materialIds));
        sort($materialIds, SORT_STRING);
        $rows = [];
        foreach ($materialIds as $materialId) {
            $rows[$materialId] = self::lockActiveMaterial($pdo, $materialId);
        }
        return $rows;
    }

    /**
     * Release-time validation. The caller already holds the parent order lock.
     * No stock is reserved or deducted here.
     */
    public static function assertReleaseConfiguration(
        PDO $pdo,
        string $orderId,
        string $productId,
        int $quantity,
        ?string $acknowledgement,
        array $user
    ): void {
        if (!$pdo->inTransaction()) {
            self::conflict('TRANSACTION_REQUIRED', 'Release validation requires an active transaction.');
        }
        if ($quantity < 1) {
            self::conflict('ORDER_QUANTITY_INVALID', 'The order quantity is invalid for production.');
        }
        self::lockProductSerialization($pdo, $productId);
        self::assertActiveProduct($pdo, $productId);
        $rules = self::lockedUsageRules($pdo, $productId);
        if ($rules === []) {
            self::conflict('USAGE_CONFIG_MISSING', 'Production release requires material usage configuration.');
        }
        $totals = self::aggregateRequirements($pdo, $quantity, $rules);
        $lockedMaterials = self::lockMaterialsInOrder($pdo, array_keys($totals));
        foreach ($totals as $materialId => $required) {
            $material = $lockedMaterials[$materialId];
            if (self::compareDecimal((string) $material['quantity'], $required) < 0) {
                self::conflict(
                    'MATERIAL_STOCK_INSUFFICIENT_AT_RELEASE',
                    'Insufficient material stock for production release.'
                );
            }
        }
        $fingerprint = self::usageFingerprint($orderId, $productId, $rules);
        $missing = array_values(array_diff(
            self::TASK_TYPES, array_column($rules, 'production_task')
        ));
        if ($missing !== []) {
            // Only an Owner may acknowledge missing material configuration;
            // a matching fingerprint alone proves consistency, not authority.
            self::assertOwnerActor($user);
            if (
                !is_string($acknowledgement)
                || preg_match('/^[0-9a-f]{64}$/D', $acknowledgement) !== 1
                || !hash_equals($fingerprint, $acknowledgement)
            ) {
                self::conflict(
                    'USAGE_ACKNOWLEDGEMENT_REQUIRED',
                    'A valid Owner acknowledgement is required for the missing material configuration.'
                );
            }
            self::audit(
                $pdo, $user, self::USAGE_ACK_AUDIT, 'order', $orderId, null,
                ['orderId' => $orderId, 'usageFingerprint' => $fingerprint, 'missingTasks' => $missing]
            );
        }
        self::audit(
            $pdo, $user, self::RELEASE_VALIDATION_AUDIT, 'order', $orderId, null,
            ['orderId' => $orderId, 'productId' => $productId, 'usageFingerprint' => $fingerprint]
        );
    }

    private static function hasReleaseValidation(PDO $pdo, string $orderId, string $fingerprint): bool
    {
        $statement = $pdo->prepare(
            'SELECT new_values FROM audit_log WHERE action = :action AND entity_id = :id '
            . 'ORDER BY id DESC LIMIT 1 LOCK IN SHARE MODE'
        );
        $statement->execute(['action' => self::RELEASE_VALIDATION_AUDIT, 'id' => $orderId]);
        $raw = $statement->fetchColumn();
        if (!is_string($raw)) {
            return false;
        }
        try {
            $values = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            return false;
        }
        return is_array($values) && ($values['usageFingerprint'] ?? null) === $fingerprint;
    }

    private static function deductionKey(string $orderId, string $taskId, string $materialId): string
    {
        $key = 'PROD|' . $orderId . '|' . $taskId . '|' . $materialId;
        if (strlen($key) > self::DEDUCTION_KEY_MAX) {
            self::conflict('DEDUCTION_KEY_INVALID', 'The deduction key is too long.');
        }
        return $key;
    }

    /**
     * Deduct materials when a task becomes Completed. The caller holds the
     * parent order lock and an active transaction. All failures throw so the
     * entire labor submission rolls back.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $task
     * @return array<int, array<string, mixed>>
     */
    public static function deductForTaskCompletion(PDO $pdo, array $order, array $task, array $user): array
    {
        if (!$pdo->inTransaction()) {
            self::conflict('TRANSACTION_REQUIRED', 'Material deduction requires an active transaction.');
        }
        $orderId = (string) $order['id'];
        $productId = (string) $order['product_id'];
        $taskId = (string) $task['id'];
        $pieces = (int) $task['required_pieces'];
        if ($pieces !== (int) $order['quantity'] || $pieces < 1) {
            self::conflict('TASK_QUANTITY_MISMATCH', 'Task pieces do not match the order quantity.');
        }

        self::lockProductSerialization($pdo, $productId);
        $rules = self::lockedUsageRules($pdo, $productId);
        $fingerprint = self::usageFingerprint($orderId, $productId, $rules);
        if (!self::hasReleaseValidation($pdo, $orderId, $fingerprint)) {
            self::conflict(
                'DEDUCTION_ELIGIBILITY_UNKNOWN',
                'Material deduction eligibility could not be established for this order.'
            );
        }

        $taskType = (string) $task['task_type'];
        $taskRules = array_values(array_filter(
            $rules, static fn (array $r): bool => (string) $r['production_task'] === $taskType
        ));
        if ($taskRules === []) {
            return [];
        }
        $totals = self::aggregateRequirements($pdo, $pieces, $taskRules);
        $lockedMaterials = self::lockMaterialsInOrder($pdo, array_keys($totals));

        $planned = [];
        foreach ($totals as $materialId => $required) {
            $material = $lockedMaterials[$materialId];
            $current = (string) $material['quantity'];
            if (self::compareDecimal($current, $required) < 0) {
                self::conflict(
                    'MATERIAL_STOCK_INSUFFICIENT',
                    'Production materials are insufficient to complete this task.'
                );
            }
            $after = self::sqlDecimal(
                $pdo,
                'CAST(:current AS DECIMAL(30,6)) - CAST(:required AS DECIMAL(30,6))',
                ['current' => $current, 'required' => $required]
            );
            if (str_starts_with($after, '-')) {
                self::conflict('MATERIAL_STOCK_INSUFFICIENT', 'Production materials are insufficient.');
            }
            $planned[] = [
                'materialId' => $materialId, 'current' => $current,
                'delta' => '-' . $required, 'after' => $after,
                'key' => self::deductionKey($orderId, $taskId, $materialId),
            ];
        }

        $deductions = [];
        foreach ($planned as $item) {
            $update = $pdo->prepare(
                'UPDATE materials SET quantity = :after WHERE id = :id AND deleted_at IS NULL'
            );
            $update->execute(['after' => $item['after'], 'id' => $item['materialId']]);
            if ($update->rowCount() !== 1) {
                self::conflict('MATERIAL_NOT_UPDATED', 'A material balance could not be updated.');
            }
            $insert = $pdo->prepare(
                'INSERT INTO stock_movements '
                . '(material_id, order_id, production_task_id, movement_type, quantity_delta, '
                . 'quantity_after, deduction_key, reason, recorded_by) '
                . 'VALUES (:material_id, :order_id, :task_id, \'Production Deduction\', '
                . ':delta, :after, :key, :reason, :recorded_by)'
            );
            try {
                $insert->execute([
                    'material_id' => $item['materialId'], 'order_id' => $orderId, 'task_id' => $taskId,
                    'delta' => $item['delta'], 'after' => $item['after'], 'key' => $item['key'],
                    'reason' => self::DEDUCTION_REASON, 'recorded_by' => (string) $user['id'],
                ]);
            } catch (PDOException $exception) {
                $driverCode = isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : 0;
                if ((string) $exception->getCode() === '23000' && $driverCode === 1062) {
                    self::conflict('DEDUCTION_DUPLICATE', 'This material was already deducted for the task.');
                }
                throw $exception; // other 23000 integrity failures are not duplicates
            }
            $movementId = (string) $pdo->lastInsertId();
            self::audit(
                $pdo, $user, self::DEDUCTION_AUDIT, 'stock_movement', $movementId,
                ['materialId' => $item['materialId'], 'quantity' => $item['current']],
                [
                    'materialId' => $item['materialId'], 'orderId' => $orderId,
                    'productionTaskId' => $taskId, 'quantityDelta' => $item['delta'],
                    'quantityAfter' => $item['after'], 'deductionKey' => $item['key'],
                ]
            );
            $deductions[] = [
                'id' => $movementId, 'materialId' => $item['materialId'],
                'quantityDelta' => $item['delta'], 'quantityAfter' => $item['after'],
                'deductionKey' => $item['key'],
            ];
        }
        return $deductions;
    }

    /** Owner-only usage-rule removal. Requires DELETE permission at runtime. */
    public static function removeUsage(array $input, array $user): array
    {
        $action = self::requireAction($input, ['remove']);
        self::rejectUnknownInputs($input, self::USAGE_ALLOWLISTS[$action]);
        $usageId = self::validateUsageRuleId($input['id'] ?? null);
        self::assertOwnerActor($user);

        return Database::transaction(
            static function (PDO $pdo) use ($usageId, $user): array {
                // Planning-only hint; authoritative values are re-read after locks.
                $hint = $pdo->prepare(
                    'SELECT product_id, material_id FROM product_material_usage WHERE id = :id'
                );
                $hint->execute(['id' => $usageId]);
                $hintRow = $hint->fetch();
                if (!is_array($hintRow)) {
                    self::notFound('USAGE_NOT_FOUND', 'Usage rule not found.');
                }
                $productId = (string) $hintRow['product_id'];
                self::assertUsageProductEditable($pdo, $productId);

                // Material lock precedes the usage-row read (no inversion).
                $lockIds = [(string) $hintRow['material_id']];
                self::lockMaterialsInOrder($pdo, $lockIds);

                // Current read under product and material locks.
                $statement = $pdo->prepare(
                    'SELECT * FROM product_material_usage WHERE id = :id LOCK IN SHARE MODE'
                );
                $statement->execute(['id' => $usageId]);
                $row = $statement->fetch();
                if (!is_array($row)) {
                    self::notFound('USAGE_NOT_FOUND', 'Usage rule not found.');
                }
                if (!in_array((string) $row['material_id'], $lockIds, true)) {
                    self::conflict('USAGE_CHANGED', 'The usage rule changed. Reload and retry.');
                }

                $previous = self::hydrateUsage($row);
                $delete = $pdo->prepare('DELETE FROM product_material_usage WHERE id = :id');
                $delete->execute(['id' => $usageId]);
                if ($delete->rowCount() !== 1) {
                    self::conflict('USAGE_NOT_REMOVED', 'The usage rule could not be removed.');
                }
                self::audit(
                    $pdo, $user, 'inventory.usage.remove', 'product_material_usage', $usageId, $previous, null
                );
                return ['usage' => $previous, 'removed' => true];
            }
        );
    }

    private static function nextMaterialId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('MAT', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'MAT' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM materials WHERE id REGEXP '^MAT-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The material ID sequence is invalid.');
        }
        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'MAT'");
        $statement->execute(['next' => $next + 1]);

        return 'MAT-' . $next;
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     */
    private static function audit(
        PDO $pdo,
        array $user,
        string $action,
        string $entityType,
        string $entityId,
        ?array $old,
        ?array $new
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO audit_log '
            . '(user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent) '
            . 'VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, '
            . ':ip_address, :user_agent)'
        );
        $statement->execute([
            'user_id' => (string) $user['id'],
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => self::jsonValues($old),
            'new_values' => self::jsonValues($new),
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
        // Byte-safe fallback: never truncate in the middle of a UTF-8 sequence.
        $agent = substr($agent, 0, 255);
        while ($agent !== '' && preg_match('//u', $agent) !== 1) {
            $agent = substr($agent, 0, -1);
        }
        return $agent === '' ? null : $agent;
    }

    /** @param array<string, mixed>|null $values */
    private static function jsonValues(?array $values): ?string
    {
        return $values === null ? null : json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Service-level defence in depth: endpoints pass the authenticated session
     * user, but a direct caller must not be able to supply a forged actor.
     * This validates the session identity only; it does not lock a users row.
     * Row locking is applied to materials/orders/products as documented above.
     */
    private static function assertOwnerActor(array $user): void
    {
        $owner = Authorization::requireOwner();
        if ((string) ($user['id'] ?? '') !== (string) $owner['id'] || ($user['role'] ?? null) !== 'Owner') {
            self::permissionDenied();
        }
    }

    private static function invalidInput(string $message): never
    {
        throw new InventoryServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(string $code, string $message): never
    {
        throw new InventoryServiceException($code, $message, 404);
    }

    private static function conflict(string $code, string $message): never
    {
        throw new InventoryServiceException($code, $message, 409);
    }

    private static function permissionDenied(): never
    {
        throw new InventoryServiceException('PERMISSION_DENIED', 'You do not have permission for this action.', 403);
    }
}
