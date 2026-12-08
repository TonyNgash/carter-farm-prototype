<?php
declare(strict_types=1);

use App\Core\Database;
use App\Services\RegistrationService;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

$config = require $projectRoot . '/config/database.php';

$pdo = null;
$farmIds = [];

$passed = 0;
$failed = 0;

$suffix = bin2hex(random_bytes(6));

$farmAName = 'CARTER ISOLATION A ' . strtoupper($suffix);
$farmBName = 'CARTER ISOLATION B ' . strtoupper($suffix);

$test = function (string $description, bool $condition) use (
    &$passed,
    &$failed
): void {
    if ($condition) {
        echo "[PASS] {$description}" . PHP_EOL;
        $passed++;
    } else {
        echo "[FAIL] {$description}" . PHP_EOL;
        $failed++;
    }
};

/*
 * Returns true only when MySQL rejects the operation
 * specifically because a foreign-key constraint failed.
 */
$expectForeignKeyRejection = function (
    callable $operation
): bool {
    try {
        $operation();
        return false;

    } catch (PDOException $exception) {
        $errorInfo = $exception->errorInfo ?? [];

        return ($errorInfo[0] ?? null) === '23000'
            && (int) ($errorInfo[1] ?? 0) === 1452;
    }
};

echo PHP_EOL;
echo "CARTER FARM CROSS-FARM ISOLATION TEST\n";
echo "------------------------------------\n";

try {
    $database = new Database($config);
    $pdo = $database->getConnection();

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('MySQL is required for this test.');
    }

    $service = new RegistrationService($pdo);

    /*
     * Create Farm A and its administrator.
     */
    $registrationA = $service->register([
        'farm_name' => $farmAName,
        'full_name' => 'Isolation Test Administrator A',
        'username' => 'isolationa' . $suffix,
        'email' => 'isolationa' . $suffix . '@example.invalid',
        'phone' => '0712' . random_int(100000, 999999),
        'password' => 'CarterIsolationTest!2026',
    ]);

    $farmAId = (int) $registrationA['farm_id'];
    $userAId = (int) $registrationA['user_id'];
    $adminRoleAId = (int) $registrationA['admin_role_id'];
    $staffRoleAId = (int) $registrationA['staff_role_id'];

    $farmIds[] = $farmAId;

    /*
     * Create Farm B and its administrator.
     */
    $registrationB = $service->register([
        'farm_name' => $farmBName,
        'full_name' => 'Isolation Test Administrator B',
        'username' => 'isolationb' . $suffix,
        'email' => 'isolationb' . $suffix . '@example.invalid',
        'phone' => '0713' . random_int(100000, 999999),
        'password' => 'CarterIsolationTest!2026',
    ]);

    $farmBId = (int) $registrationB['farm_id'];
    $userBId = (int) $registrationB['user_id'];
    $adminRoleBId = (int) $registrationB['admin_role_id'];

    $farmIds[] = $farmBId;

    $test(
        'Two independent farms were created',
        $farmAId > 0
            && $farmBId > 0
            && $farmAId !== $farmBId
    );

    $test(
        'Each administrator belongs to their own farm',
        $userAId > 0
            && $userBId > 0
            && $registrationA['farm_id'] === $farmAId
            && $registrationB['farm_id'] === $farmBId
    );

    /*
     * Test 1:
     * Try assigning Farm A's user to Farm B's admin role,
     * while claiming the relationship belongs to Farm A.
     */
    $userRoleRejected = $expectForeignKeyRejection(
        function () use (
            $pdo,
            $userAId,
            $adminRoleBId,
            $farmAId
        ): void {
            $statement = $pdo->prepare("
                INSERT INTO user_roles (
                    user_id,
                    role_id,
                    farm_id
                ) VALUES (
                    :user_id,
                    :role_id,
                    :farm_id
                )
            ");

            $statement->execute([
                'user_id' => $userAId,
                'role_id' => $adminRoleBId,
                'farm_id' => $farmAId,
            ]);
        }
    );

    $test(
        'Farm A user cannot be assigned Farm B role',
        $userRoleRejected
    );

    /*
     * Test 2:
     * Try attaching a permission to Farm A's staff role
     * while claiming the relationship belongs to Farm B.
     *
     * reports.export is intentionally not assigned to
     * the default staff role.
     */
    $statement = $pdo->prepare("
        SELECT id
        FROM permissions
        WHERE code = :code
    ");

    $statement->execute(['code' => 'reports.export']);
    $permissionId = (int) $statement->fetchColumn();

    if ($permissionId <= 0) {
        throw new RuntimeException(
            'The reports.export permission was not found.'
        );
    }

    $rolePermissionRejected = $expectForeignKeyRejection(
        function () use (
            $pdo,
            $staffRoleAId,
            $permissionId,
            $farmBId
        ): void {
            $statement = $pdo->prepare("
                INSERT INTO role_permissions (
                    role_id,
                    permission_id,
                    farm_id
                ) VALUES (
                    :role_id,
                    :permission_id,
                    :farm_id
                )
            ");

            $statement->execute([
                'role_id' => $staffRoleAId,
                'permission_id' => $permissionId,
                'farm_id' => $farmBId,
            ]);
        }
    );

    $test(
        'Farm A role cannot receive a permission under Farm B',
        $rolePermissionRejected
    );

    /*
     * Test 3:
     * Confirm the valid relationships remain intact.
     */
    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM user_roles
        WHERE user_id = :user_id
          AND role_id = :role_id
          AND farm_id = :farm_id
    ");

    $statement->execute([
        'user_id' => $userAId,
        'role_id' => $adminRoleAId,
        'farm_id' => $farmAId,
    ]);

    $validAssignmentA = (int) $statement->fetchColumn() === 1;

    $statement->execute([
        'user_id' => $userBId,
        'role_id' => $adminRoleBId,
        'farm_id' => $farmBId,
    ]);

    $validAssignmentB = (int) $statement->fetchColumn() === 1;

    $test(
        'Both farms retain their own valid administrator assignments',
        $validAssignmentA && $validAssignmentB
    );

} catch (Throwable $exception) {
    $failed++;

    echo PHP_EOL;
    echo "[FAIL] Unexpected test error: "
        . $exception->getMessage()
        . PHP_EOL;

} finally {
    /*
     * Clean up only the farms created by this test.
     */
    if ($pdo instanceof PDO) {
        foreach ($farmIds as $farmId) {
            try {
                $farmId = (int) $farmId;

                foreach ([
                    'user_roles',
                    'role_permissions',
                    'users',
                    'roles',
                ] as $table) {
                    $statement = $pdo->prepare("
                        DELETE FROM {$table}
                        WHERE farm_id = :farm_id
                    ");

                    $statement->execute(['farm_id' => $farmId]);
                }

                $statement = $pdo->prepare("
                    DELETE FROM farms
                    WHERE id = :farm_id
                ");

                $statement->execute(['farm_id' => $farmId]);

            } catch (Throwable $exception) {
                $failed++;

                echo "[FAIL] Cleanup failed for farm {$farmId}: "
                    . $exception->getMessage()
                    . PHP_EOL;
            }
        }

        if (count($farmIds) > 0) {
            echo PHP_EOL;
            echo "Test farm cleanup completed.\n";
        }
    }
}

echo PHP_EOL;
echo "------------------------------------\n";
echo "Tests passed: {$passed}\n";
echo "Tests failed: {$failed}\n";

if ($failed === 0) {
    echo "RESULT: ALL FARM ISOLATION TESTS PASSED\n";
    exit(0);
}

echo "RESULT: FARM ISOLATION TESTS FAILED\n";
exit(1);
