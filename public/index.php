<?php
declare(strict_types=1);

use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

$projectRoot = dirname(__DIR__);

require $projectRoot . '/vendor/autoload.php';

// Load environment configuration.
$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

// Load application configuration.
$appConfig = require $projectRoot . '/config/app.php';

// Set application timezone.
date_default_timezone_set($appConfig['timezone']);

// --------------------------------------------------
// Secure session configuration
// --------------------------------------------------

// Prevent session fixation through uninitialized session IDs.
ini_set('session.use_strict_mode', '1');

// Only accept session IDs through cookies.
ini_set('session.use_only_cookies', '1');

// Prevent JavaScript from accessing the session cookie.
ini_set('session.cookie_httponly', '1');

// Detect direct HTTPS connections.
$isHttps = (
    !empty($_SERVER['HTTPS'])
    && $_SERVER['HTTPS'] !== 'off'
) || (
    (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
);

// Configure the session cookie.
session_name('CARTER_FARM_SESSION');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

// Start the session before handling requests.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// --------------------------------------------------
// Initialize Slim
// --------------------------------------------------

$app = AppFactory::create();

// Initialize Twig.
$twig = Twig::create(
    $projectRoot . '/views',
    [
        'cache' => false,
    ]
);

$app->add(TwigMiddleware::create($app, $twig));
$app->addBodyParsingMiddleware();

// Register application routes.
$registerRoutes = require $projectRoot . '/routes/web.php';
$registerRoutes($app);

$app->run();
