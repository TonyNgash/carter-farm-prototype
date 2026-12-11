<?php
declare(strict_types=1);

namespace App\Services;

use App\Exceptions\RegistrationException;
use PDO;
use PDOException;
use Throwable;

final class RegistrationService
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * Register a new farm and its first administrator.
     *
     * Required data:
     * farm_name, full_name, username, email, phone, password
     */
    public function register(array $data): array
    {
        $data = $this->validateAndNormalize($data);

        try {
            $this->pdo->beginTransaction();

            $this->assertAccountDetailsAvailable($data);

            /*
             * Create the farm.
             */
            $statement = $this->pdo->prepare("
                INSERT INTO farms (
                    name,
                    country_code,
                    currency_code,
                    timezone,
                    measurement_system
                ) VALUES (
                    :name,
                    'KE',
                    'KES',
                    'Africa/Nairobi',
                    'metric'
                )
            ");

            $statement->execute([
                'name' => $data['farm_name'],
            ]);

            $farmId = (int) $this->pdo->lastInsertId();

            /*
             * Create the first farm administrator.
             */
            $passwordHash = password_hash(
                $data['password'],
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new \RuntimeException(
                    'Password hashing failed.'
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
                    phone,
                    phone_normalized,
                    password_hash,
                    status,
                    password_changed_at
                ) VALUES (
                    :farm_id,
                    :full_name,
                    :username,
                    :username_normalized,
                    :email,
                    :email_normalized,
                    :phone,
                    :phone_normalized,
                    :password_hash,
                    'active',
                    CURRENT_TIMESTAMP
                )
            ");

            $statement->execute([
                'farm_id' => $farmId,
                'full_name' => $data['full_name'],
                'username' => $data['username'],
                'username_normalized' => $data['username_normalized'],
                'email' => $data['email'],
                'email_normalized' => $data['email_normalized'],
                'phone' => $data['phone'],
                'phone_normalized' => $data['phone_normalized'],
                'password_hash' => $passwordHash,
            ]);

            $userId = (int) $this->pdo->lastInsertId();

            /*
             * Create the farm's default roles.
             */
            $adminRoleId = $this->createRole(
                $farmId,
                'Farm Administrator',
                'farm_admin',
                'Full administrative access to this farm.',
                true,
                false
            );

            $staffRoleId = $this->createRole(
                $farmId,
                'Farm Staff',
                'farm_staff',
                'Standard farm staff access.',
                true,
                true
            );

            /*
             * Assign permissions to each role.
             */
            $this->assignPermissions(
                $farmId,
                $adminRoleId,
                $this->getAllPermissionCodes()
            );

            $this->assignPermissions(
                $farmId,
                $staffRoleId,
                [
                    'dashboard.view',
                    'livestock.view',
                    'milk.view',
                    'milk.create',
                ]
            );

            /*
             * Give the registering user the administrator role.
             */
            $statement = $this->pdo->prepare("
                INSERT INTO user_roles (
                    user_id,
                    role_id,
                    farm_id
                ) VALUES (
                    :user_id,
                    :role_id,
                    :farm_id
                )
            ");

            $statement->execute([
                'user_id' => $userId,
                'role_id' => $adminRoleId,
                'farm_id' => $farmId,
            ]);

            $this->pdo->commit();

            return [
                'farm_id' => $farmId,
                'user_id' => $userId,
                'admin_role_id' => $adminRoleId,
                'staff_role_id' => $staffRoleId,
            ];

        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            /*
             * Unique indexes remain the final protection against
             * duplicate registrations occurring concurrently.
             */
            if (
                $exception->getCode() === '23000'
                && (int) ($exception->errorInfo[1] ?? 0) === 1062
            ) {
                throw new RegistrationException(
                    'An account with one or more of those details already exists.',
                    [
                        'account' => 'Please check your username, email and phone number.',
                    ]
                );
            }

            throw $exception;

        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Validate input and produce normalized account identifiers.
     */
    private function validateAndNormalize(array $data): array
    {
        $errors = [];

        $farmName = trim((string) ($data['farm_name'] ?? ''));
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $password = (string) ($data['password'] ?? '');

        if ($this->length($farmName) < 2 || $this->length($farmName) > 150) {
            $errors['farm_name'] = 'Farm name must be between 2 and 150 characters.';
        }

        if ($this->length($fullName) < 2 || $this->length($fullName) > 150) {
            $errors['full_name'] = 'Full name must be between 2 and 150 characters.';
        }

        if (!preg_match('/^[a-zA-Z0-9_.-]{3,32}$/', $username)) {
            $errors['username'] = 'Username must be 3–32 characters and may contain letters, numbers, dots, underscores and hyphens.';
        }

        if (
            $this->length($email) > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $errors['email'] = 'Enter a valid email address.';
        }

        $normalizedPhone = $this->normalizePhone($phone);

        if ($normalizedPhone === null) {
            $errors['phone'] = 'Enter a valid phone number, including the country code if it is not Kenyan.';
        }

        if (strlen($password) < 12 || strlen($password) > 72) {
            $errors['password'] = 'Password must be at least 12 characters and no more than 72 bytes.';
        }

        if ($errors !== []) {
            throw new RegistrationException(
                'Please correct the registration details.',
                $errors
            );
        }

        return [
            'farm_name' => $farmName,
            'full_name' => $fullName,
            'username' => $username,
            'username_normalized' => strtolower($username),
            'email' => $email,
            'email_normalized' => strtolower($email),
            'phone' => '+' . $normalizedPhone,
            'phone_normalized' => $normalizedPhone,
            'password' => $password,
        ];
    }

    /**
     * Normalize Kenyan local numbers and international numbers
     * into digits-only international format.
     */
    private function normalizePhone(string $phone): ?string
    {
        $phone = trim($phone);

        if ($phone === '') {
            return null;
        }

        $phone = preg_replace('/[\s().-]+/', '', $phone);

        if (!is_string($phone)) {
            return null;
        }

        if (str_starts_with($phone, '+')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '00')) {
            $phone = substr($phone, 2);
        } elseif (
            strlen($phone) === 10
            && str_starts_with($phone, '0')
        ) {
            $phone = '254' . substr($phone, 1);
        }

        if (!preg_match('/^[1-9][0-9]{7,14}$/', $phone)) {
            return null;
        }

        return $phone;
    }

    private function assertAccountDetailsAvailable(array $data): void
    {
        $checks = [
            'username_normalized' => 'Username is already registered.',
            'email_normalized' => 'Email address is already registered.',
            'phone_normalized' => 'Phone number is already registered.',
        ];

        $statement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM users
            WHERE username_normalized = :username
               OR email_normalized = :email
               OR phone_normalized = :phone
        ");

        $statement->execute([
            'username' => $data['username_normalized'],
            'email' => $data['email_normalized'],
            'phone' => $data['phone_normalized'],
        ]);

        if ((int) $statement->fetchColumn() > 0) {
            $errors = [];

            foreach ($checks as $field => $message) {
                $column = $field;

                $check = $this->pdo->prepare("
                    SELECT COUNT(*)
                    FROM users
                    WHERE {$column} = :value
                ");

                $check->execute([
                    'value' => $data[$field],
                ]);

                if ((int) $check->fetchColumn() > 0) {
                    $errors[str_replace('_normalized', '', $field)] = $message;
                }
            }

            throw new RegistrationException(
                'Some registration details are already in use.',
                $errors
            );
        }
    }

    private function createRole(
        int $farmId,
        string $name,
        string $slug,
        string $description,
        bool $system,
        bool $assignable
    ): int {
        $statement = $this->pdo->prepare("
            INSERT INTO roles (
                farm_id,
                name,
                slug,
                description,
                is_system,
                is_assignable
            ) VALUES (
                :farm_id,
                :name,
                :slug,
                :description,
                :is_system,
                :is_assignable
            )
        ");

        $statement->execute([
            'farm_id' => $farmId,
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'is_system' => $system ? 1 : 0,
            'is_assignable' => $assignable ? 1 : 0,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function assignPermissions(
        int $farmId,
        int $roleId,
        array $permissionCodes
    ): void {
        $statement = $this->pdo->prepare("
            SELECT id
            FROM permissions
            WHERE code = :code
        ");

        $insert = $this->pdo->prepare("
            INSERT INTO role_permissions (
                role_id,
                permission_id,
                farm_id
            ) VALUES (
                :role_id,
                :permission_id,
                :farm_id
            )
        ");

        foreach ($permissionCodes as $code) {
            $statement->execute(['code' => $code]);

            $permissionId = $statement->fetchColumn();

            if ($permissionId === false) {
                throw new \RuntimeException(
                    "Required permission is missing: {$code}"
                );
            }

            $insert->execute([
                'role_id' => $roleId,
                'permission_id' => (int) $permissionId,
                'farm_id' => $farmId,
            ]);
        }
    }

    private function getAllPermissionCodes(): array
    {
        return [
            'dashboard.view',
            'users.view',
            'users.create',
            'users.update',
            'users.disable',
            'roles.view',
            'roles.create',
            'roles.update',
            'roles.assign',
            'farm.settings.view',
            'farm.settings.update',
            'reports.view',
            'reports.export',
            'livestock.view',
            'livestock.create',
            'livestock.update',
            'livestock.manage_lifecycle',
            'livestock.archive',
            'milk.view',
            'milk.create',
            'milk.update',
            'milk.void',
        ];
    }

    private function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        preg_match_all('/./us', $value, $matches);

        return count($matches[0]);
    }
}
