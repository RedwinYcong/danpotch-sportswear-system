<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/OrderService.php';

try {
    Api::requireMethod('GET');
    $user = Auth::requireRole('Owner', 'Employee');

    Api::success(['requests' => OrderService::priceAdjustmentRequests($user)]);
} catch (OrderServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
