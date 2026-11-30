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
            if ($parameter !== 'id' && $parameter !== 'lowStock') {
                Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
            }
        }
        $hasId = array_key_exists('id', $_GET);
        $hasLowStock = array_key_exists('lowStock', $_GET);
        if ($hasId && $hasLowStock) {
            Api::error(422, 'VALIDATION_FAILED', 'id and lowStock cannot be combined.');
        }
        if ($hasId) {
            if (!is_string($_GET['id']) || trim($_GET['id']) === '') {
                Api::error(422, 'VALIDATION_FAILED', 'A valid material ID is required.');
            }
            Api::success(['material' => InventoryService::find($_GET['id'])]);
        }
        if ($hasLowStock) {
            if ($_GET['lowStock'] !== '1' && $_GET['lowStock'] !== '0') {
                Api::error(422, 'VALIDATION_FAILED', 'lowStock must be 1 or 0.');
            }
            if ($_GET['lowStock'] === '1') {
                Api::success(['materials' => InventoryService::lowStock()]);
            }
        }
        Api::success(['materials' => InventoryService::all()]);
    }

    if ($method === 'POST') {
        Api::requireMethod('POST');
        $input = Api::jsonBody();
        Auth::verifyCsrf($input['_csrf'] ?? null);
        if (($input['action'] ?? null) === 'archive') {
            Api::success(['material' => InventoryService::archive($input, $user)]);
        }
        $result = InventoryService::save($input, $user);
        Api::success(['material' => $result['material']], $result['created'] ? 201 : 200);
    }

    Api::error(405, 'METHOD_NOT_ALLOWED', 'The request method is not allowed.');
} catch (InventoryServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
