<?php
declare(strict_types=1);

use App\Core\Database;
use App\Services\LivestockService;
use App\Exceptions\RegistrationException;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);

// Load environment variables from the project's .env file.
\Dotenv\Dotenv::createImmutable($projectRoot)->safeLoad();

// Load the database configuration after loading .env.
$config = require $projectRoot . '/config/database.php';

$database = new \App\Core\Database($config);
$pdo = $database->getConnection();

$service = new \App\Services\LivestockService($pdo);

$passed = 0;
$failed = 0;
$farmIds = [];

echo PHP_EOL;
echo "CARTER FARM LIVESTOCK REGISTRATION TESTS" . PHP_EOL;
echo "----------------------------------------" . PHP_EOL;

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

$createFarm = function (string $name) use ($pdo, &$farmIds): int {
    $statement = $pdo->prepare(
        'INSERT INTO farms (name) VALUES (:name)'
    );

    $statement->execute(['name' => $name]);

    $id = (int) $pdo->lastInsertId();
    $farmIds[] = $id;

    return $id;
};

$getAnimal = function (int $farmId, string $tag) use ($pdo): ?array {
    $statement = $pdo->prepare(
        'SELECT id, tag, sex, breed
         FROM animals
         WHERE farm_id = :farm_id
         AND tag_normalized = :tag
         LIMIT 1'
    );

    $statement->execute([
        'farm_id' => $farmId,
        'tag' => strtoupper($tag),
    ]);

    $result = $statement->fetch(PDO::FETCH_ASSOC);

    return $result ?: null;
};

$countAnimals = function (int $farmId) use ($pdo): int {
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM animals WHERE farm_id = :farm_id'
    );

    $statement->execute(['farm_id' => $farmId]);

    return (int) $statement->fetchColumn();
};

$getSequence = function (int $farmId) use ($pdo): ?array {
    $statement = $pdo->prepare(
        'SELECT prefix, next_number, padding_length
         FROM animal_tag_sequences
         WHERE farm_id = :farm_id
         LIMIT 1'
    );

    $statement->execute(['farm_id' => $farmId]);

    $result = $statement->fetch(PDO::FETCH_ASSOC);

    return $result ?: null;
};

try {
    /*
     * Create three temporary farms.
     * Neither is the real farm.
     */
    $suffix = bin2hex(random_bytes(4));

    $farmA = $createFarm('Livestock Test Farm');
    $farmB = $createFarm('Livestock Test Farm B ' . $suffix);
    $farmC = $createFarm('Livestock Test Farm C ' . $suffix);

    /*
     * TEST 1: Registration defaults.
     */
    $run('Initial registration defaults are derived correctly', function () use (
        $service,
        $farmA,
        $check
    ): void {
        $defaults = $service->getRegistrationDefaults($farmA);

        if (
            $defaults['prefix'] !== 'LTF'
            || $defaults['next_number'] !== 1
            || $defaults['padding_length'] !== 3
        ) {
            throw new RuntimeException(
                'Unexpected defaults: ' . json_encode($defaults)
            );
        }
    });

    /*
     * TEST 2: Register one animal.
     */
    $run('Single animal registration generates LTF-001', function () use (
        $service,
        $farmA
    ): void {
        $result = $service->registerBulk($farmA, 1, [
            'quantity' => 1,
            'sex' => 'female',
            'breed' => 'Friesian',
            'prefix' => 'LTF',
        ]);

        if (
            $result['first_tag'] !== 'LTF-001'
            || $result['last_tag'] !== 'LTF-001'
            || $result['next_number'] !== 2
        ) {
            throw new RuntimeException(
                'Unexpected registration result.'
            );
        }
    });

    /*
     * TEST 3: Verify the animal and identifier were both created.
     */
    $run('Animal and identifier are both persisted', function () use (
        $pdo,
        $farmA,
        $getAnimal
    ): void {
        $animal = $getAnimal($farmA, 'LTF-001');

        if (!$animal) {
            throw new RuntimeException('Animal not found.');
        }

        $statement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM animal_identifiers
             WHERE farm_id = :farm_id
             AND animal_id = :animal_id
             AND identifier_type = :type
             AND identifier_normalized = :tag'
        );

        $statement->execute([
            'farm_id' => $farmA,
            'animal_id' => $animal['id'],
            'type' => 'farm_tag',
            'tag' => 'LTF-001',
        ]);

        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException('Farm tag identifier missing.');
        }
    });

    /*
     * TEST 4: Register a batch of ten.
     */
    $run('Bulk registration creates ten sequential animals', function () use (
        $service,
        $farmA
    ): void {
        $result = $service->registerBulk($farmA, 1, [
            'quantity' => 10,
            'sex' => 'male',
            'breed' => 'Ayrshire',
            'prefix' => 'LTF',
        ]);

        if (
            $result['quantity'] !== 10
            || $result['first_tag'] !== 'LTF-002'
            || $result['last_tag'] !== 'LTF-011'
            || $result['next_number'] !== 12
        ) {
            throw new RuntimeException(
                'Unexpected bulk registration sequence.'
            );
        }
    });

    /*
     * TEST 5: Verify persisted animal count.
     */
    $run('All eleven registered animals exist', function () use (
        $countAnimals,
        $farmA
    ): void {
        if ($countAnimals($farmA) !== 11) {
            throw new RuntimeException('Expected eleven animals.');
        }
    });

    /*
     * TEST 6: Change prefix without resetting numbering.
     */
    $run('Changing prefix preserves the numbering sequence', function () use (
        $service,
        $farmA
    ): void {
        $result = $service->registerBulk($farmA, 1, [
            'quantity' => 1,
            'sex' => 'female',
            'breed' => '',
            'prefix' => 'NEW',
        ]);

        if (
            $result['first_tag'] !== 'NEW-012'
            || $result['next_number'] !== 13
        ) {
            throw new RuntimeException(
                'Prefix change reset or altered numbering.'
            );
        }
    });

    /*
     * TEST 7: Optional fields.
     */
    $run('Missing optional fields use sensible defaults', function () use (
        $service,
        $farmA,
        $getAnimal
    ): void {
        $result = $service->registerBulk($farmA, 1, [
            'quantity' => 1,
            'prefix' => 'NEW',
        ]);

        $animal = $getAnimal($farmA, $result['first_tag']);

        if (
            !$animal
            || $animal['sex'] !== 'unknown'
            || $animal['breed'] !== null
        ) {
            throw new RuntimeException(
                'Unexpected optional field defaults.'
            );
        }
    });

    /*
     * TEST 8: Invalid quantity.
     */
    $run('Invalid quantity is rejected', function () use (
        $service,
        $farmA
    ): void {
        try {
            $service->registerBulk($farmA, 1, [
                'quantity' => 501,
                'prefix' => 'NEW',
            ]);

            throw new RuntimeException('Invalid quantity was accepted.');
        } catch (RegistrationException $exception) {
            if (!isset($exception->getErrors()['quantity'])) {
                throw new RuntimeException(
                    'Quantity validation error missing.'
                );
            }
        }
    });

    /*
     * TEST 9: Invalid prefix.
     */
    $run('Invalid prefix is rejected', function () use (
        $service,
        $farmA
    ): void {
        try {
            $service->registerBulk($farmA, 1, [
                'quantity' => 1,
                'prefix' => 'BAD@PREFIX',
            ]);

            throw new RuntimeException('Invalid prefix was accepted.');
        } catch (RegistrationException $exception) {
            if (!isset($exception->getErrors()['prefix'])) {
                throw new RuntimeException(
                    'Prefix validation error missing.'
                );
            }
        }
    });

    /*
     * TEST 10: Farm isolation.
     */
    $run('Each farm maintains an independent tag sequence', function () use (
        $service,
        $farmA,
        $farmB
    ): void {
        $defaultsA = $service->getRegistrationDefaults($farmA);
        $defaultsB = $service->getRegistrationDefaults($farmB);

        if (
            $defaultsA['next_number'] !== 14
            || $defaultsB['next_number'] !== 1
        ) {
            throw new RuntimeException(
                'Farm sequences are not independent.'
            );
        }

        $result = $service->registerBulk($farmB, 1, [
            'quantity' => 1,
            'prefix' => 'OTHER',
        ]);

        if ($result['first_tag'] !== 'OTHER-001') {
            throw new RuntimeException(
                'Second farm received an unexpected tag.'
            );
        }

        $defaultsA = $service->getRegistrationDefaults($farmA);

        if ($defaultsA['next_number'] !== 14) {
            throw new RuntimeException(
                'Registering on another farm changed farm A.'
            );
        }
    });

    /*
     * TEST 11: Historical identifier collision and transaction rollback.
     *
     * An existing animal has a retired identifier COL-005.
     * A new registration must not be allowed to reuse it.
     */
    $run('Historical identifier collision rolls back the entire batch', function () use (
        $pdo,
        $service,
        $farmC,
        $countAnimals,
        $getSequence
    ): void {
        $insertSequence = $pdo->prepare(
            'INSERT INTO animal_tag_sequences
                (farm_id, prefix, next_number, padding_length)
             VALUES (:farm_id, :prefix, 5, 3)'
        );

        $insertSequence->execute([
            'farm_id' => $farmC,
            'prefix' => 'COL',
        ]);

        $insertAnimal = $pdo->prepare(
            "INSERT INTO animals (
                farm_id,
                species_code,
                tag,
                tag_normalized,
                sex,
                lactation_status,
                lifecycle_status
            ) VALUES (
                :farm_id,
                'cattle',
                'HIST-001',
                'HIST-001',
                'female',
                'unknown',
                'active'
            )"
        );

        $insertAnimal->execute(['farm_id' => $farmC]);

        $existingAnimalId = (int) $pdo->lastInsertId();

        $insertIdentifier = $pdo->prepare(
            "INSERT INTO animal_identifiers (
                farm_id,
                animal_id,
                identifier_type,
                identifier_value,
                identifier_normalized,
                is_current,
                retired_at
            ) VALUES (
                :farm_id,
                :animal_id,
                'farm_tag',
                'COL-005',
                'COL-005',
                0,
                CURRENT_TIMESTAMP
            )"
        );

        $insertIdentifier->execute([
            'farm_id' => $farmC,
            'animal_id' => $existingAnimalId,
        ]);

        $beforeCount = $countAnimals($farmC);

        try {
            $service->registerBulk($farmC, 1, [
                'quantity' => 2,
                'prefix' => 'COL',
            ]);

            throw new RuntimeException(
                'Historical identifier collision was accepted.'
            );
        } catch (RegistrationException $exception) {
            // Expected: the unique identifier constraint rejects the batch.
        }

        $afterCount = $countAnimals($farmC);
        $sequence = $getSequence($farmC);

        if ($afterCount !== $beforeCount) {
            throw new RuntimeException(
                'Partial animal records remained after rollback.'
            );
        }

        if (
            !$sequence
            || (int) $sequence['next_number'] !== 5
            || $sequence['prefix'] !== 'COL'
        ) {
            throw new RuntimeException(
                'Sequence changed despite failed registration.'
            );
        }
    });

} finally {
    /*
     * Remove temporary test data in dependency order.
     * The real farm is never included in this cleanup.
     */
    foreach ($farmIds as $farmId) {
        $deleteIdentifiers = $pdo->prepare(
            'DELETE FROM animal_identifiers WHERE farm_id = :farm_id'
        );
        $deleteIdentifiers->execute(['farm_id' => $farmId]);

        $deleteAnimals = $pdo->prepare(
            'DELETE FROM animals WHERE farm_id = :farm_id'
        );
        $deleteAnimals->execute(['farm_id' => $farmId]);

        $deleteSequence = $pdo->prepare(
            'DELETE FROM animal_tag_sequences WHERE farm_id = :farm_id'
        );
        $deleteSequence->execute(['farm_id' => $farmId]);

        $deleteFarm = $pdo->prepare(
            'DELETE FROM farms WHERE id = :farm_id'
        );
        $deleteFarm->execute(['farm_id' => $farmId]);
    }
}

echo PHP_EOL;
echo "----------------------------------------" . PHP_EOL;
echo "PASSED: {$passed}" . PHP_EOL;
echo "FAILED: {$failed}" . PHP_EOL;
echo "----------------------------------------" . PHP_EOL;

if ($failed > 0) {
    echo "RESULT: TESTS FAILED" . PHP_EOL;
    exit(1);
}

echo "RESULT: ALL TESTS PASSED" . PHP_EOL;
