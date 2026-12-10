<?php
declare(strict_types=1);

use App\Core\Database;
use App\Exceptions\RegistrationException;
use App\Security\CsrfTokenManager;
use App\Services\RegistrationService;
use Slim\Views\Twig;
use App\Services\AuthService;


return function ($app): void {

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
            if (!session_regenerate_id(true)) {
                throw new \RuntimeException(
                    'Unable to regenerate the session after registration.'
                );
            }

            $csrf->regenerateToken();

            // Store a one-time success message for the login page.
            $_SESSION['_flash']['success'] =
                'Your NEW farm has been registered successfully. You can now sign in using the account details you just created.';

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

        // Retrieve and consume the one-time registration message.
        $successMessage = $_SESSION['_flash']['success'] ?? null;
        unset($_SESSION['_flash']['success']);

        return $view->render($response, 'pages/public/login.twig', [
            'csrf_token' => $csrf->getToken(),
            'errors' => [],
            'old' => [],
            'success_message' => $successMessage,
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

   
};
