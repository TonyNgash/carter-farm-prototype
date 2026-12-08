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
        if (($config['connection'] ?? '') !== 'mysql') {
            throw new RuntimeException(
                'Unsupported database connection.'
            );
        }

        $required = [
            'host',
            'database',
            'username',
            'password',
        ];

        foreach ($required as $key) {
            if (!isset($config[$key]) || $config[$key] === '') {
                throw new RuntimeException(
                    "Missing database configuration: {$key}"
                );
            }
        }

        $host = $config['host'];
        $port = $config['port'] ?? 3306;
        $database = $config['database'];
        $charset = $config['charset'] ?? 'utf8mb4';

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $database)) {
            throw new RuntimeException(
                'Invalid database name.'
            );
        }

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new RuntimeException(
                'Invalid database charset.'
            );
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $database,
            $charset
        );

        try {
            $this->connection = new PDO(
                $dsn,
                $config['username'],
                $config['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,

                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

                    PDO::ATTR_EMULATE_PREPARES => false,

                    PDO::ATTR_STRINGIFY_FETCHES => false,

                    PDO::ATTR_PERSISTENT => false,
                ]
            );

            // Confirm that the database connection is responsive.
            $this->connection->query('SELECT 1');

            // Ensure the connection uses UTC internally.
            $this->connection->exec(
                "SET time_zone = '+00:00'"
            );

        } catch (PDOException $exception) {
            throw new RuntimeException(
                'MySQL database connection failed: '
                . $exception->getMessage(),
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
