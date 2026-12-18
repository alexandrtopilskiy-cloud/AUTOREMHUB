<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StoReservationOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class RecoverStoReservation extends Command
{
    protected $signature = 'sto:recover-reservation
        {tenant : Required ARH tenant ID}
        {command_uuid : Exact needs_review command UUID}
        {revision : Expected command revision}
        {--apply : Explicitly acknowledge an exact verified remote effect locally}';

    protected $description = 'Recover a fenced STO command only after a fresh exact peer status match';

    public function handle(StoReservationOutbox $outbox): int
    {
        $tenantId = filter_var($this->argument('tenant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $revision = filter_var($this->argument('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $command = $this->argument('command_uuid');
        if ($tenantId === false || $revision === false || !Str::isUuid($command) || !$this->option('apply')) {
            $this->error('Specify tenant, command UUID, revision and explicit --apply. Inspect using sto:review-reservations first.');
            return self::INVALID;
        }
        $result = $outbox->recoverExactReview($tenantId, strtolower($command), $revision);
        Log::notice('STO reservation local recovery', ['tenantId' => $tenantId] + $result);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $result['classification'] === 'recovered' ? self::SUCCESS : self::FAILURE;
    }
}
