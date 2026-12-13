<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

final class MilkProductionService
{
    private const DEFAULT_PERIODS = [
        ['morning', 'Morning', 1],
        ['midday', 'Midday', 2],
        ['evening', 'Evening', 3],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly MilkEligibilityService $eligibility
    ) {
    }

    /** Create default periods lazily for farms created before/after this migration. */
    public function getPeriods(int $farmId): array
    {
        $this->assertIds($farmId);
        $insert = $this->pdo->prepare('INSERT IGNORE INTO farm_milking_periods
            (farm_id, code, name, sort_order, is_active)
            VALUES (:farm_id, :code, :name, :sort_order, 1)');

        foreach (self::DEFAULT_PERIODS as [$code, $name, $order]) {
            $insert->execute([
                'farm_id' => $farmId,
                'code' => $code,
                'name' => $name,
                'sort_order' => $order,
            ]);
        }

        $statement = $this->pdo->prepare('SELECT id, code, name, sort_order
            FROM farm_milking_periods
            WHERE farm_id = :farm_id AND is_active = 1
            ORDER BY sort_order, id');
        $statement->execute(['farm_id' => $farmId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Create a new draft or resume the existing non-discarded farm/date/period session. */
    public function createOrResumeDraft(
        int $farmId,
        int $userId,
        string $recordingDate,
        int $periodId
    ): array {
        $this->assertIds($farmId, $userId);
        $this->validateDate($recordingDate);
        if ($periodId <= 0) {
            throw new InvalidArgumentException('Choose a valid milking period.');
        }

        $periodCheck = $this->pdo->prepare('SELECT id FROM farm_milking_periods
            WHERE id = :period_id AND farm_id = :farm_id AND is_active = 1 LIMIT 1');
        $periodCheck->execute(['period_id' => $periodId, 'farm_id' => $farmId]);
        if (!$periodCheck->fetchColumn()) {
            throw new InvalidArgumentException('The selected milking period is unavailable.');
        }

        try {
            $this->pdo->beginTransaction();

            $existing = $this->findSessionId($farmId, $recordingDate, $periodId);
            if ($existing !== null) {
                $status = $this->lockSessionStatus($farmId, $existing);
                if ($status === 'draft') {
                    $this->syncDraftRosterInTransaction($farmId, $existing);
                }
                $this->pdo->commit();
                return $this->getSession($farmId, $existing);
            }

            $animals = $this->eligibility->getEligibleAnimals($farmId);
            if ($animals === []) {
                throw new InvalidArgumentException(
                    'There are no eligible cows marked as in milk. Update lactation status in the Livestock registry first.'
                );
            }

            $insert = $this->pdo->prepare("INSERT INTO milk_sessions
                (farm_id, milking_period_id, recording_date, status, created_by_user_id)
                VALUES (:farm_id, :period_id, :recording_date, 'draft', :user_id)");
            $insert->execute([
                'farm_id' => $farmId,
                'period_id' => $periodId,
                'recording_date' => $recordingDate,
                'user_id' => $userId,
            ]);
            $sessionId = (int) $this->pdo->lastInsertId();

            $this->insertEligibleEntries($farmId, $sessionId, $animals);

            $this->pdo->commit();
            return $this->getSession($farmId, $sessionId);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            // A concurrent request may have won the unique farm/date/period race.
            $existing = $this->findSessionId($farmId, $recordingDate, $periodId);
            if ($existing !== null) {
                $this->refreshDraftRoster($farmId, $existing);
                return $this->getSession($farmId, $existing);
            }
            throw $exception;
        }
    }

    /**
     * Add newly eligible cows to an open draft without changing existing entries.
     * Animals that are no longer currently eligible remain in the historical draft.
     */
    public function refreshDraftRoster(int $farmId, int $sessionId): array
    {
        $this->assertIds($farmId, $sessionId);
        try {
            $this->pdo->beginTransaction();
            $status = $this->lockSessionStatus($farmId, $sessionId);
            if ($status === 'draft') {
                $this->syncDraftRosterInTransaction($farmId, $sessionId);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $this->getSession($farmId, $sessionId);
    }

    public function getSession(int $farmId, int $sessionId): array
    {
        $this->assertIds($farmId, $sessionId);
        $statement = $this->pdo->prepare('SELECT s.id, s.recording_date, s.status,
                s.notes, s.created_at, s.committed_at, s.discarded_at, s.discard_reason,
                p.id AS period_id, p.code AS period_code, p.name AS period_name
            FROM milk_sessions s
            INNER JOIN farm_milking_periods p
                ON p.id = s.milking_period_id AND p.farm_id = s.farm_id
            WHERE s.id = :session_id AND s.farm_id = :farm_id LIMIT 1');
        $statement->execute(['session_id' => $sessionId, 'farm_id' => $farmId]);
        $session = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$session) {
            throw new InvalidArgumentException('Milk recording session not found.');
        }

        $entries = $this->pdo->prepare('SELECT id, animal_id, animal_tag_snapshot,
                entry_status, quantity_litres, notes
            FROM milk_session_entries
            WHERE milk_session_id = :session_id AND farm_id = :farm_id
            ORDER BY animal_tag_snapshot ASC, animal_id ASC');
        $entries->execute(['session_id' => $sessionId, 'farm_id' => $farmId]);
        $session['entries'] = $entries->fetchAll(PDO::FETCH_ASSOC);

        $summary = $this->pdo->prepare("SELECT COUNT(*) AS total_entries,
                COALESCE(SUM(entry_status = 'recorded'), 0) AS recorded_count,
                COALESCE(SUM(entry_status = 'pending'), 0) AS pending_count,
                COALESCE(SUM(entry_status = 'not_milked'), 0) AS not_milked_count,
                COALESCE(SUM(entry_status = 'excluded'), 0) AS excluded_count,
                COALESCE(SUM(CASE WHEN entry_status = 'recorded' THEN quantity_litres ELSE 0 END), 0) AS total_litres
            FROM milk_session_entries
            WHERE milk_session_id = :session_id AND farm_id = :farm_id");
        $summary->execute(['session_id' => $sessionId, 'farm_id' => $farmId]);
        $session['summary'] = $summary->fetch(PDO::FETCH_ASSOC) ?: [];

        return $session;
    }

    /** @return array<int, array<string,mixed>> */
    public function getRecentSessions(int $farmId, int $limit = 6): array
    {
        $this->assertIds($farmId);
        $limit = max(1, min(50, $limit));
        $statement = $this->pdo->prepare("SELECT s.id, s.recording_date, s.status,
                p.name AS period_name,
                COUNT(e.id) AS animal_count,
                COALESCE(SUM(CASE WHEN s.status <> 'discarded' AND e.entry_status = 'recorded' THEN e.quantity_litres ELSE 0 END), 0) AS total_litres
            FROM milk_sessions s
            INNER JOIN farm_milking_periods p
                ON p.id = s.milking_period_id AND p.farm_id = s.farm_id
            LEFT JOIN milk_session_entries e
                ON e.milk_session_id = s.id AND e.farm_id = s.farm_id
            WHERE s.farm_id = :farm_id AND s.status <> 'discarded'
            GROUP BY s.id, s.recording_date, s.status, p.name, p.sort_order
            ORDER BY s.recording_date DESC, p.sort_order DESC, s.id DESC
            LIMIT :limit");
        $statement->bindValue(':farm_id', $farmId, PDO::PARAM_INT);
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Return farm-scoped production totals for the dashboard.
     * Only completed sessions contribute; drafts and discarded sessions are ignored.
     */
    public function getProductionSummary(int $farmId): array
    {
        $this->assertIds($farmId);

        $farmStatement = $this->pdo->prepare(
            'SELECT timezone FROM farms WHERE id = :farm_id LIMIT 1'
        );
        $farmStatement->execute(['farm_id' => $farmId]);
        $timezoneName = $farmStatement->fetchColumn();

        if (!is_string($timezoneName) || $timezoneName === '') {
            throw new InvalidArgumentException('Farm timezone could not be determined.');
        }

        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('The farm timezone is invalid.', 0, $exception);
        }

        $today = (new DateTimeImmutable('now', $timezone))->format('Y-m-d');

        $statement = $this->pdo->prepare("SELECT
                COALESCE(SUM(
                    CASE
                        WHEN s.status = 'committed'
                         AND s.recording_date = :today
                         AND e.entry_status = 'recorded'
                        THEN e.quantity_litres ELSE 0
                    END
                ), 0) AS today_litres,
                COALESCE(SUM(
                    CASE
                        WHEN s.status = 'committed'
                         AND e.entry_status = 'recorded'
                        THEN e.quantity_litres ELSE 0
                    END
                ), 0) AS lifetime_litres,
                MIN(
                    CASE WHEN s.status = 'committed'
                         THEN s.recording_date ELSE NULL END
                ) AS first_completed_date
            FROM milk_sessions s
            LEFT JOIN milk_session_entries e
                ON e.milk_session_id = s.id
               AND e.farm_id = s.farm_id
            WHERE s.farm_id = :farm_id");

        $statement->execute([
            'today' => $today,
            'farm_id' => $farmId,
        ]);

        $summary = $statement->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'today_litres' => (string) ($summary['today_litres'] ?? '0.00'),
            'lifetime_litres' => (string) ($summary['lifetime_litres'] ?? '0.00'),
            'first_completed_date' => $summary['first_completed_date'] ?: null,
        ];
    }

    /** Save submitted entries. An omitted entry is deliberately left unchanged. */
    public function saveDraft(int $farmId, int $userId, int $sessionId, array $submittedEntries): array
    {
        $this->assertIds($farmId, $userId, $sessionId);
        if (count($submittedEntries) > 500) {
            throw new InvalidArgumentException('Too many milk entries were submitted.');
        }

        $allowed = ['pending', 'recorded', 'not_milked', 'excluded'];
        try {
            $this->pdo->beginTransaction();
            $status = $this->lockSessionStatus($farmId, $sessionId);
            if ($status !== 'draft') {
                throw new InvalidArgumentException('Only draft sessions can be edited.');
            }

            $lookup = $this->pdo->prepare('SELECT id FROM milk_session_entries
                WHERE milk_session_id = :session_id AND farm_id = :farm_id AND animal_id = :animal_id LIMIT 1');
            $update = $this->pdo->prepare('UPDATE milk_session_entries
                SET entry_status = :entry_status, quantity_litres = :quantity,
                    notes = :notes, recorded_by_user_id = :user_id,
                    recorded_at = CASE WHEN :is_recorded = 1 THEN CURRENT_TIMESTAMP ELSE NULL END
                WHERE id = :entry_id AND farm_id = :farm_id');

            foreach ($submittedEntries as $animalId => $entry) {
                $animalId = filter_var((string) $animalId, FILTER_VALIDATE_INT);
                if ($animalId === false || $animalId <= 0 || !is_array($entry)) {
                    throw new InvalidArgumentException('A submitted animal entry is invalid.');
                }

                $entryStatus = $entry['status'] ?? 'pending';
                if (!is_string($entryStatus) || !in_array($entryStatus, $allowed, true)) {
                    throw new InvalidArgumentException('Choose a valid recording status.');
                }

                $raw = $entry['quantity'] ?? null;
                if ($raw !== null && !is_string($raw) && !is_int($raw) && !is_float($raw)) {
                    throw new InvalidArgumentException('Enter a valid milk quantity.');
                }
                $raw = $raw === null ? '' : trim((string) $raw);

                // Quantity-first recording: a non-empty quantity is an explicit recording.
                if ($entryStatus === 'pending' && $raw !== '') {
                    $entryStatus = 'recorded';
                }
                // A blank quantity must never become an accidental zero-litre recording.
                if ($entryStatus === 'recorded' && $raw === '') {
                    $entryStatus = 'pending';
                }

                $quantity = null;
                if ($entryStatus === 'recorded') {
                    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw)) {
                        throw new InvalidArgumentException('Milk quantity must be a non-negative number with up to two decimal places.');
                    }
                    $quantity = $raw;
                }

                $notes = $entry['notes'] ?? null;
                if ($notes !== null && !is_string($notes)) {
                    throw new InvalidArgumentException('Enter valid entry notes.');
                }
                $notes = $notes !== null ? trim($notes) : null;
                if ($notes !== null && strlen($notes) > 500) {
                    throw new InvalidArgumentException('Entry notes cannot exceed 500 characters.');
                }
                if ($notes === '') {
                    $notes = null;
                }

                $lookup->execute([
                    'session_id' => $sessionId,
                    'farm_id' => $farmId,
                    'animal_id' => $animalId,
                ]);
                $entryId = $lookup->fetchColumn();
                if (!$entryId) {
                    throw new InvalidArgumentException('An animal does not belong to this recording session.');
                }

                $update->execute([
                    'entry_status' => $entryStatus,
                    'quantity' => $quantity,
                    'notes' => $notes,
                    'user_id' => $userId,
                    'is_recorded' => $entryStatus === 'recorded' ? 1 : 0,
                    'entry_id' => (int) $entryId,
                    'farm_id' => $farmId,
                ]);
            }

            $this->pdo->commit();
            return $this->getSession($farmId, $sessionId);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Mark a fully reviewed draft as the official production record. */
    public function completeSession(int $farmId, int $userId, int $sessionId): array
    {
        $this->assertIds($farmId, $userId, $sessionId);
        try {
            $this->pdo->beginTransaction();
            $status = $this->lockSessionStatus($farmId, $sessionId);
            if ($status !== 'draft') {
                throw new InvalidArgumentException('Only draft sessions can be completed.');
            }

            // Catch eligibility changes made since the draft was last opened.
            $this->syncDraftRosterInTransaction($farmId, $sessionId);

            $pending = $this->pdo->prepare("SELECT COUNT(*) FROM milk_session_entries
                WHERE milk_session_id = :session_id AND farm_id = :farm_id
                  AND entry_status = 'pending'");
            $pending->execute(['session_id' => $sessionId, 'farm_id' => $farmId]);
            if ((int) $pending->fetchColumn() > 0) {
                throw new InvalidArgumentException(
                    'Resolve every pending cow before completing this session. Enter a quantity or choose Not milked or Excluded.'
                );
            }

            $complete = $this->pdo->prepare("UPDATE milk_sessions
                SET status = 'committed', committed_by_user_id = :user_id,
                    committed_at = CURRENT_TIMESTAMP
                WHERE id = :session_id AND farm_id = :farm_id AND status = 'draft'");
            $complete->execute([
                'user_id' => $userId,
                'session_id' => $sessionId,
                'farm_id' => $farmId,
            ]);
            if ($complete->rowCount() !== 1) {
                throw new InvalidArgumentException('This session could not be completed. Refresh and try again.');
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $this->getSession($farmId, $sessionId);
    }

    /** Soft-discard a draft so it is retained for traceability but excluded from production. */
    public function discardDraft(int $farmId, int $userId, int $sessionId, ?string $reason = null): array
    {
        $this->assertIds($farmId, $userId, $sessionId);
        $reason = $reason !== null ? trim($reason) : null;
        if ($reason !== null && strlen($reason) > 500) {
            throw new InvalidArgumentException('The discard reason cannot exceed 500 characters.');
        }
        if ($reason === '') {
            $reason = null;
        }

        try {
            $this->pdo->beginTransaction();
            $status = $this->lockSessionStatus($farmId, $sessionId);
            if ($status !== 'draft') {
                throw new InvalidArgumentException('Only draft sessions can be discarded.');
            }

            $discard = $this->pdo->prepare("UPDATE milk_sessions
                SET status = 'discarded', discarded_by_user_id = :user_id,
                    discarded_at = CURRENT_TIMESTAMP, discard_reason = :reason
                WHERE id = :session_id AND farm_id = :farm_id AND status = 'draft'");
            $discard->execute([
                'user_id' => $userId,
                'reason' => $reason,
                'session_id' => $sessionId,
                'farm_id' => $farmId,
            ]);
            if ($discard->rowCount() !== 1) {
                throw new InvalidArgumentException('This draft could not be discarded. Refresh and try again.');
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $this->getSession($farmId, $sessionId);
    }

    private function lockSessionStatus(int $farmId, int $sessionId): string
    {
        $statement = $this->pdo->prepare('SELECT status FROM milk_sessions
            WHERE id = :session_id AND farm_id = :farm_id FOR UPDATE');
        $statement->execute(['session_id' => $sessionId, 'farm_id' => $farmId]);
        $status = $statement->fetchColumn();
        if (!is_string($status)) {
            throw new InvalidArgumentException('Milk recording session not found.');
        }
        return $status;
    }

    /** Must be called inside a transaction after the session row is locked. */
    private function syncDraftRosterInTransaction(int $farmId, int $sessionId): void
    {
        $animals = $this->eligibility->getEligibleAnimals($farmId);
        $this->insertEligibleEntries($farmId, $sessionId, $animals);
    }

    private function insertEligibleEntries(int $farmId, int $sessionId, array $animals): void
    {
        $insert = $this->pdo->prepare("INSERT IGNORE INTO milk_session_entries
            (farm_id, milk_session_id, animal_id, animal_tag_snapshot, entry_status)
            VALUES (:farm_id, :session_id, :animal_id, :tag, 'pending')");
        foreach ($animals as $animal) {
            $insert->execute([
                'farm_id' => $farmId,
                'session_id' => $sessionId,
                'animal_id' => (int) $animal['id'],
                'tag' => (string) $animal['tag'],
            ]);
        }
    }

    private function findSessionId(int $farmId, string $date, int $periodId): ?int
    {
        $statement = $this->pdo->prepare("SELECT id FROM milk_sessions
            WHERE farm_id = :farm_id AND recording_date = :recording_date
              AND milking_period_id = :period_id AND status <> 'discarded'
            ORDER BY CASE WHEN status = 'draft' THEN 0 ELSE 1 END, id DESC
            LIMIT 1");
        $statement->execute([
            'farm_id' => $farmId,
            'recording_date' => $date,
            'period_id' => $periodId,
        ]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function validateDate(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$parsed || $parsed->format('Y-m-d') !== $date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Enter a valid recording date.');
        }
        if ($parsed > new DateTimeImmutable('today')) {
            throw new InvalidArgumentException('A milk recording date cannot be in the future.');
        }
    }

    private function assertIds(int ...$ids): void
    {
        foreach ($ids as $id) {
            if ($id <= 0) {
                throw new InvalidArgumentException('Your session is invalid. Please sign in again.');
            }
        }
    }
}
