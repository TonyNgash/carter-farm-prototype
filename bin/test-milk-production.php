<?php
declare(strict_types=1);

use App\Core\Database;
use App\Services\MilkEligibilityService;
use App\Services\MilkProductionService;
use Dotenv\Dotenv;

$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
Dotenv::createImmutable($projectRoot)->safeLoad();
$appConfig = require $projectRoot . '/config/app.php';
date_default_timezone_set($appConfig['timezone']);
$pdo = (new Database(require $projectRoot . '/config/database.php'))->getConnection();
$eligibility = new MilkEligibilityService($pdo);
$service = new MilkProductionService($pdo, $eligibility);

$passed = 0;
$failed = 0;
$testFarmId = 0;
$testUserId = 0;
$animalIds = [];

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$message}\n";
    } else {
        $failed++;
        echo "[FAIL] {$message}\n";
    }
}

function expectException(callable $callback): bool
{
    try {
        $callback();
        return false;
    } catch (Throwable) {
        return true;
    }
}

try {
    $pdo->beginTransaction();
    $farmInsert = $pdo->prepare("INSERT INTO farms (name, country_code, currency_code, timezone, measurement_system)
        VALUES (:name, 'KE', 'KES', 'Africa/Nairobi', 'metric')");
    $farmInsert->execute(['name' => 'Milk Test Farm ' . bin2hex(random_bytes(4))]);
    $testFarmId = (int) $pdo->lastInsertId();

    $userInsert = $pdo->prepare("INSERT INTO users
        (farm_id, full_name, username, username_normalized, email, email_normalized,
         phone, phone_normalized, password_hash, status)
        VALUES (:farm_id, 'Milk Test User', :username, :username_normalized,
         :email, :email_normalized, :phone, :phone_normalized, 'test-hash', 'active')");
    $suffix = bin2hex(random_bytes(5));
    $userInsert->execute([
        'farm_id' => $testFarmId,
        'username' => 'milk_' . $suffix,
        'username_normalized' => 'milk_' . $suffix,
        'email' => 'milk_' . $suffix . '@example.test',
        'email_normalized' => 'milk_' . $suffix . '@example.test',
        'phone' => '+254700' . substr($suffix, 0, 6),
        'phone_normalized' => '+254700' . substr($suffix, 0, 6),
    ]);
    $testUserId = (int) $pdo->lastInsertId();
    $pdo->commit();

    $animalInsert = $pdo->prepare("INSERT INTO animals
        (farm_id, species_code, tag, tag_normalized, sex, lactation_status, lifecycle_status)
        VALUES (:farm_id, 'cattle', :tag, :tag_normalized, :sex, :lactation, :lifecycle)");
    $fixtures = [
        ['MILK-001', 'female', 'in_milk', 'active'],
        ['MILK-002', 'female', 'in_milk', 'active'],
        ['MILK-003', 'male', 'in_milk', 'active'],
        ['MILK-004', 'female', 'dry', 'active'],
        ['MILK-005', 'female', 'in_milk', 'sold'],
        ['MILK-006', 'female', 'in_milk', 'active'],
        ['MILK-007', 'female', 'in_milk', 'active'],
    ];
    foreach ($fixtures as [$tag, $sex, $lactation, $lifecycle]) {
        $animalInsert->execute([
            'farm_id' => $testFarmId,
            'tag' => $tag,
            'tag_normalized' => $tag,
            'sex' => $sex,
            'lactation' => $lactation,
            'lifecycle' => $lifecycle,
        ]);
        $animalIds[$tag] = (int) $pdo->lastInsertId();
    }

    $eligible = $eligibility->getEligibleAnimals($testFarmId);
    check(count($eligible) === 4, 'Eligibility includes only active female cattle marked in milk');

    $periods = $service->getPeriods($testFarmId);
    check(count($periods) === 3, 'Default morning, midday and evening periods are initialized per farm');

    $date = date('Y-m-d');
    $session = $service->createOrResumeDraft($testFarmId, $testUserId, $date, (int) $periods[0]['id']);
    check($session['status'] === 'draft' && count($session['entries']) === 4,
        'Draft session snapshots all and only eligible cows');

    $resumed = $service->createOrResumeDraft($testFarmId, $testUserId, $date, (int) $periods[0]['id']);
    check((int) $resumed['id'] === (int) $session['id'],
        'Repeated farm/date/period request resumes the existing session');

    $service->saveDraft($testFarmId, $testUserId, (int) $session['id'], [
        $animalIds['MILK-001'] => ['status' => 'recorded', 'quantity' => '0'],
        $animalIds['MILK-002'] => ['status' => 'not_milked'],
        $animalIds['MILK-006'] => ['status' => 'excluded'],
    ]);

    $saved = $service->getSession($testFarmId, (int) $session['id']);
    check((int) $saved['summary']['recorded_count'] === 1
        && (float) $saved['summary']['total_litres'] === 0.0,
        'Zero litres is preserved as a recorded quantity, not treated as blank');
    check((int) $saved['summary']['not_milked_count'] === 1
        && (int) $saved['summary']['excluded_count'] === 1
        && (int) $saved['summary']['pending_count'] === 1,
        'Not-milked, excluded and pending remain distinct from zero-litre production');

    $atomicRejected = expectException(function () use ($service, $testFarmId, $testUserId, $session, $animalIds): void {
        $service->saveDraft($testFarmId, $testUserId, (int) $session['id'], [
            $animalIds['MILK-001'] => ['status' => 'recorded', 'quantity' => '12.5'],
            999999999 => ['status' => 'recorded', 'quantity' => '4'],
        ]);
    });
    $afterRejected = $service->getSession($testFarmId, (int) $session['id']);
    $firstEntry = array_values(array_filter($afterRejected['entries'],
        static fn(array $entry): bool => (int) $entry['animal_id'] === $animalIds['MILK-001']))[0];
    check($atomicRejected && (float) $firstEntry['quantity_litres'] === 0.0,
        'Invalid animal entry rejects the entire save without partial updates');

    // Simulate a cow becoming eligible after the draft was first created.
    $animalInsert->execute([
        'farm_id' => $testFarmId,
        'tag' => 'MILK-008',
        'tag_normalized' => 'MILK-008',
        'sex' => 'female',
        'lactation' => 'in_milk',
        'lifecycle' => 'active',
    ]);
    $animalIds['MILK-008'] = (int) $pdo->lastInsertId();

    $refreshed = $service->refreshDraftRoster($testFarmId, (int) $session['id']);
    $newEntry = array_values(array_filter($refreshed['entries'],
        static fn(array $entry): bool => (int) $entry['animal_id'] === $animalIds['MILK-008']))[0] ?? null;
    $preservedEntry = array_values(array_filter($refreshed['entries'],
        static fn(array $entry): bool => (int) $entry['animal_id'] === $animalIds['MILK-001']))[0] ?? null;
    check(count($refreshed['entries']) === 5 && $newEntry !== null
        && $newEntry['entry_status'] === 'pending'
        && $preservedEntry !== null && (float) $preservedEntry['quantity_litres'] === 0.0,
        'Reopening a draft adds newly eligible cows while preserving existing entries');

    check(expectException(fn() => $service->completeSession($testFarmId, $testUserId, (int) $session['id'])),
        'A session with pending cows cannot be completed');

    // Quantity-first saves promote pending rows to recorded without requiring a status selection.
    $service->saveDraft($testFarmId, $testUserId, (int) $session['id'], [
        $animalIds['MILK-007'] => ['status' => 'pending', 'quantity' => '10'],
        $animalIds['MILK-008'] => ['status' => 'pending', 'quantity' => '8.25'],
    ]);
    $quantityFirst = $service->getSession($testFarmId, (int) $session['id']);
    $quantityFirstEntries = [];
    foreach ($quantityFirst['entries'] as $entry) {
        $quantityFirstEntries[(int) $entry['animal_id']] = $entry;
    }
    check($quantityFirstEntries[$animalIds['MILK-008']]['entry_status'] === 'recorded'
        && (float) $quantityFirstEntries[$animalIds['MILK-008']]['quantity_litres'] === 8.25,
        'Entering litres automatically records the cow even when submitted status was pending');

    $completed = $service->completeSession($testFarmId, $testUserId, (int) $session['id']);
    check($completed['status'] === 'committed'
        && (int) $completed['summary']['pending_count'] === 0
        && abs((float) $completed['summary']['total_litres'] - 18.25) < 0.001,
        'A resolved session can be completed and its recorded litres become official');
    check(expectException(fn() => $service->saveDraft($testFarmId, $testUserId, (int) $session['id'], [])),
        'Completed sessions cannot be edited through the draft workflow');

    // A later eligibility change must not mutate the completed session.
    $animalInsert->execute([
        'farm_id' => $testFarmId,
        'tag' => 'MILK-009',
        'tag_normalized' => 'MILK-009',
        'sex' => 'female',
        'lactation' => 'in_milk',
        'lifecycle' => 'active',
    ]);
    $animalIds['MILK-009'] = (int) $pdo->lastInsertId();
    $completedAgain = $service->refreshDraftRoster($testFarmId, (int) $session['id']);
    check(count($completedAgain['entries']) === 5,
        'Completed session rosters remain fixed when new cows become eligible');

    $discardDraft = $service->createOrResumeDraft($testFarmId, $testUserId, $date, (int) $periods[1]['id']);
    $service->saveDraft($testFarmId, $testUserId, (int) $discardDraft['id'], [
        $animalIds['MILK-001'] => ['status' => 'pending', 'quantity' => '3.5'],
    ]);
    $discarded = $service->discardDraft($testFarmId, $testUserId, (int) $discardDraft['id'], 'Created by mistake');
    $discardedRecent = array_values(array_filter(
        $service->getRecentSessions($testFarmId),
        static fn(array $item): bool => (int) $item['id'] === (int) $discardDraft['id']
    ))[0] ?? null;
    check($discarded['status'] === 'discarded'
        && $discarded['discard_reason'] === 'Created by mistake'
        && $discardedRecent === null,
        'Discarded drafts remain stored but are excluded from recent activity');
    $replacementDraft = $service->createOrResumeDraft(
        $testFarmId, $testUserId, $date, (int) $periods[1]['id']
    );
    check((int) $replacementDraft['id'] !== (int) $discardDraft['id']
        && $replacementDraft['status'] === 'draft',
        'A discarded session does not prevent a fresh draft for the same date and period');
    check(expectException(fn() => $service->saveDraft($testFarmId, $testUserId, (int) $discardDraft['id'], [])),
        'Discarded sessions cannot be edited');
    check(expectException(fn() => $service->discardDraft($testFarmId, $testUserId, (int) $session['id'])),
        'Completed sessions cannot be discarded');

    check(expectException(fn() => $service->getSession($testFarmId + 1000000, (int) $session['id'])),
        'A session cannot be read through another farm ID');
    check(expectException(fn() => $service->createOrResumeDraft(
        $testFarmId, $testUserId, date('Y-m-d', strtotime('+1 day')), (int) $periods[0]['id']
    )), 'Future recording dates are rejected');
    check(expectException(fn() => $service->createOrResumeDraft(
        $testFarmId, $testUserId, $date, 999999999
    )), 'A milking period from another farm or a nonexistent period is rejected');

    echo "\n--------------------------------------\n";
    echo "PASSED: {$passed}\nFAILED: {$failed}\n";
    echo $failed === 0 ? "RESULT: ALL CHECKS PASSED\n" : "RESULT: CHECKS FAILED\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failed++;
    echo '[ERROR] ' . $exception->getMessage() . "\n";
} finally {
    if ($testFarmId > 0) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE e FROM milk_session_entries e INNER JOIN milk_sessions s ON s.id = e.milk_session_id AND s.farm_id = e.farm_id WHERE e.farm_id = ?')->execute([$testFarmId]);
            $pdo->prepare('DELETE FROM milk_sessions WHERE farm_id = ?')->execute([$testFarmId]);
            $pdo->prepare('DELETE FROM farm_milking_periods WHERE farm_id = ?')->execute([$testFarmId]);
            $pdo->prepare('DELETE FROM animals WHERE farm_id = ?')->execute([$testFarmId]);
            if ($testUserId > 0) {
                $pdo->prepare('DELETE FROM users WHERE id = ? AND farm_id = ?')->execute([$testUserId, $testFarmId]);
            }
            $pdo->prepare('DELETE FROM farms WHERE id = ?')->execute([$testFarmId]);
            $pdo->commit();
        } catch (Throwable $cleanupException) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo '[CLEANUP WARNING] ' . $cleanupException->getMessage() . "\n";
        }
    }
}

exit($failed === 0 ? 0 : 1);
