<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

final class AuthorizationService
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Get all permissions assigned to an active user
     * through roles belonging to the same farm.
     *
     * @return string[]
     */
    public function getUserPermissions(
        int $userId,
        int $farmId
    ): array {
        $sql = "
            SELECT DISTINCT p.code
            FROM users u
            INNER JOIN user_roles ur
                ON ur.user_id = u.id
                AND ur.farm_id = u.farm_id
            INNER JOIN roles r
                ON r.id = ur.role_id
                AND r.farm_id = ur.farm_id
            INNER JOIN role_permissions rp
                ON rp.role_id = r.id
                AND rp.farm_id = r.farm_id
            INNER JOIN permissions p
                ON p.id = rp.permission_id
            WHERE u.id = :user_id
                AND u.farm_id = :farm_id
                AND u.status = 'active'
            ORDER BY p.code
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => $userId,
            'farm_id' => $farmId,
        ]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Check whether an active user has a specific permission.
     */
    public function hasPermission(
        int $userId,
        int $farmId,
        string $permission
    ): bool {
        $sql = "
            SELECT 1
            FROM users u
            INNER JOIN user_roles ur
                ON ur.user_id = u.id
                AND ur.farm_id = u.farm_id
            INNER JOIN roles r
                ON r.id = ur.role_id
                AND r.farm_id = ur.farm_id
            INNER JOIN role_permissions rp
                ON rp.role_id = r.id
                AND rp.farm_id = r.farm_id
            INNER JOIN permissions p
                ON p.id = rp.permission_id
            WHERE u.id = :user_id
                AND u.farm_id = :farm_id
                AND u.status = 'active'
                AND p.code = :permission
            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => $userId,
            'farm_id' => $farmId,
            'permission' => $permission,
        ]);

        return $statement->fetchColumn() !== false;
    }
}
