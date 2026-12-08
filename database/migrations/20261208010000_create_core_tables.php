<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {

    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE farms (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

                name VARCHAR(150) NOT NULL,
                legal_name VARCHAR(150) NULL,

                country_code CHAR(2) NOT NULL DEFAULT 'KE',
                currency_code CHAR(3) NOT NULL DEFAULT 'KES',
                timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',

                measurement_system VARCHAR(20) NOT NULL DEFAULT 'metric',

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE users (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,

                full_name VARCHAR(150) NOT NULL,

                username VARCHAR(32) NOT NULL,
                username_normalized VARCHAR(32) NOT NULL,

                email VARCHAR(254) NOT NULL,
                email_normalized VARCHAR(254) NOT NULL,

                phone VARCHAR(32) NOT NULL,
                phone_normalized VARCHAR(32) NOT NULL,

                password_hash VARCHAR(255) NOT NULL,

                status VARCHAR(20) NOT NULL DEFAULT 'active',

                last_login_at DATETIME NULL,
                password_changed_at DATETIME NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                UNIQUE KEY uq_users_username (username_normalized),
                UNIQUE KEY uq_users_email (email_normalized),
                UNIQUE KEY uq_users_phone (phone_normalized),

                UNIQUE KEY uq_users_id_farm (id, farm_id),

                KEY idx_users_farm_status (farm_id, status),

                CONSTRAINT fk_users_farm
                    FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE roles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                farm_id BIGINT UNSIGNED NOT NULL,

                name VARCHAR(100) NOT NULL,
                slug VARCHAR(50) NOT NULL,
                description VARCHAR(255) NULL,

                is_system TINYINT(1) NOT NULL DEFAULT 0,
                is_assignable TINYINT(1) NOT NULL DEFAULT 1,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,

                UNIQUE KEY uq_roles_farm_slug (farm_id, slug),
                UNIQUE KEY uq_roles_id_farm (id, farm_id),

                CONSTRAINT fk_roles_farm
                    FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE permissions (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

                code VARCHAR(100) NOT NULL,
                name VARCHAR(150) NOT NULL,
                description VARCHAR(255) NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE KEY uq_permissions_code (code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE role_permissions (
                role_id BIGINT UNSIGNED NOT NULL,
                permission_id BIGINT UNSIGNED NOT NULL,
                farm_id BIGINT UNSIGNED NOT NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                PRIMARY KEY (role_id, permission_id),

                KEY idx_role_permissions_permission (permission_id),

                CONSTRAINT fk_role_permissions_role
                    FOREIGN KEY (role_id, farm_id)
                    REFERENCES roles(id, farm_id)
                    ON DELETE CASCADE,

                CONSTRAINT fk_role_permissions_permission
                    FOREIGN KEY (permission_id)
                    REFERENCES permissions(id)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE user_roles (
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                farm_id BIGINT UNSIGNED NOT NULL,

                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

                PRIMARY KEY (user_id, role_id),

                KEY idx_user_roles_role (role_id),

                CONSTRAINT fk_user_roles_user
                    FOREIGN KEY (user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE CASCADE,

                CONSTRAINT fk_user_roles_role
                    FOREIGN KEY (role_id, farm_id)
                    REFERENCES roles(id, farm_id)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS user_roles');
        $pdo->exec('DROP TABLE IF EXISTS role_permissions');
        $pdo->exec('DROP TABLE IF EXISTS permissions');
        $pdo->exec('DROP TABLE IF EXISTS roles');
        $pdo->exec('DROP TABLE IF EXISTS users');
        $pdo->exec('DROP TABLE IF EXISTS farms');
    }
};
