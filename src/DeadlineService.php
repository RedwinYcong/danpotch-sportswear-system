<?php

declare(strict_types=1);

/**
 * Shared Philippine-business-date deadline calculation.
 *
 * The legacy vw_active_order_deadlines view uses CURDATE(), which follows the
 * database server timezone. Dashboard and Order Management must agree, so both
 * use this helper for the displayed daysRemaining/deadlinePriority. The view
 * itself is deliberately not modified.
 *
 * One request uses exactly one business date and one effective urgency
 * threshold: both are cached here and reused by every classification call.
 */
final class DeadlineService
{
    public const BUSINESS_TIMEZONE = 'Asia/Manila';

    private const FALLBACK_THRESHOLD_DAYS = 3;

    private static ?DateTimeImmutable $requestBusinessDate = null;

    private static ?int $requestThreshold = null;

    /** Philippine business calendar date, cached for the whole request. */
    public static function businessDate(): DateTimeImmutable
    {
        if (!self::$requestBusinessDate instanceof DateTimeImmutable) {
            self::$requestBusinessDate = new DateTimeImmutable(
                'today',
                new DateTimeZone(self::BUSINESS_TIMEZONE)
            );
        }

        return self::$requestBusinessDate;
    }

    /** Stored setting when present, else the 3-day fallback; cached per request. */
    public static function effectiveThreshold(?PDO $pdo = null): int
    {
        if (self::$requestThreshold !== null) {
            return self::$requestThreshold;
        }

        $value = ($pdo ?? Database::connection())
            ->query('SELECT urgent_threshold_days FROM settings WHERE id = 1')
            ->fetchColumn();
        self::$requestThreshold = ($value === false || $value === null)
            ? self::FALLBACK_THRESHOLD_DAYS
            : max(0, (int) $value);

        return self::$requestThreshold;
    }

    /**
     * Pure classification with explicitly supplied inputs. Exact calendar-day
     * difference; a due date of today yields 0 and is Urgent for threshold >= 0.
     *
     * @return array{daysRemaining:int, deadlinePriority:string}
     */
    public static function classify(string $dueDate, DateTimeImmutable $businessDate, int $threshold): array
    {
        $due = new DateTimeImmutable($dueDate . ' 00:00:00', $businessDate->getTimezone());
        $difference = $businessDate->diff($due);
        $days = $due < $businessDate ? -$difference->days : $difference->days;

        if ($due < $businessDate) {
            $priority = 'Overdue';
        } elseif ($days <= max(0, $threshold)) {
            $priority = 'Urgent';
        } else {
            $priority = 'On Schedule';
        }

        return ['daysRemaining' => $days, 'deadlinePriority' => $priority];
    }

    /**
     * Request-scoped classification using the same cached date/threshold as
     * the Dashboard's deadline list and business-date fields.
     *
     * @return array{daysRemaining:int, deadlinePriority:string}
     */
    public static function classification(string $dueDate, ?PDO $pdo = null): array
    {
        return self::classify($dueDate, self::businessDate(), self::effectiveThreshold($pdo));
    }

    /**
     * Active, unfinished deadlines sorted deterministically by due date, id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function deadlines(PDO $pdo, int $limit): array
    {
        $businessDate = self::businessDate();
        $threshold = self::effectiveThreshold($pdo);
        $statement = $pdo->prepare(
            'SELECT o.id, o.due_date, o.order_status, c.name AS customer_name, p.name AS product_name '
            . 'FROM orders o '
            . 'INNER JOIN customers c ON c.id = o.customer_id '
            . 'INNER JOIN products p ON p.id = o.product_id '
            . "WHERE o.lifecycle = 'active' AND o.order_status <> 'Completed' "
            . 'ORDER BY o.due_date ASC, o.id ASC LIMIT :deadlineLimit'
        );
        $statement->bindValue(':deadlineLimit', $limit, PDO::PARAM_INT);
        $statement->execute();

        $result = [];
        foreach ($statement->fetchAll() as $record) {
            $classification = self::classify((string) $record['due_date'], $businessDate, $threshold);
            $result[] = [
                'id' => (string) $record['id'],
                'customerName' => (string) $record['customer_name'],
                'productName' => (string) $record['product_name'],
                'due' => (string) $record['due_date'],
                'status' => (string) $record['order_status'],
                'daysRemaining' => $classification['daysRemaining'],
                'deadlinePriority' => $classification['deadlinePriority'],
            ];
        }

        return $result;
    }
}
