<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/Database.php';

try {
    $pdo = Database::connection();
    $status = $pdo->query(
        'SELECT VERSION() AS server_version, DATABASE() AS database_name, '
        . '@@character_set_connection AS connection_charset'
    )->fetch();

    $tableCount = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables "
        . "WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
    )->fetchColumn();

    echo "Connection successful.\n";
    echo 'Database: ' . $status['database_name'] . "\n";
    echo 'Server: ' . $status['server_version'] . "\n";
    echo 'Connection charset: ' . $status['connection_charset'] . "\n";
    echo 'Base tables: ' . $tableCount . "\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, "Connection test failed.\n" . $exception->getMessage() . "\n");
    exit(1);
}
