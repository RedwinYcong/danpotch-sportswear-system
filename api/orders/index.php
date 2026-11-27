<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/OrderService.php';

try {
    Api::requireMethod('GET');
    $user = Auth::requireRole('Owner', 'Employee');

    if (array_key_exists('id', $_GET)) {
        Api::success(['order' => OrderService::find($_GET['id'], $user['role'])]);
    }

    Api::success(['orders' => OrderService::all($_GET['view'] ?? 'active', $user['role'])]);
} catch (OrderServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
