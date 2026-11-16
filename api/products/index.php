<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductService.php';

try {
    Api::requireMethod('GET');
    Auth::requireRole('Owner', 'Employee');

    if (array_key_exists('id', $_GET)) {
        Api::success(['product' => ProductService::find($_GET['id'])]);
    }

    Api::success(['products' => ProductService::all()]);
} catch (ProductServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
