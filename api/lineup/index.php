<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/LineupService.php';

try {
    Api::requireMethod('GET');
    Auth::requireRole('Owner', 'Employee');

    Api::success(LineupService::get($_GET));
} catch (LineupServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
