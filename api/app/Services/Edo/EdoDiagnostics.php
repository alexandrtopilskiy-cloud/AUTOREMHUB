<?php

declare(strict_types=1);

namespace App\Services\Edo;

use App\Exceptions\ApiException;
use App\Models\EdoDocument;
use App\Services\Edo\Drivers\Sbis\SbisLogPayload;
use App\Services\Edo\Drivers\Sbis\SbisRpcException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Контекст одной операции; не использует глобальный Log::withContext в воркерах. */
final class EdoDiagnostics
{
    private ?Request $request = null;
    private array $data = [];
    private string $stage = 'rpc';
    private string $requestId;
    private string $operationId;
    private int $started;

    public function __construct()
    {
        $this->requestId = (string) Str::uuid();
        $this->operationId = $this->requestId;
        $this->started = hrtime(true);
    }

    public function begin(Request $request): void
    {
        $this->request = $request;
        $this->data = [];
        $this->requestId = (string) Str::uuid();
        $provided = $request->header('X-EDO-Operation-ID', '');
        $this->operationId = is_string($provided) && Str::isUuid($provided) ? $provided : $this->requestId;
        $this->started = hrtime(true);
        $this->checkpoint('request.started');
    }

    public function bindDocument(EdoDocument $document, string $side): void
    {
        $this->data = [
            ...$this->data, 'local_document_id' => $document->id,
            'tenant_id' => $document->tenant_id, 'document_uuid' => $document->uuid,
            'document_number' => $document->number,
            'external_document_id' => $document->external_id, 'side' => $side,
        ];
    }

    public function checkpoint(string $stage, array $data = []): void
    {
        $this->stage = $stage;
        $this->data = [...$this->data, ...SbisLogPayload::redact($data)];
        $this->request?->attributes->set('edo_diagnostic', $this->identifiers());
        $this->event('EDO: checkpoint');
    }

    public function identifiers(): array
    {
        return ['diagnosticId' => $this->requestId, 'operationId' => $this->operationId, 'stage' => $this->stage];
    }

    public function context(): array
    {
        $revision = base_path('../REVISION');
        return [
            ...$this->data, 'request_id' => $this->requestId, 'operation_id' => $this->operationId,
            'stage' => $this->stage, 'elapsed_ms' => round((hrtime(true) - $this->started) / 1e6, 2),
            'user_id' => $this->request?->user()?->id,
            'organization_id' => $this->request?->user()?->organization_id,
            'actor_organization_id' => $this->request?->user()?->organization_id,
            'route' => $this->request?->route()?->uri(),
            'release' => is_file($revision)
                ? substr(trim((string) file_get_contents($revision)), 0, 12) : 'development',
        ];
    }

    public function event(string $message, array $context = [], string $level = 'info'): void
    {
        try {
            Log::channel('edo')->{$level}($message, [...$this->context(), ...SbisLogPayload::redact($context)]);
        } catch (Throwable $loggingError) {
            // Сбой диагностики не должен прерывать подписание/отправку.
            error_log('EDO diagnostics unavailable; request_id=' . $this->requestId . '; type=' . $loggingError::class);
        }
    }

    public function failure(Throwable $error, int $status, string $code): void
    {
        if ($this->request?->attributes->get('edo_failure_logged')) {
            return;
        }
        $this->request?->attributes->set('edo_failure_logged', true);
        $kind = match (true) {
            $error instanceof ApiException => 'business_rule',
            $error instanceof ValidationException => 'validation',
            $error instanceof \Illuminate\Database\QueryException => 'database',
            $error instanceof ConnectionException => 'transport',
            $error instanceof SbisRpcException => 'provider_rpc',
            default => 'unexpected',
        };
        $message = match ($kind) {
            'business_rule', 'validation', 'transport', 'provider_rpc' => SbisLogPayload::text($error->getMessage()),
            default => 'Unexpected exception; see exception_type, source and trace without arguments',
        };
        $this->event('EDO: operation failed', [
            'http_status' => $status, 'error_code' => $code, 'failure_type' => $kind,
            'exception_type' => $error::class, 'exception_code' => $error->getCode(), 'message' => $message,
            'rpc_error_code' => $error instanceof SbisRpcException ? $error->rpcCode : null,
            'source' => str_replace(base_path() . '/', '', $error->getFile()) . ':' . $error->getLine(),
            'trace' => array_map(static fn (array $frame): array => array_intersect_key(
                $frame,
                array_flip(['file', 'line', 'class', 'function']),
            ), array_slice($error->getTrace(), 0, 8)),
        ], $status >= 500 ? 'error' : 'warning');
    }

    public function end(): void
    {
        $this->request = null;
        $this->data = [];
        $this->stage = 'rpc';
        $this->requestId = (string) Str::uuid();
        $this->operationId = $this->requestId;
        $this->started = hrtime(true);
    }
}
