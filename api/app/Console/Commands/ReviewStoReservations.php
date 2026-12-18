<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StoReservationOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class ReviewStoReservations extends Command
{
    protected $signature = 'sto:review-reservations
        {tenant : Required ARH tenant ID}
        {--command= : Inspect one needs_review command by UUID using read-only STO status}
        {--limit=20 : Maximum queue rows (1-100)}';

    protected $description = 'List unresolved STO reservations or diagnose one exact command without mutations';

    public function handle(StoReservationOutbox $outbox): int
    {
        $tenantId = filter_var($this->argument('tenant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $command = $this->option('command');
        if ($tenantId === false || $limit === false || ($command !== null && !Str::isUuid($command))) {
            $this->error('Specify a positive tenant ID, a limit between 1 and 100 and an optional command UUID.');
            return self::INVALID;
        }
        if ($command !== null) {
            $result = $outbox->inspectReview($tenantId, strtolower($command));
            if ($result === null) {
                $this->error('No matching needs_review command in this tenant.');
                return self::FAILURE;
            }
        } else {
            $result = ['commands' => $outbox->reviewQueue($tenantId, $limit), 'limit' => $limit];
        }
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }
}
