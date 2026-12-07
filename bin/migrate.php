<?php
declare(strict_types=1);

use App\Core\Database;
use App\Core\MigrationRunner;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

$databaseConfig = require $projectRoot . '/config/database.php';

try {
    $database = new Database($databaseConfig);

    $pdo = $database->getConnection();

    // Verify the database is responding.
    $pdo->query('SELECT 1');

    // Verify foreign key enforcement.
    $foreignKeys = (int) $pdo
        ->query('PRAGMA foreign_keys')
        ->fetchColumn();

    if ($foreignKeys !== 1) {
        throw new RuntimeException(
            'SQLite foreign key enforcement is disabled.'
        );
    }

    $runner = new MigrationRunner(
        $pdo,
        $projectRoot . '/database/migrations'
    );

    $applied = $runner->migrate();

    echo PHP_EOL;
    echo "CARTER FARM DATABASE" . PHP_EOL;
    echo "--------------------" . PHP_EOL;

    echo "Database connection: OK" . PHP_EOL;
    echo "Foreign keys: ENABLED" . PHP_EOL;

    if (count($applied) > 0) {
        foreach ($applied as $migration) {
            echo "Applied: {$migration}" . PHP_EOL;
        }
    } else {
        echo "No pending migrations." . PHP_EOL;
    }

    echo PHP_EOL;
    echo "Migration process completed successfully." . PHP_EOL;

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        PHP_EOL . "DATABASE ERROR: " . $exception->getMessage() . PHP_EOL
    );

    exit(1);
}
