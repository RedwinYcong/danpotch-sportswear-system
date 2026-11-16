<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/UserService.php';

try {
    Api::requireMethod('GET');
    Authorization::requireOwner();

    Api::success(['users' => UserService::all()]);
} catch (UserServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
