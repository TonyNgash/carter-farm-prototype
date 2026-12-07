<?php
declare(strict_types=1);

return [
    'name' => $_ENV['APP_NAME'] ?? 'CARTER FARM',

    'environment' => $_ENV['APP_ENV'] ?? 'development',

    'debug' => filter_var(
        $_ENV['APP_DEBUG'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    ),

    'timezone' => $_ENV['APP_TIMEZONE'] ?? 'Africa/Nairobi',

    'root' => dirname(__DIR__),

    'storage' => dirname(__DIR__) . '/storage',
];
