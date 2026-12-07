<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private PDO $connection;

    public function __construct(array $config)
    {
        if ($config['connection'] !== 'sqlite') {
            throw new RuntimeException(
                'Unsupported database connection: ' .
                $config['connection']
            );
        }

        $database = $config['database'];

        // Allow SQLite in-memory databases.
        if ($database !== ':memory:') {
            $isAbsolute =
                str_starts_with($database, '/') ||
                str_starts_with($database, '\\') ||
                preg_match('/^[A-Za-z]:[\/\\\\]/', $database) === 1;

            if (!$isAbsolute) {
                $database = $config['root']
                    . DIRECTORY_SEPARATOR
                    . str_replace(
                        ['/', '\\'],
                        DIRECTORY_SEPARATOR,
                        $database
                    );
            }

            $directory = dirname($database);

            if (!is_dir($directory)) {
                if (!mkdir($directory, 0775, true) && !is_dir($directory)) {
                    throw new RuntimeException(
                        'Unable to create database directory: ' . $directory
                    );
                }
            }
        }

        $dsn = 'sqlite:' . $database;

        try {
            $this->connection = new PDO(
                $dsn,
                null,
                null,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );

            // Enforce foreign key relationships.
            $this->connection->exec('PRAGMA foreign_keys = ON');

            // Wait briefly if another operation holds a database lock.
            $this->connection->exec('PRAGMA busy_timeout = 5000');

            // Improve concurrent read/write behaviour.
            $this->connection->exec('PRAGMA journal_mode = WAL');

        } catch (PDOException $exception) {
            throw new RuntimeException(
                'Database connection failed: ' . $exception->getMessage(),
                0,
                $exception
            );
        }
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }
}
