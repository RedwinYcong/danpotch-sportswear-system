<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/OrderService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireEmployee();
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    Api::success(['request' => OrderService::requestPriceAdjustment($input, $user)], 201);
} catch (OrderServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
