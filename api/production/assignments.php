<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductionService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireOwner();

    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    if (array_key_exists('assignmentId', $input)) {
        Api::success([
            'assignment' => ProductionService::updateAssignment($input, $user)
        ], 200);
    } else {
        Api::success([
            'assignment' => ProductionService::assign($input, $user)
        ], 201);
    }
} catch (ProductionServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
