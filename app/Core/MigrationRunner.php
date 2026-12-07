<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
    public function __construct(
        private PDO $pdo,
        private string $migrationPath
    ) {
    }

    public function migrate(): array
    {
        $this->createMigrationTable();

        if (!is_dir($this->migrationPath)) {
            throw new RuntimeException(
                'Migration directory does not exist.'
            );
        }

        $files = glob(
            $this->migrationPath . '/*.php'
        );

        sort($files);

        $applied = [];

        foreach ($files as $file) {
            $name = basename($file);

            if (!preg_match(
                '/^\d{14}_[a-z0-9_]+\.php$/i',
                $name
            )) {
                continue;
            }

            if ($this->hasRun($name)) {
                continue;
            }

            $migration = require $file;

            if (!$migration instanceof Migration) {
                throw new RuntimeException(
                    "Invalid migration: {$name}"
                );
            }

            $this->pdo->beginTransaction();

            try {
                $migration->up($this->pdo);

                $statement = $this->pdo->prepare(
                    'INSERT INTO schema_migrations (migration_name)
                     VALUES (:name)'
                );

                $statement->execute([
                    'name' => $name,
                ]);

                $this->pdo->commit();

                $applied[] = $name;

            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                throw new RuntimeException(
                    "Migration failed: {$name}. " .
                    $exception->getMessage(),
                    0,
                    $exception
                );
            }
        }

        return $applied;
    }

    private function createMigrationTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                migration_name TEXT NOT NULL UNIQUE,
                applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
    }

    private function hasRun(string $name): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM schema_migrations
             WHERE migration_name = :name'
        );

        $statement->execute([
            'name' => $name,
        ]);

        return (int) $statement->fetchColumn() > 0;
    }
}
