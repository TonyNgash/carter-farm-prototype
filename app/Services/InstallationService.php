<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

final class InstallationService
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    public function install(
        string $farmName,
        string $fullName,
        string $username,
        string $email,
        string $password
    ): array {
        $farmName = trim($farmName);
        $fullName = trim($fullName);
        $username = trim($username);
        $email = strtolower(trim($email));
        $usernameNormalized = strtolower($username);

        // Validate input.
        if ($farmName === '' || mb_strlen($farmName) > 150) {
            throw new RuntimeException('Invalid farm name.');
        }

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            throw new RuntimeException('Invalid full name.');
        }

        if (!preg_match('/^[a-zA-Z0-9_]{3,32}$/', $username)) {
            throw new RuntimeException(
                'Username must contain 3–32 letters, numbers or underscores.'
            );
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid email address.');
        }

        if (strlen($password) < 12) {
            throw new RuntimeException(
                'Password must contain at least 12 characters.'
            );
        }

        if (strlen($password) > 4096) {
            throw new RuntimeException('Password is too long.');
        }

        // Ensure the database has been migrated.
        $migrationTable = $this->pdo->query("
            SELECT COUNT(*)
            FROM sqlite_master
            WHERE type = 'table'
            AND name = 'schema_migrations'
        ")->fetchColumn();

        if ((int) $migrationTable !== 1) {
            throw new RuntimeException(
                'Database migrations have not been completed.'
            );
        }

        // Begin an immediate SQLite transaction to prevent
        // two simultaneous installation attempts.
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            // Ensure this installation has not already been initialized.
            $existingInstallation = $this->pdo->query("
                SELECT COUNT(*) FROM installations
            ")->fetchColumn();

            if ((int) $existingInstallation > 0) {
                throw new RuntimeException(
                    'This installation has already been initialized.'
                );
            }

            $existingFarm = $this->pdo->query("
                SELECT COUNT(*) FROM farms
            ")->fetchColumn();

            if ((int) $existingFarm > 0) {
                throw new RuntimeException(
                    'A farm already exists in this database.'
                );
            }

            $existingAdmin = $this->pdo->query("
                SELECT COUNT(*)
                FROM users
                WHERE is_primary_admin = 1
            ")->fetchColumn();

            if ((int) $existingAdmin > 0) {
                throw new RuntimeException(
                    'A primary administrator already exists.'
                );
            }

            $now = gmdate('Y-m-d H:i:s');

            // Generate a unique installation identifier.
            $uuidBytes = random_bytes(16);

            $uuidBytes[6] = chr(
                (ord($uuidBytes[6]) & 0x0f) | 0x40
            );

            $uuidBytes[8] = chr(
                (ord($uuidBytes[8]) & 0x3f) | 0x80
            );

            $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(
                bin2hex($uuidBytes),
                4
            ));

            // Create installation record.
            $statement = $this->pdo->prepare("
                INSERT INTO installations (
                    id,
                    installation_uuid,
                    status,
                    setup_completed_at,
                    created_at
                )
                VALUES (1, :uuid, 'pending', :now, :now)
            ");

            $statement->execute([
                'uuid' => $uuid,
                'now' => $now,
            ]);

            // Create the farm.
            $statement = $this->pdo->prepare("
                INSERT INTO farms (
                    installation_id,
                    name,
                    country_code,
                    currency_code,
                    timezone,
                    measurement_system,
                    created_at,
                    updated_at
                )
                VALUES (
                    1,
                    :name,
                    'KE',
                    'KES',
                    'Africa/Nairobi',
                    'metric',
                    :now,
                    :now
                )
            ");

            $statement->execute([
                'name' => $farmName,
                'now' => $now,
            ]);

            $farmId = (int) $this->pdo->lastInsertId();

            // Create system roles.
            $roleStatement = $this->pdo->prepare("
                INSERT INTO roles (
                    farm_id,
                    name,
                    slug,
                    description,
                    is_system,
                    is_assignable,
                    created_at,
                    updated_at
                )
                VALUES (
                    :farm_id,
                    :name,
                    :slug,
                    :description,
                    1,
                    :assignable,
                    :now,
                    :now
                )
            ");

            $roleStatement->execute([
                'farm_id' => $farmId,
                'name' => 'Farm Administrator',
                'slug' => 'farm_admin',
                'description' => 'Primary administrator of this farm.',
                'assignable' => 0,
                'now' => $now,
            ]);

            $adminRoleId = (int) $this->pdo->lastInsertId();

            $roleStatement->execute([
                'farm_id' => $farmId,
                'name' => 'Farm Staff',
                'slug' => 'farm_staff',
                'description' => 'Standard farm staff role.',
                'assignable' => 1,
                'now' => $now,
            ]);

            $staffRoleId = (int) $this->pdo->lastInsertId();

            // Give the administrator all currently registered permissions.
            $this->pdo->prepare("
                INSERT INTO role_permissions (role_id, permission_id)
                SELECT :role_id, id
                FROM permissions
            ")->execute([
                'role_id' => $adminRoleId,
            ]);

            // Give ordinary staff basic dashboard access initially.
            $this->pdo->prepare("
                INSERT INTO role_permissions (role_id, permission_id)
                SELECT :role_id, id
                FROM permissions
                WHERE code = 'dashboard.view'
            ")->execute([
                'role_id' => $staffRoleId,
            ]);

            // Create the primary administrator.
            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new RuntimeException(
                    'Unable to securely hash the password.'
                );
            }

            $statement = $this->pdo->prepare("
                INSERT INTO users (
                    farm_id,
                    full_name,
                    username,
                    username_normalized,
                    email,
                    email_normalized,
                    password_hash,
                    status,
                    is_primary_admin,
                    password_changed_at,
                    created_at,
                    updated_at
                )
                VALUES (
                    :farm_id,
                    :full_name,
                    :username,
                    :username_normalized,
                    :email,
                    :email_normalized,
                    :password_hash,
                    'active',
                    1,
                    :now,
                    :now,
                    :now
                )
            ");

            $statement->execute([
                'farm_id' => $farmId,
                'full_name' => $fullName,
                'username' => $username,
                'username_normalized' => $usernameNormalized,
                'email' => $email,
                'email_normalized' => $email,
                'password_hash' => $passwordHash,
                'now' => $now,
            ]);

            $userId = (int) $this->pdo->lastInsertId();

            // Assign the primary administrator role.
            $this->pdo->prepare("
                INSERT INTO user_roles (
                    user_id,
                    role_id,
                    farm_id,
                    created_at
                )
                VALUES (:user_id, :role_id, :farm_id, :now)
            ")->execute([
                'user_id' => $userId,
                'role_id' => $adminRoleId,
                'farm_id' => $farmId,
                'now' => $now,
            ]);

            // Complete installation setup.
            // Licence activation remains a separate operation.
            $this->pdo->prepare("
                UPDATE installations
                SET setup_completed_at = :now
                WHERE id = 1
            ")->execute([
                'now' => $now,
            ]);

            $this->pdo->exec('COMMIT');

            return [
                'installation_uuid' => $uuid,
                'farm_id' => $farmId,
                'user_id' => $userId,
            ];

        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            } else {
                // BEGIN IMMEDIATE is issued through exec().
                // Attempt rollback if the transaction is still active.
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (Throwable) {
                    // No active transaction remains.
                }
            }

            throw $exception;
        }
    }
}
