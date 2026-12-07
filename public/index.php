<?php
declare(strict_types=1);

use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);

// Load environment configuration.
$dotenv = Dotenv\Dotenv::createImmutable($projectRoot);
$dotenv->safeLoad();

// Load application configuration.
$appConfig = require $projectRoot . '/config/app.php';

// Set application timezone.
date_default_timezone_set($appConfig['timezone']);

// Initialize Slim.
$app = AppFactory::create();

// Initialize Twig.
$twig = Twig::create(
    $projectRoot . '/views',
    [
        'cache' => false,
    ]
);

$app->add(TwigMiddleware::create($app, $twig));

// Register application routes.
$registerRoutes = require $projectRoot . '/routes/web.php';
$registerRoutes($app);

$app->run();
