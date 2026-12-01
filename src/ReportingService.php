<?php

declare(strict_types=1);

/** Read-only reporting over authoritative order snapshots and payment records. */
final class ReportingServiceException extends RuntimeException
{
    public function __construct(
        public string $errorCode,
        public string $safeMessage,
        public int $httpStatus
    ) {
        parent::__construct($safeMessage);
    }
}

final class ReportingService
{
    private const STATUSES = [
        'Pending', 'Design Preparation', 'Design Approved', 'In Production',
        'Quality Checking', 'Ready for Pickup', 'Completed',
    ];

    /**
     * Validate one inclusive YYYY-MM-DD calendar date boundary.
     */
    public static function dateBoundary(mixed $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (
            !is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
        ) {
            self::invalid($label . ' must be a valid YYYY-MM-DD date.');
        }

        return $value;
    }

    /** @return array{0:?string,1:?string} */
    public static function dateRange(mixed $start, mixed $end): array
    {
        $startDate = self::dateBoundary($start, 'startDate');
        $endDate = self::dateBoundary($end, 'endDate');
        if ($startDate !== null && $endDate !== null && $startDate > $endDate) {
            self::invalid('startDate must not be later than endDate.');
        }

        return [$startDate, $endDate];
    }

    /**
     * All financial aggregation is performed by SQL DECIMAL arithmetic. PHP
     * only transports the resulting decimal strings; no float math is used.
     *
     * @return array<string, mixed>
     */
    public static function summary(mixed $startDate, mixed $endDate): array
    {
        [$start, $end] = self::dateRange($startDate, $endDate);
        $pdo = Database::connection();

        $where = "f.lifecycle = 'active'";
        $params = [];
        if ($start !== null) {
            $where .= ' AND f.order_date >= :startDate';
            $params[':startDate'] = $start;
        }
        if ($end !== null) {
            $where .= ' AND f.order_date <= :endDate';
            $params[':endDate'] = $end;
        }

        // vw_order_financials contains exactly one row per order: payments are
        // aggregated inside the view, so no one-to-many join can double count.
        $statement = $pdo->prepare(
            'SELECT COUNT(*) AS orderCount, '
            . 'CAST(COALESCE(SUM(CAST(f.estimated_revenue AS DECIMAL(20,2))), 0.00) AS CHAR) AS estimatedRevenue, '
            . 'CAST(COALESCE(SUM(CAST(f.estimated_production_cost AS DECIMAL(20,2))), 0.00) AS CHAR) AS estimatedProductionCost, '
            . 'CAST(COALESCE(SUM(CAST(f.estimated_profit AS DECIMAL(20,2))), 0.00) AS CHAR) AS estimatedProfit, '
            . 'CAST(COALESCE(SUM(CAST(f.payments_received AS DECIMAL(20,2))), 0.00) AS CHAR) AS paymentsReceived, '
            . 'CAST(COALESCE(SUM(CAST(f.remaining_balance AS DECIMAL(20,2))), 0.00) AS CHAR) AS outstandingBalances '
            . 'FROM vw_order_financials f WHERE ' . $where
        );
        $statement->execute($params);
        $totals = $statement->fetch();

        $statusStatement = $pdo->prepare(
            'SELECT f.order_status AS status, COUNT(*) AS orderCount '
            . 'FROM vw_order_financials f WHERE ' . $where . ' GROUP BY f.order_status'
        );
        $statusStatement->execute($params);
        $statusCounts = array_fill_keys(self::STATUSES, 0);
        foreach ($statusStatement->fetchAll() as $row) {
            $statusCounts[(string) $row['status']] = (int) $row['orderCount'];
        }

        return [
            'filters' => [
                'startDate' => $start,
                'endDate' => $end,
            ],
            'financial' => [
                'totalOrders' => (int) $totals['orderCount'],
                'estimatedRevenue' => (string) $totals['estimatedRevenue'],
                'estimatedProductionCost' => (string) $totals['estimatedProductionCost'],
                'estimatedProfit' => (string) $totals['estimatedProfit'],
                'paymentsReceived' => (string) $totals['paymentsReceived'],
                'outstandingBalances' => (string) $totals['outstandingBalances'],
            ],
            'orderStatusCounts' => $statusCounts,
            'productSummaries' => self::grouped($pdo, 'product', $where, $params),
            'customerSummaries' => self::grouped($pdo, 'customer', $where, $params),
        ];
    }

    /**
     * @param array<string, string> $params
     * @return array<int, array<string, mixed>>
     */
    private static function grouped(PDO $pdo, string $kind, string $where, array $params): array
    {
        $isProduct = $kind === 'product';
        $table = $isProduct ? 'products' : 'customers';
        $alias = $isProduct ? 'p' : 'c';
        $statement = $pdo->prepare(
            'SELECT ' . $alias . '.id AS entityId, ' . $alias . '.name AS entityName, '
            . 'COUNT(*) AS orderCount, '
            . 'CAST(COALESCE(SUM(o.quantity), 0) AS CHAR) AS jerseyQuantity, '
            . 'CAST(COALESCE(SUM(CAST(f.estimated_revenue AS DECIMAL(20,2))), 0.00) AS CHAR) AS estimatedRevenue '
            . 'FROM orders o '
            . 'INNER JOIN vw_order_financials f ON f.order_id = o.id '
            . 'INNER JOIN ' . $table . ' ' . $alias . ' ON ' . $alias . '.id = o.' . ($isProduct ? 'product_id' : 'customer_id') . ' '
            . 'WHERE ' . str_replace('f.lifecycle', 'o.lifecycle', str_replace('f.order_date', 'o.order_date', $where)) . ' '
            . 'GROUP BY ' . $alias . '.id, ' . $alias . '.name '
            . 'ORDER BY ' . $alias . '.name ASC, ' . $alias . '.id ASC'
        );
        $statement->execute($params);

        $result = [];
        foreach ($statement->fetchAll() as $row) {
            $item = [
                'id' => (string) $row['entityId'],
                'name' => (string) $row['entityName'],
                'orderCount' => (int) $row['orderCount'],
                'jerseyQuantity' => (int) $row['jerseyQuantity'],
                'estimatedRevenue' => (string) $row['estimatedRevenue'],
            ];
            if (!$isProduct) {
                unset($item['jerseyQuantity']);
            }
            $result[] = $item;
        }

        return $result;
    }

    private static function invalid(string $message): never
    {
        throw new ReportingServiceException('VALIDATION_FAILED', $message, 422);
    }
}
