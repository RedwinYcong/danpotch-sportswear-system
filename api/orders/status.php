<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/OrderService.php';
require_once dirname(__DIR__, 2) . '/src/InventoryService.php';

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $input = null;

    if ($method === 'GET') {
        Api::requireMethod('GET');
        // Acknowledgement tokens are Owner-only; Employees never receive them.
        $user = Authorization::requireOwner();
        foreach (array_keys($_GET) as $parameter) {
            if ($parameter !== 'orderId') {
                Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported query parameters.');
            }
        }
        $orderId = $_GET['orderId'] ?? null;
        if (!is_string($orderId) || trim($orderId) === '') {
            Api::error(422, 'VALIDATION_FAILED', 'A valid order ID is required.');
        }
        Api::success(['usage' => InventoryService::usageAcknowledgementToken(
            Database::connection(), trim($orderId), $user
        )]);
    }

    if ($method === 'POST') {
        Api::requireMethod('POST');
        $user = Auth::requireRole('Owner', 'Employee');
        $input = Api::jsonBody();
        Auth::verifyCsrf($input['_csrf'] ?? null);
        foreach (array_keys($input) as $field) {
            if (!in_array($field, ['_csrf', 'id', 'status', 'usageAcknowledgement'], true)) {
                Api::error(422, 'VALIDATION_FAILED', 'The request contains unsupported fields.');
            }
        }
        $payload = [
            'id' => $input['id'] ?? null,
            'status' => $input['status'] ?? null,
        ];
        if (array_key_exists('usageAcknowledgement', $input)) {
            if (($input['status'] ?? null) !== 'In Production') {
                Api::error(422, 'VALIDATION_FAILED', 'An acknowledgement is only valid for production release.');
            }
            if (
                !is_string($input['usageAcknowledgement'])
                || preg_match('/^[0-9a-f]{64}$/D', $input['usageAcknowledgement']) !== 1
            ) {
                Api::error(422, 'VALIDATION_FAILED', 'The acknowledgement token is malformed.');
            }
            $payload['usageAcknowledgement'] = $input['usageAcknowledgement'];
        }
        Api::success(['order' => OrderService::changeStatus($payload, $user)]);
    }

    Api::error(405, 'METHOD_NOT_ALLOWED', 'The request method is not allowed.');
} catch (OrderServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (InventoryServiceException $exception) {
    Api::error($exception->httpStatus, $exception->errorCode, $exception->safeMessage);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
