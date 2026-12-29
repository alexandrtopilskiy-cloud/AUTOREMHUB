<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sto_production_outbox', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('repair_request_id');
            $table->unsignedBigInteger('binding_id');
            $table->uuid('command_id')->unique();
            $table->unsignedInteger('revision');
            $table->unsignedTinyInteger('stage');
            $table->longText('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('order_id', 128)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['binding_id', 'revision']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['repair_request_id', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sto_production_outbox');
    }
};
