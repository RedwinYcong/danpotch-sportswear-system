<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductionService.php';

try {
    Api::requireMethod('POST');
    $user = Auth::requireRole('Owner', 'Employee');

    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $result = ProductionService::recordLabor($input, $user);
    Api::success($result, $result['created'] ? 201 : 200);
} catch (ProductionServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
