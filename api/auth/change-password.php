<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

try {
    Api::requireMethod('POST');
    $input = Api::jsonBody();
    Auth::verifyCsrf($input['_csrf'] ?? null);

    $currentPassword = $input['currentPassword'] ?? null;
    $newPassword = $input['newPassword'] ?? null;
    $confirmation = $input['passwordConfirmation'] ?? null;

    if (
        !is_string($currentPassword)
        || !is_string($newPassword)
        || !is_string($confirmation)
    ) {
        Api::error(422, 'INVALID_PASSWORD_INPUT', 'All password fields are required.');
    }

    Auth::changePassword($currentPassword, $newPassword, $confirmation);
    $user = Auth::currentUser();

    Api::success([
        'user' => $user,
        'csrfToken' => Auth::csrfToken(),
    ]);
} catch (Throwable $exception) {
    Api::serverError($exception);
}
