<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {

    public function up(PDO $pdo): void
    {
        $permissions = [
            [
                'dashboard.view',
                'View Dashboard',
                'Access the farm dashboard.'
            ],
            [
                'users.view',
                'View Users',
                'View farm user accounts.'
            ],
            [
                'users.create',
                'Create Users',
                'Create staff accounts.'
            ],
            [
                'users.update',
                'Update Users',
                'Edit staff account information.'
            ],
            [
                'users.disable',
                'Disable Users',
                'Disable staff accounts.'
            ],
            [
                'roles.view',
                'View Roles',
                'View farm roles and their permissions.'
            ],
            [
                'roles.create',
                'Create Roles',
                'Create additional farm roles.'
            ],
            [
                'roles.update',
                'Update Roles',
                'Modify farm roles and permissions.'
            ],
            [
                'roles.assign',
                'Assign Roles',
                'Assign roles to staff accounts.'
            ],
            [
                'farm.settings.view',
                'View Farm Settings',
                'View farm configuration.'
            ],
            [
                'farm.settings.update',
                'Update Farm Settings',
                'Modify farm configuration.'
            ],
            [
                'reports.view',
                'View Reports',
                'Access farm reports.'
            ],
            [
                'reports.export',
                'Export Reports',
                'Export farm reports.'
            ],
        ];

        $statement = $pdo->prepare("
            INSERT INTO permissions (code, name, description)
            VALUES (:code, :name, :description)
        ");

        foreach ($permissions as $permission) {
            $statement->execute([
                'code' => $permission[0],
                'name' => $permission[1],
                'description' => $permission[2],
            ]);
        }
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DELETE FROM permissions');
    }
};
