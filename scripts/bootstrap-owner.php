<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/Database.php';
require dirname(__DIR__) . '/src/PasswordPolicy.php';

function promptLine(string $label): string
{
    if (!stream_isatty(STDIN)) {
        throw new RuntimeException('An interactive terminal is required; piped credentials are not accepted.');
    }

    fwrite(STDOUT, $label);
    $value = fgets(STDIN);
    if ($value === false) {
        throw new RuntimeException('Input was cancelled.');
    }

    return trim($value);
}

function promptPassword(string $label): string
{
    if (!stream_isatty(STDIN)) {
        throw new RuntimeException('An interactive terminal is required; piped credentials are not accepted.');
    }

    $mode = shell_exec('stty -g 2>/dev/null');
    if (!is_string($mode) || trim($mode) === '') {
        throw new RuntimeException('Secure password input is unavailable in this terminal.');
    }
    $mode = trim($mode);

    fwrite(STDOUT, $label);
    system('stty -echo 2>/dev/null', $status);
    if ($status !== 0) {
        throw new RuntimeException('Secure password input is unavailable in this terminal.');
    }

    try {
        $value = fgets(STDIN);
    } finally {
        system('stty ' . escapeshellarg($mode) . ' 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }

    if ($value === false) {
        throw new RuntimeException('Input was cancelled.');
    }

    return rtrim($value, "\r\n");
}

try {
    fwrite(STDOUT, "Danpotch Sportswear — first Owner bootstrap\n");
    fwrite(STDOUT, "This creates one Active Owner and never overwrites an existing account.\n");
    fwrite(STDOUT, "The Owner must change this initial password at first login.\n\n");

    $fullName = promptLine('Full name: ');
    $username = promptLine('Username (3–40 characters; letters, numbers, dot, underscore, hyphen): ');

    $nameLength = PasswordPolicy::characterLength($fullName);
    if ($nameLength < 1 || $nameLength > 80) {
        throw new InvalidArgumentException('Full name must be 1–80 characters.');
    }
    if (preg_match('/^[A-Za-z0-9._-]{3,40}$/', $username) !== 1) {
        throw new InvalidArgumentException('Username format is invalid.');
    }

    $password = promptPassword('Initial password: ');
    $confirmation = promptPassword('Confirm initial password: ');
    $policyError = PasswordPolicy::validate($password);
    if ($policyError !== null) {
        throw new InvalidArgumentException($policyError);
    }
    if (!hash_equals($password, $confirmation)) {
        throw new InvalidArgumentException('Password confirmation does not match.');
    }

    $id = 'USR-' . bin2hex(random_bytes(16));
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    unset($password, $confirmation);

    $pdo = Database::connection();
    $lockName = 'danpotch_owner_bootstrap';
    $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $lock->execute(['lock_name' => $lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('Bootstrap could not obtain the Owner creation lock. Try again later.');
    }

    try {
        Database::transaction(static function (PDO $pdo) use (
            $id,
            $fullName,
            $username,
            $passwordHash
        ): void {
            $ownerCheck = $pdo->query("SELECT id FROM users WHERE role = 'Owner' LIMIT 1 FOR UPDATE");
            if ($ownerCheck->fetchColumn() !== false) {
                throw new DomainException('Bootstrap refused: an Owner already exists. No account was changed.');
            }

            $statement = $pdo->prepare(
                'INSERT INTO users '
                . '(id, full_name, username, password_hash, role, status, must_change_password) '
                . "VALUES (:id, :full_name, :username, :password_hash, 'Owner', 'Active', TRUE)"
            );

            try {
                $statement->execute([
                    'id' => $id,
                    'full_name' => $fullName,
                    'username' => $username,
                    'password_hash' => $passwordHash,
                ]);
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    throw new DomainException(
                        'Bootstrap refused: the username or generated ID already exists. No account was changed.',
                        0,
                        $exception
                    );
                }

                throw $exception;
            }
        });
    } finally {
        // Keep the advisory lock through commit; release only after success or rollback.
        $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $release->execute(['lock_name' => $lockName]);
    }

    fwrite(STDOUT, "\nOwner created successfully. Sign in at login.html and change the initial password.\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, "\n" . $exception->getMessage() . "\n");
    exit(1);
}
