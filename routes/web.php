<?php
declare(strict_types=1);

return function ($app): void {
    $registerPublicRoutes = require __DIR__ . '/public.php';
    $registerAuthRoutes = require __DIR__ . '/auth.php';
    $registerDashboardRoutes = require __DIR__ . '/user/dashboard.php';
    $registerLivestockRoutes = require __DIR__ . '/user/livestock.php';
    $registerMilkRoutes = require __DIR__ . '/user/milk.php';

    $registerPublicRoutes($app);
    $registerAuthRoutes($app);
    $registerDashboardRoutes($app);
    $registerLivestockRoutes($app);
    $registerMilkRoutes($app);
};
    