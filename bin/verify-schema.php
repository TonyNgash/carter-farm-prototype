<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);

$databasePath = $projectRoot
    . '/storage/database/carter_farm.sqlite';

if (!file_exists($databasePath)) {
    exit("Database file not found.\n");
}

$pdo = new PDO('sqlite:' . $databasePath);
$pdo->exec('PRAGMA foreign_keys = ON');

$tables = $pdo->query("
    SELECT name
    FROM sqlite_master
    WHERE type = 'table'
    ORDER BY name
")->fetchAll(PDO::FETCH_COLUMN);

echo "CARTER FARM SCHEMA VERIFICATION\n";
echo "--------------------------------\n";

foreach ($tables as $table) {
    echo "[OK] {$table}\n";
}

$permissionCount = (int) $pdo
    ->query('SELECT COUNT(*) FROM permissions')
    ->fetchColumn();

echo "\nRegistered permissions: {$permissionCount}\n";

$foreignKeys = (int) $pdo
    ->query('PRAGMA foreign_keys')
    ->fetchColumn();

echo "Foreign keys in this connection: "
    . ($foreignKeys === 1 ? 'ENABLED' : 'DISABLED')
    . "\n";
