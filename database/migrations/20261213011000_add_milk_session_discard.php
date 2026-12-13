<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE milk_sessions
            ADD COLUMN discarded_by_user_id BIGINT UNSIGNED NULL AFTER committed_at,
            ADD COLUMN discarded_at DATETIME NULL AFTER discarded_by_user_id,
            ADD COLUMN discard_reason VARCHAR(500) NULL AFTER discarded_at,
            ADD CONSTRAINT fk_milk_session_discarder
                FOREIGN KEY (discarded_by_user_id, farm_id)
                REFERENCES users(id, farm_id) ON DELETE RESTRICT
        ");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE milk_sessions
            DROP FOREIGN KEY fk_milk_session_discarder,
            DROP COLUMN discard_reason,
            DROP COLUMN discarded_at,
            DROP COLUMN discarded_by_user_id
        ");
    }
};
