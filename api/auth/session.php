<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

try {
    Api::requireMethod('GET');
    $user = Auth::currentUser();

    Api::success([
        'authenticated' => $user !== null,
        'user' => $user,
        'csrfToken' => Auth::csrfToken(),
    ]);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
