<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Services\LivestockService;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
\Dotenv\Dotenv::createImmutable($projectRoot)->safeLoad();
$appConfig = require $projectRoot . '/config/app.php';
date_default_timezone_set($appConfig['timezone']);
$config = require $projectRoot . '/config/database.php';
$pdo = (new Database($config))->getConnection();
$service = new LivestockService($pdo);

$passed = 0;
$failed = 0;
$farmIds = [];
$userIds = [];

$check = function (bool $condition, string $description) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$description}" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$description}" . PHP_EOL;
    }
};

$run = function (string $description, callable $test) use ($check): void {
    try {
        $test();
        $check(true, $description);
    } catch (Throwable $exception) {
        $check(false, $description . ' — ' . $exception->getMessage());
    }
};

$suffix = bin2hex(random_bytes(5));

$createFarm = function (string $name) use ($pdo, &$farmIds): int {
    $statement = $pdo->prepare('INSERT INTO farms (name) VALUES (:name)');
    $statement->execute(['name' => $name]);
    $id = (int) $pdo->lastInsertId();
    $farmIds[] = $id;
    return $id;
};

$createUser = function (int $farmId, string $suffix) use ($pdo, &$userIds): int {
    $statement = $pdo->prepare("\n        INSERT INTO users (\n            farm_id, full_name, username, username_normalized,\n            email, email_normalized, phone, phone_normalized, password_hash\n        ) VALUES (\n            :farm_id, 'Lactation Test User', :username, :username_normalized,\n            :email, :email_normalized, :phone, :phone_normalized, :password_hash\n        )\n    ");

    $username = 'lacttest' . $suffix;
    $email = 'lacttest' . $suffix . '@example.invalid';
    $phone = '+254700' . substr(str_pad($suffix, 6, '0'), -6);

    $statement->execute([
        'farm_id' => $farmId,
        'username' => $username,
        'username_normalized' => strtolower($username),
        'email' => $email,
        'email_normalized' => strtolower($email),
        'phone' => $phone,
        'phone_normalized' => $phone,
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);

    $id = (int) $pdo->lastInsertId();
    $userIds[] = $id;
    return $id;
};

$createAnimal = function (int $farmId, string $tag, string $sex = 'female', string $lifecycle = 'active') use ($pdo): int {
    $statement = $pdo->prepare("\n        INSERT INTO animals (\n            farm_id, species_code, tag, tag_normalized, sex,\n            lactation_status, lifecycle_status\n        ) VALUES (\n            :farm_id, 'cattle', :tag, :tag_normalized, :sex, 'unknown', :lifecycle\n        )\n    ");

    $statement->execute([
        'farm_id' => $farmId,
        'tag' => $tag,
        'tag_normalized' => strtoupper($tag),
        'sex' => $sex,
        'lifecycle' => $lifecycle,
    ]);

    return (int) $pdo->lastInsertId();
};

try {
    $farmA = $createFarm('Lactation Test Farm ' . $suffix);
    $farmB = $createFarm('Lactation Isolation Farm ' . $suffix);
    $userA = $createUser($farmA, $suffix . 'a');
    $userB = $createUser($farmB, $suffix . 'b');

    $cowA = $createAnimal($farmA, 'LAC-A-001');
    $cowB = $createAnimal($farmA, 'LAC-A-002');
    $bull = $createAnimal($farmA, 'LAC-A-003', 'male');
    $inactiveCow = $createAnimal($farmA, 'LAC-A-004', 'female', 'sold');
    $otherFarmCow = $createAnimal($farmB, 'LAC-B-001');

    $today = (new DateTimeImmutable('today'))->format('Y-m-d');

    echo PHP_EOL . 'CARTER FARM LACTATION MANAGEMENT TESTS' . PHP_EOL;
    echo '--------------------------------------' . PHP_EOL;

    $run('Bulk status update changes selected active female cattle atomically', function () use ($service, $farmA, $userA, $cowA, $cowB, $today, $pdo): void {
        $result = $service->updateBulkLactationStatus(
            $farmA,
            $userA,
            [$cowA, $cowB],
            'in_milk',
            $today
        );

        if ($result['updated'] !== 2 || $result['unchanged'] !== 0) {
            throw new RuntimeException('Unexpected update summary.');
        }

        $statement = $pdo->prepare('SELECT COUNT(*) FROM animals WHERE farm_id = :farm_id AND id IN (:a, :b) AND lactation_status = \'in_milk\'');
        $statement->execute(['farm_id' => $farmA, 'a' => $cowA, 'b' => $cowB]);

        if ((int) $statement->fetchColumn() !== 2) {
            throw new RuntimeException('Both animals were not updated.');
        }
    });

    $run('Dry-off creates a dated dry_off event with previous and new status', function () use ($service, $farmA, $userA, $cowA, $today, $pdo): void {
        $service->updateBulkLactationStatus(
            $farmA,
            $userA,
            [$cowA],
            'dry',
            $today,
            'Dry-off test note'
        );

        $statement = $pdo->prepare("\n            SELECT e.event_type, e.event_date, e.details, e.notes, a.lactation_status\n            FROM animal_events e\n            INNER JOIN animals a ON a.id = e.animal_id AND a.farm_id = e.farm_id\n            WHERE e.farm_id = :farm_id AND e.animal_id = :animal_id\n            ORDER BY e.id DESC LIMIT 1\n        ");
        $statement->execute(['farm_id' => $farmA, 'animal_id' => $cowA]);
        $event = $statement->fetch(PDO::FETCH_ASSOC);
        $details = json_decode((string) ($event['details'] ?? ''), true);

        if (
            !$event
            || $event['event_type'] !== 'dry_off'
            || $event['event_date'] !== $today
            || $event['lactation_status'] !== 'dry'
            || $event['notes'] !== 'Dry-off test note'
            || ($details['previous_status'] ?? null) !== 'in_milk'
            || ($details['new_status'] ?? null) !== 'dry'
        ) {
            throw new RuntimeException('Dry-off event was not recorded correctly.');
        }
    });

    $run('A male animal rejects the entire batch without partial updates', function () use ($service, $farmA, $userA, $cowB, $bull, $today, $pdo): void {
        try {
            $service->updateBulkLactationStatus($farmA, $userA, [$cowB, $bull], 'dry', $today);
            throw new RuntimeException('Male animal was accepted.');
        } catch (RegistrationException $exception) {
            $statement = $pdo->prepare('SELECT lactation_status FROM animals WHERE id = :id AND farm_id = :farm_id');
            $statement->execute(['id' => $cowB, 'farm_id' => $farmA]);
            if ($statement->fetchColumn() !== 'in_milk') {
                throw new RuntimeException('The eligible cow was partially updated.');
            }
        }
    });

    $run('Inactive cattle cannot receive a lactation status update', function () use ($service, $farmA, $userA, $inactiveCow, $today): void {
        try {
            $service->updateBulkLactationStatus($farmA, $userA, [$inactiveCow], 'in_milk', $today);
            throw new RuntimeException('Inactive animal was accepted.');
        } catch (RegistrationException $exception) {
            // Expected rejection.
        }
    });

    $run('Cross-farm animal IDs are rejected', function () use ($service, $farmA, $userA, $otherFarmCow, $today): void {
        try {
            $service->updateBulkLactationStatus($farmA, $userA, [$otherFarmCow], 'in_milk', $today);
            throw new RuntimeException('Cross-farm animal was accepted.');
        } catch (RegistrationException $exception) {
            // Expected rejection.
        }
    });

    $run('Future effective dates are rejected', function () use ($service, $farmA, $userA, $cowB): void {
        $future = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
        try {
            $service->updateBulkLactationStatus($farmA, $userA, [$cowB], 'dry', $future);
            throw new RuntimeException('Future date was accepted.');
        } catch (RegistrationException $exception) {
            // Expected rejection.
        }
    });

} finally {
    foreach ($farmIds as $farmId) {
        $deleteEvents = $pdo->prepare('DELETE FROM animal_events WHERE farm_id = :farm_id');
        $deleteEvents->execute(['farm_id' => $farmId]);

        $deleteRestrictions = $pdo->prepare('DELETE FROM animal_milk_restrictions WHERE farm_id = :farm_id');
        $deleteRestrictions->execute(['farm_id' => $farmId]);

        $deleteIdentifiers = $pdo->prepare('DELETE FROM animal_identifiers WHERE farm_id = :farm_id');
        $deleteIdentifiers->execute(['farm_id' => $farmId]);

        $deletePhotos = $pdo->prepare('DELETE FROM animal_photos WHERE farm_id = :farm_id');
        $deletePhotos->execute(['farm_id' => $farmId]);

        $deleteAnimals = $pdo->prepare('DELETE FROM animals WHERE farm_id = :farm_id');
        $deleteAnimals->execute(['farm_id' => $farmId]);

        $deleteUsers = $pdo->prepare('DELETE FROM users WHERE farm_id = :farm_id');
        $deleteUsers->execute(['farm_id' => $farmId]);

        $deleteSequences = $pdo->prepare('DELETE FROM animal_tag_sequences WHERE farm_id = :farm_id');
        $deleteSequences->execute(['farm_id' => $farmId]);

        $deleteFarm = $pdo->prepare('DELETE FROM farms WHERE id = :farm_id');
        $deleteFarm->execute(['farm_id' => $farmId]);
    }
}

echo PHP_EOL . '--------------------------------------' . PHP_EOL;
echo "PASSED: {$passed}" . PHP_EOL;
echo "FAILED: {$failed}" . PHP_EOL;
echo '--------------------------------------' . PHP_EOL;

if ($failed > 0) {
    echo 'RESULT: TESTS FAILED' . PHP_EOL;
    exit(1);
}

echo 'RESULT: ALL CHECKS PASSED' . PHP_EOL;
