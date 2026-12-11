<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Middleware\AuthenticationMiddleware;
use App\Security\CsrfTokenManager;
use App\Services\AuthorizationService;
use App\Services\LivestockService;

return function ($app): void {

    /*
     * Retrieve registration defaults.
     *
     * The authenticated session determines the farm.
     * A user must have livestock.create permission.
     */
    $app->get('/livestock/registration-defaults', function (
        $request,
        $response
    ) {
        try {
            $projectRoot = dirname(__DIR__, 2);
            $config = require $projectRoot . '/config/database.php';

            $database = new Database($config);
            $pdo = $database->getConnection();

            $auth = $_SESSION['auth'] ?? [];

            $userId = (int) ($auth['user_id'] ?? 0);
            $farmId = (int) ($auth['farm_id'] ?? 0);

            $authorization = new AuthorizationService($pdo);

            if (!$authorization->hasPermission(
                $userId,
                $farmId,
                'livestock.create'
            )) {
                $status = 403;
                $result = [
                    'success' => false,
                    'message' => 'You do not have permission to register livestock.',
                ];

                $response->getBody()->write(
                    json_encode($result, JSON_THROW_ON_ERROR)
                );

                return $response
                    ->withHeader('Content-Type', 'application/json')
                    ->withStatus($status);
            }

            $service = new LivestockService($pdo);
            $defaults = $service->getRegistrationDefaults($farmId);

            $result = [
                'success' => true,
                'defaults' => $defaults,
            ];

            $response->getBody()->write(
                json_encode($result, JSON_THROW_ON_ERROR)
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
    ) {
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
            $projectRoot = dirname(__DIR__, 2);
            $config = require $projectRoot . '/config/database.php';

            $database = new Database($config);
            $pdo = $database->getConnection();

            $auth = $_SESSION['auth'] ?? [];

            // Never accept farm or user IDs from the browser.
            $userId = (int) ($auth['user_id'] ?? 0);
            $farmId = (int) ($auth['farm_id'] ?? 0);

            $authorization = new AuthorizationService($pdo);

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
};
