<?php

declare(strict_types=1);

// The production release gate is owned by LineupService. Services are loaded
// individually by API endpoints, so the dependency is declared here.
require_once __DIR__ . '/LineupService.php';
require_once __DIR__ . '/InventoryService.php';

final class ProductionServiceException extends RuntimeException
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
 * Server-side production, labor-cost, and reject/rework workflow.
 *
 * Lock ordering for every mutation in this service:
 *   orders (first, always held for the whole transaction)
 *   -> production_tasks
 *   -> task_assignments
 *   -> labor_entries
 *   -> rejects
 *   -> users (LOCK IN SHARE MODE for active-employee checks)
 *   -> id_sequences (ID allocation, last)
 *
 * Mutation limits use current locking reads, never stale snapshot aggregates.
 * Callers must run mutations inside Database::transaction(). The task
 * initializer is internal: it is intended to be called by the guarded order
 * status transition, never by a standalone endpoint.
 */
final class ProductionService
{
    private const TASK_TYPES = ['Printing', 'Cutting', 'Heat Pressing'];

    /** @var array<int, string> */
    private const PRODUCTION_STATUSES = ['In Production'];

    /** @var array<int, string> */
    private const REJECTABLE_STATUSES = ['In Production', 'Quality Checking'];

    /** @var array<int, string> */
    private const ASSIGN_ALLOWLIST = [
        '_csrf', 'taskId', 'employeeId', 'assignedPieces',
    ];

    /** @var array<int, string> */
    private const LABOR_ALLOWLIST = [
        '_csrf', 'assignmentId', 'piecesCompleted', 'workDate', 'notes',
    ];

    /** @var array<int, string> */
    private const REJECT_REPORT_ALLOWLIST = [
        '_csrf', 'action', 'orderId', 'productionTaskId', 'reason', 'quantity',
    ];

    /** @var array<int, string> */
    private const REJECT_COMPLETE_ALLOWLIST = [
        '_csrf', 'action', 'id', 'resolutionNotes',
    ];

    /** @var array<int, string> */
    private const RESTRICTED_LABOR_FIELDS = ['laborRate', 'laborCost'];

    /**
     * INTERNAL integration hook. Creates the three paper-defined tasks for an
     * order that is being released into production.
     *
     * The caller MUST already hold an active transaction and MUST NOT use this
     * as a public endpoint. This method locks the parent order itself (an
     * idempotent re-lock when the caller already holds it) and verifies the
     * Owner-approved line-up through LineupService::assertPrintable().
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public static function initializeTasksForRelease(
        PDO $pdo,
        string $orderId,
        array $user,
        ?string $usageAcknowledgement = null
    ): array
    {
        self::assertAuthenticatedActor($user);
        if (!$pdo->inTransaction()) {
            self::conflict('TRANSACTION_REQUIRED', 'Production task initialization requires an active transaction.');
        }

        $order = self::lockOrder($pdo, $orderId);
        if ($order['lifecycle'] !== 'active' || $order['order_status'] !== 'Design Approved') {
            self::conflict('ORDER_NOT_RELEASABLE', 'Only an active, design-approved order can enter production.');
        }

        $existing = $pdo->prepare(
            'SELECT id FROM production_tasks WHERE order_id = :order_id FOR UPDATE'
        );
        $existing->execute(['order_id' => $orderId]);
        if ($existing->fetchColumn() !== false) {
            self::conflict('PRODUCTION_TASKS_EXIST', 'Production tasks already exist for this order.');
        }

        try {
            LineupService::assertPrintable($pdo, $orderId);
        } catch (LineupServiceException $exception) {
            self::conflict($exception->errorCode, $exception->safeMessage);
        }

        // Material configuration is validated inside this transaction, after
        // the parent order lock, with no reservation or stock deduction.
        try {
            InventoryService::assertReleaseConfiguration(
                $pdo,
                $orderId,
                (string) $order['product_id'],
                (int) $order['quantity'],
                $usageAcknowledgement,
                $user
            );
        } catch (InventoryServiceException $exception) {
            self::inventoryFailure($exception);
        }

        $quantity = (int) $order['quantity'];
        if ($quantity < 1) {
            self::conflict('ORDER_QUANTITY_INVALID', 'The order quantity is invalid for production.');
        }

        $created = [];
        foreach (self::TASK_TYPES as $taskType) {
            $id = self::nextId($pdo, 'TSK', 'production_tasks');
            $statement = $pdo->prepare(
                'INSERT INTO production_tasks (id, order_id, task_type, required_pieces, status) '
                . 'VALUES (:id, :order_id, :task_type, :required_pieces, \'Pending\')'
            );
            $statement->execute([
                'id' => $id,
                'order_id' => $orderId,
                'task_type' => $taskType,
                'required_pieces' => $quantity,
            ]);
            $task = self::lockTask($pdo, $id);
            $created[] = $task;
            self::audit(
                $pdo,
                $user,
                'production.task.initialize',
                $id,
                null,
                self::taskAuditValues($task),
                'production_task'
            );
        }

        return $created;
    }

    /**
     * INTERNAL integration hook for the In Production -> Quality Checking
     * transition. The parent order is already locked by the caller; all task
     * and labor rows are read with current locking reads.
     *
     * @param array<string, mixed> $user
     */
    public static function assertReadyForQualityChecking(PDO $pdo, string $orderId, array $user): void
    {
        self::assertAuthenticatedActor($user);
        self::assertTransitionTransaction($pdo);

        $order = self::lockOrder($pdo, $orderId);
        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before advancing production.');
        }
        if ((string) $order['order_status'] !== 'In Production') {
            self::conflict('ORDER_STATUS_CONFLICT', 'The order is not ready for quality checking.');
        }

        self::assertTasksComplete($pdo, self::lockedTasksForOrder($pdo, $orderId), (int) $order['quantity']);
    }

    /**
     * INTERNAL integration hook for Quality Checking -> Ready for Pickup and
     * Ready for Pickup -> Completed. Rejects must all be resolved, while
     * Quality Checking itself deliberately allows open rework to remain visible.
     *
     * @param array<string, mixed> $user
     */
    public static function assertReadyForCompletion(PDO $pdo, string $orderId, array $user): void
    {
        self::assertAuthenticatedActor($user);
        self::assertTransitionTransaction($pdo);

        $order = self::lockOrder($pdo, $orderId);
        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before completing production.');
        }
        if (!in_array((string) $order['order_status'], ['Quality Checking', 'Ready for Pickup'], true)) {
            self::conflict('ORDER_STATUS_CONFLICT', 'The order is not ready for completion.');
        }

        self::assertTasksComplete($pdo, self::lockedTasksForOrder($pdo, $orderId), (int) $order['quantity']);

        $statement = $pdo->prepare(
            'SELECT id, quantity FROM rejects '
            . 'WHERE order_id = :order_id AND status = \'Needs Redo\' FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);
        $unresolved = 0;
        foreach ($statement->fetchAll() as $row) {
            $unresolved += (int) $row['quantity'];
        }
        if ($unresolved > 0) {
            self::conflict('REJECTS_UNRESOLVED', 'Complete all Needs Redo rejects before finalizing the order.');
        }
    }

    /**
     * Owner-only assignment of an active Employee to a production task.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function assign(array $input, array $user): array
    {
        self::rejectUnknownInputs($input, self::ASSIGN_ALLOWLIST);
        self::assertOwner($user);

        $taskId = self::validateId($input['taskId'] ?? null, 'task');
        $employeeId = self::validateId($input['employeeId'] ?? null, 'employee');
        $pieces = self::positiveInt($input['assignedPieces'] ?? null, 'Assigned pieces');

        return Database::transaction(
            static function (PDO $pdo) use ($taskId, $employeeId, $pieces, $user): array {
                $order = self::lockOrderForTask($pdo, $taskId);
                self::assertProductionOrder($order);

                $task = self::lockTask($pdo, $taskId);
                self::assertTaskEditable($task, $order);

                $duplicate = $pdo->prepare(
                    'SELECT id FROM task_assignments '
                    . 'WHERE production_task_id = :task_id AND employee_id = :employee_id FOR UPDATE'
                );
                $duplicate->execute(['task_id' => $taskId, 'employee_id' => $employeeId]);
                if ($duplicate->fetchColumn() !== false) {
                    self::conflict('EMPLOYEE_ALREADY_ASSIGNED', 'This employee is already assigned to the task.');
                }

                $rows = $pdo->prepare(
                    'SELECT id, assigned_pieces FROM task_assignments '
                    . 'WHERE production_task_id = :task_id FOR UPDATE'
                );
                $rows->execute(['task_id' => $taskId]);
                $assignedTotal = 0;
                foreach ($rows->fetchAll() as $row) {
                    $assignedTotal += (int) ($row['assigned_pieces'] ?? 0);
                }

                $remaining = (int) $task['required_pieces'] - $assignedTotal;
                if ($pieces > $remaining) {
                    self::conflict(
                        'ASSIGNED_PIECES_EXCEEDED',
                        'Total assigned pieces cannot exceed the required task pieces.'
                    );
                }

                // Users are locked last, after production rows, so a concurrent
                // deactivation cannot commit while this assignment is written.
                $employee = self::activeEmployee($pdo, $employeeId);

                $id = self::nextId($pdo, 'ASG', 'task_assignments');
                $statement = $pdo->prepare(
                    'INSERT INTO task_assignments '
                    . '(id, production_task_id, employee_id, assigned_pieces, assigned_by) '
                    . 'VALUES (:id, :task_id, :employee_id, :assigned_pieces, :assigned_by)'
                );
                $statement->execute([
                    'id' => $id,
                    'task_id' => $taskId,
                    'employee_id' => $employeeId,
                    'assigned_pieces' => $pieces,
                    'assigned_by' => (string) $user['id'],
                ]);

                $assignment = self::lockAssignment($pdo, $id);
                $result = self::hydrateAssignment($assignment, $employee['full_name'], 0);
                self::audit(
                    $pdo,
                    $user,
                    'production.assignment.create',
                    $id,
                    null,
                    self::assignmentAuditValues($assignment),
                    'task_assignment'
                );

                return $result;
            }
        );
    }

    /**
     * Owner-only correction of assigned quantity.
     * Existing employee, task and labor records are preserved.
     */
    public static function updateAssignment(array $input, array $user): array
    {
        self::rejectUnknownInputs($input, [
            '_csrf', 'assignmentId', 'assignedPieces'
        ]);
        self::assertOwner($user);

        $assignmentId = self::validateId(
            $input['assignmentId'] ?? null, 'assignment'
        );
        $pieces = self::positiveInt(
            $input['assignedPieces'] ?? null, 'Assigned pieces'
        );

        return Database::transaction(
            static function (PDO $pdo) use ($assignmentId, $pieces, $user): array {
                $hint = self::findAssignment($pdo, $assignmentId);
                if ($hint === null) {
                    self::assignmentNotFound();
                }

                $taskId = (string) $hint['production_task_id'];
                $order = self::lockOrderForTask($pdo, $taskId);
                self::assertProductionOrder($order);

                $task = self::lockTask($pdo, $taskId);
                self::assertTaskEditable($task, $order);

                $assignment = self::lockAssignment($pdo, $assignmentId);

                if ((string) $assignment['production_task_id'] !== $taskId) {
                    self::conflict(
                        'ASSIGNMENT_CHANGED',
                        'The assignment changed. Refresh and try again.'
                    );
                }

                $rows = $pdo->prepare(
                    'SELECT id, assigned_pieces FROM task_assignments '
                    . 'WHERE production_task_id = :task_id FOR UPDATE'
                );
                $rows->execute(['task_id' => $taskId]);

                $otherAssigned = 0;
                foreach ($rows->fetchAll() as $row) {
                    if ((string) $row['id'] !== $assignmentId) {
                        $otherAssigned += (int) ($row['assigned_pieces'] ?? 0);
                    }
                }

                $maximum = (int) $task['required_pieces'] - $otherAssigned;

                if ($pieces > $maximum) {
                    self::conflict(
                        'ASSIGNED_PIECES_EXCEEDED',
                        'Total assigned pieces cannot exceed the required task pieces.'
                    );
                }

                $recorded = self::lockedAssignmentPieces($pdo, $assignmentId);

                if ($pieces < $recorded) {
                    self::conflict(
                        'ASSIGNMENT_BELOW_RECORDED',
                        'Assigned pieces cannot be lower than recorded completed pieces.'
                    );
                }

                $employee = self::activeEmployee(
                    $pdo, (string) $assignment['employee_id']
                );

                if ($assignment['assigned_pieces'] !== null
                    && (int) $assignment['assigned_pieces'] === $pieces) {
                    return self::hydrateAssignment(
                        $assignment, $employee['full_name'], $recorded
                    );
                }

                $before = self::assignmentAuditValues($assignment);

                $statement = $pdo->prepare(
                    'UPDATE task_assignments SET assigned_pieces = :pieces '
                    . 'WHERE id = :id'
                );
                $statement->execute([
                    'pieces' => $pieces,
                    'id' => $assignmentId,
                ]);

                $updated = self::lockAssignment($pdo, $assignmentId);

                self::audit(
                    $pdo,
                    $user,
                    'production.assignment.update',
                    $assignmentId,
                    $before,
                    self::assignmentAuditValues($updated),
                    'task_assignment'
                );

                return self::hydrateAssignment(
                    $updated, $employee['full_name'], $recorded
                );
            }
        );
    }

    /**
     * Record or update one cumulative labor entry for an assignment/work date.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function recordLabor(array $input, array $user): array
    {
        self::rejectUnknownInputs($input, self::LABOR_ALLOWLIST);

        $role = self::assertAuthenticatedActor($user);
        $actorId = self::validateId($user['id'] ?? null, 'actor');

        $assignmentId = self::validateId($input['assignmentId'] ?? null, 'assignment');
        $pieces = self::positiveInt($input['piecesCompleted'] ?? null, 'Completed pieces');
        $workDate = self::validateDate($input['workDate'] ?? null, 'Work date');
        $notesProvided = array_key_exists('notes', $input);
        $notes = $notesProvided
            ? self::optionalText($input['notes'], 'Notes', 65535)
            : null;

        return Database::transaction(
            static function (PDO $pdo) use (
                $assignmentId, $pieces, $workDate, $notes, $notesProvided, $actorId, $role, $user
            ): array {
                $hint = self::findAssignment($pdo, $assignmentId);
                if ($hint === null) {
                    self::assignmentNotFound();
                }

                $order = self::lockOrderForTask($pdo, (string) $hint['production_task_id']);
                self::assertProductionOrder($order);

                $task = self::lockTask($pdo, (string) $hint['production_task_id']);
                self::assertTaskForOrder($task, $order);

                $assignment = self::lockAssignment($pdo, $assignmentId);

                if ($role === 'Employee' && (string) $assignment['employee_id'] !== $actorId) {
                    self::permissionDenied();
                }

                $today = self::currentDatabaseDate($pdo);
                if ($workDate > $today) {
                    self::invalidInput('The work date cannot be in the future.');
                }
                $assignedDate = substr((string) $assignment['assigned_at'], 0, 10);
                if ($workDate < $assignedDate) {
                    self::invalidInput('The work date cannot be earlier than the assignment date.');
                }

                $existing = $pdo->prepare(
                    'SELECT * FROM labor_entries '
                    . 'WHERE task_assignment_id = :assignment_id AND work_date = :work_date FOR UPDATE'
                );
                $existing->execute(['assignment_id' => $assignmentId, 'work_date' => $workDate]);
                $rows = $existing->fetchAll();
                if (count($rows) > 1) {
                    self::conflict('DUPLICATE_DAILY_ENTRY', 'More than one labor entry exists for this date.');
                }
                $current = $rows[0] ?? null;

                // All mutation limits use current locking reads so a repeatable-
                // read snapshot taken before the order lock cannot make totals
                // stale under concurrent submissions.
                $assignmentTotal = self::lockedAssignmentPieces($pdo, $assignmentId);
                $taskTotal = self::lockedTaskPieces($pdo, (string) $task['id']);

                $oldPieces = $current === null ? 0 : (int) $current['pieces_completed'];
                $delta = $pieces - $oldPieces;

                if ($assignment['assigned_pieces'] !== null) {
                    $assignmentAfter = $assignmentTotal + $delta;
                    if ($assignmentAfter > (int) $assignment['assigned_pieces']) {
                        self::conflict(
                            'ASSIGNMENT_LIMIT_EXCEEDED',
                            'Completed pieces cannot exceed the pieces assigned to this employee.'
                        );
                    }
                }
                $taskAfter = $taskTotal + $delta;
                if ($taskAfter > (int) $task['required_pieces']) {
                    self::conflict('TASK_LIMIT_EXCEEDED', 'Completed pieces cannot exceed the required task pieces.');
                }

                $oldNotes = $current === null ? null : ($current['notes'] === null ? null : (string) $current['notes']);
                $samePieces = $current !== null && $oldPieces === $pieces;
                $sameNotes = !$notesProvided || $notes === $oldNotes;
                if ($samePieces && $sameNotes) {
                    return [
                        'changed' => false,
                        'created' => false,
                        'entry' => self::forViewer(
                            self::hydrateLaborEntry($current),
                            $role,
                            self::RESTRICTED_LABOR_FIELDS
                        ),
                        'task' => self::taskProgress($pdo, (string) $task['id']),
                    ];
                }

                if ((string) $task['status'] === 'Completed') {
                    self::conflict('TASK_ALREADY_COMPLETED', 'Ordinary labor changes are not allowed on a completed task.');
                }

                if ($delta < 0) {
                    $unresolved = self::lockedUnresolvedRejectPieces($pdo, (string) $task['id']);
                    if ($unresolved > $taskAfter) {
                        self::conflict(
                            'REJECT_QUANTITY_EXCEEDED',
                            'The reduction would leave fewer completed pieces than unresolved rejects.'
                        );
                    }
                }

                // Lock users after production rows; deactivation then cannot
                // commit while this labor entry is written.
                self::activeEmployee($pdo, (string) $assignment['employee_id']);

                // Omitted notes preserve the saved value; explicitly supplied
                // notes (including an empty string) replace it.
                $savedNotes = $notesProvided ? $notes : $oldNotes;

                $rate = self::rateForTask($order, (string) $task['task_type']);
                $laborCost = self::calculateLaborCost($pdo, $pieces, $rate);
                $before = $current === null ? null : self::laborAuditValues($current);

                if ($current === null) {
                    $id = self::nextId($pdo, 'LAB', 'labor_entries');
                    $statement = $pdo->prepare(
                        'INSERT INTO labor_entries '
                        . '(id, task_assignment_id, pieces_completed, labor_rate_snapshot, labor_cost, '
                        . 'work_date, notes, recorded_by) '
                        . 'VALUES (:id, :assignment_id, :pieces, :rate, :cost, :work_date, :notes, :recorded_by)'
                    );
                    $statement->execute([
                        'id' => $id,
                        'assignment_id' => $assignmentId,
                        'pieces' => $pieces,
                        'rate' => $rate,
                        'cost' => $laborCost,
                        'work_date' => $workDate,
                        'notes' => $savedNotes,
                        'recorded_by' => $actorId,
                    ]);
                    $entry = self::lockLaborEntry($pdo, $id);
                    $action = 'production.labor.create';
                    $created = true;
                } else {
                    $statement = $pdo->prepare(
                        'UPDATE labor_entries SET pieces_completed = :pieces, labor_cost = :cost, '
                        . 'notes = :notes, recorded_by = :recorded_by WHERE id = :id'
                    );
                    $statement->execute([
                        'pieces' => $pieces,
                        'cost' => $laborCost,
                        'notes' => $savedNotes,
                        'recorded_by' => $actorId,
                        'id' => (string) $current['id'],
                    ]);
                    $entry = self::lockLaborEntry($pdo, (string) $current['id']);
                    $action = 'production.labor.update';
                    $created = false;
                }

                self::syncTask($pdo, (string) $task['id'], $order, $user);
                self::audit(
                    $pdo,
                    $user,
                    $action,
                    (string) $entry['id'],
                    $before,
                    self::laborAuditValues($entry),
                    'labor_entry'
                );

                return [
                    'changed' => true,
                    'created' => $created,
                    'entry' => self::forViewer(
                        self::hydrateLaborEntry($entry),
                        $role,
                        self::RESTRICTED_LABOR_FIELDS
                    ),
                    'task' => self::taskProgress($pdo, (string) $task['id']),
                ];
            }
        );
    }

    /**
     * Dispatch a reject report or completion. Both actions are available to
     * Owner and Employee accounts.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function saveReject(array $input, array $user): array
    {
        self::assertAuthenticatedActor($user);
        $action = $input['action'] ?? null;
        if ($action === 'report') {
            return self::reportReject($input, $user);
        }
        if ($action === 'complete') {
            return self::completeReject($input, $user);
        }

        self::invalidInput('Select a valid reject action.');
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function reportReject(array $input, array $user): array
    {
        self::rejectUnknownInputs($input, self::REJECT_REPORT_ALLOWLIST);
        self::assertAuthenticatedActor($user);

        $orderId = self::validateId($input['orderId'] ?? null, 'order');
        $reason = self::requiredText($input['reason'] ?? null, 'Reason', 65535);
        $quantity = self::positiveInt($input['quantity'] ?? null, 'Reject quantity');
        $taskId = array_key_exists('productionTaskId', $input)
            && $input['productionTaskId'] !== null
            && $input['productionTaskId'] !== ''
            ? self::validateId($input['productionTaskId'], 'production task')
            : null;
        $actorId = (string) $user['id'];

        return Database::transaction(
            static function (PDO $pdo) use ($orderId, $reason, $quantity, $taskId, $actorId, $user): array {
                $order = self::lockOrder($pdo, $orderId);
                self::assertRejectableOrder($order);

                if ($quantity > (int) $order['quantity']) {
                    self::conflict('REJECT_QUANTITY_EXCEEDED', 'Reject quantity cannot exceed the order quantity.');
                }

                $task = null;
                $taskPieces = 0;
                if ($taskId !== null) {
                    // Lock only a task that is already scoped to the locked
                    // order; never lock a task belonging to another order.
                    $task = self::lockTaskForOrder($pdo, $orderId, $taskId);
                    $taskPieces = self::lockedTaskPieces($pdo, $taskId);
                    if ($quantity > $taskPieces) {
                        self::conflict('REJECT_QUANTITY_EXCEEDED', 'Reject quantity cannot exceed completed task pieces.');
                    }
                }

                $rows = $pdo->prepare(
                    'SELECT id, production_task_id, quantity FROM rejects '
                    . 'WHERE order_id = :order_id AND status = \'Needs Redo\' FOR UPDATE'
                );
                $rows->execute(['order_id' => $orderId]);
                $orderUnresolved = 0;
                $taskUnresolved = 0;
                foreach ($rows->fetchAll() as $row) {
                    $orderUnresolved += (int) $row['quantity'];
                    if ($task !== null && $row['production_task_id'] === $taskId) {
                        $taskUnresolved += (int) $row['quantity'];
                    }
                }

                if ($orderUnresolved + $quantity > (int) $order['quantity']) {
                    self::conflict('REJECT_QUANTITY_EXCEEDED', 'Unresolved rejects cannot exceed the order quantity.');
                }
                if ($task !== null && $taskUnresolved + $quantity > $taskPieces) {
                    self::conflict('REJECT_QUANTITY_EXCEEDED', 'Unresolved rejects cannot exceed completed task pieces.');
                }

                $id = self::nextId($pdo, 'REJ', 'rejects');
                $statement = $pdo->prepare(
                    'INSERT INTO rejects '
                    . '(id, order_id, production_task_id, reason, quantity, status, reported_by) '
                    . 'VALUES (:id, :order_id, :task_id, :reason, :quantity, \'Needs Redo\', :reported_by)'
                );
                $statement->execute([
                    'id' => $id,
                    'order_id' => $orderId,
                    'task_id' => $taskId,
                    'reason' => $reason,
                    'quantity' => $quantity,
                    'reported_by' => $actorId,
                ]);

                $reject = self::lockReject($pdo, $id);
                self::audit(
                    $pdo,
                    $user,
                    'production.reject.report',
                    $id,
                    null,
                    self::rejectAuditValues($reject),
                    'reject'
                );

                return ['changed' => true, 'reject' => self::hydrateReject($reject)];
            }
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function completeReject(array $input, array $user): array
    {
        self::rejectUnknownInputs($input, self::REJECT_COMPLETE_ALLOWLIST);
        self::assertAuthenticatedActor($user);

        $id = self::validateId($input['id'] ?? null, 'reject');
        $notes = array_key_exists('resolutionNotes', $input)
            ? self::optionalText($input['resolutionNotes'], 'Resolution notes', 65535)
            : null;
        $actorId = (string) $user['id'];

        return Database::transaction(
            static function (PDO $pdo) use ($id, $notes, $actorId, $user): array {
                $hint = self::findReject($pdo, $id);
                if ($hint === null) {
                    self::rejectNotFound();
                }

                $order = self::lockOrder($pdo, (string) $hint['order_id']);
                self::assertRejectableOrder($order);

                $reject = self::lockReject($pdo, $id);
                if ((string) $reject['status'] !== 'Needs Redo') {
                    return ['changed' => false, 'reject' => self::hydrateReject($reject)];
                }

                $before = self::rejectAuditValues($reject);
                $statement = $pdo->prepare(
                    'UPDATE rejects SET status = \'Completed\', completed_by = :completed_by, '
                    . 'completed_at = CURRENT_TIMESTAMP, resolution_notes = :notes WHERE id = :id'
                );
                $statement->execute([
                    'completed_by' => $actorId,
                    'notes' => $notes,
                    'id' => $id,
                ]);

                $updated = self::lockReject($pdo, $id);
                self::audit(
                    $pdo,
                    $user,
                    'production.reject.complete',
                    $id,
                    $before,
                    self::rejectAuditValues($updated),
                    'reject'
                );

                return ['changed' => true, 'reject' => self::hydrateReject($updated)];
            }
        );
    }

    /**
     * Database-backed production read model. Employees receive operational
     * progress and only their own labor entries; no financial fields are
     * emitted for roles other than Owner.
     *
     * @return array<string, mixed>
     */
    public static function overview(mixed $orderId, string $role, string $userId): array
    {
        self::assertAuthenticatedActor(['id' => $userId, 'role' => $role]);

        // A single read transaction keeps task status and piece counts on one
        // consistent snapshot; no writes or ID allocations occur here.
        return Database::transaction(
            static function (PDO $pdo) use ($orderId, $role, $userId): array {
                if ($orderId !== null && $orderId !== '') {
                    $id = self::validateId($orderId, 'order');
                    $order = self::findOrder($pdo, $id);
                    if ($order === null) {
                        self::notFound();
                    }
                    $orders = [$order];
                } else {
                    $statement = $pdo->query(
                        'SELECT o.* FROM orders AS o WHERE o.lifecycle = \'active\' '
                        . 'AND (o.order_status IN (\'In Production\', \'Quality Checking\') '
                        . 'OR EXISTS (SELECT 1 FROM production_tasks AS pt WHERE pt.order_id = o.id)) '
                        . 'ORDER BY o.due_date, o.id'
                    );
                    $orders = $statement->fetchAll();
                }

                $result = [];
                foreach ($orders as $order) {
                    $result[] = self::hydrateOverviewOrder($pdo, $order, $role, $userId);
                }

                return ['orders' => $result];
            }
        );
    }

    /**
     * Owner-only labor cost totals. All rows come from vw_labor_cost_summary,
     * whose joins produce exactly one row per labor entry, so no entry is
     * duplicated by the aggregation.
     *
     * @return array<string, mixed>
     */
    public static function laborSummary(mixed $orderId, string $role, string $userId): array
    {
        self::assertOwner(['id' => $userId, 'role' => $role]);

        // All aggregations share one read snapshot so staff, task, order, and
        // overall totals cannot disagree. This performs no writes.
        return Database::transaction(
            static function (PDO $pdo) use ($orderId): array {
                $where = '';
                $parameters = [];
                if ($orderId !== null && $orderId !== '') {
                    $where = 'WHERE order_id = :order_id';
                    $parameters['order_id'] = self::validateId($orderId, 'order');
                }

                $byStaff = self::summaryRows(
                    $pdo,
                    'SELECT employee_id, employee_name, '
                    . 'CAST(SUM(pieces_completed) AS UNSIGNED) AS pieces_completed, '
                    . 'CAST(SUM(labor_cost) AS DECIMAL(15,2)) AS labor_cost '
                    . 'FROM vw_labor_cost_summary ' . $where . ' '
                    . 'GROUP BY employee_id, employee_name ORDER BY employee_name, employee_id',
                    $parameters
                );
                $byTask = self::summaryRows(
                    $pdo,
                    'SELECT production_task_id AS task_id, task_type, '
                    . 'CAST(SUM(pieces_completed) AS UNSIGNED) AS pieces_completed, '
                    . 'CAST(SUM(labor_cost) AS DECIMAL(15,2)) AS labor_cost '
                    . 'FROM vw_labor_cost_summary ' . $where . ' '
                    . 'GROUP BY production_task_id, task_type ORDER BY task_type, production_task_id',
                    $parameters
                );
                $byOrder = self::summaryRows(
                    $pdo,
                    'SELECT order_id, CAST(SUM(pieces_completed) AS UNSIGNED) AS pieces_completed, '
                    . 'CAST(SUM(labor_cost) AS DECIMAL(15,2)) AS labor_cost '
                    . 'FROM vw_labor_cost_summary ' . $where . ' '
                    . 'GROUP BY order_id ORDER BY order_id',
                    $parameters
                );
                $detail = self::summaryRows(
                    $pdo,
                    'SELECT order_id, production_task_id, task_type, employee_id, employee_name, '
                    . 'CAST(SUM(pieces_completed) AS UNSIGNED) AS pieces_completed, '
                    . 'CAST(SUM(labor_cost) AS DECIMAL(15,2)) AS labor_cost '
                    . 'FROM vw_labor_cost_summary ' . $where . ' '
                    . 'GROUP BY order_id, production_task_id, task_type, employee_id, employee_name '
                    . 'ORDER BY order_id, production_task_id, employee_id',
                    $parameters
                );

                $statement = $pdo->prepare(
                    'SELECT CAST(SUM(pieces_completed) AS UNSIGNED) AS pieces_completed, '
                    . 'CAST(SUM(labor_cost) AS DECIMAL(15,2)) AS labor_cost '
                    . 'FROM vw_labor_cost_summary ' . $where
                );
                $statement->execute($parameters);
                $totals = $statement->fetch();

                return [
                    'orderId' => $parameters['order_id'] ?? null,
                    'byStaff' => $byStaff,
                    'byTask' => $byTask,
                    'byOrder' => $byOrder,
                    'entries' => $detail,
                    'total' => [
                        'piecesCompleted' => (int) ($totals['pieces_completed'] ?? 0),
                        'laborCost' => self::moneyString($totals['labor_cost'] ?? '0.00'),
                    ],
                ];
            }
        );
    }

    /** ------------------------------------------------------------------ */
    /** Internal helpers                                                    */
    /** ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private static function hydrateOverviewOrder(PDO $pdo, array $order, string $role, string $userId): array
    {
        $orderId = (string) $order['id'];
        $rejects = self::rejectsForOrder($pdo, $orderId);
        $unresolvedQuantity = 0;
        $unresolvedCount = 0;
        foreach ($rejects as $reject) {
            if ($reject['status'] === 'Needs Redo') {
                $unresolvedQuantity += $reject['quantity'];
                $unresolvedCount++;
            }
        }

        $taskStatement = $pdo->prepare(
            'SELECT * FROM production_tasks WHERE order_id = :order_id ORDER BY id'
        );
        $taskStatement->execute(['order_id' => $orderId]);
        $tasks = [];
        foreach ($taskStatement->fetchAll() as $task) {
            $taskId = (string) $task['id'];
            $completedPieces = self::taskPiecesByTaskId($pdo, $taskId);

            // Employees see only their own assignment details; overall task
            // progress above still reflects all recorded pieces.
            $assignmentFilter = '';
            $assignmentParameters = ['task_id' => $taskId];
            if ($role !== 'Owner') {
                $assignmentFilter = ' AND ta.employee_id = :viewer_id';
                $assignmentParameters['viewer_id'] = $userId;
            }
            $assignmentStatement = $pdo->prepare(
                'SELECT ta.*, u.full_name AS employee_name FROM task_assignments AS ta '
                . 'INNER JOIN users AS u ON u.id = ta.employee_id '
                . 'WHERE ta.production_task_id = :task_id' . $assignmentFilter . ' '
                . 'ORDER BY ta.assigned_at, ta.id'
            );
            $assignmentStatement->execute($assignmentParameters);
            $assignments = [];
            foreach ($assignmentStatement->fetchAll() as $assignment) {
                $assignments[] = [
                    'id' => (string) $assignment['id'],
                    'employeeId' => (string) $assignment['employee_id'],
                    'employeeName' => (string) $assignment['employee_name'],
                    'assignedPieces' => $assignment['assigned_pieces'] === null
                        ? null
                        : (int) $assignment['assigned_pieces'],
                    'recordedPieces' => self::assignmentPieces($pdo, (string) $assignment['id']),
                    'assignedBy' => (string) $assignment['assigned_by'],
                    'assignedAt' => (string) $assignment['assigned_at'],
                ];
            }

            $laborFilter = '';
            $laborParameters = ['task_id' => $taskId];
            if ($role !== 'Owner') {
                $laborFilter = ' AND ta.employee_id = :viewer_id';
                $laborParameters['viewer_id'] = $userId;
            }
            $laborStatement = $pdo->prepare(
                'SELECT le.*, ta.production_task_id, ta.employee_id, u.full_name AS employee_name '
                . 'FROM labor_entries AS le '
                . 'INNER JOIN task_assignments AS ta ON ta.id = le.task_assignment_id '
                . 'INNER JOIN users AS u ON u.id = ta.employee_id '
                . 'WHERE ta.production_task_id = :task_id' . $laborFilter . ' '
                . 'ORDER BY le.work_date, le.id'
            );
            $laborStatement->execute($laborParameters);
            $laborEntries = array_map(
                static fn (array $entry): array => self::forViewer(
                    self::hydrateLaborEntry($entry),
                    $role,
                    self::RESTRICTED_LABOR_FIELDS
                ),
                $laborStatement->fetchAll()
            );

            $taskUnresolved = 0;
            foreach ($rejects as $reject) {
                if ($reject['status'] === 'Needs Redo' && $reject['productionTaskId'] === $taskId) {
                    $taskUnresolved += $reject['quantity'];
                }
            }

            $tasks[] = [
                'id' => $taskId,
                'taskType' => (string) $task['task_type'],
                'requiredPieces' => (int) $task['required_pieces'],
                'completedPieces' => $completedPieces,
                'status' => (string) $task['status'],
                'startedAt' => $task['started_at'] === null ? null : (string) $task['started_at'],
                'completedAt' => $task['completed_at'] === null ? null : (string) $task['completed_at'],
                'assignments' => $assignments,
                'laborEntries' => $laborEntries,
                'unresolvedRejectQuantity' => $taskUnresolved,
            ];
        }

        return [
            'id' => $orderId,
            'customerId' => (string) $order['customer_id'],
            'productId' => (string) $order['product_id'],
            'team' => $order['team'] === null ? null : (string) $order['team'],
            'quantity' => (int) $order['quantity'],
            'orderStatus' => (string) $order['order_status'],
            'lifecycle' => (string) $order['lifecycle'],
            'dueDate' => (string) $order['due_date'],
            'tasks' => $tasks,
            'rejects' => $rejects,
            'unresolvedRejectQuantity' => $unresolvedQuantity,
            'unresolvedRejectCount' => $unresolvedCount,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function rejectsForOrder(PDO $pdo, string $orderId): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM rejects WHERE order_id = :order_id ORDER BY reported_at, id'
        );
        $statement->execute(['order_id' => $orderId]);

        return array_map(
            static fn (array $reject): array => self::hydrateReject($reject),
            $statement->fetchAll()
        );
    }

    /** @return array<string, mixed> */
    private static function hydrateReject(array $reject): array
    {
        return [
            'id' => (string) $reject['id'],
            'orderId' => (string) $reject['order_id'],
            'productionTaskId' => $reject['production_task_id'] === null
                ? null
                : (string) $reject['production_task_id'],
            'reason' => (string) $reject['reason'],
            'quantity' => (int) $reject['quantity'],
            'status' => (string) $reject['status'],
            'reportedBy' => (string) $reject['reported_by'],
            'reportedAt' => (string) $reject['reported_at'],
            'completedBy' => $reject['completed_by'] === null ? null : (string) $reject['completed_by'],
            'completedAt' => $reject['completed_at'] === null ? null : (string) $reject['completed_at'],
            'resolutionNotes' => $reject['resolution_notes'] === null
                ? null
                : (string) $reject['resolution_notes'],
        ];
    }

    /** @return array<string, mixed> */
    private static function hydrateLaborEntry(array $entry): array
    {
        return [
            'id' => (string) $entry['id'],
            'assignmentId' => (string) $entry['task_assignment_id'],
            'productionTaskId' => isset($entry['production_task_id']) && $entry['production_task_id'] !== null
                ? (string) $entry['production_task_id']
                : null,
            'employeeId' => isset($entry['employee_id']) && $entry['employee_id'] !== null
                ? (string) $entry['employee_id']
                : null,
            'employeeName' => isset($entry['employee_name']) && $entry['employee_name'] !== null
                ? (string) $entry['employee_name']
                : null,
            'piecesCompleted' => (int) $entry['pieces_completed'],
            'laborRate' => self::moneyString($entry['labor_rate_snapshot']),
            'laborCost' => self::moneyString($entry['labor_cost']),
            'workDate' => (string) $entry['work_date'],
            'notes' => $entry['notes'] === null ? null : (string) $entry['notes'],
            'recordedBy' => (string) $entry['recorded_by'],
            'createdAt' => (string) $entry['created_at'],
        ];
    }

    /** @return array<string, mixed> */
    private static function hydrateAssignment(array $assignment, string $employeeName, int $recordedPieces): array
    {
        return [
            'id' => (string) $assignment['id'],
            'productionTaskId' => (string) $assignment['production_task_id'],
            'employeeId' => (string) $assignment['employee_id'],
            'employeeName' => $employeeName,
            'assignedPieces' => $assignment['assigned_pieces'] === null
                ? null
                : (int) $assignment['assigned_pieces'],
            'recordedPieces' => $recordedPieces,
            'assignedBy' => (string) $assignment['assigned_by'],
            'assignedAt' => (string) $assignment['assigned_at'],
        ];
    }

    /** @return array<string, mixed> */
    private static function taskProgress(PDO $pdo, string $taskId): array
    {
        $statement = $pdo->prepare(
            'SELECT id, task_type, required_pieces, status, started_at, completed_at '
            . 'FROM production_tasks WHERE id = :id'
        );
        $statement->execute(['id' => $taskId]);
        $task = $statement->fetch();
        if (!is_array($task)) {
            throw new RuntimeException('The production task disappeared during recording.');
        }

        return [
            'id' => (string) $task['id'],
            'taskType' => (string) $task['task_type'],
            'requiredPieces' => (int) $task['required_pieces'],
            'completedPieces' => self::lockedTaskPieces($pdo, $taskId),
            'status' => (string) $task['status'],
            'startedAt' => $task['started_at'] === null ? null : (string) $task['started_at'],
            'completedAt' => $task['completed_at'] === null ? null : (string) $task['completed_at'],
        ];
    }

    /** @param array<string, mixed> $task */
    private static function taskAuditValues(array $task): array
    {
        return [
            'id' => (string) $task['id'],
            'order_id' => (string) $task['order_id'],
            'task_type' => (string) $task['task_type'],
            'required_pieces' => (int) $task['required_pieces'],
            'status' => (string) $task['status'],
        ];
    }

    /** @param array<string, mixed> $assignment */
    private static function assignmentAuditValues(array $assignment): array
    {
        return [
            'id' => (string) $assignment['id'],
            'production_task_id' => (string) $assignment['production_task_id'],
            'employee_id' => (string) $assignment['employee_id'],
            'assigned_pieces' => $assignment['assigned_pieces'] === null
                ? null
                : (int) $assignment['assigned_pieces'],
            'assigned_by' => (string) $assignment['assigned_by'],
        ];
    }

    /** @param array<string, mixed> $entry */
    private static function laborAuditValues(array $entry): array
    {
        return [
            'id' => (string) $entry['id'],
            'task_assignment_id' => (string) $entry['task_assignment_id'],
            'pieces_completed' => (int) $entry['pieces_completed'],
            'labor_rate_snapshot' => (string) $entry['labor_rate_snapshot'],
            'labor_cost' => (string) $entry['labor_cost'],
            'work_date' => (string) $entry['work_date'],
            'notes' => $entry['notes'] === null ? null : (string) $entry['notes'],
            'recorded_by' => (string) $entry['recorded_by'],
        ];
    }

    /** @param array<string, mixed> $reject */
    private static function rejectAuditValues(array $reject): array
    {
        return [
            'id' => (string) $reject['id'],
            'order_id' => (string) $reject['order_id'],
            'production_task_id' => $reject['production_task_id'] === null
                ? null
                : (string) $reject['production_task_id'],
            'reason' => (string) $reject['reason'],
            'quantity' => (int) $reject['quantity'],
            'status' => (string) $reject['status'],
            'completed_by' => $reject['completed_by'] === null ? null : (string) $reject['completed_by'],
            'resolution_notes' => $reject['resolution_notes'] === null
                ? null
                : (string) $reject['resolution_notes'],
        ];
    }

    /**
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

    /** @param array<string, mixed> $user */
    private static function assertOwner(array $user): void
    {
        $owner = Authorization::requireOwner();
        if ((string) ($user['id'] ?? '') !== (string) $owner['id']
            || ($user['role'] ?? null) !== 'Owner'
        ) {
            self::permissionDenied();
        }
    }

    /**
     * Service-level defense in depth: a caller-supplied actor array is never
     * proof of authentication. The session is resolved through Auth::requireUser(),
     * which enforces an active account and the forced-password-change gate, and
     * the supplied identity must match the authenticated user exactly.
     *
     * @param array<string, mixed> $user
     */
    private static function assertAuthenticatedActor(array $user): string
    {
        $authenticated = Auth::requireUser();
        $role = (string) ($authenticated['role'] ?? '');
        $authenticatedId = (string) ($authenticated['id'] ?? '');
        $suppliedId = $user['id'] ?? null;
        $suppliedRole = $user['role'] ?? null;

        if (
            !in_array($role, ['Owner', 'Employee'], true)
            || $authenticatedId === ''
            || !is_string($suppliedId)
            || trim($suppliedId) === ''
            || strlen(trim($suppliedId)) > 40
            || trim($suppliedId) !== $authenticatedId
            || !is_string($suppliedRole)
            || $suppliedRole !== $role
        ) {
            self::permissionDenied();
        }

        return $role;
    }

    /**
     * @param array<string, string> $parameters
     * @return array<int, array<string, mixed>>
     */
    private static function summaryRows(PDO $pdo, string $sql, array $parameters): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return array_map(
            static function (array $row): array {
                $keys = [
                    'order_id' => 'orderId',
                    'production_task_id' => 'productionTaskId',
                    'task_id' => 'taskId',
                    'task_type' => 'taskType',
                    'employee_id' => 'employeeId',
                    'employee_name' => 'employeeName',
                    'pieces_completed' => 'piecesCompleted',
                    'labor_cost' => 'laborCost',
                ];
                $result = [];
                foreach ($row as $key => $value) {
                    $name = $keys[$key] ?? $key;
                    if ($key === 'pieces_completed') {
                        $result[$name] = (int) $value;
                    } elseif ($key === 'labor_cost') {
                        $result[$name] = self::moneyString($value);
                    } else {
                        $result[$name] = $value === null ? null : (string) $value;
                    }
                }

                return $result;
            },
            $statement->fetchAll()
        );
    }

    private static function moneyString(mixed $value): string
    {
        $value = $value === null ? '0.00' : (string) $value;
        // DECIMAL(15,2) allows at most 13 whole digits; labor costs and rates
        // are never negative. No float conversion is performed.
        if (preg_match('/^\d{1,13}\.\d{2}$/', $value) !== 1) {
            throw new RuntimeException('A stored labor cost is outside the supported monetary range.');
        }

        return $value;
    }

    private static function calculateLaborCost(PDO $pdo, int $pieces, string $rate): string
    {
        $statement = $pdo->prepare(
            'SELECT ROUND(CAST(:pieces AS UNSIGNED) * CAST(:rate AS DECIMAL(13,2)), 2) AS labor_cost'
        );
        $statement->execute(['pieces' => $pieces, 'rate' => $rate]);
        $cost = $statement->fetchColumn();

        if (!is_scalar($cost) || preg_match('/^\d{1,13}\.\d{2}$/', (string) $cost) !== 1) {
            self::conflict('LABOR_COST_OVERFLOW', 'The calculated labor cost exceeds the supported monetary range.');
        }

        return (string) $cost;
    }

    /**
     * @param array<string, mixed> $order
     */
    private static function rateForTask(array $order, string $taskType): string
    {
        $field = match ($taskType) {
            'Printing' => 'printing_labor_rate_snapshot',
            'Cutting' => 'cutting_labor_rate_snapshot',
            'Heat Pressing' => 'heat_pressing_labor_rate_snapshot',
            default => throw new RuntimeException('Unsupported production task type.'),
        };
        $rate = $order[$field] ?? null;
        if (!is_string($rate) || preg_match('/^\d{1,11}\.\d{2}$/', $rate) !== 1) {
            throw new RuntimeException('The saved labor rate for this task is invalid.');
        }

        return $rate;
    }

    private static function assertTransitionTransaction(PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            self::conflict('TRANSACTION_REQUIRED', 'Production transition checks require an active transaction.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    private static function lockedTasksForOrder(PDO $pdo, string $orderId): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM production_tasks WHERE order_id = :order_id FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    /**
     * @param array<int, array<string, mixed>> $tasks
     */
    private static function assertTasksComplete(PDO $pdo, array $tasks, int $quantity): void
    {
        if (count($tasks) !== count(self::TASK_TYPES)) {
            self::conflict('PRODUCTION_TASKS_INCOMPLETE', 'Exactly three production tasks are required.');
        }

        $seen = [];
        foreach ($tasks as $task) {
            $type = (string) $task['task_type'];
            if (!in_array($type, self::TASK_TYPES, true) || isset($seen[$type])) {
                self::conflict('PRODUCTION_TASKS_INVALID', 'Each required production task must exist exactly once.');
            }
            $seen[$type] = true;

            $required = (int) $task['required_pieces'];
            if ($required !== $quantity) {
                self::conflict('PRODUCTION_TASKS_INVALID', 'Task required pieces must match the order quantity.');
            }
            if ((string) $task['status'] !== 'Completed') {
                self::conflict('PRODUCTION_TASKS_INCOMPLETE', 'All production tasks must be completed.');
            }
            if (self::lockedTaskPieces($pdo, (string) $task['id']) !== $required) {
                self::conflict('PRODUCTION_TASKS_INVALID', 'Recorded pieces must equal the required task pieces.');
            }
        }

        foreach (self::TASK_TYPES as $type) {
            if (!isset($seen[$type])) {
                self::conflict('PRODUCTION_TASKS_INVALID', 'A required production task is missing.');
            }
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $user
     */
    private static function syncTask(PDO $pdo, string $taskId, array $order, array $user): void
    {
        $statement = $pdo->prepare(
            'SELECT id, task_type, required_pieces, status FROM production_tasks WHERE id = :id FOR UPDATE'
        );
        $statement->execute(['id' => $taskId]);
        $task = $statement->fetch();
        if (!is_array($task)) {
            throw new RuntimeException('The production task disappeared during synchronization.');
        }

        $total = self::lockedTaskPieces($pdo, $taskId);
        $required = (int) $task['required_pieces'];
        if ($total > $required) {
            self::conflict('TASK_PIECES_OVERFLOW', 'Recorded pieces exceed the required task pieces.');
        }
        if ($total === 0) {
            $status = 'Pending';
            $timestamps = 'started_at = NULL, completed_at = NULL';
        } elseif ($total === $required) {
            $status = 'Completed';
            $timestamps = 'started_at = COALESCE(started_at, CURRENT_TIMESTAMP), '
                . 'completed_at = COALESCE(completed_at, CURRENT_TIMESTAMP)';
        } else {
            $status = 'In Progress';
            $timestamps = 'started_at = COALESCE(started_at, CURRENT_TIMESTAMP), completed_at = NULL';
        }

        // Deduct only on the actual Pending/In Progress -> Completed transition.
        if ($status === 'Completed' && (string) $task['status'] !== 'Completed') {
            try {
                InventoryService::deductForTaskCompletion($pdo, $order, $task, $user);
            } catch (InventoryServiceException $exception) {
                self::inventoryFailure($exception);
            }
        }

        $update = $pdo->prepare(
            'UPDATE production_tasks SET status = :status, ' . $timestamps . ' WHERE id = :id'
        );
        $update->execute(['status' => $status, 'id' => $taskId]);
    }

    private static function taskPiecesByTaskId(PDO $pdo, string $taskId): int
    {
        $statement = $pdo->prepare(
            'SELECT COALESCE(SUM(le.pieces_completed), 0) FROM labor_entries AS le '
            . 'INNER JOIN task_assignments AS ta ON ta.id = le.task_assignment_id '
            . 'WHERE ta.production_task_id = :task_id'
        );
        $statement->execute(['task_id' => $taskId]);

        return (int) $statement->fetchColumn();
    }

    private static function assignmentPieces(PDO $pdo, string $assignmentId): int
    {
        $statement = $pdo->prepare(
            'SELECT COALESCE(SUM(pieces_completed), 0) FROM labor_entries '
            . 'WHERE task_assignment_id = :assignment_id'
        );
        $statement->execute(['assignment_id' => $assignmentId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Current-locking-read variants used ONLY by mutation paths. Plain
     * aggregates above remain available for read-only views. Locking rows and
     * summing them in PHP avoids a stale REPEATABLE READ snapshot.
     */
    private static function lockedAssignmentPieces(PDO $pdo, string $assignmentId): int
    {
        $statement = $pdo->prepare(
            'SELECT id, pieces_completed FROM labor_entries '
            . 'WHERE task_assignment_id = :assignment_id FOR UPDATE'
        );
        $statement->execute(['assignment_id' => $assignmentId]);

        $total = 0;
        foreach ($statement->fetchAll() as $row) {
            $total += (int) $row['pieces_completed'];
        }

        return $total;
    }

    private static function lockedTaskPieces(PDO $pdo, string $taskId): int
    {
        $statement = $pdo->prepare(
            'SELECT le.id, le.pieces_completed FROM labor_entries AS le '
            . 'INNER JOIN task_assignments AS ta ON ta.id = le.task_assignment_id '
            . 'WHERE ta.production_task_id = :task_id FOR UPDATE'
        );
        $statement->execute(['task_id' => $taskId]);

        $total = 0;
        foreach ($statement->fetchAll() as $row) {
            $total += (int) $row['pieces_completed'];
        }

        return $total;
    }

    private static function lockedUnresolvedRejectPieces(PDO $pdo, string $taskId): int
    {
        $statement = $pdo->prepare(
            'SELECT id, quantity FROM rejects '
            . 'WHERE production_task_id = :task_id AND status = \'Needs Redo\' FOR UPDATE'
        );
        $statement->execute(['task_id' => $taskId]);

        $total = 0;
        foreach ($statement->fetchAll() as $row) {
            $total += (int) $row['quantity'];
        }

        return $total;
    }

    /** Keep work-date validation in the database's timezone. */
    private static function currentDatabaseDate(PDO $pdo): string
    {
        $date = $pdo->query('SELECT CURDATE()')->fetchColumn();
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new RuntimeException('The database date is unavailable.');
        }

        return $date;
    }

    /**
     * Verify immutable task ownership before locking, then lock the task and
     * recheck ownership. InnoDB may lock a primary-key row before evaluating a
     * secondary predicate, so the SQL predicate alone is not treated as a
     * guarantee that an unrelated order's row is never locked.
     *
     * @return array<string, mixed>
     */
    private static function lockTaskForOrder(PDO $pdo, string $orderId, string $taskId): array
    {
        $hint = $pdo->prepare('SELECT order_id FROM production_tasks WHERE id = :id');
        $hint->execute(['id' => $taskId]);
        $owner = $hint->fetchColumn();
        if ($owner === false || (string) $owner !== $orderId) {
            self::invalidInput('The production task does not belong to this order.');
        }

        $statement = $pdo->prepare(
            'SELECT * FROM production_tasks WHERE id = :id AND order_id = :order_id FOR UPDATE'
        );
        $statement->execute(['id' => $taskId, 'order_id' => $orderId]);
        $task = $statement->fetch();
        if (!is_array($task) || (string) $task['order_id'] !== $orderId) {
            self::invalidInput('The production task does not belong to this order.');
        }

        return $task;
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $order
     */
    private static function assertTaskForOrder(array $task, array $order): void
    {
        if ((string) $task['order_id'] !== (string) $order['id']) {
            self::invalidInput('The production task does not belong to this order.');
        }
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $order
     */
    private static function assertTaskEditable(array $task, array $order): void
    {
        self::assertTaskForOrder($task, $order);
        if ((string) $task['status'] === 'Completed') {
            self::conflict('TASK_ALREADY_COMPLETED', 'The production task is already completed.');
        }
    }

    /** @param array<string, mixed> $order */
    private static function assertProductionOrder(array $order): void
    {
        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before changing production records.');
        }
        if (!in_array((string) $order['order_status'], self::PRODUCTION_STATUSES, true)) {
            self::conflict('ORDER_NOT_IN_PRODUCTION', 'The order is not in production.');
        }
    }

    /** @param array<string, mixed> $order */
    private static function assertRejectableOrder(array $order): void
    {
        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Restore the order before changing reject records.');
        }
        if (!in_array((string) $order['order_status'], self::REJECTABLE_STATUSES, true)) {
            self::conflict('ORDER_NOT_REJECTABLE', 'Rejects can only change during production or quality checking.');
        }
    }

    /** @return array<string, mixed> */
    private static function lockOrder(PDO $pdo, string $orderId): array
    {
        $statement = $pdo->prepare('SELECT * FROM orders WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $orderId]);
        $order = $statement->fetch();
        if (!is_array($order)) {
            self::notFound();
        }

        return $order;
    }

    /** @return array<string, mixed>|null */
    private static function findOrder(PDO $pdo, string $orderId): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $statement->execute(['id' => $orderId]);
        $order = $statement->fetch();

        return is_array($order) ? $order : null;
    }

    /** @return array<string, mixed> */
    private static function lockOrderForTask(PDO $pdo, string $taskId): array
    {
        $statement = $pdo->prepare('SELECT order_id FROM production_tasks WHERE id = :id');
        $statement->execute(['id' => $taskId]);
        $orderId = $statement->fetchColumn();
        if ($orderId === false) {
            self::taskNotFound();
        }

        return self::lockOrder($pdo, (string) $orderId);
    }

    /** @return array<string, mixed> */
    private static function lockTask(PDO $pdo, string $taskId): array
    {
        $statement = $pdo->prepare('SELECT * FROM production_tasks WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $taskId]);
        $task = $statement->fetch();
        if (!is_array($task)) {
            self::taskNotFound();
        }

        return $task;
    }

    /** @return array<string, mixed>|null */
    private static function findAssignment(PDO $pdo, string $assignmentId): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM task_assignments WHERE id = :id');
        $statement->execute(['id' => $assignmentId]);
        $assignment = $statement->fetch();

        return is_array($assignment) ? $assignment : null;
    }

    /** @return array<string, mixed> */
    private static function lockAssignment(PDO $pdo, string $assignmentId): array
    {
        $statement = $pdo->prepare('SELECT * FROM task_assignments WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $assignmentId]);
        $assignment = $statement->fetch();
        if (!is_array($assignment)) {
            self::assignmentNotFound();
        }

        return $assignment;
    }

    /** @return array<string, mixed> */
    private static function lockLaborEntry(PDO $pdo, string $entryId): array
    {
        $statement = $pdo->prepare('SELECT * FROM labor_entries WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $entryId]);
        $entry = $statement->fetch();
        if (!is_array($entry)) {
            throw new RuntimeException('The labor entry disappeared during recording.');
        }

        return $entry;
    }

    /** @return array<string, mixed>|null */
    private static function findReject(PDO $pdo, string $rejectId): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM rejects WHERE id = :id');
        $statement->execute(['id' => $rejectId]);
        $reject = $statement->fetch();

        return is_array($reject) ? $reject : null;
    }

    /** @return array<string, mixed> */
    private static function lockReject(PDO $pdo, string $rejectId): array
    {
        $statement = $pdo->prepare('SELECT * FROM rejects WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $rejectId]);
        $reject = $statement->fetch();
        if (!is_array($reject)) {
            self::rejectNotFound();
        }

        return $reject;
    }

    /**
     * @return array<string, mixed>
     */
    private static function activeEmployee(PDO $pdo, string $employeeId): array
    {
        $statement = $pdo->prepare(
            "SELECT id, full_name FROM users WHERE id = :id AND role = 'Employee' "
            . "AND status = 'Active' LOCK IN SHARE MODE"
        );
        $statement->execute(['id' => $employeeId]);
        $employee = $statement->fetch();
        if (!is_array($employee)) {
            self::invalidInput('Select an existing active Employee account.');
        }

        return $employee;
    }

    /**
     * Allocate a server-side ID from the existing id_sequences table. The
     * table name comes only from internal constants, never from client input.
     */
    private static function nextId(PDO $pdo, string $prefix, string $table): string
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('ID allocation requires an active transaction.');
        }
        if (!in_array($table, ['production_tasks', 'task_assignments', 'labor_entries', 'rejects'], true)) {
            throw new RuntimeException('Unsupported production ID table.');
        }

        $statement = $pdo->prepare(
            'INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES (:prefix, 1001)'
        );
        $statement->execute(['prefix' => $prefix]);

        $statement = $pdo->prepare(
            'SELECT next_value FROM id_sequences WHERE prefix = :prefix FOR UPDATE'
        );
        $statement->execute(['prefix' => $prefix]);
        $next = (int) $statement->fetchColumn();

        $pattern = sprintf('^%s-[0-9]+$', $prefix);
        $statement = $pdo->prepare(
            sprintf(
                'SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) '
                . 'FROM `%s` WHERE id REGEXP :pattern',
                $table
            )
        );
        $statement->execute(['pattern' => $pattern]);
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The production ID sequence is invalid.');
        }

        $statement = $pdo->prepare(
            'UPDATE id_sequences SET next_value = :next WHERE prefix = :prefix'
        );
        $statement->execute(['next' => $next + 1, 'prefix' => $prefix]);

        return $prefix . '-' . $next;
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
        string $entityId,
        ?array $oldValues,
        ?array $newValues,
        string $entityType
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

    /** @param array<int, string> $allowed */
    private static function rejectUnknownInputs(array $input, array $allowed): void
    {
        foreach (array_keys($input) as $field) {
            if (!in_array($field, $allowed, true)) {
                self::invalidInput('The production request contains unsupported fields.');
            }
        }
    }

    private static function validateId(mixed $id, string $label): string
    {
        if (!is_string($id) || trim($id) === '' || strlen(trim($id)) > 40) {
            self::invalidInput('A valid ' . $label . ' ID is required.');
        }

        return trim($id);
    }

    private static function positiveInt(mixed $value, string $label): int
    {
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', trim($value)) === 1) {
            $number = (int) trim($value);
        } else {
            self::invalidInput($label . ' must be a positive whole number.');
        }

        if ($number < 1 || $number > 2147483647) {
            self::invalidInput($label . ' is outside the supported range.');
        }

        return $number;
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
        if ($value === '' || strlen($value) > $maximum) {
            self::invalidInput($label . ' must contain between 1 and ' . $maximum . ' characters.');
        }

        return $value;
    }

    private static function optionalText(mixed $value, string $label, int $maximum): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            self::invalidInput($label . ' must contain text.');
        }
        $value = trim($value);
        if (strlen($value) > $maximum) {
            self::invalidInput($label . ' must be no more than ' . $maximum . ' characters.');
        }

        return $value === '' ? null : $value;
    }

    private static function invalidInput(string $message): never
    {
        throw new ProductionServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new ProductionServiceException('ORDER_NOT_FOUND', 'Order not found.', 404);
    }

    private static function taskNotFound(): never
    {
        throw new ProductionServiceException('PRODUCTION_TASK_NOT_FOUND', 'Production task not found.', 404);
    }

    private static function assignmentNotFound(): never
    {
        throw new ProductionServiceException('ASSIGNMENT_NOT_FOUND', 'Staff assignment not found.', 404);
    }

    private static function rejectNotFound(): never
    {
        throw new ProductionServiceException('REJECT_NOT_FOUND', 'Reject record not found.', 404);
    }

    private static function conflict(string $code, string $message): never
    {
        throw new ProductionServiceException($code, $message, 409);
    }

    private static function permissionDenied(): never
    {
        throw new ProductionServiceException(
            'PERMISSION_DENIED',
            'You do not have permission to perform this action.',
            403
        );
    }

    /** Inventory conflicts are exposed to staff without material details. */
    private static function inventoryFailure(InventoryServiceException $exception): never
    {
        $safeCodes = [
            'USAGE_CONFIG_MISSING', 'USAGE_ACKNOWLEDGEMENT_REQUIRED',
            'MATERIAL_STOCK_INSUFFICIENT_AT_RELEASE', 'MATERIAL_STOCK_INSUFFICIENT',
            'DEDUCTION_ELIGIBILITY_UNKNOWN', 'TASK_QUANTITY_MISMATCH',
        ];
        $safe = in_array($exception->errorCode, $safeCodes, true);
        throw new ProductionServiceException(
            $safe ? $exception->errorCode : 'MATERIAL_DEDUCTION_FAILED',
            $safe ? $exception->safeMessage : 'Production materials could not be verified.',
            $exception->httpStatus
        );
    }
}
