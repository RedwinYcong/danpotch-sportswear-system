<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ReportingService.php';
require_once dirname(__DIR__, 2) . '/src/DeadlineService.php';
require_once dirname(__DIR__, 2) . '/src/InventoryService.php';

try {
    Api::requireMethod('GET');

    // requireUser enforces 401 and PASSWORD_CHANGE_REQUIRED; requireRole
    // additionally rejects every role outside the two authorized roles.
    $user = Auth::requireRole('Owner', 'Employee');
    $isOwner = $user['role'] === 'Owner';
    $pdo = Database::connection();

    foreach (array_keys($_GET) as $parameter) {
        Api::error(422, 'VALIDATION_FAILED', 'The dashboard does not accept query parameters.');
    }

    $counts = $pdo->query(
        'SELECT COUNT(*) AS totalOrders, '
        . "COALESCE(SUM(o.order_status = 'Pending'), 0) AS pendingOrders, "
        . "COALESCE(SUM(o.order_status = 'In Production'), 0) AS inProductionOrders, "
        . "COALESCE(SUM(o.order_status = 'Completed'), 0) AS completedOrders "
        . "FROM orders o WHERE o.lifecycle = 'active'"
    )->fetch();

    // Employee requests never select amount, cost, payment or inventory data.
    $amountColumn = $isOwner ? ', o.total_amount AS totalAmount' : '';
    $recentStatement = $pdo->prepare(
        'SELECT o.id, o.customer_id, c.name AS customer_name, o.product_id, p.name AS product_name, '
        . 'o.quantity, o.due_date, o.order_date, o.order_status' . $amountColumn . ' '
        . 'FROM orders o '
        . 'INNER JOIN customers c ON c.id = o.customer_id '
        . 'INNER JOIN products p ON p.id = o.product_id '
        . "WHERE o.lifecycle = 'active' "
        . 'ORDER BY o.order_date DESC, o.id DESC LIMIT 6'
    );
    $recentStatement->execute();
    $recentOrders = [];
    foreach ($recentStatement->fetchAll() as $record) {
        $item = [
            'id' => (string) $record['id'],
            'customerName' => (string) $record['customer_name'],
            'productName' => (string) $record['product_name'],
            'quantity' => (int) $record['quantity'],
            'due' => (string) $record['due_date'],
            'date' => (string) $record['order_date'],
            'status' => (string) $record['order_status'],
        ];
        if ($isOwner) {
            $item['totalAmount'] = (string) $record['totalAmount'];
        }
        $recentOrders[] = $item;
    }

    $dashboard = [
        'role' => $user['role'],
        'businessDate' => DeadlineService::businessDate()->format('Y-m-d'),
        'timezone' => DeadlineService::BUSINESS_TIMEZONE,
        'urgencyThreshold' => DeadlineService::effectiveThreshold($pdo),
        'counts' => [
            'totalActiveOrders' => (int) $counts['totalOrders'],
            'pendingOrders' => (int) $counts['pendingOrders'],
            'inProductionOrders' => (int) $counts['inProductionOrders'],
            'completedOrders' => (int) $counts['completedOrders'],
        ],
        'recentOrders' => $recentOrders,
        'deadlines' => DeadlineService::deadlines($pdo, 5),
    ];

    if ($isOwner) {
        $dashboard['financial'] = ReportingService::summary(null, null)['financial'];

        $lowStock = InventoryService::lowStock();
        $alerts = [];
        foreach ($lowStock as $material) {
            $alerts[] = [
                'id' => (string) $material['id'],
                'name' => (string) $material['name'],
                'quantity' => (string) $material['quantity'],
                'unit' => (string) $material['unit'],
                'minimumQuantity' => (string) $material['minimumQuantity'],
            ];
        }
        $dashboard['lowStockCount'] = count($alerts);
        $dashboard['lowStockAlerts'] = $alerts;

        $paymentStatement = $pdo->query(
            'SELECT p.id, p.order_id, p.payment_type, p.payment_date, p.amount, p.method '
            . 'FROM payments p '
            . 'INNER JOIN orders o ON o.id = p.order_id '
            . "WHERE o.lifecycle = 'active' "
            . 'ORDER BY p.payment_date DESC, p.id DESC LIMIT 4'
        );
        $payments = [];
        foreach ($paymentStatement->fetchAll() as $payment) {
            $payments[] = [
                'id' => (string) $payment['id'],
                'orderId' => (string) $payment['order_id'],
                'paymentType' => (string) $payment['payment_type'],
                'date' => (string) $payment['payment_date'],
                'amount' => (string) $payment['amount'],
                'method' => (string) $payment['method'],
            ];
        }
        $dashboard['recentPayments'] = $payments;
    }

    Api::success(['dashboard' => $dashboard]);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
