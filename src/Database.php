<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    private function __construct()
    {
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $config = require dirname(__DIR__) . '/config/database.php';

        if ($config['username'] === '') {
            throw new RuntimeException(
                'Database credentials are not configured. Copy config/database.local.php.example '
                . 'to config/database.local.php and enter an existing dedicated account.'
            );
        }

        if ($config['socket'] !== '') {
            $dsn = 'mysql:unix_socket=' . $config['socket']
                . ';dbname=' . $config['database']
                . ';charset=' . $config['charset'];
        } else {
            $dsn = 'mysql:host=' . $config['host']
                . ';port=' . $config['port']
                . ';dbname=' . $config['database']
                . ';charset=' . $config['charset'];
        }

        try {
            self::$connection = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_PERSISTENT => false,
            ]);
        } catch (PDOException $exception) {
            throw new RuntimeException(
                'Database connection failed. Verify the server, database name, and local credentials.',
                0,
                $exception
            );
        }

        return self::$connection;
    }

    /**
     * Run related writes atomically. Nested calls join the existing transaction.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connection();

        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }

        try {
            $pdo->beginTransaction();
            $result = $callback($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }
}
