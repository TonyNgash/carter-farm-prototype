<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE farm_milking_periods (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            farm_id BIGINT UNSIGNED NOT NULL,
            code VARCHAR(30) NOT NULL,
            name VARCHAR(60) NOT NULL,
            sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_farm_milking_period_code (farm_id, code),
            UNIQUE KEY uq_farm_milking_period_id (id, farm_id),
            KEY idx_farm_milking_period_active (farm_id, is_active, sort_order),
            CONSTRAINT fk_farm_milking_period_farm FOREIGN KEY (farm_id)
                REFERENCES farms(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE milk_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            farm_id BIGINT UNSIGNED NOT NULL,
            milking_period_id BIGINT UNSIGNED NOT NULL,
            recording_date DATE NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            notes TEXT NULL,
            created_by_user_id BIGINT UNSIGNED NOT NULL,
            committed_by_user_id BIGINT UNSIGNED NULL,
            committed_at DATETIME NULL,
            voided_by_user_id BIGINT UNSIGNED NULL,
            voided_at DATETIME NULL,
            void_reason VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_milk_session_id_farm (id, farm_id),
            UNIQUE KEY uq_milk_session_farm_date_period (farm_id, recording_date, milking_period_id),
            KEY idx_milk_sessions_farm_date (farm_id, recording_date, status),
            CONSTRAINT fk_milk_session_farm FOREIGN KEY (farm_id)
                REFERENCES farms(id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_session_period FOREIGN KEY (milking_period_id, farm_id)
                REFERENCES farm_milking_periods(id, farm_id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_session_creator FOREIGN KEY (created_by_user_id, farm_id)
                REFERENCES users(id, farm_id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_session_committer FOREIGN KEY (committed_by_user_id, farm_id)
                REFERENCES users(id, farm_id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_session_voider FOREIGN KEY (voided_by_user_id, farm_id)
                REFERENCES users(id, farm_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE milk_session_entries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            farm_id BIGINT UNSIGNED NOT NULL,
            milk_session_id BIGINT UNSIGNED NOT NULL,
            animal_id BIGINT UNSIGNED NOT NULL,
            animal_tag_snapshot VARCHAR(50) NOT NULL,
            entry_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            quantity_litres DECIMAL(10,2) NULL,
            notes VARCHAR(500) NULL,
            recorded_by_user_id BIGINT UNSIGNED NULL,
            recorded_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_milk_session_animal (milk_session_id, animal_id),
            UNIQUE KEY uq_milk_entry_id_farm (id, farm_id),
            KEY idx_milk_entries_farm_animal (farm_id, animal_id),
            KEY idx_milk_entries_session_status (milk_session_id, entry_status),
            CONSTRAINT fk_milk_entry_session FOREIGN KEY (milk_session_id, farm_id)
                REFERENCES milk_sessions(id, farm_id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_entry_animal FOREIGN KEY (animal_id, farm_id)
                REFERENCES animals(id, farm_id) ON DELETE RESTRICT,
            CONSTRAINT fk_milk_entry_recorder FOREIGN KEY (recorded_by_user_id, farm_id)
                REFERENCES users(id, farm_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS milk_session_entries');
        $pdo->exec('DROP TABLE IF EXISTS milk_sessions');
        $pdo->exec('DROP TABLE IF EXISTS farm_milking_periods');
    }
};
