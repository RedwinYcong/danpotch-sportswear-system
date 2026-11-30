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
            if ($parameter !== 'materialId') {
                Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
            }
        }
        $materialId = $_GET['materialId'] ?? null;
        if ($materialId !== null && (!is_string($materialId) || trim($materialId) === '')) {
            Api::error(422, 'VALIDATION_FAILED', 'A valid material ID is required.');
        }
        Api::success(['movements' => InventoryService::movements($materialId)]);
    }

    if ($method === 'POST') {
        Api::requireMethod('POST');
        $input = Api::jsonBody();
        Auth::verifyCsrf($input['_csrf'] ?? null);
        $result = InventoryService::recordMovement($input, $user);
        Api::success(['movement' => $result['movement'], 'material' => $result['material']], 201);
    }

    Api::error(405, 'METHOD_NOT_ALLOWED', 'The request method is not allowed.');
} catch (InventoryServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
