<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductionService.php';

try {
    Api::requireMethod('GET');
    $user = Auth::requireRole('Owner', 'Employee');

    foreach (array_keys($_GET) as $parameter) {
        if ($parameter !== 'orderId') {
            Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
        }
    }

    Api::success(ProductionService::overview(
        $_GET['orderId'] ?? null,
        (string) $user['role'],
        (string) $user['id']
    ));
} catch (ProductionServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
