<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Sanitized STO outcome; never carries the raw HTTP body or exception chain. */
final class StoReservationException extends RuntimeException
{
    public function __construct(
        public readonly string $kind,
        public readonly string $reason,
        public readonly ?int $peerStatus = null,
        public readonly ?string $operationId = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct('STO reservation: '.$reason);
    }
}
