<?php

declare(strict_types=1);

final class Api
{
    /**
     * @param array<string, mixed> $data
     */
    public static function success(array $data, int $status = 200): never
    {
        self::json([
            'ok' => true,
            'data' => $data,
        ], $status);
    }

    public static function error(int $status, string $code, string $message): never
    {
        self::json([
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }

    public static function serverError(Throwable $exception): never
    {
        error_log(sprintf(
            'Phase 2A API error in %s:%d: %s',
            $exception->getFile(),
            $exception->getLine(),
            $exception->getMessage()
        ));

        self::error(500, 'SERVER_ERROR', 'The request could not be completed. Please try again.');
    }

    public static function requireMethod(string $method): void
    {
        $method = strtoupper($method);
        $requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($requestMethod !== $method) {
            header('Allow: ' . $method);
            self::error(405, 'METHOD_NOT_ALLOWED', 'The request method is not allowed.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function jsonBody(bool $allowEmpty = false): array
    {
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > 16384) {
            self::error(413, 'PAYLOAD_TOO_LARGE', 'The request body is too large.');
        }

        $raw = file_get_contents('php://input');
        if ($raw === false) {
            self::error(400, 'INVALID_REQUEST', 'The request body could not be read.');
        }

        if (trim($raw) === '') {
            if ($allowEmpty) {
                return [];
            }

            self::error(400, 'INVALID_JSON', 'A JSON request body is required.');
        }

        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($contentType !== 'application/json') {
            self::error(415, 'UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json.');
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::error(400, 'INVALID_JSON', 'The request body must contain valid JSON.');
        }

        if (!is_array($decoded)) {
            self::error(400, 'INVALID_JSON', 'The JSON request body must be an object.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload, int $status): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

        try {
            echo json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
        } catch (JsonException $exception) {
            error_log('Phase 2A JSON encoding failed: ' . $exception->getMessage());
            http_response_code(500);
            echo '{"ok":false,"error":{"code":"SERVER_ERROR","message":"The request could not be completed."}}';
        }

        exit;
    }
}
