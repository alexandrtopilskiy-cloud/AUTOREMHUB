<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StoProductionOutbox;
use Illuminate\Console\Command;

final class DeliverStoProduction extends Command
{
    protected $signature = 'sto:deliver-production';
    protected $description = 'Deliver pending ARH production commands to STO';

    public function handle(StoProductionOutbox $outbox): int
    {
        $outbox->deliverDue();
        return self::SUCCESS;
    }
}
