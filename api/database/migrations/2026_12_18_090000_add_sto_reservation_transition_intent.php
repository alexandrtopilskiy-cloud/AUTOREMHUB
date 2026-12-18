<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sto_reservation_outbox', function (Blueprint $table): void {
            // Local actor and original comment; never part of the peer payload.
            $table->text('transition_intent')->nullable();
        });
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_terminal_intent_check CHECK (
            transition_intent IS NULL OR (action = 'release' AND source_stage = 1)
            OR (action = 'confirm' AND source_stage = 3)
        )");
    }

    public function down(): void
    {
        // Do not discard unresolved original decisions on rollback.
        if (DB::table('sto_reservation_outbox')->whereNotNull('transition_intent')->exists()) {
            throw new RuntimeException('Reservation transition history must be retained.');
        }
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_terminal_intent_check');
        Schema::table('sto_reservation_outbox', fn (Blueprint $table) => $table->dropColumn('transition_intent'));
    }
};
