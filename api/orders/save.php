<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/OrderService.php';

try {
    Api::requireMethod('POST');
    $user = Auth::requireRole('Owner', 'Employee');
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $result = OrderService::save($input, $user);
    Api::success(['order' => $result['order']], $result['created'] ? 201 : 200);
} catch (OrderServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
