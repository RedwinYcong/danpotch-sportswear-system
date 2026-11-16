<?php

declare(strict_types=1);

/**
 * Database configuration loader.
 *
 * Environment variables take precedence over config/database.local.php.
 * The local file is intentionally excluded from Git and blocked from HTTP access.
 */
$localFile = __DIR__ . '/database.local.php';
$local = is_file($localFile) ? require $localFile : [];

if (!is_array($local)) {
    throw new RuntimeException('The local database configuration must return an array.');
}

$config = array_merge([
    'host' => '127.0.0.1',
    'port' => 3306,
    'socket' => '',
    'database' => 'danpotch_sportswear',
    'username' => '',
    'password' => '',
    'charset' => 'utf8mb4',
], $local);

$environment = [
    'host' => 'DB_HOST',
    'port' => 'DB_PORT',
    'socket' => 'DB_SOCKET',
    'database' => 'DB_DATABASE',
    'username' => 'DB_USERNAME',
    'password' => 'DB_PASSWORD',
];

foreach ($environment as $key => $variable) {
    $value = getenv($variable);
    if ($value !== false) {
        $config[$key] = $value;
    }
}

$config['port'] = (int) $config['port'];
$config['charset'] = 'utf8mb4';

if ($config['port'] < 1 || $config['port'] > 65535) {
    throw new RuntimeException('The configured database port is invalid.');
}

if ($config['database'] === '' || !preg_match('/^[A-Za-z0-9_]+$/', $config['database'])) {
    throw new RuntimeException('The configured database name is invalid.');
}

return $config;
