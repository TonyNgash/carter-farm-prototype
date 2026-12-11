<?php
declare(strict_types=1);

use App\Core\Database;
use App\Security\CsrfTokenManager;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthorizationService;
use Slim\Views\Twig;

return function ($app): void {

    // Resolve the project root and establish one shared connection.
    $projectRoot = dirname(__DIR__, 2);

    $config = require $projectRoot . '/config/database.php';

    $database = new Database($config);
    $pdo = $database->getConnection();

    // Authorization service uses the same database connection.
    $authorization = new AuthorizationService($pdo);

    // Dashboard page.
    $app->get('/dashboard', function ($request, $response) use ($pdo, $authorization) {

        $auth = $_SESSION['auth'];

        $userId = $auth['user_id'];
        $farmId = $auth['farm_id'];

        // Retrieve the user within their authenticated farm.
        $userStatement = $pdo->prepare('
            SELECT
                id,
                farm_id,
                full_name,
                username,
                email,
                status
            FROM users
            WHERE id = :user_id
            AND farm_id = :farm_id
            AND status = :status
            LIMIT 1
        ');

        $userStatement->execute([
            'user_id' => $userId,
            'farm_id' => $farmId,
            'status' => 'active',
        ]);

        $user = $userStatement->fetch(\PDO::FETCH_ASSOC);

        // Revoke access if the account no longer exists or is disabled.
        if (!$user) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);

            return $response
                ->withHeader('Location', '/login')
                ->withStatus(303);
        }

        // Retrieve only the farm belonging to this authenticated session.
        $farmStatement = $pdo->prepare('
            SELECT
                id,
                name,
                legal_name,
                country_code,
                currency_code,
                timezone,
                measurement_system
            FROM farms
            WHERE id = :farm_id
            LIMIT 1
        ');

        $farmStatement->execute([
            'farm_id' => $farmId,
        ]);

        $farm = $farmStatement->fetch(\PDO::FETCH_ASSOC);

        if (!$farm) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);

            return $response
                ->withHeader('Location', '/login')
                ->withStatus(303);
        }

        // Determine whether the authenticated user can register livestock.
        $canRegisterLivestock = $authorization->hasPermission(
            (int) $userId,
            (int) $farmId,
            'livestock.create'
        );

        // Count active staff assigned to the farm_staff role.
        $staffStatement = $pdo->prepare('
            SELECT COUNT(DISTINCT u.id)
            FROM users u
            INNER JOIN user_roles ur
                ON ur.user_id = u.id
                AND ur.farm_id = u.farm_id
            INNER JOIN roles r
                ON r.id = ur.role_id
                AND r.farm_id = ur.farm_id
            WHERE u.farm_id = :farm_id
            AND u.status = :status
            AND r.slug = :role_slug
        ');

        $staffStatement->execute([
            'farm_id' => $farmId,
            'status' => 'active',
            'role_slug' => 'farm_staff',
        ]);

        $staffCount = (int) $staffStatement->fetchColumn();

        $view = Twig::fromRequest($request);

        $csrf = new CsrfTokenManager();

        return $view->render(
            $response,
            'pages/user/dashboard.twig',
            [
                'user' => $user,
                'farm' => $farm,
                'stats' => [
                    'total_livestock' => null,
                    'active_livestock' => null,
                    'health_records' => null,
                    'staff_count' => $staffCount,
                ],
                'recent_activity' => [],
                'current_page' => 'dashboard',
                'page_title' => 'Dashboard',
                'csrf_token' => $csrf->getToken(),
                'can_register_livestock' => $canRegisterLivestock,
            ]
        );

    })
        // Authentication must execute before permission checking.
        ->add(
            new PermissionMiddleware(
                $authorization,
                'dashboard.view'
            )
        )
        ->add(new AuthenticationMiddleware())
        ->setName('dashboard');
};
