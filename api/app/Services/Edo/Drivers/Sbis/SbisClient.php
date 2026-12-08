<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

use App\Enums\Edo\EdoProvider;
use App\Models\Organization;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * JSON-RPC клиент СБИС (API ЭДО).
 *
 * Логин — organizations.edo_client_id, пароль — organizations.edo_refresh_token,
 * идентификатор сессии (X-SBISSessionID) — organizations.edo_token
 * (оба поля зашифрованы cast'ом модели).
 */
final class SbisClient
{
    private const SESSION_TTL_SECONDS = 3 * 3600;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $authUrl,
        private readonly Organization $organization,
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 10,
    ) {
    }

    /**
     * Выполняет JSON-RPC запрос к СБИС. При истёкшей сессии один раз
     * переавторизуется и повторяет запрос.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = []): array
    {
        $trace = app(\App\Services\Edo\EdoDiagnostics::class);
        $started = hrtime(true);
        $rpcId = (string) Str::uuid();
        $attempt = 1;
        $response = null;
        $context = ['rpc_id' => $rpcId, 'organization_id' => $this->organization->id, 'method' => $method];
        $trace->event("SBIS: {$method}", [...$context, 'request_summary' => self::summary($params)]);
        try {
            $response = $this->rawRequest($method, $params, $this->sessionId(), $rpcId);
            if ($this->isSessionError($response)) {
                $attempt = 2;
                $trace->event('SBIS: session retry', [...$context, 'attempt' => $attempt]);
                $this->forgetSession();
                $response = $this->rawRequest($method, $params, $this->sessionId(), $rpcId);
            }
            $result = $this->decode($response);
            $trace->event('SBIS: RPC result', [
                ...$context, 'attempts' => $attempt, 'http_status' => $response->status(),
                'duration_ms' => round((hrtime(true) - $started) / 1e6, 2),
                'summary' => self::summary($result),
                'rpc_envelope_valid' => is_array($response->json()) && array_key_exists('result', $response->json()),
                ...(in_array($method, [
                    'СБИС.ПрочитатьДокумент', 'СБИС.ПодготовитьДействие', 'СБИС.ЗаписатьДокумент',
                    'СБИС.ЗаписатьВложение', 'СБИС.ВыполнитьДействие',
                ], true) ? ['request' => SbisLogPayload::redact($params),
                    'response' => SbisLogPayload::redact($result)] : []),
            ]);

            return $result;
        } catch (\Throwable $e) {
            $trace->event('SBIS: RPC failed', [
                ...$context, 'attempts' => $attempt, 'http_status' => $response?->status(),
                'duration_ms' => round((hrtime(true) - $started) / 1e6, 2),
                'exception_type' => $e::class,
                'rpc_error_code' => $e instanceof SbisRpcException ? $e->rpcCode : null,
                'message' => $e instanceof \Illuminate\Database\QueryException
                    ? 'Database error: ' . $e->getCode() : SbisLogPayload::text($e->getMessage()),
                'request' => SbisLogPayload::redact($params),
            ], 'error');
            throw $e;
        }
    }

    /** Краткая сводка не должна менять обработку неоднозначного ответа. */
    private static function summary(array $value): array
    {
        $documents = SbisSigningResponse::objects($value['Документ'] ?? $value);
        $document = $documents[0] ?? [];
        $stages = SbisSigningResponse::objects($document['Этап'] ?? []);

        return [
            'document_count' => count($documents), 'external_id' => $document['Идентификатор'] ?? null,
            'type' => $document['Тип'] ?? null, 'state' => $document['Состояние'] ?? null,
            'revisions' => array_column(SbisSigningResponse::objects($document['Редакция'] ?? []), 'Идентификатор'),
            'attachment_count' => count(SbisSigningResponse::objects($document['Вложение'] ?? [])),
            'stages' => array_map(static fn (array $stage): array => [
                'id' => $stage['Идентификатор'] ?? null, 'name' => $stage['Название'] ?? null,
                'attachment_count' => count(SbisSigningResponse::objects($stage['Вложение'] ?? [])),
                'actions' => array_map(static fn (array $action): array => array_intersect_key(
                    $action,
                    array_flip(['Название', 'ТребуетПодписания', 'ТребуетКомментария']),
                ), SbisSigningResponse::objects($stage['Действие'] ?? [])),
            ], $stages),
        ];
    }

    /**
     * Авторизация по логину и паролю (СБИС.Аутентифицировать).
     * Сохраняет идентификатор сессии в организации.
     */
    public function login(): string
    {
        $login = (string) ($this->organization->edo_client_id ?? '');
        $password = (string) ($this->organization->edo_refresh_token ?? '');

        if ($login === '' || $password === '') {
            throw new RuntimeException("У организации «{$this->organization->name}» не заполнены логин или пароль СБИС (edo:sbis-connect).");
        }

        $response = Http::timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withHeaders(['Content-Type' => 'application/json-rpc;charset=utf-8'])
            ->post($this->authUrl, [
                'jsonrpc' => '2.0',
                'method'  => 'СБИС.Аутентифицировать',
                'params'  => ['Логин' => $login, 'Пароль' => $password],
                'id'      => Str::uuid()->toString(),
            ]);

        $result = $response->json();

        if ($response->failed() || isset($result['error']) || !is_string($result['result'] ?? null)) {
            app(\App\Services\Edo\EdoDiagnostics::class)->event(
                'SBIS: authentication failed',
                ['organization_id' => $this->organization->id,
                    'http_status' => $response->status(), 'rpc_error_code' => $result['error']['code'] ?? null],
                'error',
            );

            throw new RuntimeException('Ошибка авторизации в СБИС. Проверьте логин, пароль и права аккаунта.');
        }

        $sessionId = $result['result'];

        $this->organization->forceFill([
            'edo_provider'         => EdoProvider::Sbis,
            'edo_token'            => $sessionId,
            'edo_token_expires_at' => now()->addSeconds(self::SESSION_TTL_SECONDS - 60),
            'edo_registered_at'    => $this->organization->edo_registered_at ?? now(),
        ])->save();

        return $sessionId;
    }

    /**
     * @return array<string, mixed>
     */
    public function readDocument(string $externalId): array
    {
        return $this->request('СБИС.ПрочитатьДокумент', [
            'Документ' => ['Идентификатор' => $externalId],
        ]);
    }

    /**
     * Скачивает файл по ссылке СБИС (Файл.Ссылка) с сессией организации.
     * Возвращает содержимое в base64.
     */
    public function downloadBase64(string $url): string
    {
        $get = fn (string $sessionId): Response => Http::withHeaders([
            'X-SBISSessionID' => $sessionId,
            'User-Agent'      => 'AUTOREMHUB/1.0',
        ])
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->get($url);

        $trace = app(\App\Services\Edo\EdoDiagnostics::class);
        $started = hrtime(true);
        $context = ['organization_id' => $this->organization->id, 'host' => parse_url($url, PHP_URL_HOST)];
        $trace->event('SBIS: file download started', $context);
        try {
            $response = $get($this->sessionId());
            if ($response->status() === 401 || $response->status() === 403) {
                $trace->event('SBIS: file download session retry', $context);
                $this->forgetSession();
                $response = $get($this->sessionId());
            }
            if ($response->failed()) {
                throw new RuntimeException("Не удалось скачать файл из СБИС: HTTP {$response->status()}");
            }
            $trace->event('SBIS: file download completed', [
                ...$context, 'http_status' => $response->status(), 'bytes' => strlen($response->body()),
                'duration_ms' => round((hrtime(true) - $started) / 1e6, 2),
            ]);

            return base64_encode($response->body());
        } catch (\Throwable $e) {
            $trace->event('SBIS: file download failed', [
                ...$context, 'duration_ms' => round((hrtime(true) - $started) / 1e6, 2),
                'exception_type' => $e::class, 'message' => $e instanceof \Illuminate\Database\QueryException
                    ? 'Database error: ' . $e->getCode() : SbisLogPayload::text($e->getMessage()),
            ], 'error');
            throw $e;
        }
    }

    private function sessionId(): string
    {
        $token = (string) ($this->organization->edo_token ?? '');
        $expires = $this->organization->edo_token_expires_at;

        if ($token !== '' && ($expires === null || $expires->isFuture())) {
            return $token;
        }

        return $this->login();
    }

    private function forgetSession(): void
    {
        $this->organization->forceFill([
            'edo_token'            => null,
            'edo_token_expires_at' => null,
        ])->save();

        Log::channel('edo')->info("SBIS: сессия организации {$this->organization->id} сброшена");
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rawRequest(string $method, array $params, string $sessionId, string $rpcId): Response
    {
        return Http::withHeaders([
            'X-SBISSessionID' => $sessionId,
            'Content-Type'    => 'application/json-rpc;charset=utf-8',
            'Accept'          => 'application/json-rpc',
            'User-Agent'      => 'AUTOREMHUB/1.0',
        ])
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->post($this->baseUrl, [
                'jsonrpc' => '2.0',
                'method'  => $method,
                'params'  => $params,
                'id'      => $rpcId,
            ]);
    }

    private function isSessionError(Response $response): bool
    {
        if ($response->status() === 401) {
            return true;
        }

        $message = mb_strtolower((string) ($response->json('error.message') ?? ''));

        return $message !== '' && (str_contains($message, 'сесси') || str_contains($message, 'авториз') || str_contains($message, 'unauthorized'));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $result = $response->json();

        if (is_array($result) && isset($result['error'])) {
            app(\App\Services\Edo\EdoDiagnostics::class)->event(
                'SBIS: provider error',
                ['error' => SbisLogPayload::redact($result['error'])],
                'error',
            );
            $error = $result['error'];
            $details = is_array($error) ? trim((string) ($error['details'] ?? '')) : '';

            throw new SbisRpcException(
                is_array($error) ? (string) ($error['message'] ?? '') : (string) $error,
                is_array($error) ? ($error['code'] ?? null) : null,
                $details,
            );
        }

        if ($response->failed()) {
            app(\App\Services\Edo\EdoDiagnostics::class)->event(
                'SBIS: HTTP failed',
                ['http_status' => $response->status()],
                'error',
            );

            throw new RuntimeException("Ошибка HTTP при запросе к СБИС: {$response->status()}");
        }

        $value = is_array($result) ? ($result['result'] ?? []) : [];

        return is_array($value) ? $value : ['value' => $value];
    }
}
