<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ReportingService.php';

try {
    Api::requireMethod('GET');

    // Authorization is checked before any financial query is attempted.
    Authorization::requireOwner();

    foreach (array_keys($_GET) as $parameter) {
        if ($parameter !== 'startDate' && $parameter !== 'endDate') {
            Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
        }
    }

    $report = ReportingService::summary($_GET['startDate'] ?? null, $_GET['endDate'] ?? null);
    Api::success(['report' => $report]);
} catch (ReportingServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
