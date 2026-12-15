<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\StoIntegration;
use App\Services\StoIntegrationApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class DeliverStoRevocations extends Command
{
    protected $signature = 'sto:deliver-revocations';
    protected $description = 'Deliver pending STO revocations';

    public function handle(): int
    {
        $rows = DB::table('sto_revocation_outbox')->whereNull('delivered_at')
            ->whereNull('failed_at')->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')->limit(20)->get();
        foreach ($rows as $row) {
            $attempt = $row->attempts + 1;
            $query = fn () => DB::table('sto_revocation_outbox')
                ->where('connection_id', $row->connection_id);
            if (!$query()->where('attempts', $row->attempts)->whereNull('delivered_at')
                ->whereNull('failed_at')->where('next_attempt_at', '<=', now())
                ->update(['attempts' => $attempt, 'next_attempt_at' => now()->addMinutes(2), 'updated_at' => now()])) continue;
            $error = 'transport_error';
            $permanent = false;
            try {
                $connection = StoIntegration::query()->where('connection_id', $row->connection_id)
                    ->whereNotNull('revoked_at')->first();
                if (!$connection || (!$connection->outgoing_token && !$connection->pending_incoming_token)) {
                    $error = 'missing_credentials';
                    $permanent = true;
                } else {
                    $recovery = !$connection->outgoing_token;
                    $token = $recovery ? $connection->pending_incoming_token : $connection->outgoing_token;
                    $response = Http::acceptJson()->withToken($token)
                        ->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])
                        ->post(StoIntegrationApiClient::baseUrl().'/connections/'.$row->connection_id.($recovery ? '/recover-revoke' : '/revoke'));
                    if ($response->successful() && $response->json('connectionId') === $row->connection_id
                        && $response->json('state') === 'revoked') {
                        $query()->where('attempts', $attempt)->update(['delivered_at' => now(),
                            'next_attempt_at' => null, 'last_error_code' => null, 'updated_at' => now()]);
                        continue;
                    }
                    $error = 'http_'.$response->status();
                    $permanent = in_array($response->status(), [400, 401, 403, 404, 422], true)
                        && !($recovery && in_array($response->status(), [401, 404], true));
                }
            } catch (\Throwable) {
                // Never log credentials or remote response bodies.
            }
            $permanent = $permanent || $attempt >= 12;
            $query()->where('attempts', $attempt)->update([
                'failed_at' => $permanent ? now() : null,
                'next_attempt_at' => $permanent ? null : now()->addSeconds(min(3600, 15 * (2 ** min($attempt, 8))) + random_int(0, 15)),
                'last_error_code' => $error, 'updated_at' => now(),
            ]);
        }
        return self::SUCCESS;
    }
}
