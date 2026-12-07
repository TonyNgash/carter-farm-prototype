<?php
declare(strict_types=1);

use App\Core\Database;
use App\Core\MigrationRunner;
use App\Services\InstallationService;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

try {
    // Create a temporary in-memory database.
    $database = new Database([
        'connection' => 'sqlite',
        'database' => ':memory:',
        'root' => $projectRoot,
    ]);

    $pdo = $database->getConnection();

    // Apply the existing migrations.
    $runner = new MigrationRunner(
        $pdo,
        $projectRoot . '/database/migrations'
    );

    $runner->migrate();

    // Initialize the installation.
    $service = new InstallationService($pdo);

    $result = $service->install(
        'Carter Farm Test',
        'Test Administrator',
        'testadmin',
        'test@example.com',
        'TestPassword123!'
    );

    echo "INSTALLATION TEST\n";
    echo "-----------------\n";

    echo "Installation UUID: "
        . $result['installation_uuid'] . "\n";

    echo "Farm ID: "
        . $result['farm_id'] . "\n";

    echo "Administrator ID: "
        . $result['user_id'] . "\n";

    // Verify setup lock.
    $setupCompleted = $pdo->query("
        SELECT setup_completed_at
        FROM installations
        WHERE id = 1
    ")->fetchColumn();

    echo "Setup completed: "
        . ($setupCompleted ? 'YES' : 'NO') . "\n";

    // Verify primary administrator.
    $adminCount = (int) $pdo->query("
        SELECT COUNT(*)
        FROM users
        WHERE is_primary_admin = 1
    ")->fetchColumn();

    echo "Primary administrators: "
        . $adminCount . "\n";

    // Verify administrator role.
    $role = $pdo->query("
        SELECT r.slug
        FROM user_roles ur
        JOIN roles r ON r.id = ur.role_id
        WHERE ur.user_id = 1
    ")->fetchColumn();

    echo "Administrator role: "
        . $role . "\n";

    // Verify password hashing.
    $hash = $pdo->query("
        SELECT password_hash
        FROM users
        WHERE id = 1
    ")->fetchColumn();

    echo "Password securely hashed: "
        . (password_verify('TestPassword123!', $hash) ? 'YES' : 'NO')
        . "\n";

    // Verify second installation is rejected.
    try {
        $service->install(
            'Another Farm',
            'Another Administrator',
            'anotheradmin',
            'another@example.com',
            'AnotherPassword123!'
        );

        echo "Repeated installation protection: FAILED\n";

    } catch (RuntimeException) {
        echo "Repeated installation protection: PASSED\n";
    }

    echo "\nAll installation tests completed.\n";

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        "TEST FAILED: " . $exception->getMessage() . "\n"
    );

    exit(1);
}
