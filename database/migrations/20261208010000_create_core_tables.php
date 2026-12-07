<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {

    public function up(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE installations (
                id INTEGER PRIMARY KEY CHECK (id = 1),

                installation_uuid TEXT NOT NULL UNIQUE,

                status TEXT NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'active', 'suspended')),

                setup_completed_at TEXT NULL,
                activated_at TEXT NULL,
                license_expires_at TEXT NULL,

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE farms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,

                installation_id INTEGER NOT NULL UNIQUE,

                name TEXT NOT NULL,
                legal_name TEXT NULL,

                country_code TEXT NOT NULL DEFAULT 'KE',
                currency_code TEXT NOT NULL DEFAULT 'KES',

                timezone TEXT NOT NULL DEFAULT 'Africa/Nairobi',

                measurement_system TEXT NOT NULL DEFAULT 'metric'
                    CHECK (measurement_system IN ('metric', 'imperial')),

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

                FOREIGN KEY (installation_id)
                    REFERENCES installations(id)
                    ON DELETE RESTRICT
            )
        ");

        $pdo->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,

                farm_id INTEGER NOT NULL,

                full_name TEXT NOT NULL,

                username TEXT NOT NULL,
                username_normalized TEXT NOT NULL,

                email TEXT NOT NULL,
                email_normalized TEXT NOT NULL,

                password_hash TEXT NOT NULL,

                status TEXT NOT NULL DEFAULT 'active'
                    CHECK (status IN ('active', 'disabled')),

                is_primary_admin INTEGER NOT NULL DEFAULT 0
                    CHECK (is_primary_admin IN (0, 1)),

                last_login_at TEXT NULL,
                password_changed_at TEXT NULL,

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE (farm_id, username_normalized),
                UNIQUE (farm_id, email_normalized),
                UNIQUE (id, farm_id),

                FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT
            )
        ");

        // At most one primary administrator per farm.
        $pdo->exec("
            CREATE UNIQUE INDEX idx_users_single_primary_admin
            ON users(farm_id)
            WHERE is_primary_admin = 1
        ");

        $pdo->exec("
            CREATE TABLE roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,

                farm_id INTEGER NOT NULL,

                name TEXT NOT NULL,
                slug TEXT NOT NULL,
                description TEXT NULL,

                is_system INTEGER NOT NULL DEFAULT 0
                    CHECK (is_system IN (0, 1)),

                is_assignable INTEGER NOT NULL DEFAULT 1
                    CHECK (is_assignable IN (0, 1)),

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE (farm_id, slug),
                UNIQUE (id, farm_id),

                FOREIGN KEY (farm_id)
                    REFERENCES farms(id)
                    ON DELETE RESTRICT
            )
        ");

        $pdo->exec("
            CREATE TABLE permissions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,

                code TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT NULL,

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE role_permissions (
                role_id INTEGER NOT NULL,
                permission_id INTEGER NOT NULL,

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

                PRIMARY KEY (role_id, permission_id),

                FOREIGN KEY (role_id)
                    REFERENCES roles(id)
                    ON DELETE CASCADE,

                FOREIGN KEY (permission_id)
                    REFERENCES permissions(id)
                    ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE TABLE user_roles (
                user_id INTEGER NOT NULL,
                role_id INTEGER NOT NULL,
                farm_id INTEGER NOT NULL,

                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,

                PRIMARY KEY (user_id, role_id),

                FOREIGN KEY (user_id, farm_id)
                    REFERENCES users(id, farm_id)
                    ON DELETE CASCADE,

                FOREIGN KEY (role_id, farm_id)
                    REFERENCES roles(id, farm_id)
                    ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE INDEX idx_users_farm_status
            ON users(farm_id, status)
        ");

        $pdo->exec("
            CREATE INDEX idx_user_roles_role
            ON user_roles(role_id)
        ");

        $pdo->exec("
            CREATE INDEX idx_role_permissions_permission
            ON role_permissions(permission_id)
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
        $pdo->exec('DROP TABLE IF EXISTS installations');
    }
};
