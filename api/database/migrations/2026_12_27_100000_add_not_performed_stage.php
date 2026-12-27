<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const TABLES = [
        'repair_requests' => 'request_stage',
        'request_status_periods' => 'request_status_periods_stage_check',
        'request_events' => 'request_events_stage_check',
        'request_approvals' => 'request_approvals_stage_check',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $constraint) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK (stage BETWEEN 0 AND 11)");
        }
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_terminal_intent_check');
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_terminal_intent_check CHECK (
            transition_intent IS NULL OR (action = 'release' AND source_stage = 1)
            OR (action = 'release' AND source_stage IN (2, 3) AND transition_intent::jsonb @> '{\"expiry\":true}'::jsonb)
            OR (action = 'confirm' AND source_stage = 3)
            OR (action = 'hold' AND source_stage = 1)
            OR (action = 'rebook' AND source_stage IN (1, 2, 3))
        )");
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $constraint) {
            if (DB::table($table)->where('stage', 11)->exists()) {
                throw new \RuntimeException('Not-performed request history must be retained.');
            }
        }
        if (DB::table('sto_reservation_outbox')->where('action', 'release')->whereIn('source_stage', [2, 3])->exists()) {
            throw new \RuntimeException('Expired reservation history must be retained.');
        }
        foreach (self::TABLES as $table => $constraint) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK (stage BETWEEN 0 AND 10)");
        }
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_terminal_intent_check');
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_terminal_intent_check CHECK (
            transition_intent IS NULL OR (action = 'release' AND source_stage = 1)
            OR (action = 'confirm' AND source_stage = 3)
            OR (action = 'hold' AND source_stage = 1)
            OR (action = 'rebook' AND source_stage IN (1, 2, 3))
        )");
    }
};
