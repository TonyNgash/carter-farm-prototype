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

    $pdo->query('SELECT 1');

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver !== 'mysql') {
        throw new RuntimeException(
            'CARTER FARM requires the MySQL database driver.'
        );
    }

    $foreignKeys = (int) $pdo
        ->query('SELECT @@FOREIGN_KEY_CHECKS')
        ->fetchColumn();

    if ($foreignKeys !== 1) {
        throw new RuntimeException(
            'MySQL foreign key checks are disabled.'
        );
    }

    $runner = new MigrationRunner(
        $pdo,
        $projectRoot . '/database/migrations'
    );

    $applied = $runner->migrate();

    echo PHP_EOL;
    echo "CARTER FARM DATABASE MIGRATIONS\n";
    echo "--------------------------------\n";
    echo "Database connection: OK\n";
    echo "Database driver: MySQL\n";
    echo "Foreign key checks: ENABLED\n";

    if (count($applied) > 0) {
        foreach ($applied as $migration) {
            echo "Applied: {$migration}\n";
        }
    } else {
        echo "No pending migrations.\n";
    }

    echo "\nMigration process completed successfully.\n";

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        "\nDATABASE ERROR: "
        . $exception->getMessage()
        . "\n"
    );

    exit(1);
}
