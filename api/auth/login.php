<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

try {
    Api::requireMethod('POST');
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $username = $input['username'] ?? null;
    $password = $input['password'] ?? null;
    if (!is_string($username) || !is_string($password)) {
        Api::error(401, 'INVALID_CREDENTIALS', 'Invalid username or password.');
    }

    $user = Auth::login($username, $password);

    Api::success([
        'user' => $user,
        'csrfToken' => Auth::csrfToken(),
    ]);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
