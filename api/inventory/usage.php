<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/InventoryService.php';

try {
    $user = Authorization::requireOwner();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        Api::requireMethod('GET');
        foreach (array_keys($_GET) as $parameter) {
            if ($parameter !== 'productId') {
                Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
            }
        }
        $productId = $_GET['productId'] ?? null;
        if (!is_string($productId) || trim($productId) === '') {
            Api::error(422, 'VALIDATION_FAILED', 'A product ID is required.');
        }
        Api::success(['usageRules' => InventoryService::usageForProduct($productId)]);
    }

    if ($method === 'POST') {
        Api::requireMethod('POST');
        $input = Api::jsonBody();
        Auth::verifyCsrf($input['_csrf'] ?? null);
        $result = InventoryService::saveUsage($input, $user);
        $payload = ['usageRule' => $result['usage']];
        if (array_key_exists('removed', $result)) {
            $payload['removed'] = $result['removed'];
        }
        Api::success($payload, !empty($result['created']) ? 201 : 200);
    }

    Api::error(405, 'METHOD_NOT_ALLOWED', 'The request method is not allowed.');
} catch (InventoryServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
