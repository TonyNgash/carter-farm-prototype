<?php
declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration
{
    public function up(PDO $pdo): void
    {
        // Discarded attempts may repeat for the same farm/date/period. A generated
        // nullable key keeps exactly one non-discarded session in that slot.
        $pdo->exec('ALTER TABLE milk_sessions
            DROP INDEX uq_milk_session_farm_date_period,
            ADD COLUMN active_session_key VARCHAR(100)
                GENERATED ALWAYS AS (
                    CASE WHEN status <> \'discarded\'
                    THEN CONCAT(farm_id, \':\', recording_date, \':\', milking_period_id)
                    ELSE NULL END
                ) STORED,
            ADD UNIQUE KEY uq_milk_session_active_slot (active_session_key)');
    }

    public function down(PDO $pdo): void
    {
        // Rollback is only possible when each farm/date/period has at most one
        // session. If repeated discarded attempts exist, consolidate them first.
        $duplicates = $pdo->query("SELECT COUNT(*) FROM (
            SELECT farm_id, recording_date, milking_period_id
            FROM milk_sessions
            GROUP BY farm_id, recording_date, milking_period_id
            HAVING COUNT(*) > 1
        ) duplicate_slots")->fetchColumn();

        if ((int) $duplicates > 0) {
            throw new RuntimeException(
                'Cannot roll back: repeated milk session attempts exist for one or more date/period slots.'
            );
        }

        $pdo->exec('ALTER TABLE milk_sessions
            DROP INDEX uq_milk_session_active_slot,
            DROP COLUMN active_session_key,
            ADD UNIQUE KEY uq_milk_session_farm_date_period
                (farm_id, recording_date, milking_period_id)');
    }
};
