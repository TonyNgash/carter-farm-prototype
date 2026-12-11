<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Services\RegistrationService;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

$config = require $projectRoot . '/config/database.php';

$pdo = null;
$farmName = 'CARTER TEST FARM ' . strtoupper(bin2hex(random_bytes(4)));
$passed = 0;
$failed = 0;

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

echo PHP_EOL;
echo "CARTER FARM REGISTRATION TEST\n";
echo "-----------------------------\n";

try {
    $database = new Database($config);
    $pdo = $database->getConnection();

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('MySQL is required for this test.');
    }

    $service = new RegistrationService($pdo);

    $suffix = bin2hex(random_bytes(4));

    $registration = [
        'farm_name' => $farmName,
        'full_name' => 'Test Farm Administrator',
        'username' => 'testadmin' . $suffix,
        'email' => 'test' . $suffix . '@example.invalid',
        'phone' => '0712' . random_int(100000, 999999),
        'password' => 'CarterTestPassword!2026',
    ];

    /*
     * Test 1: Successful registration.
     */
    $result = $service->register($registration);

    $farmId = (int) $result['farm_id'];
    $userId = (int) $result['user_id'];
    $adminRoleId = (int) $result['admin_role_id'];
    $staffRoleId = (int) $result['staff_role_id'];

    $test(
        'Registration returns valid farm and user IDs',
        $farmId > 0 && $userId > 0
    );

    /*
     * Test 2: Farm was created.
     */
    $statement = $pdo->prepare("
        SELECT name, currency_code, country_code, timezone
        FROM farms
        WHERE id = :id
    ");

    $statement->execute(['id' => $farmId]);
    $farm = $statement->fetch();

    $test(
        'Farm was created with the expected defaults',
        $farm !== false
            && $farm['name'] === $farmName
            && $farm['currency_code'] === 'KES'
            && $farm['country_code'] === 'KE'
            && $farm['timezone'] === 'Africa/Nairobi'
    );

    /*
     * Test 3: Administrator account was created.
     */
    $statement = $pdo->prepare("
        SELECT *
        FROM users
        WHERE id = :id AND farm_id = :farm_id
    ");

    $statement->execute([
        'id' => $userId,
        'farm_id' => $farmId,
    ]);

    $user = $statement->fetch();

    $test(
        'Administrator account belongs to the new farm',
        $user !== false
            && $user['username'] === $registration['username']
            && $user['status'] === 'active'
    );

    $test(
        'Password is securely hashed',
        $user !== false
            && $user['password_hash'] !== $registration['password']
            && password_verify(
                $registration['password'],
                $user['password_hash']
            )
    );

    $test(
        'Phone number is normalized to international format',
        $user !== false
            && $user['phone'] === '+' . $user['phone_normalized']
            && str_starts_with($user['phone_normalized'], '254')
    );

    /*
     * Test 4: Default roles were created.
     */
    $statement = $pdo->prepare("
        SELECT slug, is_system, is_assignable
        FROM roles
        WHERE farm_id = :farm_id
    ");

    $statement->execute(['farm_id' => $farmId]);
    $roles = $statement->fetchAll();

    $roleMap = [];

    foreach ($roles as $role) {
        $roleMap[$role['slug']] = $role;
    }

    $test(
        'Farm administrator and farm staff roles were created',
        count($roles) === 2
            && isset($roleMap['farm_admin'])
            && isset($roleMap['farm_staff'])
    );

    $test(
        'Administrator role is protected from ordinary assignment',
        isset($roleMap['farm_admin'])
            && (int) $roleMap['farm_admin']['is_system'] === 1
            && (int) $roleMap['farm_admin']['is_assignable'] === 0
    );

    $test(
        'Staff role is assignable',
        isset($roleMap['farm_staff'])
            && (int) $roleMap['farm_staff']['is_assignable'] === 1
    );

    /*
     * Test 5: Administrator has all 22 permissions.
     */
    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM role_permissions
        WHERE farm_id = :farm_id
          AND role_id = :role_id
    ");

    $statement->execute([
        'farm_id' => $farmId,
        'role_id' => $adminRoleId,
    ]);

    $adminPermissionCount = (int) $statement->fetchColumn();

    $test(
        'Administrator role has all 22 permissions',
        $adminPermissionCount === 22
    );

    /*
     * Test 6: Staff has the agreed launch permissions.
     */
    $statement = $pdo->prepare("
        SELECT p.code
        FROM role_permissions rp
        INNER JOIN permissions p ON p.id = rp.permission_id
        WHERE rp.farm_id = :farm_id
          AND rp.role_id = :role_id
        ORDER BY p.code
    ");

    $statement->execute([
        'farm_id' => $farmId,
        'role_id' => $staffRoleId,
    ]);

    $staffPermissions = $statement->fetchAll(PDO::FETCH_COLUMN);

    $test(
        'Staff role has dashboard, livestock view and milk recording permissions',
        $staffPermissions === [
            'dashboard.view',
            'livestock.view',
            'milk.create',
            'milk.view',
        ]
    );

    /*
     * Test 7: Registering user received farm_admin.
     */
    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM user_roles
        WHERE user_id = :user_id
          AND role_id = :role_id
          AND farm_id = :farm_id
    ");

    $statement->execute([
        'user_id' => $userId,
        'role_id' => $adminRoleId,
        'farm_id' => $farmId,
    ]);

    $test(
        'Registering user received the farm_admin role',
        (int) $statement->fetchColumn() === 1
    );

    /*
     * Test 8: Duplicate account details are rejected.
     */
    $duplicateRejected = false;

    try {
        $service->register($registration);
    } catch (RegistrationException $exception) {
        $duplicateRejected = true;
    }

    $test(
        'Duplicate registration is rejected',
        $duplicateRejected
    );

    /*
     * Test 9: Invalid input is rejected before database writes.
     */
    $invalid = $registration;
    $invalid['username'] = 'x';
    $invalidRejected = false;

    try {
        $service->register($invalid);
    } catch (RegistrationException $exception) {
        $invalidRejected = isset(
            $exception->getErrors()['username']
        );
    }

    $test(
        'Invalid registration data is rejected',
        $invalidRejected
    );

} catch (Throwable $exception) {
    $failed++;

    echo PHP_EOL;
    echo "[FAIL] Unexpected test error: "
        . $exception->getMessage()
        . PHP_EOL;

} finally {
    /*
     * Remove only the uniquely named test farm and its records.
     */
    if ($pdo instanceof PDO) {
        try {
            $statement = $pdo->prepare("
                SELECT id
                FROM farms
                WHERE name = :name
            ");

            $statement->execute(['name' => $farmName]);

            $farmIds = $statement->fetchAll(PDO::FETCH_COLUMN);

            foreach ($farmIds as $farmId) {
                $farmId = (int) $farmId;

                $deleteTables = [
                    'user_roles',
                    'role_permissions',
                    'users',
                    'roles',
                ];

                foreach ($deleteTables as $table) {
                    $delete = $pdo->prepare("
                        DELETE FROM {$table}
                        WHERE farm_id = :farm_id
                    ");

                    $delete->execute(['farm_id' => $farmId]);
                }

                $delete = $pdo->prepare("
                    DELETE FROM farms
                    WHERE id = :farm_id
                ");

                $delete->execute(['farm_id' => $farmId]);
            }

            echo PHP_EOL;
            echo "Test farm cleanup completed.\n";

        } catch (Throwable $cleanupException) {
            $failed++;

            echo "[FAIL] Test cleanup failed: "
                . $cleanupException->getMessage()
                . PHP_EOL;
        }
    }
}

echo PHP_EOL;
echo "-----------------------------\n";
echo "Tests passed: {$passed}\n";
echo "Tests failed: {$failed}\n";

if ($failed === 0) {
    echo "RESULT: ALL REGISTRATION TESTS PASSED\n";
    exit(0);
}

echo "RESULT: REGISTRATION TESTS FAILED\n";
exit(1);
