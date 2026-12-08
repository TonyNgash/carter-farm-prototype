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
$constraintCreated = false;

$constraintName = 'chk_carter_rollback_' . bin2hex(random_bytes(4));

$suffix = bin2hex(random_bytes(6));

$farmName = 'CARTER ROLLBACK TEST ' . strtoupper($suffix);
$email = 'rollback' . $suffix . '@example.invalid';

$passed = 0;
$failed = 0;
$registrationFailedAsExpected = false;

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
echo "CARTER FARM REGISTRATION ROLLBACK TEST\n";
echo "-------------------------------------\n";

try {
    $database = new Database($config);
    $pdo = $database->getConnection();

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('MySQL is required for this test.');
    }

    $service = new RegistrationService($pdo);

    /*
     * Temporarily reject every new user_roles record.
     * This forces registration to fail at its final assignment step.
     */
    $pdo->exec("
        ALTER TABLE user_roles
        ADD CONSTRAINT `{$constraintName}`
        CHECK (1 = 0)
    ");

    $constraintCreated = true;

    echo "[INFO] Temporary CHECK constraint created.\n";

    $registration = [
        'farm_name' => $farmName,
        'full_name' => 'Rollback Test Administrator',
        'username' => 'rollback' . $suffix,
        'email' => $email,
        'phone' => '0712' . random_int(100000, 999999),
        'password' => 'CarterRollbackTest!2026',
    ];

    try {
        $service->register($registration);

        echo "[FAIL] Registration unexpectedly succeeded.\n";
        $failed++;

    } catch (Throwable $exception) {
        $registrationFailedAsExpected = str_contains(
            strtolower($exception->getMessage()),
            strtolower($constraintName)
        );

        if ($registrationFailedAsExpected) {
            echo "[INFO] Registration failed at the intended point.\n";
        } else {
            echo "[INFO] Unexpected registration error: "
                . $exception->getMessage()
                . PHP_EOL;
        }
    }

} catch (Throwable $exception) {
    $failed++;

    echo "[FAIL] Unexpected test error: "
        . $exception->getMessage()
        . PHP_EOL;

} finally {
    /*
     * Always remove the temporary CHECK constraint.
     */
    if ($pdo instanceof PDO && $constraintCreated) {
        try {
            $pdo->exec("
                ALTER TABLE user_roles
                DROP CHECK `{$constraintName}`
            ");

            echo "[INFO] Temporary CHECK constraint removed.\n";

        } catch (Throwable $exception) {
            $failed++;

            echo "[FAIL] Could not remove temporary constraint: "
                . $exception->getMessage()
                . PHP_EOL;
        }
    }
}

/*
 * Verify that the failed registration left no records behind.
 */
if ($pdo instanceof PDO) {
    try {
        $statement = $pdo->prepare("
            SELECT COUNT(*)
            FROM farms
            WHERE name = :name
        ");

        $statement->execute(['name' => $farmName]);
        $farmCount = (int) $statement->fetchColumn();

        $statement = $pdo->prepare("
            SELECT COUNT(*)
            FROM users
            WHERE email_normalized = :email
        ");

        $statement->execute([
            'email' => strtolower($email),
        ]);

        $userCount = (int) $statement->fetchColumn();

        $test(
            'Registration failed at the intended database operation',
            $registrationFailedAsExpected
        );

        $test(
            'No farm record survived the failed registration',
            $farmCount === 0
        );

        $test(
            'No administrator account survived the failed registration',
            $userCount === 0
        );

    } catch (Throwable $exception) {
        $failed++;

        echo "[FAIL] Rollback verification error: "
            . $exception->getMessage()
            . PHP_EOL;
    }
}

echo PHP_EOL;
echo "-------------------------------------\n";
echo "Tests passed: {$passed}\n";
echo "Tests failed: {$failed}\n";

if ($failed === 0) {
    echo "RESULT: REGISTRATION ROLLBACK TEST PASSED\n";
    exit(0);
}

echo "RESULT: REGISTRATION ROLLBACK TEST FAILED\n";
exit(1);
