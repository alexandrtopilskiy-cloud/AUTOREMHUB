<?php

declare(strict_types=1);

namespace App\Services;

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

    public function ping(string $connectionId, string $token): bool
    {
        $response = $this->client($token)->get('ping');
        return $response->successful() && $response->json('active') === true
            && $response->json('connectionId') === $connectionId;
    }
}
