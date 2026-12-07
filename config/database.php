<?php
declare(strict_types=1);

return [
    'connection' => $_ENV['DB_CONNECTION'] ?? 'sqlite',

    'database' => $_ENV['DB_DATABASE']
        ?? 'storage/database/carter_farm.sqlite',

    'root' => dirname(__DIR__),
];
