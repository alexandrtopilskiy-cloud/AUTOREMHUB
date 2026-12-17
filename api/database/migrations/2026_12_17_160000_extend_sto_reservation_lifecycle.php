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
            // Existing commands without a verified local snapshot require review.
            $table->string('work_snapshot_hash', 64)->nullable();
        });
        $this->replaceShapeCheck(true);
    }

    private function replaceShapeCheck(bool $allowCustomerStage): void
    {
        $stages = $allowCustomerStage ? '1, 2, 3' : '1, 2';
        DB::statement('ALTER TABLE sto_reservation_outbox DROP CONSTRAINT sto_cmd_shape_check');
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_shape_check CHECK (
            revision >= 0 AND attempts >= 0 AND source_stage IN ($stages)
            AND action IN ('hold', 'rebook', 'confirm', 'release')
            AND ((action = 'hold' AND reservation_id IS NULL) OR (action <> 'hold' AND reservation_id IS NOT NULL))
            AND ((action IN ('hold','rebook') AND current_route IS NULL) OR (action IN ('confirm','release') AND current_route IS NOT NULL))
            AND ((lease_token IS NULL AND lease_until IS NULL) OR (lease_token IS NOT NULL AND lease_until IS NOT NULL))
            AND ((status = 'pending' AND next_attempt_at IS NOT NULL AND delivered_at IS NULL)
                OR (status = 'needs_review' AND next_attempt_at IS NULL AND lease_token IS NULL AND delivered_at IS NULL)
                OR (status = 'delivered' AND next_attempt_at IS NULL AND lease_token IS NULL
                    AND delivered_at IS NOT NULL AND receipt IS NOT NULL AND resolution IS NOT NULL))
            AND (resolution IS NULL OR resolution IN ('command','status'))
        )");
    }

    public function down(): void
    {
        // Fail rather than discard any stage-3 command history.
        $this->replaceShapeCheck(false);
        Schema::table('sto_reservation_outbox', fn (Blueprint $table) => $table->dropColumn('work_snapshot_hash'));
    }
};
