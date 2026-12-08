<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

use RuntimeException;

/** Ошибка RPC отдельно от таймаутов/HTTP: сбой сети не означает отсутствие документа. */
final class SbisRpcException extends RuntimeException
{
    public function __construct(
        public readonly string $rpcMessage,
        public readonly mixed $rpcCode,
        string $details = '',
    ) {
        parent::__construct('Ошибка СБИС: ' . $rpcMessage . ($details !== '' ? ' (' . $details . ')' : ''));
    }

    public function isDocumentMissing(): bool
    {
        return (bool) preg_match('/^(?:запись не найдена|документ не найден)\.?$/iu', trim($this->rpcMessage));
    }
}
