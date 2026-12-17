<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('repair_requests', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id', 'uuid'], 'rr_sto_identity_unique');
        });
        Schema::table('sto_integrations', function (Blueprint $table): void {
            $table->unique(['connection_id', 'tenant_id'], 'sto_conn_tenant_unique');
        });
        Schema::create('sto_request_reservations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('repair_request_id')->unique();
            $table->uuid('request_uuid');
            $table->unsignedBigInteger('station_id');
            $table->uuid('connection_id');
            $table->string('remote_reservation_id', 128)->nullable();
            $table->unsignedInteger('remote_revision')->nullable();
            $table->string('remote_state', 16)->nullable();
            $table->text('remote_route')->nullable();
            $table->timestampsTz();
            $table->foreign(['repair_request_id', 'tenant_id', 'request_uuid'], 'sto_res_request_fk')
                ->references(['id', 'tenant_id', 'uuid'])->on('repair_requests')->restrictOnDelete();
            $table->foreign(['station_id', 'tenant_id'], 'sto_res_station_fk')
                ->references(['id', 'tenant_id'])->on('stations')->restrictOnDelete();
            $table->foreign(['connection_id', 'tenant_id'], 'sto_res_connection_fk')
                ->references(['connection_id', 'tenant_id'])->on('sto_integrations')->restrictOnDelete();
            $table->unique(['connection_id', 'remote_reservation_id'], 'sto_res_remote_unique');
        });
        DB::statement("ALTER TABLE sto_request_reservations ADD CONSTRAINT sto_res_remote_check CHECK (
            (remote_reservation_id IS NULL AND remote_revision IS NULL AND remote_state IS NULL AND remote_route IS NULL)
            OR (remote_reservation_id IS NOT NULL AND remote_revision IS NOT NULL AND remote_revision >= 0
                AND remote_state IS NOT NULL AND remote_state IN ('HELD', 'CONFIRMED', 'RELEASED') AND remote_route IS NOT NULL)
        )");
        Schema::create('sto_reservation_outbox', function (Blueprint $table): void {
            $table->uuid('command_id')->primary();
            $table->foreignId('binding_id')->constrained('sto_request_reservations')->restrictOnDelete();
            $table->string('action', 16);
            $table->unsignedInteger('revision');
            $table->unsignedSmallInteger('source_stage');
            $table->string('reservation_id', 128)->nullable();
            // Text retains the exact prepared JSON. No tokens or PII.
            $table->text('payload');
            $table->text('current_route')->nullable();
            $table->string('intent_hash', 64);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('resolution', 16)->nullable();
            $table->text('receipt')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->unique(['binding_id', 'revision'], 'sto_cmd_binding_revision_unique');
            $table->index(['status', 'next_attempt_at', 'lease_until'], 'sto_cmd_due_index');
        });
        DB::statement("ALTER TABLE sto_reservation_outbox ADD CONSTRAINT sto_cmd_shape_check CHECK (
            revision >= 0 AND attempts >= 0 AND source_stage IN (1, 2)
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
        DB::statement("CREATE UNIQUE INDEX sto_cmd_one_unresolved ON sto_reservation_outbox (binding_id) WHERE status <> 'delivered'");
    }

    public function down(): void
    {
        Schema::dropIfExists('sto_reservation_outbox');
        Schema::dropIfExists('sto_request_reservations');
        Schema::table('sto_integrations', fn (Blueprint $table) => $table->dropUnique('sto_conn_tenant_unique'));
        Schema::table('repair_requests', fn (Blueprint $table) => $table->dropUnique('rr_sto_identity_unique'));
    }
};
