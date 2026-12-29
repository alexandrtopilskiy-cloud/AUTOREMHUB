<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\RepairRequest;
use App\Services\StoProductionOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SyncStoProduction extends Command
{
    protected $signature = 'sto:sync-production {tenant} {request_uuid : Request UUID or number}';
    protected $description = 'Queue current stage 4–6 or confirmed payment at stage 10 (rollout recovery)';

    public function handle(StoProductionOutbox $outbox): int
    {
        if (!config('sto_integration.production_flow')) {
            $this->error('Production flow disabled.');
            return self::FAILURE;
        }
        return DB::transaction(function () use ($outbox): int {
            $key = (string) $this->argument('request_uuid');
            $request = RepairRequest::query()->where('tenant_id', $this->argument('tenant'))
                ->where(Str::isUuid($key) ? 'uuid' : 'number', $key)->lock(RepairRequest::ROW_LOCK)->first();
            if (!$request || !in_array($request->stage->value, [4, 5, 6, 10], true)) {
                $this->error('Request not found or stage not in 4–6 or 10.');
                return self::FAILURE;
            }
            if ($request->stage->value === 10) {
                $outbox->enqueuePayment($request);
            } else {
                $outbox->enqueue($request, $request->stage);
            }
            $status = $outbox->status($request);
            if (!$status || ($request->stage->value === 10 && $status['stage'] !== 10)) {
                $this->error('No confirmed reservation.');
                return self::FAILURE;
            }
            $this->info(json_encode($status, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        });
    }
}
