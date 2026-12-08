<?php
declare(strict_types=1);

use App\Core\Database;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

$config = require $projectRoot . '/config/database.php';

try {
    $database = new Database($config);

    $pdo = $database->getConnection();

    $version = $pdo->query('SELECT VERSION()')->fetchColumn();

    $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();

    echo PHP_EOL;
    echo "CARTER FARM DATABASE CONNECTION TEST\n";
    echo "------------------------------------\n";

    echo "Connection: SUCCESS\n";
    echo "Database: {$databaseName}\n";
    echo "MySQL version: {$version}\n";

    echo PHP_EOL;
    echo "Database connection test passed.\n";

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        "DATABASE TEST FAILED: "
        . $exception->getMessage()
        . PHP_EOL
    );

    exit(1);
}
