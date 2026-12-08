<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

final class AuthService
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Authenticate using an email address or username.
     *
     * Returns the authenticated user's basic account details,
     * or null when the credentials are invalid or the account
     * is not active.
     */
    public function authenticate(
        string $identifier,
        string $password
    ): ?array {
        $identifier = strtolower(trim($identifier));

        if (
            $identifier === ''
            || $password === ''
            || strlen($identifier) > 254
            || strlen($password) > 72
        ) {
            return null;
        }

        // Choose the appropriate globally unique identifier column.
        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;

        if ($isEmail) {
            $sql = '
                SELECT
                    id,
                    farm_id,
                    full_name,
                    username,
                    email,
                    password_hash,
                    status
                FROM users
                WHERE email_normalized = :identifier
                LIMIT 1
            ';
        } else {
            $sql = '
                SELECT
                    id,
                    farm_id,
                    full_name,
                    username,
                    email,
                    password_hash,
                    status
                FROM users
                WHERE username_normalized = :identifier
                LIMIT 1
            ';
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'identifier' => $identifier,
        ]);

        $user = $statement->fetch(PDO::FETCH_ASSOC);

        // Perform a password verification even when no account
        // exists, reducing the timing difference between outcomes.
        $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

        $hashToVerify = is_array($user)
            ? $user['password_hash']
            : $dummyHash;

        $passwordIsValid = password_verify($password, $hashToVerify);

        if (
            !is_array($user)
            || !$passwordIsValid
            || $user['status'] !== 'active'
        ) {
            return null;
        }

        // Upgrade older password hashes when PHP's default changes.
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);

            $updateHash = $this->pdo->prepare('
                UPDATE users
                SET password_hash = :password_hash,
                    password_changed_at = CURRENT_TIMESTAMP
                WHERE id = :user_id
                  AND farm_id = :farm_id
            ');

            $updateHash->execute([
                'password_hash' => $newHash,
                'user_id' => (int) $user['id'],
                'farm_id' => (int) $user['farm_id'],
            ]);
        }

        // Record the successful login.
        $updateLogin = $this->pdo->prepare('
            UPDATE users
            SET last_login_at = CURRENT_TIMESTAMP
            WHERE id = :user_id
              AND farm_id = :farm_id
        ');

        $updateLogin->execute([
            'user_id' => (int) $user['id'],
            'farm_id' => (int) $user['farm_id'],
        ]);

        return [
            'id' => (int) $user['id'],
            'farm_id' => (int) $user['farm_id'],
            'full_name' => $user['full_name'],
            'username' => $user['username'],
            'email' => $user['email'],
        ];
    }
}
