<?php
declare(strict_types=1);

namespace App\Services;

use App\Exceptions\RegistrationException;
use PDO;
use Throwable;

final class LivestockService
{
    private const MAX_BATCH_SIZE = 500;

    private const ALLOWED_SEXES = [
        'female',
        'male',
        'unknown',
    ];

    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * Return the current registration defaults for a farm.
     */
    public function getRegistrationDefaults(int $farmId): array
    {
        if ($farmId <= 0) {
            throw new RegistrationException('Invalid farm.');
        }

        $farmStatement = $this->pdo->prepare(
            'SELECT name FROM farms WHERE id = :farm_id LIMIT 1'
        );

        $farmStatement->execute(['farm_id' => $farmId]);

        $farmName = $farmStatement->fetchColumn();

        if (!is_string($farmName) || $farmName === '') {
            throw new RegistrationException('Farm not found.');
        }

        $statement = $this->pdo->prepare(
            'SELECT prefix, next_number, padding_length
             FROM animal_tag_sequences
             WHERE farm_id = :farm_id
             LIMIT 1'
        );

        $statement->execute(['farm_id' => $farmId]);

        $sequence = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$sequence) {
            return [
                'prefix' => $this->derivePrefix($farmName),
                'next_number' => 1,
                'padding_length' => 3,
            ];
        }

        return [
            'prefix' => $sequence['prefix'],
            'next_number' => (int) $sequence['next_number'],
            'padding_length' => (int) $sequence['padding_length'],
        ];
    }

    /**
     * Register a batch of cattle atomically.
     *
     * The farm and user IDs must come from the authenticated session.
     */
    public function registerBulk(
        int $farmId,
        int $userId,
        array $data
    ): array {
        if ($farmId <= 0 || $userId <= 0) {
            throw new RegistrationException(
                'Your session is invalid. Please sign in again.'
            );
        }

        $errors = [];

        $quantity = filter_var(
            $data['quantity'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $quantity === false
            || $quantity < 1
            || $quantity > self::MAX_BATCH_SIZE
        ) {
            $errors['quantity'] =
                'Enter a quantity between 1 and 500.';
        }

        $sex = $data['sex'] ?? 'unknown';

        if (
            !is_string($sex)
            || !in_array($sex, self::ALLOWED_SEXES, true)
        ) {
            $errors['sex'] = 'Select a valid sex.';
        }

        $breed = $data['breed'] ?? '';

        if (!is_string($breed)) {
            $errors['breed'] = 'Enter a valid breed.';
        } else {
            $breed = trim($breed);

            if (strlen($breed) > 100) {
                $errors['breed'] =
                    'Breed cannot exceed 100 characters.';
            }
        }

        $prefix = $data['prefix'] ?? '';

        if (!is_string($prefix)) {
            $errors['prefix'] = 'Enter a valid tag prefix.';
        } else {
            $prefix = strtoupper(trim($prefix));

            if (
                $prefix === ''
                || strlen($prefix) > 12
                || !preg_match('/^[A-Z0-9-]+$/', $prefix)
            ) {
                $errors['prefix'] =
                    'Use 1–12 letters, numbers or hyphens.';
            }
        }

        if ($errors !== []) {
            throw new RegistrationException(
                'Please correct the highlighted fields.',
                $errors
            );
        }

        $breed = $breed === '' ? null : $breed;

        try {
            $this->pdo->beginTransaction();

            // Confirm the farm exists and derive its initial prefix.
            $farmStatement = $this->pdo->prepare(
                'SELECT name FROM farms WHERE id = :farm_id LIMIT 1'
            );

            $farmStatement->execute(['farm_id' => $farmId]);

            $farmName = $farmStatement->fetchColumn();

            if (!is_string($farmName) || $farmName === '') {
                throw new RegistrationException('Farm not found.');
            }

            $defaultPrefix = $this->derivePrefix($farmName);

            /*
             * Create the sequence row if this is the farm's first
             * livestock registration. INSERT IGNORE preserves an
             * existing counter and prefix.
             */
            $insertSequence = $this->pdo->prepare(
                'INSERT IGNORE INTO animal_tag_sequences
                    (farm_id, prefix, next_number, padding_length)
                 VALUES
                    (:farm_id, :prefix, 1, 3)'
            );

            $insertSequence->execute([
                'farm_id' => $farmId,
                'prefix' => $defaultPrefix,
            ]);

            // Lock this farm's counter for the duration of the transaction.
            $sequenceStatement = $this->pdo->prepare(
                'SELECT prefix, next_number, padding_length
                 FROM animal_tag_sequences
                 WHERE farm_id = :farm_id
                 FOR UPDATE'
            );

            $sequenceStatement->execute(['farm_id' => $farmId]);

            $sequence = $sequenceStatement->fetch(PDO::FETCH_ASSOC);

            if (!$sequence) {
                throw new \RuntimeException(
                    'Unable to initialize the farm tag sequence.'
                );
            }

            $startNumber = (int) $sequence['next_number'];
            $paddingLength = (int) $sequence['padding_length'];

            // Changing the prefix must never reset the number.
            $updatePrefix = $this->pdo->prepare(
                'UPDATE animal_tag_sequences
                 SET prefix = :prefix
                 WHERE farm_id = :farm_id'
            );

            $updatePrefix->execute([
                'prefix' => $prefix,
                'farm_id' => $farmId,
            ]);

            $animalStatement = $this->pdo->prepare(
                'INSERT INTO animals (
                    farm_id,
                    species_code,
                    tag,
                    tag_normalized,
                    sex,
                    breed,
                    lactation_status,
                    lifecycle_status
                ) VALUES (
                    :farm_id,
                    :species_code,
                    :tag,
                    :tag_normalized,
                    :sex,
                    :breed,
                    :lactation_status,
                    :lifecycle_status
                )'
            );

            $identifierStatement = $this->pdo->prepare(
                'INSERT INTO animal_identifiers (
                    farm_id,
                    animal_id,
                    identifier_type,
                    identifier_value,
                    identifier_normalized,
                    is_current
                ) VALUES (
                    :farm_id,
                    :animal_id,
                    :identifier_type,
                    :identifier_value,
                    :identifier_normalized,
                    1
                )'
            );

            $firstTag = null;
            $lastTag = null;

            for ($i = 0; $i < $quantity; $i++) {
                $number = $startNumber + $i;

                $tag = $prefix . '-' . str_pad(
                    (string) $number,
                    $paddingLength,
                    '0',
                    STR_PAD_LEFT
                );

                $normalizedTag = strtoupper($tag);

                $animalStatement->execute([
                    'farm_id' => $farmId,
                    'species_code' => 'cattle',
                    'tag' => $tag,
                    'tag_normalized' => $normalizedTag,
                    'sex' => $sex,
                    'breed' => $breed,
                    'lactation_status' => 'unknown',
                    'lifecycle_status' => 'active',
                ]);

                $animalId = (int) $this->pdo->lastInsertId();

                $identifierStatement->execute([
                    'farm_id' => $farmId,
                    'animal_id' => $animalId,
                    'identifier_type' => 'farm_tag',
                    'identifier_value' => $tag,
                    'identifier_normalized' => $normalizedTag,
                ]);

                $firstTag ??= $tag;
                $lastTag = $tag;
            }

            // Advance the counter only after every record was inserted.
            $nextNumber = $startNumber + $quantity;

            $counterStatement = $this->pdo->prepare(
                'UPDATE animal_tag_sequences
                 SET next_number = :next_number
                 WHERE farm_id = :farm_id'
            );

            $counterStatement->execute([
                'next_number' => $nextNumber,
                'farm_id' => $farmId,
            ]);

            $this->pdo->commit();

            return [
                'quantity' => $quantity,
                'first_tag' => $firstTag,
                'last_tag' => $lastTag,
                'prefix' => $prefix,
                'next_number' => $nextNumber,
            ];

        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($exception instanceof RegistrationException) {
                throw $exception;
            }

            throw new RegistrationException(
                'We could not complete livestock registration. '
                . 'No animals were added. Please try again.'
            );
        }
    }


    /**
     * Return farm-wide cattle summary figures for the registry.
     */
    public function getRegistrySummary(int $farmId): array
    {
        if ($farmId <= 0) {
            throw new RegistrationException('Invalid farm.');
        }

        $statement = $this->pdo->prepare("
            SELECT
                COUNT(*) AS total,
                COALESCE(SUM(
                    CASE WHEN lifecycle_status = 'active' THEN 1 ELSE 0 END
                ), 0) AS active,
                COALESCE(SUM(
                    CASE WHEN sex = 'female' THEN 1 ELSE 0 END
                ), 0) AS female,
                COALESCE(SUM(
                    CASE WHEN sex = 'male' THEN 1 ELSE 0 END
                ), 0) AS male
            FROM animals
            WHERE farm_id = :farm_id
              AND species_code = 'cattle'
        ");

        $statement->execute(['farm_id' => $farmId]);

        $summary = $statement->fetch(PDO::FETCH_ASSOC);

        return [
            'total' => (int) ($summary['total'] ?? 0),
            'active' => (int) ($summary['active'] ?? 0),
            'female' => (int) ($summary['female'] ?? 0),
            'male' => (int) ($summary['male'] ?? 0),
        ];
    }

    /**
     * Return lifecycle statuses currently used by this farm's cattle.
     */
    public function getLifecycleStatuses(int $farmId): array
    {
        if ($farmId <= 0) {
            throw new RegistrationException('Invalid farm.');
        }

        $statement = $this->pdo->prepare("
            SELECT DISTINCT lifecycle_status
            FROM animals
            WHERE farm_id = :farm_id
              AND species_code = 'cattle'
            ORDER BY lifecycle_status ASC
        ");

        $statement->execute(['farm_id' => $farmId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Return a filtered, paginated cattle registry for one farm.
     */
    public function getRegistryAnimals(
        int $farmId,
        array $filters = [],
        int $page = 1,
        int $perPage = 20
    ): array {
        if ($farmId <= 0) {
            throw new RegistrationException('Invalid farm.');
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $conditions = [
            'farm_id = :farm_id',
            "species_code = 'cattle'",
        ];

        $parameters = [
            'farm_id' => $farmId,
        ];

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $conditions[] = "(
                tag LIKE :search_tag
                OR name LIKE :search_name
                OR breed LIKE :search_breed
            )";

            $searchTerm = '%' . $search . '%';

            $parameters['search_tag'] = $searchTerm;
            $parameters['search_name'] = $searchTerm;
            $parameters['search_breed'] = $searchTerm;
        }

        $sex = $filters['sex'] ?? '';

        if (in_array($sex, ['female', 'male', 'unknown'], true)) {
            $conditions[] = 'sex = :sex';
            $parameters['sex'] = $sex;
        }

        $status = $filters['status'] ?? '';

        if (is_string($status) && $status !== '') {
            $conditions[] = 'lifecycle_status = :lifecycle_status';
            $parameters['lifecycle_status'] = $status;
        }

        $lactationStatus = $filters['lactation_status'] ?? '';

        if (in_array($lactationStatus, ['unknown', 'in_milk', 'dry', 'not_lactating'], true)) {
            $conditions[] = 'lactation_status = :lactation_status';
            $parameters['lactation_status'] = $lactationStatus;
        }

        $where = implode(' AND ', $conditions);

        // Count the filtered records before retrieving the current page.
        $countStatement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM animals
            WHERE {$where}
        ");

        $countStatement->execute($parameters);

        $total = (int) $countStatement->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);

        $offset = ($page - 1) * $perPage;

        $statement = $this->pdo->prepare("
            SELECT
                id,
                tag,
                name,
                sex,
                breed,
                date_of_birth,
                lactation_status,
                lifecycle_status,
                created_at
            FROM animals
            WHERE {$where}
            ORDER BY tag_normalized ASC, id ASC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value);
        }

        $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);

        $statement->execute();

        $animals = $statement->fetchAll(PDO::FETCH_ASSOC);

        return [
            'animals' => $animals,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'from' => $total > 0 ? $offset + 1 : 0,
            'to' => min($offset + $perPage, $total),
        ];
    }


    /**
     * Update lactation status for a selected group of active female cattle.
     * Every actual status change is recorded as an animal event.
     *
     * The selected IDs are always resolved inside the supplied farm. The
     * operation is atomic: an invalid or ineligible animal rejects the batch.
     */
    public function updateBulkLactationStatus(
        int $farmId,
        int $userId,
        array $animalIds,
        string $status,
        string $eventDate,
        ?string $notes = null
    ): array {
        $allowedStatuses = [
            'unknown',
            'in_milk',
            'dry',
            'not_lactating',
        ];

        if ($farmId <= 0 || $userId <= 0) {
            throw new RegistrationException(
                'Your session is invalid. Please sign in again.'
            );
        }

        if (!in_array($status, $allowedStatuses, true)) {
            throw new RegistrationException(
                'Select a valid lactation status.'
            );
        }

        if (!is_array($animalIds) || $animalIds === [] || count($animalIds) > 100) {
            throw new RegistrationException(
                'Select between 1 and 100 cattle.'
            );
        }

        $normalizedIds = [];

        foreach ($animalIds as $animalId) {
            $validatedId = filter_var($animalId, FILTER_VALIDATE_INT);

            if ($validatedId === false || $validatedId <= 0) {
                throw new RegistrationException(
                    'The selected cattle list is invalid. Refresh the page and try again.'
                );
            }

            $normalizedIds[] = (int) $validatedId;
        }

        $normalizedIds = array_values(array_unique($normalizedIds));

        if (count($normalizedIds) !== count($animalIds)) {
            throw new RegistrationException(
                'The selected cattle list contains duplicate records. Please refresh and try again.'
            );
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $eventDate);
        $dateErrors = \DateTimeImmutable::getLastErrors();

        if (
            !$date
            || $date->format('Y-m-d') !== $eventDate
            || ($dateErrors !== false && (
                $dateErrors['warning_count'] > 0
                || $dateErrors['error_count'] > 0
            ))
        ) {
            throw new RegistrationException(
                'Enter a valid effective date.'
            );
        }

        $today = new \DateTimeImmutable('today');

        if ($date > $today) {
            throw new RegistrationException(
                'The effective date cannot be in the future.'
            );
        }

        $notes = $notes !== null ? trim($notes) : null;

        if ($notes !== null && strlen($notes) > 1000) {
            throw new RegistrationException(
                'Notes cannot exceed 1,000 characters.'
            );
        }

        if ($notes === '') {
            $notes = null;
        }

        $placeholders = implode(',', array_fill(0, count($normalizedIds), '?'));

        try {
            $this->pdo->beginTransaction();

            $selectSql = "
                SELECT id, tag, lactation_status
                FROM animals
                WHERE farm_id = ?
                  AND species_code = 'cattle'
                  AND sex = 'female'
                  AND lifecycle_status = 'active'
                  AND id IN ({$placeholders})
                ORDER BY id ASC
                FOR UPDATE
            ";

            $select = $this->pdo->prepare($selectSql);
            $select->execute(array_merge([$farmId], $normalizedIds));
            $animals = $select->fetchAll(PDO::FETCH_ASSOC);

            if (count($animals) !== count($normalizedIds)) {
                throw new RegistrationException(
                    'One or more selected records are unavailable or cannot have a lactation status changed. No records were updated.'
                );
            }

            $update = $this->pdo->prepare(
                'UPDATE animals
                 SET lactation_status = :status
                 WHERE id = :animal_id
                   AND farm_id = :farm_id'
            );

            $insertEvent = $this->pdo->prepare(
                'INSERT INTO animal_events (
                    farm_id,
                    animal_id,
                    event_type,
                    event_date,
                    details,
                    notes,
                    created_by_user_id
                 ) VALUES (
                    :farm_id,
                    :animal_id,
                    :event_type,
                    :event_date,
                    :details,
                    :notes,
                    :user_id
                 )'
            );

            $updated = 0;
            $unchanged = 0;
            $updatedTags = [];

            foreach ($animals as $animal) {
                $previousStatus = (string) $animal['lactation_status'];

                if ($previousStatus === $status) {
                    $unchanged++;
                    continue;
                }

                $animalId = (int) $animal['id'];

                $update->execute([
                    'status' => $status,
                    'animal_id' => $animalId,
                    'farm_id' => $farmId,
                ]);

                $eventType = $status === 'dry'
                    ? 'dry_off'
                    : 'lactation_status_changed';

                $details = json_encode([
                    'previous_status' => $previousStatus,
                    'new_status' => $status,
                ], JSON_THROW_ON_ERROR);

                $insertEvent->execute([
                    'farm_id' => $farmId,
                    'animal_id' => $animalId,
                    'event_type' => $eventType,
                    'event_date' => $eventDate,
                    'details' => $details,
                    'notes' => $notes,
                    'user_id' => $userId,
                ]);

                $updated++;
                $updatedTags[] = $animal['tag'];
            }

            $this->pdo->commit();

            return [
                'requested' => count($normalizedIds),
                'updated' => $updated,
                'unchanged' => $unchanged,
                'status' => $status,
                'event_date' => $eventDate,
                'updated_tags' => $updatedTags,
            ];

        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($exception instanceof RegistrationException) {
                throw $exception;
            }

            throw new RegistrationException(
                'We could not update the selected cattle. No records were changed.'
            );
        }
    }


    /**
     * Generate a short prefix from a farm name.
     */
    private function derivePrefix(string $farmName): string
    {
        $words = preg_split(
            '/\s+/',
            trim($farmName),
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        if (!$words) {
            return 'CF';
        }

        if (count($words) === 1) {
            $prefix = strtoupper(substr($words[0], 0, 2));
        } else {
            $prefix = '';

            foreach ($words as $word) {
                $prefix .= strtoupper(substr($word, 0, 1));

                if (strlen($prefix) >= 12) {
                    break;
                }
            }
        }

        $prefix = preg_replace('/[^A-Z0-9]/', '', $prefix);

        return $prefix !== '' ? substr($prefix, 0, 12) : 'CF';
    }
}
