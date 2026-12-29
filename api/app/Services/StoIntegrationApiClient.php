<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\StoReservationException;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class StoIntegrationApiClient
{
    public static function baseUrl(): string
    {
        $url = rtrim((string) config('sto_integration.base_url'), '/');
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '/api/integrations/v1') {
            throw new RuntimeException('Invalid STO integration base URL.');
        }
        return $url;
    }

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl(self::baseUrl())
            ->acceptJson()->asJson()->withToken($token)
            ->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false]);
    }

    public function exchange(string $code, string $connectionId, string $organizationId, string $incomingToken): array
    {
        $bootstrap = config('sto_integration.bootstrap_token');
        if (!is_string($bootstrap) || strlen($bootstrap) < 43) {
            throw new RuntimeException('STO integration is not configured.');
        }

        $response = $this->client($bootstrap)->post('pairing/exchange', [
            'code' => $code,
            'connectionId' => $connectionId,
            'remoteOrganizationId' => $organizationId,
            'outgoingToken' => $incomingToken,
        ]);
        $data = $response->json();
        if (!$response->successful() || !is_array($data)
            || ($data['connectionId'] ?? null) !== $connectionId
            || !is_string($data['companyId'] ?? null) || $data['companyId'] === ''
            || !is_string($data['incomingToken'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $data['incomingToken'])) {
            throw new RuntimeException('STO pairing exchange failed.');
        }
        return $data;
    }

    public function cancel(string $connectionId, string $organizationId): string
    {
        $bootstrap = config('sto_integration.bootstrap_token');
        if (!is_string($bootstrap) || strlen($bootstrap) < 43) {
            throw new RuntimeException('STO integration is not configured.');
        }
        $response = $this->client($bootstrap)->post('pairing/cancel', [
            'connectionId' => $connectionId,
            'remoteOrganizationId' => $organizationId,
        ]);
        if (!$response->successful() || $response->json('connectionId') !== $connectionId
            || $response->json('remoteOrganizationId') !== $organizationId
            || !in_array($response->json('state'), ['cancelled', 'registered'], true)) {
            throw new RuntimeException('STO cancellation not confirmed.');
        }
        return $response->json('state');
    }

    public function confirm(string $connectionId, string $token): void
    {
        $response = $this->client($token)->post('pairing/confirm', ['connectionId' => $connectionId]);
        if (!$response->successful() || $response->json('active') !== true) {
            throw new RuntimeException('STO pairing confirmation failed.');
        }
    }

    /** Read-only advisory schedule query. The caller validates the peer contract. */
    public function availability(string $token, array $payload): Response
    {
        return $this->client($token)->post('schedule/availability', $payload);
    }

    /**
     * Internal transport for a persisted command. No automatic retries or new
     * command IDs. The future outbox must reconcile any non-success.
     */
    public function reservationCommand(
        string $token,
        string $action,
        array $payload,
        ?string $reservationId = null,
        ?array $currentRoute = null,
    ): array {
        StoReservationContract::assertToken($token);
        $expected = StoReservationContract::command($action, $payload, $reservationId, $currentRoute);
        $path = $action === 'hold' ? 'reservations' : 'reservations/'.$reservationId.'/'.$action;
        return $this->reservationHttp(fn () => $this->client($token)->post($path, $payload), $expected);
    }

    /** Recover current state by known request UUID even if the hold response was lost. */
    public function reservationStatus(string $token, string $connectionId, string $requestId, ?string $reservationId = null): array
    {
        StoReservationContract::assertToken($token);
        $expected = StoReservationContract::lookup($connectionId, $requestId, $reservationId);
        return $this->reservationHttp(
            fn () => $reservationId === null
                ? $this->client($token)->get('reservations', ['requestId' => $requestId])
                : $this->client($token)->get('reservations/'.$reservationId),
            $expected,
        );
    }

    private function reservationHttp(Closure $send, array $expected): array
    {
        try {
            $response = $send();
        } catch (\Throwable) {
            // Timeouts and broken connections may occur after STO commits.
            // Do not append the original exception, which may contain secrets.
            throw new StoReservationException('ambiguous', 'transport_failure');
        }
        return StoReservationContract::decode($response, $expected);
    }

    /** Exact receipt validation. Retrying the same persisted command is safe. */
    public function productionCommand(string $token, string $reservationId, array $payload): array
    {
        StoReservationContract::assertToken($token);
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reservationId)) {
            return ['ok' => false, 'error' => 'invalid_reservation_id'];
        }
        $response = $this->client($token)->post('reservations/'.$reservationId.'/production', $payload);
        $data = $response->json();
        if (!$response->successful()) {
            $error = $data['error'] ?? null;
            return ['ok' => false, 'error' => is_string($error) && preg_match('/^[a-z_]{1,64}$/D', $error) ? $error : 'peer_failure'];
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['reservationId'] ?? null) !== $reservationId) {
            return ['ok' => false, 'error' => 'invalid_receipt'];
        }
        foreach (['connectionId', 'requestId', 'commandId', 'revision', 'stage'] as $key) {
            if (($data[$key] ?? null) !== $payload[$key]) {
                return ['ok' => false, 'error' => 'invalid_receipt'];
            }
        }
        $order = $data['orderId'] ?? null;
        if (!array_key_exists('orderId', $data) || (in_array($payload['stage'], [7, 10], true)
            ? !is_string($order) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $order)
                || ($payload['stage'] === 10 && $order !== ($payload['payment']['orderId'] ?? null))
            : $order !== null)) {
            return ['ok' => false, 'error' => 'invalid_receipt'];
        }
        return ['ok' => true, 'orderId' => $order];
    }

    /** Read-only preflight of an acknowledged production snapshot, never a posting command. */
    public function productionReadiness(string $token, string $reservationId, array $payload): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reservationId)) {
            return ['ok' => false, 'error' => 'invalid_reservation_id'];
        }
        try {
            StoReservationContract::assertToken($token);
            $response = $this->client($token)->post('reservations/'.$reservationId.'/production/readiness', $payload);
            $data = $response->json();
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'transport_failure'];
        }
        if (!$response->successful()) {
            $error = $data['error'] ?? null;
            return ['ok' => false, 'error' => is_string($error) && preg_match('/^[a-z_]{1,64}$/D', $error) ? $error : 'peer_failure'];
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['ready'] ?? null) !== true || ($data['reservationId'] ?? null) !== $reservationId) {
            return ['ok' => false, 'error' => 'invalid_receipt'];
        }
        foreach (['connectionId', 'requestId', 'commandId', 'revision', 'stage'] as $key) {
            if (($data[$key] ?? null) !== $payload[$key]) {
                return ['ok' => false, 'error' => 'invalid_receipt'];
            }
        }
        return ['ok' => true];
    }

    public function ping(string $connectionId, string $token): bool
    {
        $response = $this->client($token)->get('ping');
        return $response->successful() && $response->json('active') === true
            && $response->json('connectionId') === $connectionId;
    }
}
