<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StoReservationOutbox;
use Illuminate\Console\Command;

final class DeliverStoReservations extends Command
{
    protected $signature = 'sto:deliver-reservations';
    protected $description = 'Deliver pending STO reservation commands';

    public function handle(StoReservationOutbox $outbox): int
    {
        $outbox->enqueueExpired();
        $outbox->deliverDue();
        return self::SUCCESS;
    }
}

