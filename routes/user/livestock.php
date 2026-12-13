<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Security\CsrfTokenManager;
use App\Services\AuthorizationService;
use App\Services\LivestockService;
use Slim\Views\Twig;

return function ($app): void {

    $projectRoot = dirname(__DIR__, 2);
    $config = require $projectRoot . '/config/database.php';

    $database = new Database($config);
    $pdo = $database->getConnection();

    $authorization = new AuthorizationService($pdo);

    /*
     * Livestock registry.
     *
     * Viewing cattle requires livestock.view.
     * Registration permission is checked separately for the
     * optional registration shortcut.
     */
    $app->get('/livestock', function (
        $request,
        $response
    ) use ($pdo, $authorization) {

        $auth = $_SESSION['auth'] ?? [];

        $userId = (int) ($auth['user_id'] ?? 0);
        $farmId = (int) ($auth['farm_id'] ?? 0);

        // Retrieve the active user within the authenticated farm.
        $userStatement = $pdo->prepare("
            SELECT id, farm_id, full_name, username, email, status
            FROM users
            WHERE id = :user_id
              AND farm_id = :farm_id
              AND status = 'active'
            LIMIT 1
        ");

        $userStatement->execute([
            'user_id' => $userId,
            'farm_id' => $farmId,
        ]);

        $user = $userStatement->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);

            return $response
                ->withHeader('Location', '/login')
                ->withStatus(303);
        }

        // Retrieve the farm belonging to this authenticated session.
        $farmStatement = $pdo->prepare("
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
        ");

        $farmStatement->execute([
            'farm_id' => $farmId,
        ]);

        $farm = $farmStatement->fetch(PDO::FETCH_ASSOC);

        if (!$farm) {
            unset($_SESSION['auth']);
            session_regenerate_id(true);

            return $response
                ->withHeader('Location', '/login')
                ->withStatus(303);
        }

        $service = new LivestockService($pdo);

        $queryParams = $request->getQueryParams();

        // Validate search input.
        $search = $queryParams['q'] ?? '';

        if (!is_string($search)) {
            $search = '';
        }

        $search = trim(substr($search, 0, 100));

        // Validate sex filter.
        $sex = $queryParams['sex'] ?? '';

        if (
            !is_string($sex)
            || !in_array($sex, ['', 'female', 'male', 'unknown'], true)
        ) {
            $sex = '';
        }

        // Only allow lifecycle statuses that actually exist for this farm.
        $statuses = $service->getLifecycleStatuses($farmId);

        $status = $queryParams['status'] ?? '';

        if (
            !is_string($status)
            || !in_array($status, $statuses, true)
        ) {
            $status = '';
        }

        // Validate the requested page.
        $requestedPage = filter_var(
            $queryParams['page'] ?? 1,
            FILTER_VALIDATE_INT
        );

        $page = $requestedPage !== false
            ? max(1, $requestedPage)
            : 1;

        $lactationStatus = $queryParams['lactation'] ?? '';

        if (
            !is_string($lactationStatus)
            || !in_array($lactationStatus, ['', 'unknown', 'in_milk', 'dry', 'not_lactating'], true)
        ) {
            $lactationStatus = '';
        }

        $filters = [
            'search' => $search,
            'sex' => $sex,
            'status' => $status,
            'lactation_status' => $lactationStatus,
        ];

        $summary = $service->getRegistrySummary($farmId);

        $registry = $service->getRegistryAnimals(
            $farmId,
            $filters,
            $page,
            20
        );

        $canRegisterLivestock = $authorization->hasPermission(
            $userId,
            $farmId,
            'livestock.create'
        );

        $canUpdateLivestock = $authorization->hasPermission(
            $userId,
            $farmId,
            'livestock.update'
        );

        $csrf = new CsrfTokenManager();

        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/user/livestock/index.twig',
            [
                'user' => $user,
                'farm' => $farm,
                'summary' => $summary,
                'animals' => $registry['animals'],
                'pagination' => $registry,
                'filters' => $filters,
                'statuses' => $statuses,
                'can_register_livestock' => $canRegisterLivestock,
                'can_update_livestock' => $canUpdateLivestock,
                'csrf_token' => $csrf->getToken(),
                'current_page' => 'livestock',
                'page_title' => 'Livestock Registry',
            ]
        );
    })
        ->add(
            new PermissionMiddleware(
                $authorization,
                'livestock.view'
            )
        )
        ->add(new AuthenticationMiddleware())
        ->setName('livestock.registry');


    /*
     * Retrieve registration defaults.
     */
    $app->get('/livestock/registration-defaults', function (
        $request,
        $response
    ) use ($pdo, $authorization) {

        try {
            $auth = $_SESSION['auth'] ?? [];

            $userId = (int) ($auth['user_id'] ?? 0);
            $farmId = (int) ($auth['farm_id'] ?? 0);

            if (!$authorization->hasPermission(
                $userId,
                $farmId,
                'livestock.create'
            )) {
                $response->getBody()->write(
                    json_encode([
                        'success' => false,
                        'message' => 'You do not have permission to register livestock.',
                    ])
                );

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withStatus(403);
            }

            $service = new LivestockService($pdo);
            $defaults = $service->getRegistrationDefaults($farmId);

            $response->getBody()->write(
                json_encode([
                    'success' => true,
                    'defaults' => $defaults,
                ], JSON_THROW_ON_ERROR)
            );

            return $response->withHeader(
                'Content-Type',
                'application/json'
            );

        } catch (Throwable $exception) {
            error_log(
                'CARTER FARM livestock defaults error: '
                . $exception->getMessage()
            );

            $response->getBody()->write(
                json_encode([
                    'success' => false,
                    'message' => 'We could not load the registration details. Please try again.',
                ])
            );

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }
    })
        ->add(new AuthenticationMiddleware())
        ->setName('livestock.registration.defaults');


    /*
     * Register multiple cattle in one transaction.
     */
    $app->post('/livestock/bulk', function (
        $request,
        $response
    ) use ($pdo, $authorization) {

        $csrf = new CsrfTokenManager();

        $data = $request->getParsedBody();

        if (!is_array($data)) {
            $data = [];
        }

        $submittedToken = $data['_csrf_token'] ?? '';

        if (
            !is_string($submittedToken)
            || !$csrf->isValid($submittedToken)
        ) {
            $response->getBody()->write(
                json_encode([
                    'success' => false,
                    'message' => 'Your session could not be verified. Refresh the page and try again.',
                ])
            );

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(400);
        }

        try {
            $auth = $_SESSION['auth'] ?? [];

            // Never accept farm or user IDs from the browser.
            $userId = (int) ($auth['user_id'] ?? 0);
            $farmId = (int) ($auth['farm_id'] ?? 0);

            if (!$authorization->hasPermission(
                $userId,
                $farmId,
                'livestock.create'
            )) {
                $response->getBody()->write(
                    json_encode([
                        'success' => false,
                        'message' => 'You do not have permission to register livestock.',
                    ])
                );

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withStatus(403);
            }

            $service = new LivestockService($pdo);

            $result = $service->registerBulk(
                $farmId,
                $userId,
                $data
            );

            $response->getBody()->write(
                json_encode([
                    'success' => true,
                    'message' => sprintf(
                        '%d cattle registered successfully.',
                        $result['quantity']
                    ),
                    'registration' => $result,
                ], JSON_THROW_ON_ERROR)
            );

            return $response
                ->withHeader('Content-Type', 'application/json');

        } catch (RegistrationException $exception) {
            $response->getBody()->write(
                json_encode([
                    'success' => false,
                    'message' => $exception->getMessage(),
                    'errors' => $exception->getErrors(),
                ], JSON_THROW_ON_ERROR)
            );

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(422);

        } catch (Throwable $exception) {
            error_log(
                'CARTER FARM bulk livestock registration error: '
                . $exception->getMessage()
            );

            $response->getBody()->write(
                json_encode([
                    'success' => false,
                    'message' => 'We could not complete livestock registration. Please try again.',
                ])
            );

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }
    })
        ->add(new AuthenticationMiddleware())
        ->setName('livestock.bulk.register');

    /*
     * Update lactation status for selected active female cattle.
     */
    $app->post('/livestock/lactation-status', function (
        $request,
        $response
    ) use ($pdo, $authorization) {

        $csrf = new CsrfTokenManager();
        $data = $request->getParsedBody();

        if (!is_array($data)) {
            $data = [];
        }

        $submittedToken = $data['_csrf_token'] ?? '';

        if (
            !is_string($submittedToken)
            || !$csrf->isValid($submittedToken)
        ) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Your session could not be verified. Refresh the page and try again.',
            ]));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(400);
        }

        try {
            $auth = $_SESSION['auth'] ?? [];
            $userId = (int) ($auth['user_id'] ?? 0);
            $farmId = (int) ($auth['farm_id'] ?? 0);

            // Farm and user identifiers are never accepted from the request.
            if (!$authorization->hasPermission(
                $userId,
                $farmId,
                'livestock.update'
            )) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'You do not have permission to update livestock records.',
                ]));

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withStatus(403);
            }

            $animalIds = $data['animal_ids'] ?? [];

            if (!is_array($animalIds)) {
                $animalIds = [];
            }

            $status = $data['status'] ?? '';
            $eventDate = $data['event_date'] ?? '';
            $notes = $data['notes'] ?? null;

            if (!is_string($status) || !is_string($eventDate)) {
                throw new RegistrationException(
                    'The submitted lactation details are invalid.'
                );
            }

            if ($notes !== null && !is_string($notes)) {
                throw new RegistrationException(
                    'Enter valid notes.'
                );
            }

            $service = new LivestockService($pdo);
            $result = $service->updateBulkLactationStatus(
                $farmId,
                $userId,
                $animalIds,
                $status,
                $eventDate,
                $notes
            );

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => sprintf(
                    '%d cattle updated; %d already had that status.',
                    $result['updated'],
                    $result['unchanged']
                ),
                'result' => $result,
            ], JSON_THROW_ON_ERROR));

            return $response->withHeader(
                'Content-Type',
                'application/json'
            );

        } catch (RegistrationException $exception) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $exception->getMessage(),
                'errors' => $exception->getErrors(),
            ], JSON_THROW_ON_ERROR));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(422);

        } catch (Throwable $exception) {
            error_log(
                'CARTER FARM lactation status update error: '
                . $exception->getMessage()
            );

            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'We could not update the selected cattle. Please try again.',
            ]));

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }
    })
        ->add(new AuthenticationMiddleware())
        ->setName('livestock.lactation.update');

};
