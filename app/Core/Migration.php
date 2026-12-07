<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

interface Migration
{
    public function up(PDO $pdo): void;

    public function down(PDO $pdo): void;
}
