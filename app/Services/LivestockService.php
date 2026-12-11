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
