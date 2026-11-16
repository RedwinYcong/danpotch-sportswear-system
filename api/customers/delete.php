<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/CustomerService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireOwner();
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    Api::success(CustomerService::remove($input, $user));
} catch (CustomerServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
