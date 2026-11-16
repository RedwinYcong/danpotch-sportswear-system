<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

try {
    Api::requireMethod('POST');
    $input = Api::jsonBody(true);
    Auth::verifyCsrf($input['_csrf'] ?? null);
    Auth::logout();

    Api::success([
        'authenticated' => false,
        'csrfToken' => Auth::csrfToken(),
    ]);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
