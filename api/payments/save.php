<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/PaymentService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireOwner();
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $payment = PaymentService::create($input, $user);
    Api::success(['payment' => $payment], 201);
} catch (PaymentServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
