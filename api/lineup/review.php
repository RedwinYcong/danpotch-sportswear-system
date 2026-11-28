<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/LineupService.php';

try {
    Api::requireMethod('POST');
    Auth::requireUser();

    $input = Api::jsonBody();
    $action = $input['action'] ?? null;

    if ($action === 'approve') {
        Authorization::requireOwner();
    } else {
        Auth::requireRole('Owner', 'Employee');
    }

    Auth::verifyCsrf($input['_csrf'] ?? null);

    Api::success(LineupService::review($input));
} catch (LineupServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
