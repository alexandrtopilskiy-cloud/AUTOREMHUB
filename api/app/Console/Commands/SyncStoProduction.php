<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\RepairRequest;
use App\Services\StoProductionOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SyncStoProduction extends Command
{
    protected $signature = 'sto:sync-production {tenant} {request_uuid}';
    protected $description = 'Queue current stage 4–6 for a confirmed reservation (rollout recovery)';

    public function handle(StoProductionOutbox $outbox): int
    {
        if (!config('sto_integration.production_flow')) {
            $this->error('Production flow disabled.');
            return self::FAILURE;
        }
        return DB::transaction(function () use ($outbox): int {
            $request = RepairRequest::query()->where('tenant_id', $this->argument('tenant'))
                ->where('uuid', $this->argument('request_uuid'))->lock(RepairRequest::ROW_LOCK)->first();
            if (!$request || !in_array($request->stage->value, [4, 5, 6], true)) {
                $this->error('Request not found or stage not in 4–6.');
                return self::FAILURE;
            }
            $outbox->enqueue($request, $request->stage);
            $status = $outbox->status($request);
            if (!$status) {
                $this->error('No confirmed reservation.');
                return self::FAILURE;
            }
            $this->info(json_encode($status, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        });
    }
}
