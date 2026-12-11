<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration
{
    public function up(PDO $pdo): void
    {
        /*
         * Farm-wide tag counters. The counter is shared across species so
         * changing a prefix never resets or reuses an animal number.
         */
        $pdo->exec("
            CREATE TABLE animal_tag_sequences (
                farm_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                prefix VARCHAR(12) NOT NULL,
                next_number BIGINT UNSIGNED NOT NULL DEFAULT 1,
                padding_length TINYINT UNSIGNED NOT NULL DEFAULT 3,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                CONSTRAINT fk_animal_tag_sequences_farm
                    FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        /*
         * Individually tracked animals. species_code is deliberately a
         * string so future modules can introduce other tracking models.
         */
        $pdo->exec("
            CREATE TABLE animals (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,

                species_code VARCHAR(30) NOT NULL DEFAULT 'cattle',
                tag VARCHAR(50) NOT NULL,
                tag_normalized VARCHAR(50) NOT NULL,
                name VARCHAR(100) NULL,

                sex VARCHAR(20) NOT NULL DEFAULT 'unknown',
                breed VARCHAR(100) NULL,
                date_of_birth DATE NULL,
                acquired_on DATE NULL,
                acquisition_type VARCHAR(30) NULL,

                lactation_status VARCHAR(20) NOT NULL DEFAULT 'unknown',
                lifecycle_status VARCHAR(20) NOT NULL DEFAULT 'active',

                mother_animal_id BIGINT UNSIGNED NULL,
                father_animal_id BIGINT UNSIGNED NULL,
                profile_photo_id BIGINT UNSIGNED NULL,

                notes TEXT NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                UNIQUE KEY uq_animals_id_farm (id, farm_id),
                UNIQUE KEY uq_animals_farm_tag (farm_id, tag_normalized),

                KEY idx_animals_farm_species_status
                    (farm_id, species_code, lifecycle_status),
                KEY idx_animals_farm_sex_lactation
                    (farm_id, sex, lactation_status),
                KEY idx_animals_mother (mother_animal_id, farm_id),
                KEY idx_animals_father (father_animal_id, farm_id),

                CONSTRAINT fk_animals_farm
                    FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animals_mother
                    FOREIGN KEY (mother_animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animals_father
                    FOREIGN KEY (father_animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        /*
         * Current and historical identifiers. Retired tags remain reserved
         * and therefore cannot accidentally be assigned to another animal.
         */
        $pdo->exec("
            CREATE TABLE animal_identifiers (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,
                animal_id BIGINT UNSIGNED NOT NULL,

                identifier_type VARCHAR(30) NOT NULL,
                identifier_value VARCHAR(100) NOT NULL,
                identifier_normalized VARCHAR(100) NOT NULL,

                is_current TINYINT(1) NOT NULL DEFAULT 1,
                issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                retired_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE KEY uq_animal_identifiers_farm_value
                    (farm_id, identifier_normalized),
                UNIQUE KEY uq_animal_identifiers_id_animal_farm
                    (id, animal_id, farm_id),
                KEY idx_animal_identifiers_animal
                    (animal_id, farm_id),

                CONSTRAINT fk_animal_identifiers_animal
                    FOREIGN KEY (animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        /*
         * Dated animal events. A calving event can later trigger creation
         * of an active colostrum_transition restriction in application code.
         */
        $pdo->exec("
            CREATE TABLE animal_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,
                animal_id BIGINT UNSIGNED NOT NULL,

                event_type VARCHAR(50) NOT NULL,
                event_date DATE NOT NULL,
                event_at DATETIME NULL,
                details JSON NULL,
                notes TEXT NULL,
                created_by_user_id BIGINT UNSIGNED NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE KEY uq_animal_events_id_animal_farm
                    (id, animal_id, farm_id),
                KEY idx_animal_events_animal_date
                    (animal_id, farm_id, event_date),
                KEY idx_animal_events_farm_type_date
                    (farm_id, event_type, event_date),

                CONSTRAINT fk_animal_events_animal
                    FOREIGN KEY (animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animal_events_user
                    FOREIGN KEY (created_by_user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        /*
         * Photo metadata only. The application will store image files outside
         * the public web root and serve them through an authorised route.
         */
        $pdo->exec("
            CREATE TABLE animal_photos (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,
                animal_id BIGINT UNSIGNED NOT NULL,

                storage_path VARCHAR(500) NOT NULL,
                original_filename VARCHAR(255) NULL,
                mime_type VARCHAR(100) NOT NULL,
                file_size_bytes BIGINT UNSIGNED NOT NULL,

                captured_at DATETIME NULL,
                uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                caption VARCHAR(500) NULL,
                category VARCHAR(50) NULL,

                uploaded_by_user_id BIGINT UNSIGNED NULL,

                UNIQUE KEY uq_animal_photos_id_animal_farm
                    (id, animal_id, farm_id),
                KEY idx_animal_photos_animal_capture
                    (animal_id, farm_id, captured_at),

                CONSTRAINT fk_animal_photos_animal
                    FOREIGN KEY (animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animal_photos_user
                    FOREIGN KEY (uploaded_by_user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        /*
         * The composite key guarantees a selected profile photo belongs to
         * the same animal and farm as the animal record.
         */
        $pdo->exec("
            ALTER TABLE animals
            ADD CONSTRAINT fk_animals_profile_photo
                FOREIGN KEY (profile_photo_id, id, farm_id)
                REFERENCES animal_photos(id, animal_id, farm_id)
                ON DELETE RESTRICT
        ");

        /*
         * Restrictions are separate from production quantity and lactation
         * state. Multiple simultaneous restrictions can coexist.
         */
        $pdo->exec("
            CREATE TABLE animal_milk_restrictions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,
                animal_id BIGINT UNSIGNED NOT NULL,

                restriction_code VARCHAR(50) NOT NULL,
                milk_handling VARCHAR(30) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',

                started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ended_at DATETIME NULL,

                source_event_id BIGINT UNSIGNED NULL,
                started_by_user_id BIGINT UNSIGNED NULL,
                ended_by_user_id BIGINT UNSIGNED NULL,

                start_note TEXT NULL,
                end_note TEXT NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                UNIQUE KEY uq_animal_milk_restrictions_id_animal_farm
                    (id, animal_id, farm_id),
                KEY idx_animal_milk_restrictions_active
                    (farm_id, animal_id, status),
                KEY idx_animal_milk_restrictions_code_status
                    (farm_id, restriction_code, status),

                CONSTRAINT fk_animal_milk_restrictions_animal
                    FOREIGN KEY (animal_id, farm_id)
                    REFERENCES animals(id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animal_milk_restrictions_event
                    FOREIGN KEY (source_event_id, animal_id, farm_id)
                    REFERENCES animal_events(id, animal_id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animal_milk_restrictions_started_by
                    FOREIGN KEY (started_by_user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE RESTRICT,

                CONSTRAINT fk_animal_milk_restrictions_ended_by
                    FOREIGN KEY (ended_by_user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $permissions = [
            ['livestock.view', 'View Livestock', 'View the farm animal register.'],
            ['livestock.create', 'Register Livestock', 'Register animals on the farm.'],
            ['livestock.update', 'Update Livestock', 'Edit animal details.'],
            ['livestock.manage_lifecycle', 'Manage Animal Lifecycle', 'Record lifecycle changes such as sale, death or transfer.'],
            ['livestock.archive', 'Archive Livestock', 'Archive animal records.'],
            ['milk.view', 'View Milk Production', 'View milk production records.'],
            ['milk.create', 'Record Milk Production', 'Create milk production records.'],
            ['milk.update', 'Update Milk Production', 'Correct milk production records.'],
            ['milk.void', 'Void Milk Production', 'Void committed milk production records.'],
        ];

        $insertPermission = $pdo->prepare("
            INSERT IGNORE INTO permissions (code, name, description)
            VALUES (:code, :name, :description)
        ");

        foreach ($permissions as [$code, $name, $description]) {
            $insertPermission->execute([
                'code' => $code,
                'name' => $name,
                'description' => $description,
            ]);
        }

        /* Grant the new permissions to every existing farm_admin role. */
        $pdo->exec("
            INSERT IGNORE INTO role_permissions (
                role_id,
                permission_id,
                farm_id
            )
            SELECT
                r.id,
                p.id,
                r.farm_id
            FROM roles r
            INNER JOIN permissions p
                ON p.code IN (
                    'livestock.view',
                    'livestock.create',
                    'livestock.update',
                    'livestock.manage_lifecycle',
                    'livestock.archive',
                    'milk.view',
                    'milk.create',
                    'milk.update',
                    'milk.void'
                )
            WHERE r.slug = 'farm_admin'
        ");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec("
            DELETE rp
            FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE p.code IN (
                'livestock.view',
                'livestock.create',
                'livestock.update',
                'livestock.manage_lifecycle',
                'livestock.archive',
                'milk.view',
                'milk.create',
                'milk.update',
                'milk.void'
            )
        ");

        $pdo->exec("
            DELETE FROM permissions
            WHERE code IN (
                'livestock.view',
                'livestock.create',
                'livestock.update',
                'livestock.manage_lifecycle',
                'livestock.archive',
                'milk.view',
                'milk.create',
                'milk.update',
                'milk.void'
            )
        ");

        $pdo->exec('DROP TABLE IF EXISTS animal_milk_restrictions');
        $pdo->exec('DROP TABLE IF EXISTS animal_events');
        $pdo->exec('DROP TABLE IF EXISTS animal_identifiers');

        /* Break the animals <-> animal_photos foreign-key cycle first. */
        $pdo->exec("
            ALTER TABLE animals
            DROP FOREIGN KEY fk_animals_profile_photo
        ");

        $pdo->exec('DROP TABLE IF EXISTS animal_photos');
        $pdo->exec('DROP TABLE IF EXISTS animals');
        $pdo->exec('DROP TABLE IF EXISTS animal_tag_sequences');
    }
};
