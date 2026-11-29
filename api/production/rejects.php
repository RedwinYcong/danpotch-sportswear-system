<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductionService.php';

try {
    Api::requireMethod('POST');
    $user = Auth::requireRole('Owner', 'Employee');

    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    Api::success(ProductionService::saveReject($input, $user));
} catch (ProductionServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
