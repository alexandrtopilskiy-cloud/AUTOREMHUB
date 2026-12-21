<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_terminal_intent_check');
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_terminal_intent_check CHECK (
            transition_intent IS NULL OR (action = 'release' AND source_stage = 1)
            OR (action = 'confirm' AND source_stage = 3)
            OR (action = 'hold' AND source_stage = 1)
            OR (action = 'rebook' AND source_stage IN (1, 2, 3))
        )");
    }

    public function down(): void
    {
        if (DB::table('sto_reservation_outbox')->where('source_stage', 1)
            ->whereIn('action', ['hold', 'rebook'])->whereNotNull('transition_intent')->exists()) {
            throw new \RuntimeException('Reservation manager advance history must be retained.');
        }
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_terminal_intent_check');
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_terminal_intent_check CHECK (
            transition_intent IS NULL OR (action = 'release' AND source_stage = 1)
            OR (action = 'confirm' AND source_stage = 3)
            OR (action = 'rebook' AND source_stage IN (2, 3))
        )");
    }
};
