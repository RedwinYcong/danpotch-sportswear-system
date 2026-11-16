<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/ProductService.php';

try {
    Api::requireMethod('POST');
    $user = Authorization::requireMasterFinancialEditor();
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $result = ProductService::save($input, $user);
    Api::success(['product' => $result['product']], $result['created'] ? 201 : 200);
} catch (ProductServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
