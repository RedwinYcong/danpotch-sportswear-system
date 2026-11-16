<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/UserService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireOwner();
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $result = UserService::save($input, $user);
    Api::success(['user' => $result['user']], $result['created'] ? 201 : 200);
} catch (UserServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
