<?php
declare(strict_types=1);

use App\Core\Database;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

$config = require $projectRoot . '/config/database.php';

$failures = 0;
$pdo = null;

$check = function (string $label, bool $passed) use (&$failures): void {
    echo ($passed ? '[OK]   ' : '[FAIL] ')
        . $label
        . PHP_EOL;

    if (!$passed) {
        $failures++;
    }
};

try {
    $database = new Database($config);
    $pdo = $database->getConnection();

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('The database driver is not MySQL.');
    }

    $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();

    if (!$databaseName) {
        throw new RuntimeException('No database is currently selected.');
    }

    echo PHP_EOL;
    echo "CARTER FARM MYSQL SCHEMA VERIFICATION\n";
    echo "-------------------------------------\n";
    echo "Database: {$databaseName}\n\n";

    /*
     * 1. Required tables
     */
    $requiredTables = [
        'schema_migrations',
        'farms',
        'users',
        'roles',
        'permissions',
        'role_permissions',
        'user_roles',
        'animal_tag_sequences',
        'animals',
        'animal_identifiers',
        'animal_events',
        'animal_photos',
        'animal_milk_restrictions',
    ];

    $tableStatement = $pdo->prepare("
        SELECT TABLE_NAME, ENGINE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = :database
          AND TABLE_TYPE = 'BASE TABLE'
    ");

    $tableStatement->execute(['database' => $databaseName]);

    $tableRows = $tableStatement->fetchAll();

    $tables = [];

    foreach ($tableRows as $row) {
        $tables[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
    }

    foreach ($requiredTables as $table) {
        $check(
            "Table exists: {$table}",
            isset($tables[$table])
        );
    }

    /*
     * 2. Storage engine
     */
    foreach ($requiredTables as $table) {
        if (!isset($tables[$table])) {
            continue;
        }

        $check(
            "{$table} uses InnoDB",
            $tables[$table] === 'INNODB'
        );
    }

    /*
     * 3. Required columns
     */
    $requiredColumns = [
        'farms' => [
            'id',
            'name',
            'country_code',
            'currency_code',
            'timezone',
            'measurement_system',
            'created_at',
            'updated_at',
        ],
        'users' => [
            'id',
            'farm_id',
            'full_name',
            'username',
            'username_normalized',
            'email',
            'email_normalized',
            'phone',
            'phone_normalized',
            'password_hash',
            'status',
        ],
        'roles' => [
            'id',
            'farm_id',
            'name',
            'slug',
            'is_system',
            'is_assignable',
        ],
        'permissions' => [
            'id',
            'code',
            'name',
        ],
        'role_permissions' => [
            'role_id',
            'permission_id',
            'farm_id',
        ],
        'user_roles' => [
            'user_id',
            'role_id',
            'farm_id',
        ],
        'schema_migrations' => [
            'id',
            'migration_name',
            'applied_at',
        ],
        'animal_tag_sequences' => [
            'farm_id', 'prefix', 'next_number', 'padding_length',
        ],
        'animals' => [
            'id', 'farm_id', 'species_code', 'tag', 'tag_normalized',
            'sex', 'breed', 'date_of_birth', 'lactation_status',
            'lifecycle_status', 'mother_animal_id', 'father_animal_id',
            'profile_photo_id',
        ],
        'animal_identifiers' => [
            'id', 'farm_id', 'animal_id', 'identifier_type',
            'identifier_value', 'identifier_normalized', 'is_current',
        ],
        'animal_events' => [
            'id', 'farm_id', 'animal_id', 'event_type', 'event_date',
            'details', 'created_by_user_id',
        ],
        'animal_photos' => [
            'id', 'farm_id', 'animal_id', 'storage_path', 'mime_type',
            'file_size_bytes', 'captured_at', 'uploaded_at',
            'uploaded_by_user_id',
        ],
        'animal_milk_restrictions' => [
            'id', 'farm_id', 'animal_id', 'restriction_code',
            'milk_handling', 'status', 'started_at', 'ended_at',
            'source_event_id', 'started_by_user_id', 'ended_by_user_id',
        ],
    ];

    $columnStatement = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = :database
          AND TABLE_NAME = :table
    ");

    foreach ($requiredColumns as $table => $columns) {
        if (!isset($tables[$table])) {
            continue;
        }

        $columnStatement->execute([
            'database' => $databaseName,
            'table' => $table,
        ]);

        $existingColumns = $columnStatement->fetchAll(PDO::FETCH_COLUMN);

        foreach ($columns as $column) {
            $check(
                "Column exists: {$table}.{$column}",
                in_array($column, $existingColumns, true)
            );
        }
    }

    /*
     * 4. Required unique indexes
     */
    $requiredUniqueIndexes = [
        'users' => [
            'uq_users_username' => ['username_normalized'],
            'uq_users_email' => ['email_normalized'],
            'uq_users_phone' => ['phone_normalized'],
            'uq_users_id_farm' => ['id', 'farm_id'],
        ],
        'roles' => [
            'uq_roles_farm_slug' => ['farm_id', 'slug'],
            'uq_roles_id_farm' => ['id', 'farm_id'],
        ],
        'permissions' => [
            'uq_permissions_code' => ['code'],
        ],
        'schema_migrations' => [
            'uq_schema_migrations_name' => ['migration_name'],
        ],
        'animals' => [
            'uq_animals_id_farm' => ['id', 'farm_id'],
            'uq_animals_farm_tag' => ['farm_id', 'tag_normalized'],
        ],
        'animal_identifiers' => [
            'uq_animal_identifiers_farm_value' => ['farm_id', 'identifier_normalized'],
            'uq_animal_identifiers_id_animal_farm' => ['id', 'animal_id', 'farm_id'],
        ],
        'animal_events' => [
            'uq_animal_events_id_animal_farm' => ['id', 'animal_id', 'farm_id'],
        ],
        'animal_photos' => [
            'uq_animal_photos_id_animal_farm' => ['id', 'animal_id', 'farm_id'],
        ],
        'animal_milk_restrictions' => [
            'uq_animal_milk_restrictions_id_animal_farm' => ['id', 'animal_id', 'farm_id'],
        ],
    ];

    $indexStatement = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = :database
          AND TABLE_NAME = :table
          AND INDEX_NAME = :index_name
          AND NON_UNIQUE = 0
        ORDER BY SEQ_IN_INDEX
    ");

    foreach ($requiredUniqueIndexes as $table => $indexes) {
        if (!isset($tables[$table])) {
            continue;
        }

        foreach ($indexes as $indexName => $expectedColumns) {
            $indexStatement->execute([
                'database' => $databaseName,
                'table' => $table,
                'index_name' => $indexName,
            ]);

            $actualColumns = $indexStatement->fetchAll(PDO::FETCH_COLUMN);

            $check(
                "Unique index: {$table}.{$indexName}",
                $actualColumns === $expectedColumns
            );
        }
    }

    /*
     * 5. Required foreign keys
     */
    $requiredForeignKeys = [
        'fk_users_farm' => [
            'table' => 'users',
            'references' => 'farms',
            'columns' => [
                'farm_id' => 'id',
            ],
        ],
        'fk_roles_farm' => [
            'table' => 'roles',
            'references' => 'farms',
            'columns' => [
                'farm_id' => 'id',
            ],
        ],
        'fk_role_permissions_role' => [
            'table' => 'role_permissions',
            'references' => 'roles',
            'columns' => [
                'role_id' => 'id',
                'farm_id' => 'farm_id',
            ],
        ],
        'fk_role_permissions_permission' => [
            'table' => 'role_permissions',
            'references' => 'permissions',
            'columns' => [
                'permission_id' => 'id',
            ],
        ],
        'fk_user_roles_user' => [
            'table' => 'user_roles',
            'references' => 'users',
            'columns' => [
                'user_id' => 'id',
                'farm_id' => 'farm_id',
            ],
        ],
        'fk_user_roles_role' => [
            'table' => 'user_roles',
            'references' => 'roles',
            'columns' => [
                'role_id' => 'id',
                'farm_id' => 'farm_id',
            ],
        ],
        'fk_animal_tag_sequences_farm' => [
            'table' => 'animal_tag_sequences',
            'references' => 'farms',
            'columns' => ['farm_id' => 'id'],
        ],
        'fk_animals_farm' => [
            'table' => 'animals',
            'references' => 'farms',
            'columns' => ['farm_id' => 'id'],
        ],
        'fk_animals_mother' => [
            'table' => 'animals',
            'references' => 'animals',
            'columns' => ['mother_animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animals_father' => [
            'table' => 'animals',
            'references' => 'animals',
            'columns' => ['father_animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animal_identifiers_animal' => [
            'table' => 'animal_identifiers',
            'references' => 'animals',
            'columns' => ['animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animal_events_animal' => [
            'table' => 'animal_events',
            'references' => 'animals',
            'columns' => ['animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animal_photos_animal' => [
            'table' => 'animal_photos',
            'references' => 'animals',
            'columns' => ['animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animal_milk_restrictions_animal' => [
            'table' => 'animal_milk_restrictions',
            'references' => 'animals',
            'columns' => ['animal_id' => 'id', 'farm_id' => 'farm_id'],
        ],
        'fk_animal_milk_restrictions_event' => [
            'table' => 'animal_milk_restrictions',
            'references' => 'animal_events',
            'columns' => ['source_event_id' => 'id', 'animal_id' => 'animal_id', 'farm_id' => 'farm_id'],
        ],
    ];

    $foreignKeyStatement = $pdo->prepare("
        SELECT
            COLUMN_NAME,
            REFERENCED_TABLE_NAME,
            REFERENCED_COLUMN_NAME
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = :database
          AND TABLE_NAME = :table
          AND CONSTRAINT_NAME = :constraint_name
          AND REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY ORDINAL_POSITION
    ");

    foreach ($requiredForeignKeys as $constraintName => $expected) {
        if (!isset($tables[$expected['table']])) {
            continue;
        }

        $foreignKeyStatement->execute([
            'database' => $databaseName,
            'table' => $expected['table'],
            'constraint_name' => $constraintName,
        ]);

        $rows = $foreignKeyStatement->fetchAll();

        $actualColumns = [];
        $referencedTable = null;
        $validReferences = true;

        foreach ($rows as $row) {
            $actualColumns[$row['COLUMN_NAME']] =
                $row['REFERENCED_COLUMN_NAME'];

            if ($referencedTable === null) {
                $referencedTable = $row['REFERENCED_TABLE_NAME'];
            } elseif ($referencedTable !== $row['REFERENCED_TABLE_NAME']) {
                $validReferences = false;
            }
        }

        $check(
            "Foreign key: {$constraintName}",
            $validReferences
                && $referencedTable === $expected['references']
                && $actualColumns === $expected['columns']
        );
    }

    /*
     * 6. Seeded permissions
     */
    $expectedPermissions = [
        'dashboard.view',
        'users.view',
        'users.create',
        'users.update',
        'users.disable',
        'roles.view',
        'roles.create',
        'roles.update',
        'roles.assign',
        'farm.settings.view',
        'farm.settings.update',
        'reports.view',
        'reports.export',
        'livestock.view',
        'livestock.create',
        'livestock.update',
        'livestock.manage_lifecycle',
        'livestock.archive',
        'milk.view',
        'milk.create',
        'milk.update',
        'milk.void',
    ];

    $permissionStatement = $pdo->query("
        SELECT code
        FROM permissions
        ORDER BY code
    ");

    $actualPermissions = $permissionStatement->fetchAll(PDO::FETCH_COLUMN);

    sort($expectedPermissions);
    sort($actualPermissions);

    $check(
        'All 22 core and launch permissions are seeded',
        $actualPermissions === $expectedPermissions
    );

    /*
     * 7. Foreign key enforcement
     */
    $foreignKeyChecks = (int) $pdo
        ->query('SELECT @@FOREIGN_KEY_CHECKS')
        ->fetchColumn();

    $check(
        'MySQL foreign key checks are enabled',
        $foreignKeyChecks === 1
    );

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        PHP_EOL . 'VERIFICATION ERROR: '
        . $exception->getMessage()
        . PHP_EOL
    );

    exit(1);
}

echo PHP_EOL;
echo "-------------------------------------\n";

if ($failures === 0) {
    echo "RESULT: ALL CHECKS PASSED\n";
    echo "The database schema is ready for registration development.\n";
    exit(0);
}

echo "RESULT: {$failures} CHECK(S) FAILED\n";
echo "Please resolve the reported issues before continuing.\n";

exit(1);
