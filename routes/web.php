<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Security\CsrfTokenManager;
use App\Services\RegistrationService;
use Slim\Views\Twig;
use App\Services\AuthService;
use App\Middleware\AuthenticationMiddleware;

return function ($app) {

    // Homepage
    $app->get('/', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/home.twig'
        );
    })->setName('home');

    // About page
    $app->get('/about', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/about.twig'
        );
    })->setName('about');

    // Contact page
    $app->get('/contact', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);

        return $view->render(
            $response,
            'pages/public/contact.twig'
        );
    })->setName('contact');


    //LOGGED IN USER ROUTES

    // Dashboard page
    $app->get('/dashboard', function ($request, $response) {
        $projectRoot = dirname(__DIR__);

        $config = require $projectRoot . '/config/database.php';

        $database = new Database($config);
        $pdo = $database->getConnection();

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
            ]
        );
    })->add(new AuthenticationMiddleware())->setName('dashboard');












    $app->post('/logout', function ($request, $response) {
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
            $response = $response->withStatus(400);
            $response->getBody()->write(
                'Your session could not be verified. Please refresh and try again.'
            );

            return $response;
        }

        // Remove all authenticated and other session data.
        $_SESSION = [];

        // Issue a fresh session ID to prevent reuse of the old session.
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException(
                'Unable to regenerate the session during logout.'
            );
        }

        // Create a fresh CSRF token for the anonymous session.
        $csrf->regenerateToken();

        return $response
            ->withHeader('Location', '/login')
            ->withStatus(303);

    })->setName('logout');

    //LOGGED IN USER ROUTES

    // Login page
    $app->get('/login', function ($request, $response) {
        // Already authenticated users should proceed to the dashboard.
        if (isset($_SESSION['auth']['user_id'])) {
            return $response
                ->withHeader('Location', '/dashboard')
                ->withStatus(303);
        }

        $view = Twig::fromRequest($request);
        $csrf = new CsrfTokenManager();

        return $view->render($response, 'pages/public/login.twig', [
            'csrf_token' => $csrf->getToken(),
            'errors' => [],
            'old' => [],
        ]);
    })->setName('login');


    $app->post('/login', function ($request, $response) {
        $view = Twig::fromRequest($request);
        $csrf = new CsrfTokenManager();

        $data = $request->getParsedBody();

        if (!is_array($data)) {
            $data = [];
        }

        $getString = static function (array $source, string $key): string {
            $value = $source[$key] ?? '';

            return is_string($value) ? trim($value) : '';
        };

        $identifier = $getString($data, 'identifier');

        // Do not trim passwords. Spaces can be part of a password.
        $passwordValue = $data['password'] ?? '';
        $password = is_string($passwordValue) ? $passwordValue : '';

        $submittedToken = $getString($data, '_csrf_token');

        // Validate CSRF token.
        if (!$csrf->isValid($submittedToken)) {
            return $view->render(
                $response->withStatus(400),
                'pages/public/login.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => [
                        'form' => 'Your session could not be verified. Please refresh the page and try again.',
                    ],
                    'old' => [],
                ]
            );
        }

        // Basic required-field validation.
        $errors = [];

        if ($identifier === '') {
            $errors['identifier'] = 'Enter your email address or username.';
        }

        if ($password === '') {
            $errors['password'] = 'Enter your password.';
        }

        if ($errors !== []) {
            return $view->render(
                $response->withStatus(422),
                'pages/public/login.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => $errors,
                    'old' => [
                        'identifier' => $identifier,
                    ],
                ]
            );
        }

        try {
            $projectRoot = dirname(__DIR__);

            $config = require $projectRoot . '/config/database.php';

            $database = new Database($config);

            $authService = new AuthService($database->getConnection());

            $user = $authService->authenticate($identifier, $password);

            if ($user === null) {
                return $view->render(
                    $response->withStatus(422),
                    'pages/public/login.twig',
                    [
                        'csrf_token' => $csrf->getToken(),
                        'errors' => [
                            'form' => 'The email/username or password is incorrect.',
                        ],
                        'old' => [
                            'identifier' => $identifier,
                        ],
                    ]
                );
            }

            // Prevent session fixation.
            if (!session_regenerate_id(true)) {
                throw new \RuntimeException(
                    'Unable to regenerate the authentication session.'
                );
            }

            // Rotate the CSRF token after authentication.
            $csrf->regenerateToken();

            // Store only the essential authentication context.
            $_SESSION['auth'] = [
                'user_id' => $user['id'],
                'farm_id' => $user['farm_id'],
                'authenticated_at' => time(),
            ];

            return $response
                ->withHeader('Location', '/dashboard')
                ->withStatus(303);

        } catch (\Throwable $exception) {
            error_log(
                'CARTER FARM login error: ' . $exception->getMessage()
            );

            return $view->render(
                $response->withStatus(500),
                'pages/public/login.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => [
                        'form' => 'We could not process your login right now. Please try again.',
                    ],
                    'old' => [
                        'identifier' => $identifier,
                    ],
                ]
            );
        }
    })->setName('login.submit');



    // Registration page
    $app->get('/register', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        $csrf = new CsrfTokenManager();

        return $view->render(
            $response,
            'pages/public/register.twig',
            [
                'csrf_token' => $csrf->getToken(),
                'errors' => [],
                'old' => [],
            ]
        );
    })->setName('register');

    // Process registration
    $app->post('/register', function ($request, $response, $args) {
        $view = Twig::fromRequest($request);
        $csrf = new CsrfTokenManager();

        $data = $request->getParsedBody();

        if (!is_array($data)) {
            $data = [];
        }

        // Accept only string values from the submitted form.
        $getString = static function (
            array $source,
            string $key
        ): string {
            $value = $source[$key] ?? '';

            return is_string($value) ? trim($value) : '';
        };

        $submittedToken = $getString($data, '_csrf_token');

        // Reject invalid CSRF submissions before processing data.
        if (!$csrf->isValid($submittedToken)) {
            return $view->render(
                $response->withStatus(400),
                'pages/public/register.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => [
                        'form' => 'Your session could not be verified. Please refresh the page and try again.',
                    ],
                    'old' => [],
                ]
            );
        }

        $old = [
            'farm_name' => $getString($data, 'farm_name'),
            'full_name' => $getString($data, 'full_name'),
            'username' => $getString($data, 'username'),
            'email' => $getString($data, 'email'),
            'phone' => $getString($data, 'phone'),
        ];

        $password = isset($data['password'])
            && is_string($data['password'])
                ? $data['password']
                : '';

        $passwordConfirmation = isset($data['password_confirmation'])
            && is_string($data['password_confirmation'])
                ? $data['password_confirmation']
                : '';

        $errors = [];

        // Confirm both password fields match.
        if (!hash_equals($password, $passwordConfirmation)) {
            $errors['password_confirmation'] = 'The passwords do not match.';
        }

        if ($errors !== []) {
            return $view->render(
                $response->withStatus(422),
                'pages/public/register.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => $errors,
                    'old' => $old,
                ]
            );
        }

        try {
            $projectRoot = dirname(__DIR__);

            $config = require $projectRoot . '/config/database.php';

            $database = new Database($config);

            $service = new RegistrationService(
                $database->getConnection()
            );

            $service->register([
                'farm_name' => $old['farm_name'],
                'full_name' => $old['full_name'],
                'username' => $old['username'],
                'email' => $old['email'],
                'phone' => $old['phone'],
                'password' => $password,
            ]);

            // Rotate the session ID after successful registration.
            session_regenerate_id(true);
            $csrf->regenerateToken();

            // Registration is complete. Login is a separate step.
            return $response
                ->withHeader('Location', '/login')
                ->withStatus(303);

        } catch (RegistrationException $exception) {
            $errors = $exception->getErrors();

            if ($errors === []) {
                $errors['form'] = $exception->getMessage();
            }

            return $view->render(
                $response->withStatus(422),
                'pages/public/register.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => $errors,
                    'old' => $old,
                ]
            );

        } catch (Throwable $exception) {
            error_log(
                'CARTER FARM registration error: '
                . $exception->getMessage()
            );

            return $view->render(
                $response->withStatus(500),
                'pages/public/register.twig',
                [
                    'csrf_token' => $csrf->getToken(),
                    'errors' => [
                        'form' => 'We could not complete your registration. Please try again later.',
                    ],
                    'old' => $old,
                ]
            );
        }
    })->setName('register.submit');


};
