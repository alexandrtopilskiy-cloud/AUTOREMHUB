<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sto_integrations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('organization_id')->unique();
            $table->uuid('connection_id')->unique();
            $table->string('remote_company_id', 191)->unique();
            $table->string('incoming_token_hash', 64)->unique();
            $table->text('outgoing_token');
            $table->boolean('active')->default(false);
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['organization_id', 'tenant_id'])
                ->references(['id', 'tenant_id'])->on('organizations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sto_integrations');
    }
};
