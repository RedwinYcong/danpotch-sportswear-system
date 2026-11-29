<?php

declare(strict_types=1);

final class LineupServiceException extends RuntimeException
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
 * Server-side line-up entries and review workflow.
 *
 * All writes use the existing lineup_entries and lineup_reviews tables and
 * reuse the project's transaction, ID-sequence, and audit conventions. Entry
 * identifiers are always allocated here; client-supplied identifiers are never
 * trusted for new records.
 */
final class LineupService
{
    /** @var array<int, string> */
    private const SIZES = ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'];

    /** @var array<int, string> */
    private const LOCKED_STATUSES = [
        'In Production',
        'Quality Checking',
        'Ready for Pickup',
        'Completed',
    ];

    /** @var array<int, string> */
    private const SAVE_ACTIONS = ['add', 'bulk_add', 'edit', 'delete'];

    /** @var array<int, string> */
    private const REVIEW_ACTIONS = ['validate', 'customer_confirm', 'approve'];

    /** @var array<int, string> */
    private const VERIFICATION_FIELDS = [
        'namesChecked',
        'numbersChecked',
        'sizesChecked',
        'designChecked',
    ];

    /** @var array<string, array<int, string>> */
    private const SAVE_ALLOWLISTS = [
        'add' => ['_csrf', 'action', 'orderId', 'playerName', 'jerseyNumber', 'size'],
        'bulk_add' => ['_csrf', 'action', 'orderId', 'entries'],
        'edit' => ['_csrf', 'action', 'orderId', 'entryId', 'playerName', 'jerseyNumber', 'size'],
        'delete' => ['_csrf', 'action', 'orderId', 'entryId'],
    ];

    /** @var array<string, array<int, string>> */
    private const REVIEW_ALLOWLISTS = [
        'validate' => [
            '_csrf', 'action', 'orderId',
            'namesChecked', 'numbersChecked', 'sizesChecked', 'designChecked',
        ],
        'customer_confirm' => ['_csrf', 'action', 'orderId', 'customerConfirmed'],
        'approve' => ['_csrf', 'action', 'orderId'],
    ];

    /** @var array<int, string> */
    private const GET_ALLOWLIST = ['orderId'];

    /**
     * Read-only line-up detail for Owner and Employee viewers. Inactive and
     * completed orders are readable; only mutations are restricted.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function get(array $input): array
    {
        Auth::requireRole('Owner', 'Employee');

        self::rejectUnsupported($input, self::GET_ALLOWLIST);
        $orderId = self::validateId($input['orderId'] ?? null, 'order');

        // All reads share one transaction so order, entries, review, and the
        // computed summary are taken from the same consistent snapshot.
        return Database::transaction(
            static function (PDO $pdo) use ($orderId): array {
                $order = self::orderRow($pdo, $orderId, false);
                $quantity = (int) $order['quantity'];

                $statement = $pdo->prepare('SELECT name FROM customers WHERE id = :id LIMIT 1');
                $statement->execute(['id' => (string) $order['customer_id']]);
                $customerName = $statement->fetchColumn();

                $entries = self::entriesForOrder($pdo, $orderId, false);
                $review = self::reviewRow($pdo, $orderId, false);

                return [
                    'order' => [
                        'id' => (string) $order['id'],
                        'customerName' => $customerName === false ? null : (string) $customerName,
                        'team' => $order['team'] === null ? null : (string) $order['team'],
                        'quantity' => $quantity,
                        'design' => $order['design_description'] === null ? null : (string) $order['design_description'],
                        'sizes' => $order['size_breakdown'] === null ? null : (string) $order['size_breakdown'],
                        'due' => (string) $order['due_date'],
                        'status' => (string) $order['order_status'],
                        'lifecycle' => (string) $order['lifecycle'],
                    ],
                    'entries' => array_map(
                        static fn (array $entry): array => self::hydrateEntry($entry),
                        $entries
                    ),
                    'review' => self::hydrateReview($review, $orderId),
                    'summary' => self::buildSummary($order, $entries, $review),
                ];
            }
        );
    }

    /**
     * Add, bulk add, edit, or delete entries. The parent order is locked first
     * so concurrent changes to the same order are serialized.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function save(array $input): array
    {
        // Authorization is enforced at this boundary as well as at the API;
        // the actor used for audit comes from the authenticated session.
        $user = Auth::requireRole('Owner', 'Employee');

        $action = self::requireAction($input, self::SAVE_ACTIONS);
        self::rejectUnsupported($input, self::SAVE_ALLOWLISTS[$action]);

        $orderId = self::validateId($input['orderId'] ?? null, 'order');

        return Database::transaction(
            static function (PDO $pdo) use ($action, $orderId, $input, $user): array {
                $order = self::lockOrder($pdo, $orderId);
                $quantity = (int) $order['quantity'];
                $entries = self::entriesForOrder($pdo, $orderId, true);

                switch ($action) {
                    case 'add':
                        return self::addEntries(
                            $pdo,
                            $order,
                            $entries,
                            [self::parseEntry($input, 'Player')],
                            $user,
                            'lineup.create',
                            false
                        );

                    case 'bulk_add':
                        return self::bulkAdd($pdo, $order, $entries, $input, $user);

                    case 'edit':
                        return self::editEntry($pdo, $order, $entries, $input, $user);

                    case 'delete':
                        return self::deleteEntry($pdo, $order, $entries, $input, $user);
                }

                self::invalidInput('A valid line-up action is required.');
            }
        );
    }

    /**
     * Validate, record external customer confirmation, or grant final
     * Owner-only printing approval.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function review(array $input): array
    {
        Auth::requireUser();

        $requestedAction = $input['action'] ?? null;
        $user = $requestedAction === 'approve'
            ? Authorization::requireOwner()
            : Auth::requireRole('Owner', 'Employee');

        $action = self::requireAction($input, self::REVIEW_ACTIONS);
        self::rejectUnsupported($input, self::REVIEW_ALLOWLISTS[$action]);

        $orderId = self::validateId($input['orderId'] ?? null, 'order');

        return Database::transaction(
            static function (PDO $pdo) use ($action, $orderId, $input, $user): array {
                $order = self::lockOrder($pdo, $orderId);
                $quantity = (int) $order['quantity'];
                // Current locking read: the order row is already locked, so
                // lock order stays orders -> lineup_entries -> lineup_reviews.
                $entries = self::entriesForOrder($pdo, $orderId, true);
                $review = self::reviewRow($pdo, $orderId, true);
                $status = $review === null ? 'Draft' : (string) $review['status'];

                switch ($action) {
                    case 'validate':
                        if (!in_array($status, ['Draft', 'Validated'], true)) {
                            self::conflict(
                                'REVIEW_STATE_CONFLICT',
                                'This line-up has already been confirmed or approved. Change an entry to restart verification.'
                            );
                        }
                        foreach (self::VERIFICATION_FIELDS as $field) {
                            if (($input[$field] ?? null) !== true) {
                                self::invalidInput('Confirm all four verification checks before validating.');
                            }
                        }
                        self::assertStoredLineupValid($entries, $quantity);

                        $statement = $pdo->prepare(
                            'INSERT INTO lineup_reviews '
                            . '(order_id, validation_passed, names_checked, numbers_checked, sizes_checked, '
                            . 'design_checked, status, customer_confirmed_by, customer_confirmed_at, '
                            . 'approved_by, approved_at) '
                            . "VALUES (:order_id, 1, 1, 1, 1, 1, 'Validated', NULL, NULL, NULL, NULL) "
                            . 'ON DUPLICATE KEY UPDATE validation_passed = 1, names_checked = 1, '
                            . 'numbers_checked = 1, sizes_checked = 1, design_checked = 1, '
                            . "status = 'Validated', customer_confirmed_by = NULL, customer_confirmed_at = NULL, "
                            . 'approved_by = NULL, approved_at = NULL'
                        );
                        $statement->execute(['order_id' => $orderId]);

                        $updated = self::requireReviewRow($pdo, $orderId);
                        self::audit(
                            $pdo,
                            $user,
                            'lineup.validate',
                            'lineup_review',
                            $orderId,
                            $review === null ? null : self::auditReviewValues($review),
                            self::auditReviewValues($updated)
                        );

                        return self::reviewResponse($pdo, $order, $updated);

                    case 'customer_confirm':
                        if ($status !== 'Validated') {
                            self::conflict(
                                'REVIEW_STATE_CONFLICT',
                                'Customer confirmation requires a currently validated line-up.'
                            );
                        }
                        if (
                            $review === null
                            || !(bool) $review['validation_passed']
                            || !(bool) $review['names_checked']
                            || !(bool) $review['numbers_checked']
                            || !(bool) $review['sizes_checked']
                            || !(bool) $review['design_checked']
                        ) {
                            self::conflict('LINEUP_REVIEW_INCOMPLETE', 'The line-up review is incomplete.');
                        }
                        if (($input['customerConfirmed'] ?? null) !== true) {
                            self::invalidInput('Confirm that the customer confirmed the line-up outside the system.');
                        }
                        self::assertStoredLineupValid($entries, $quantity);

                        $statement = $pdo->prepare(
                            "UPDATE lineup_reviews SET status = 'Customer Confirmed', "
                            . 'customer_confirmed_by = :actor, customer_confirmed_at = NOW() '
                            . "WHERE order_id = :order_id AND status = 'Validated'"
                        );
                        $statement->execute([
                            'actor' => (string) $user['id'],
                            'order_id' => $orderId,
                        ]);
                        if ($statement->rowCount() !== 1) {
                            self::conflict('REVIEW_STATE_CONFLICT', 'The line-up state changed. Refresh and retry.');
                        }

                        $updated = self::requireReviewRow($pdo, $orderId);
                        self::audit(
                            $pdo,
                            $user,
                            'lineup.customer_confirm',
                            'lineup_review',
                            $orderId,
                            self::auditReviewValues($review),
                            self::auditReviewValues($updated)
                        );

                        return self::reviewResponse($pdo, $order, $updated);

                    case 'approve':
                        if ($status !== 'Customer Confirmed') {
                            self::conflict(
                                'REVIEW_STATE_CONFLICT',
                                'Final approval requires a customer-confirmed line-up.'
                            );
                        }
                        if (
                            $review === null
                            || !(bool) $review['validation_passed']
                            || !(bool) $review['names_checked']
                            || !(bool) $review['numbers_checked']
                            || !(bool) $review['sizes_checked']
                            || !(bool) $review['design_checked']
                            || $review['customer_confirmed_by'] === null
                            || $review['customer_confirmed_at'] === null
                        ) {
                            self::conflict('LINEUP_APPROVAL_INCOMPLETE', 'The line-up review is incomplete.');
                        }
                        self::assertStoredLineupValid($entries, $quantity);

                        $statement = $pdo->prepare(
                            "UPDATE lineup_reviews SET status = 'Approved for Printing', "
                            . 'approved_by = :actor, approved_at = NOW() '
                            . "WHERE order_id = :order_id AND status = 'Customer Confirmed'"
                        );
                        $statement->execute([
                            'actor' => (string) $user['id'],
                            'order_id' => $orderId,
                        ]);
                        if ($statement->rowCount() !== 1) {
                            self::conflict('REVIEW_STATE_CONFLICT', 'The line-up state changed. Refresh and retry.');
                        }

                        $updated = self::requireReviewRow($pdo, $orderId);
                        self::audit(
                            $pdo,
                            $user,
                            'lineup.approve',
                            'lineup_review',
                            $orderId,
                            self::auditReviewValues($review),
                            self::auditReviewValues($updated)
                        );

                        return self::reviewResponse($pdo, $order, $updated);
                }

                self::invalidInput('A valid review action is required.');
            }
        );
    }

    /**
     * Reusable production-printing gate. The caller MUST call this inside its
     * own database transaction and MUST already hold the parent order row lock
     * (SELECT ... FOR UPDATE) as the first lock, following the project's lock
     * ordering. The helper re-reads that row with FOR UPDATE — idempotent when
     * the lock is already held — and uses locking reads for entries and the
     * review row so REPEATABLE READ cannot return a stale snapshot.
     *
     * This helper writes nothing and is not wired into any existing endpoint.
     *
     * @param PDO $pdo
     * @param string $orderId
     */
    public static function assertPrintable(PDO $pdo, string $orderId): void
    {
        if (!$pdo->inTransaction()) {
            self::conflict(
                'TRANSACTION_REQUIRED',
                'Printing approval checks require an active database transaction.'
            );
        }

        $order = self::orderRow($pdo, $orderId, true);
        $entries = self::entriesForOrder($pdo, $orderId, true);
        $review = self::reviewRow($pdo, $orderId, true);

        if ($order['lifecycle'] !== 'active' || $order['order_status'] === 'Completed') {
            self::conflict('ORDER_NOT_PRINTABLE', 'Only active, incomplete orders have an approved line-up.');
        }

        self::assertStoredLineupValid($entries, (int) $order['quantity']);

        if ($review === null || (string) $review['status'] !== 'Approved for Printing') {
            self::conflict('LINEUP_NOT_APPROVED', 'The line-up is not approved for printing.');
        }
        if (
            !(bool) $review['validation_passed']
            || !(bool) $review['names_checked']
            || !(bool) $review['numbers_checked']
            || !(bool) $review['sizes_checked']
            || !(bool) $review['design_checked']
            || $review['customer_confirmed_by'] === null
            || $review['customer_confirmed_at'] === null
            || $review['approved_by'] === null
            || $review['approved_at'] === null
        ) {
            self::conflict('LINEUP_APPROVAL_INCOMPLETE', 'The line-up approval record is incomplete.');
        }
    }

    /** @return array<string, mixed> */
    private static function reviewResponse(PDO $pdo, array $order, ?array $review): array
    {
        $orderId = (string) $order['id'];
        $entries = self::entriesForOrder($pdo, $orderId, false);

        return [
            'review' => self::hydrateReview($review, $orderId),
            'summary' => self::buildSummary($order, $entries, $review),
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $existing
     * @param array<int, array<string, mixed>> $parsed
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function addEntries(
        PDO $pdo,
        array $order,
        array $existing,
        array $parsed,
        array $user,
        string $auditAction,
        bool $bulk
    ): array {
        $orderId = (string) $order['id'];
        $quantity = (int) $order['quantity'];

        if (count($existing) + count($parsed) > $quantity) {
            self::conflict(
                'LINEUP_QUANTITY_EXCEEDED',
                sprintf(
                    'This order allows %d jerseys. %d entries already exist and %d were submitted.',
                    $quantity,
                    count($existing),
                    count($parsed)
                )
            );
        }

        self::assertNoDuplicates($existing, $parsed, null);

        $created = [];
        foreach ($parsed as $entry) {
            $id = self::nextId($pdo);
            $statement = $pdo->prepare(
                'INSERT INTO lineup_entries '
                . '(id, order_id, player_name, jersey_number, jersey_number_normalized, size) '
                . 'VALUES (:id, :order_id, :player_name, :jersey_number, :jersey_number_normalized, :size)'
            );
            try {
                $statement->execute([
                    'id' => $id,
                    'order_id' => $orderId,
                    'player_name' => $entry['playerName'],
                    'jersey_number' => $entry['jerseyNumber'],
                    'jersey_number_normalized' => $entry['jerseyNumberNormalized'],
                    'size' => $entry['size'],
                ]);
            } catch (PDOException $exception) {
                if (self::isUniqueViolation($exception)) {
                    self::conflict(
                        'DUPLICATE_JERSEY_NUMBER',
                        'A jersey number on this order is already used.'
                    );
                }
                throw $exception;
            }

            $row = self::findEntryRow($pdo, $orderId, $id, false);
            $created[] = $row;
            self::audit(
                $pdo,
                $user,
                $auditAction,
                'lineup_entry',
                $id,
                null,
                self::auditEntryValues($row)
            );
        }

        self::resetReview($pdo, $orderId, $user);

        return self::saveResponse($pdo, $order, $created, $bulk ? 'bulk_created' : 'created');
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $existing
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function bulkAdd(
        PDO $pdo,
        array $order,
        array $existing,
        array $input,
        array $user
    ): array {
        $entries = $input['entries'] ?? null;
        if (!is_array($entries) || $entries === [] || !array_is_list($entries)) {
            self::invalidInput('Submit a non-empty list of entries.');
        }

        $parsed = [];
        $errors = [];
        foreach ($entries as $index => $entry) {
            $label = 'Row ' . ($index + 1);
            if (!is_array($entry)) {
                $errors[] = $label . ': each entry must be an object.';
                continue;
            }
            self::rejectUnsupported($entry, ['playerName', 'jerseyNumber', 'size'], $label);
            try {
                $parsed[] = self::parseEntry($entry, $label);
            } catch (LineupServiceException $exception) {
                $errors[] = $exception->safeMessage;
            }
        }

        if ($errors !== []) {
            self::invalidInput(implode(' ', $errors));
        }

        try {
            return self::addEntries($pdo, $order, $existing, $parsed, $user, 'lineup.bulk_create', true);
        } catch (LineupServiceException $exception) {
            if ($exception->errorCode === 'VALIDATION_FAILED') {
                self::invalidInput('Bulk entry failed: ' . $exception->safeMessage);
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $existing
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function editEntry(
        PDO $pdo,
        array $order,
        array $existing,
        array $input,
        array $user
    ): array {
        $orderId = (string) $order['id'];
        $entryId = self::validateId($input['entryId'] ?? null, 'entry');
        $old = self::findEntryRow($pdo, $orderId, $entryId, true);
        $parsed = self::parseEntry($input, 'Player');

        $changed = $old['player_name'] !== $parsed['playerName']
            || $old['jersey_number'] !== $parsed['jerseyNumber']
            || $old['size'] !== $parsed['size'];

        if (!$changed) {
            return self::saveResponse($pdo, $order, [], 'unchanged');
        }

        self::assertNoDuplicates($existing, [$parsed], $entryId);

        $statement = $pdo->prepare(
            'UPDATE lineup_entries SET player_name = :player_name, jersey_number = :jersey_number, '
            . 'jersey_number_normalized = :jersey_number_normalized, size = :size WHERE id = :id'
        );
        try {
            $statement->execute([
                'player_name' => $parsed['playerName'],
                'jersey_number' => $parsed['jerseyNumber'],
                'jersey_number_normalized' => $parsed['jerseyNumberNormalized'],
                'size' => $parsed['size'],
                'id' => $entryId,
            ]);
        } catch (PDOException $exception) {
            if (self::isUniqueViolation($exception)) {
                self::conflict(
                    'DUPLICATE_JERSEY_NUMBER',
                    'A jersey number on this order is already used.'
                );
            }
            throw $exception;
        }

        $updated = self::findEntryRow($pdo, $orderId, $entryId, false);
        self::audit(
            $pdo,
            $user,
            'lineup.update',
            'lineup_entry',
            $entryId,
            self::auditEntryValues($old),
            self::auditEntryValues($updated)
        );
        self::resetReview($pdo, $orderId, $user);

        return self::saveResponse($pdo, $order, [$updated], 'updated');
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $existing
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function deleteEntry(
        PDO $pdo,
        array $order,
        array $existing,
        array $input,
        array $user
    ): array {
        $orderId = (string) $order['id'];
        $entryId = self::validateId($input['entryId'] ?? null, 'entry');
        $old = self::findEntryRow($pdo, $orderId, $entryId, true);

        $statement = $pdo->prepare('DELETE FROM lineup_entries WHERE id = :id AND order_id = :order_id');
        $statement->execute(['id' => $entryId, 'order_id' => $orderId]);
        if ($statement->rowCount() !== 1) {
            self::entryNotFound();
        }

        self::audit(
            $pdo,
            $user,
            'lineup.delete',
            'lineup_entry',
            $entryId,
            self::auditEntryValues($old),
            null
        );
        self::resetReview($pdo, $orderId, $user);

        return self::saveResponse($pdo, $order, [], 'deleted');
    }

    /** @return array<string, mixed> */
    private static function saveResponse(PDO $pdo, array $order, array $targets, string $result): array
    {
        $orderId = (string) $order['id'];
        $entries = self::entriesForOrder($pdo, $orderId, false);
        $review = self::reviewRow($pdo, $orderId, false);

        return [
            'result' => $result,
            'orderId' => $orderId,
            'entries' => array_map(
                static fn (array $entry): array => self::hydrateEntry($entry),
                $entries
            ),
            'review' => self::hydrateReview($review, $orderId),
            'summary' => self::buildSummary($order, $entries, $review),
        ];
    }

    /**
     * Invalidate an existing review after a relevant order edit. The caller
     * must run inside a transaction and must already hold the parent order
     * lock; the order row is re-locked idempotently as a safety net. An
     * existing review row is locked before it is read. Orders without a review
     * row are left untouched, and already-reset reviews are not rewritten.
     * Orders past production release are left untouched as well, so this helper
     * cannot invalidate an approved line-up on its own.
     * No transaction is started or committed here.
     *
     * @param array<string, mixed> $user
     */
    public static function resetReviewForOrderChange(PDO $pdo, string $orderId, array $user): void
    {
        if (!$pdo->inTransaction()) {
            self::conflict(
                'TRANSACTION_REQUIRED',
                'Order-change review invalidation requires an active database transaction.'
            );
        }

        $statement = $pdo->prepare(
            'SELECT id, order_status, lifecycle FROM orders WHERE id = :id FOR UPDATE'
        );
        $statement->execute(['id' => $orderId]);
        $order = $statement->fetch();
        if (!is_array($order)) {
            self::notFound();
        }
        // Defense in depth: even if a caller reaches this helper after release,
        // an approved line-up must not be reset. The parent order remains the
        // first lock, and the transaction requirement above is unchanged.
        if ($order['lifecycle'] !== 'active' || self::isLockedStatus((string) $order['order_status'])) {
            return;
        }

        $old = self::reviewRow($pdo, $orderId, true);
        if ($old === null || self::reviewIsReset($old)) {
            return;
        }

        self::performReviewReset($pdo, $orderId, $old, $user, 'lineup.review.reset_order_change');
    }

    /** @param array<string, mixed> $review */
    private static function reviewIsReset(array $review): bool
    {
        return (string) $review['status'] === 'Draft'
            && !(bool) $review['validation_passed']
            && !(bool) $review['names_checked']
            && !(bool) $review['numbers_checked']
            && !(bool) $review['sizes_checked']
            && !(bool) $review['design_checked']
            && $review['customer_confirmed_by'] === null
            && $review['customer_confirmed_at'] === null
            && $review['approved_by'] === null
            && $review['approved_at'] === null;
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed> $user
     */
    private static function performReviewReset(
        PDO $pdo,
        string $orderId,
        ?array $old,
        array $user,
        string $auditAction
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO lineup_reviews '
            . '(order_id, validation_passed, names_checked, numbers_checked, sizes_checked, '
            . 'design_checked, status, customer_confirmed_by, customer_confirmed_at, approved_by, approved_at) '
            . "VALUES (:order_id, 0, 0, 0, 0, 0, 'Draft', NULL, NULL, NULL, NULL) "
            . 'ON DUPLICATE KEY UPDATE validation_passed = 0, names_checked = 0, numbers_checked = 0, '
            . 'sizes_checked = 0, design_checked = 0, status = \'Draft\', '
            . 'customer_confirmed_by = NULL, customer_confirmed_at = NULL, '
            . 'approved_by = NULL, approved_at = NULL'
        );
        $statement->execute(['order_id' => $orderId]);

        $updated = self::requireReviewRow($pdo, $orderId);
        self::audit(
            $pdo,
            $user,
            $auditAction,
            'lineup_review',
            $orderId,
            $old === null ? null : self::auditReviewValues($old),
            self::auditReviewValues($updated)
        );
    }

    /**
     * Reset the review to Draft after any real entry mutation. The upsert
     * clears validation, all four attestations, customer confirmation, and
     * approval attribution in the same transaction as the entry change.
     *
     * @param array<string, mixed> $user
     */
    private static function resetReview(PDO $pdo, string $orderId, array $user): void
    {
        $old = self::reviewRow($pdo, $orderId, true);
        self::performReviewReset($pdo, $orderId, $old, $user, 'lineup.review.reset');
    }

    /**
     * @param array<int, array<string, mixed>> $existing
     * @param array<int, array<string, mixed>> $submitted
     */
    private static function assertNoDuplicates(array $existing, array $submitted, ?string $excludeId): void
    {
        $seen = [];
        foreach ($existing as $entry) {
            if ($excludeId !== null && (string) $entry['id'] === $excludeId) {
                continue;
            }
            $seen[(int) $entry['jersey_number_normalized']] = (string) $entry['jersey_number'];
        }

        foreach ($submitted as $entry) {
            $normalized = (int) $entry['jerseyNumberNormalized'];
            if (array_key_exists($normalized, $seen)) {
                self::invalidInput(sprintf(
                    '%s: jersey number %s duplicates %s on this order.',
                    (string) $entry['label'],
                    (string) $entry['jerseyNumber'],
                    $seen[$normalized]
                ));
            }
            $seen[$normalized] = (string) $entry['jerseyNumber'];
        }
    }

    /**
     * Pure revalidation of the supplied entries plus exact count. No database
     * access: callers pass the same entry rows they return to the client, so
     * validation errors and the response share one consistent snapshot.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, string>
     */
    private static function lineupErrors(array $entries, int $quantity): array
    {
        $errors = [];

        if (count($entries) !== $quantity) {
            $errors[] = sprintf(
                'Order requires exactly %d jersey entries; %d found.',
                $quantity,
                count($entries)
            );
        }

        $seen = [];
        foreach ($entries as $entry) {
            $label = 'Entry ' . (string) $entry['id'];
            try {
                $parsed = self::parseEntry([
                    'playerName' => $entry['player_name'],
                    'jerseyNumber' => $entry['jersey_number'],
                    'size' => $entry['size'],
                ], $label);
            } catch (LineupServiceException $exception) {
                $errors[] = $exception->safeMessage;
                continue;
            }

            $normalized = (int) $parsed['jerseyNumberNormalized'];
            if (array_key_exists($normalized, $seen)) {
                $errors[] = sprintf(
                    '%s: jersey number %s duplicates %s on this order.',
                    $label,
                    (string) $parsed['jerseyNumber'],
                    $seen[$normalized]
                );
            } else {
                $seen[$normalized] = (string) $parsed['jerseyNumber'];
            }
        }

        return $errors;
    }

    /** @param array<int, array<string, mixed>> $entries */
    private static function assertStoredLineupValid(array $entries, int $quantity): void
    {
        $errors = self::lineupErrors($entries, $quantity);
        if ($errors !== []) {
            self::conflict('LINEUP_VALIDATION_FAILED', implode(' ', $errors));
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed>|null $review
     * @return array<string, mixed>
     */
    private static function buildSummary(array $order, array $entries, ?array $review): array
    {
        $quantity = (int) $order['quantity'];
        $count = count($entries);
        $validationErrors = self::lineupErrors($entries, $quantity);

        $orderStatus = (string) $order['order_status'];
        $active = $order['lifecycle'] === 'active';
        // Editing and validation/approval actions stop at production release,
        // but an existing approval remains valid and printable after release.
        // These are deliberately separate concerns: readOnly describes write
        // permission, while the two eligibility flags describe read/print use.
        $editable = $active && !self::isLockedStatus($orderStatus);
        $printableLifecycle = $active && $orderStatus !== 'Completed';

        $status = $review === null ? 'Draft' : (string) $review['status'];
        $approved = $status === 'Approved for Printing'
            && (bool) ($review['validation_passed'] ?? false)
            && (bool) ($review['names_checked'] ?? false)
            && (bool) ($review['numbers_checked'] ?? false)
            && (bool) ($review['sizes_checked'] ?? false)
            && (bool) ($review['design_checked'] ?? false)
            && $review['customer_confirmed_by'] !== null
            && $review['customer_confirmed_at'] !== null
            && $review['approved_by'] !== null
            && $review['approved_at'] !== null;

        $validCount = $count === $quantity && $validationErrors === [];
        // This reports an existing valid approval; it is not permission to
        // perform another approval action. Those actions stay gated by
        // lockOrder() in save()/review() and by assertPrintable().
        $productionApproval = $approved && $validCount && $printableLifecycle;
        $confirmationSheet = $printableLifecycle && $validCount
            && in_array($status, ['Validated', 'Customer Confirmed', 'Approved for Printing'], true);

        return [
            'expectedQuantity' => $quantity,
            'entryCount' => $count,
            'missingCount' => max(0, $quantity - $count),
            'readOnly' => !$editable,
            'status' => $status,
            'validationErrors' => $validationErrors,
            'canValidate' => $editable && $validCount && in_array($status, ['Draft', 'Validated'], true),
            // Sheet for external customer confirmation: available once staff
            // validation exists, before or after confirmation/approval. It does
            // not depend on whether the line-up is still editable.
            'confirmationSheetEligible' => $confirmationSheet,
            // Full approval for production release (not merely sheet printing).
            'productionApprovalEligible' => $productionApproval,
            // Backward-compatible alias for production printing eligibility.
            'printable' => $productionApproval,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param string $label
     * @return array<string, mixed>
     */
    private static function parseEntry(array $input, string $label): array
    {
        return [
            'label' => $label,
            'playerName' => self::validatePlayerName($input['playerName'] ?? null, $label),
            'jerseyNumber' => self::validateJerseyNumber($input['jerseyNumber'] ?? null, $label),
            'jerseyNumberNormalized' => (int) self::requireString($input['jerseyNumber'] ?? null, $label . ' jersey number'),
            'size' => self::validateSize($input['size'] ?? null, $label),
        ];
    }

    private static function validatePlayerName(mixed $value, string $label): string
    {
        $name = self::requireString($value, $label . ' player name');
        if (preg_match('//u', $name) !== 1) {
            self::invalidInput($label . ': player name must be valid UTF-8.');
        }

        // Reject control/format characters on the raw input, before any
        // whitespace normalization could hide tabs or newlines.
        if (preg_match('/[\p{C}]/u', $name) === 1) {
            self::invalidInput($label . ': player name contains control or format characters.');
        }

        $name = preg_replace('/^\s+|\s+$/u', '', $name);
        if (!is_string($name)) {
            self::invalidInput($label . ': player name must be valid UTF-8.');
        }
        $name = preg_replace('/\s+/u', ' ', $name);
        if (!is_string($name)) {
            self::invalidInput($label . ': player name must be valid UTF-8.');
        }

        if ($name === '') {
            self::invalidInput($label . ': player name is required.');
        }

        $length = function_exists('mb_strlen')
            ? mb_strlen($name, 'UTF-8')
            : preg_match_all('/./us', $name, $matches);
        if (!is_int($length) || $length > 60) {
            self::invalidInput($label . ': player name must be no more than 60 characters.');
        }

        $pattern = '/^[\p{L}\p{M}\p{N} .\'\x{2018}\x{2019}\-\x{2010}\x{2011}\x{2012}\x{2013}\x{2014}\x{2015}]+$/u';
        if (preg_match($pattern, $name) !== 1) {
            self::invalidInput($label . ': player name contains unsupported characters.');
        }
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1) {
            self::invalidInput($label . ': player name must contain a letter or number.');
        }

        return $name;
    }

    private static function validateJerseyNumber(mixed $value, string $label): string
    {
        $number = self::requireString($value, $label . ' jersey number');
        if (preg_match('/^[0-9]{1,4}$/D', $number) !== 1) {
            self::invalidInput($label . ': jersey number must be 1 to 4 ASCII digits.');
        }

        return $number;
    }

    private static function validateSize(mixed $value, string $label): string
    {
        if (!is_string($value) || trim($value) === '') {
            self::invalidInput($label . ': Size is required.');
        }

        $size = strtoupper(trim($value));
        if (!in_array($size, self::SIZES, true)) {
            self::invalidInput($label . ': Invalid size. Choose XS, S, M, L, XL, 2XL, or 3XL.');
        }

        return $size;
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            self::invalidInput($label . ' must be a string.');
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    private static function requireAction(array $input, array $allowed): string
    {
        $action = $input['action'] ?? null;
        if (!is_string($action) || !in_array($action, $allowed, true)) {
            self::invalidInput('A valid action is required.');
        }

        return $action;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<int, string> $allowed
     */
    private static function rejectUnsupported(array $input, array $allowed, string $label = 'Request'): void
    {
        foreach (array_keys($input) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                self::invalidInput($label . ' contains an unsupported field.');
            }
        }
    }

    private static function validateId(mixed $id, string $label): string
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 40) {
            self::invalidInput('A valid ' . $label . ' ID is required.');
        }

        return trim($id);
    }

    /**
     * @return array<string, mixed>
     */
    private static function orderRow(PDO $pdo, string $orderId, bool $lock): array
    {
        $sql = 'SELECT id, customer_id, team, design_description, size_breakdown, quantity, '
            . 'due_date, order_status, lifecycle FROM orders WHERE id = :id'
            . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        $statement->execute(['id' => $orderId]);
        $record = $statement->fetch();
        if (!is_array($record)) {
            self::notFound();
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private static function lockOrder(PDO $pdo, string $orderId): array
    {
        $order = self::orderRow($pdo, $orderId, true);

        if ($order['lifecycle'] !== 'active') {
            self::conflict('ORDER_NOT_ACTIVE', 'Line-ups can only be changed for active orders.');
        }
        if ($order['order_status'] === 'Completed') {
            self::conflict('ORDER_COMPLETED', 'Line-ups cannot be changed for completed orders.');
        }
        if (self::isLockedStatus((string) $order['order_status'])) {
            self::conflict('LINEUP_LOCKED', 'Line-ups are read-only after production release.');
        }

        return $order;
    }

    private static function isLockedStatus(string $status): bool
    {
        return in_array($status, self::LOCKED_STATUSES, true);
    }

    /** @return array<int, array<string, mixed>> */
    private static function entriesForOrder(PDO $pdo, string $orderId, bool $lock): array
    {
        $sql = 'SELECT id, order_id, player_name, jersey_number, jersey_number_normalized, size, '
            . 'created_at, updated_at FROM lineup_entries WHERE order_id = :order_id '
            . 'ORDER BY jersey_number_normalized, id'
            . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        $statement->execute(['order_id' => $orderId]);

        return $statement->fetchAll();
    }

    /** @return array<string, mixed> */
    private static function findEntryRow(PDO $pdo, string $orderId, string $entryId, bool $lock): array
    {
        $sql = 'SELECT id, order_id, player_name, jersey_number, jersey_number_normalized, size, '
            . 'created_at, updated_at FROM lineup_entries WHERE id = :id AND order_id = :order_id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        $statement->execute(['id' => $entryId, 'order_id' => $orderId]);
        $record = $statement->fetch();
        if (!is_array($record)) {
            self::entryNotFound();
        }

        return $record;
    }

    /** @return array<string, mixed>|null */
    private static function reviewRow(PDO $pdo, string $orderId, bool $lock): ?array
    {
        $sql = 'SELECT order_id, validation_passed, names_checked, numbers_checked, sizes_checked, '
            . 'design_checked, status, customer_confirmed_by, customer_confirmed_at, approved_by, '
            . 'approved_at, created_at, updated_at FROM lineup_reviews WHERE order_id = :order_id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        $statement->execute(['order_id' => $orderId]);
        $record = $statement->fetch();

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed> */
    private static function requireReviewRow(PDO $pdo, string $orderId): array
    {
        $review = self::reviewRow($pdo, $orderId, false);
        if ($review === null) {
            throw new RuntimeException('The line-up review record is missing.');
        }

        return $review;
    }

    /** @param array<string, mixed> $entry */
    private static function hydrateEntry(array $entry): array
    {
        return [
            'id' => (string) $entry['id'],
            'orderId' => (string) $entry['order_id'],
            'playerName' => (string) $entry['player_name'],
            'jerseyNumber' => (string) $entry['jersey_number'],
            'jerseyNumberNormalized' => (int) $entry['jersey_number_normalized'],
            'size' => (string) $entry['size'],
            'createdAt' => (string) $entry['created_at'],
            'updatedAt' => (string) $entry['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed>|null $review
     * @return array<string, mixed>
     */
    private static function hydrateReview(?array $review, string $orderId): array
    {
        if ($review === null) {
            return [
                'orderId' => $orderId,
                'validationPassed' => false,
                'namesChecked' => false,
                'numbersChecked' => false,
                'sizesChecked' => false,
                'designChecked' => false,
                'status' => 'Draft',
                'customerConfirmedBy' => null,
                'customerConfirmedAt' => null,
                'approvedBy' => null,
                'approvedAt' => null,
                'createdAt' => null,
                'updatedAt' => null,
            ];
        }

        return [
            'orderId' => (string) $review['order_id'],
            'validationPassed' => (bool) $review['validation_passed'],
            'namesChecked' => (bool) $review['names_checked'],
            'numbersChecked' => (bool) $review['numbers_checked'],
            'sizesChecked' => (bool) $review['sizes_checked'],
            'designChecked' => (bool) $review['design_checked'],
            'status' => (string) $review['status'],
            'customerConfirmedBy' => $review['customer_confirmed_by'] === null
                ? null : (string) $review['customer_confirmed_by'],
            'customerConfirmedAt' => $review['customer_confirmed_at'] === null
                ? null : (string) $review['customer_confirmed_at'],
            'approvedBy' => $review['approved_by'] === null ? null : (string) $review['approved_by'],
            'approvedAt' => $review['approved_at'] === null ? null : (string) $review['approved_at'],
            'createdAt' => (string) $review['created_at'],
            'updatedAt' => (string) $review['updated_at'],
        ];
    }

    private static function nextId(PDO $pdo): string
    {
        $statement = $pdo->prepare(
            "INSERT IGNORE INTO id_sequences (prefix, next_value) VALUES ('LIN', 1001)"
        );
        $statement->execute();

        $statement = $pdo->prepare("SELECT next_value FROM id_sequences WHERE prefix = 'LIN' FOR UPDATE");
        $statement->execute();
        $next = (int) $statement->fetchColumn();

        $statement = $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(id, 5) AS UNSIGNED)), 1000) "
            . "FROM lineup_entries WHERE id REGEXP '^LIN-[0-9]+$'"
        );
        $maximum = (int) $statement->fetchColumn();
        $next = max($next, $maximum + 1);

        if ($next < 1001 || $next >= PHP_INT_MAX) {
            throw new RuntimeException('The line-up ID sequence is invalid.');
        }

        $statement = $pdo->prepare("UPDATE id_sequences SET next_value = :next WHERE prefix = 'LIN'");
        $statement->execute(['next' => $next + 1]);

        return 'LIN-' . $next;
    }

    private static function isUniqueViolation(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $newValues
     */
    private static function audit(
        PDO $pdo,
        array $user,
        string $action,
        string $entityType,
        string $entityId,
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

    /** @param array<string, mixed> $entry */
    private static function auditEntryValues(array $entry): array
    {
        return [
            'id' => (string) $entry['id'],
            'orderId' => (string) $entry['order_id'],
            'playerName' => (string) $entry['player_name'],
            'jerseyNumber' => (string) $entry['jersey_number'],
            'jerseyNumberNormalized' => (int) $entry['jersey_number_normalized'],
            'size' => (string) $entry['size'],
        ];
    }

    /** @param array<string, mixed> $review */
    private static function auditReviewValues(array $review): array
    {
        return [
            'orderId' => (string) $review['order_id'],
            'validationPassed' => (bool) $review['validation_passed'],
            'namesChecked' => (bool) $review['names_checked'],
            'numbersChecked' => (bool) $review['numbers_checked'],
            'sizesChecked' => (bool) $review['sizes_checked'],
            'designChecked' => (bool) $review['design_checked'],
            'status' => (string) $review['status'],
            'customerConfirmedBy' => $review['customer_confirmed_by'] === null
                ? null : (string) $review['customer_confirmed_by'],
            'customerConfirmedAt' => $review['customer_confirmed_at'] === null
                ? null : (string) $review['customer_confirmed_at'],
            'approvedBy' => $review['approved_by'] === null ? null : (string) $review['approved_by'],
            'approvedAt' => $review['approved_at'] === null ? null : (string) $review['approved_at'],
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
        throw new LineupServiceException('VALIDATION_FAILED', $message, 422);
    }

    private static function notFound(): never
    {
        throw new LineupServiceException('ORDER_NOT_FOUND', 'Order not found.', 404);
    }

    private static function entryNotFound(): never
    {
        throw new LineupServiceException('LINEUP_ENTRY_NOT_FOUND', 'Line-up entry not found.', 404);
    }

    private static function conflict(string $code, string $message): never
    {
        throw new LineupServiceException($code, $message, 409);
    }
}
