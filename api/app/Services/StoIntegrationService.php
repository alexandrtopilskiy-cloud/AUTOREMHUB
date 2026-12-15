<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrganizationKind;
use App\Models\Organization;
use App\Models\StoIntegration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class StoIntegrationService
{
    public function __construct(private readonly StoIntegrationApiClient $client) {}

    private function authorize(User $user): void
    {
        abort_unless($user->hasPlatformAccess()
            && $user->organization->kind === OrganizationKind::Station
            && in_array('integrations.manage', $user->access_rights ?? [], true), 403);
    }

    public function connect(User $user, string $code): array
    {
        $this->authorize($user);
        abort_unless(preg_match('/^[A-Za-z0-9_-]{43}$/D', $code), 422);
        // Validate local configuration before persisting a new pending pairing.
        StoIntegrationApiClient::baseUrl();
        $bootstrap = config('sto_integration.bootstrap_token');
        if (!is_string($bootstrap) || strlen($bootstrap) < 43) {
            throw new RuntimeException('STO integration is not configured.');
        }
        $row = DB::transaction(function () use ($user, $code): StoIntegration {
            $org = Organization::query()->lockForUpdate()->findOrFail($user->organization_id);
            abort_unless($org->kind === OrganizationKind::Station, 403);
            $row = StoIntegration::query()->where('organization_id', $org->id)->first();
            if ($row) {
                abort_if($row->revoked_at !== null || $row->cancelling_at !== null, 409);
                if (!$row->active) {
                    abort_unless(hash_equals((string) $row->pairing_code_hash, hash('sha256', $code)), 409);
                }
                return $row;
            }
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $row = new StoIntegration();
            $row->forceFill([
                'tenant_id' => $org->tenant_id,
                'organization_id' => $org->id,
                'connection_id' => (string) Str::uuid(),
                'incoming_token_hash' => hash('sha256', $token),
                'pending_incoming_token' => $token,
                'pairing_code_hash' => hash('sha256', $code),
                'active' => false,
            ])->save();
            return $row;
        });
        if ($row->active) return $this->status($row);

        if ($row->outgoing_token === null) {
            $result = $this->client->exchange($code, $row->connection_id,
                (string) $row->organization_id, $row->pending_incoming_token);
            DB::transaction(function () use ($row, $result): void {
                $current = StoIntegration::query()->lockForUpdate()->findOrFail($row->id);
                abort_if($current->connection_id !== $row->connection_id, 409);
                abort_if($current->cancelling_at !== null && $current->revoked_at === null, 409);
                if ($current->outgoing_token !== null) {
                    abort_unless($current->remote_company_id === $result['companyId']
                        && hash_equals($current->outgoing_token, $result['incomingToken']), 409);
                    return;
                }
                $current->forceFill([
                    'remote_company_id' => $result['companyId'],
                    'outgoing_token' => $result['incomingToken'],
                    'pending_incoming_token' => null,
                ])->save();
                if ($current->revoked_at !== null) {
                    DB::table('sto_revocation_outbox')->where('connection_id', $current->connection_id)
                        ->whereNull('delivered_at')->update(['failed_at' => null, 'next_attempt_at' => now(),
                            'attempts' => DB::raw('attempts + 1'), 'last_error_code' => null, 'updated_at' => now()]);
                }
            });
            $row->refresh();
        }
        abort_if($row->revoked_at !== null, 409);
        $this->client->confirm($row->connection_id, $row->outgoing_token);
        if (!$this->client->ping($row->connection_id, $row->outgoing_token)) {
            throw new RuntimeException('STO connection verification failed.');
        }
        DB::transaction(function () use ($row): void {
            $current = StoIntegration::query()->lockForUpdate()->findOrFail($row->id);
            abort_if($current->revoked_at !== null || $current->cancelling_at !== null || $current->connection_id !== $row->connection_id, 409);
            $current->forceFill(['active' => true, 'pairing_code_hash' => null])->save();
        });
        return $this->status($row->refresh());
    }

    public function cancel(User $user): array
    {
        $this->authorize($user);
        $row = DB::transaction(function () use ($user): StoIntegration {
            $row = StoIntegration::query()->where('organization_id', $user->organization_id)
                ->where('tenant_id', $user->tenantId())->lockForUpdate()->firstOrFail();
            abort_if($row->active || $row->revoked_at !== null || $row->outgoing_token !== null, 409);
            $row->forceFill(['cancelling_at' => $row->cancelling_at ?? now()])->save();
            return $row;
        });
        $outcome = $this->client->cancel($row->connection_id, (string) $row->organization_id);
        return DB::transaction(function () use ($row, $outcome): array {
            $current = StoIntegration::query()->lockForUpdate()->findOrFail($row->id);
            abort_if($current->connection_id !== $row->connection_id || $current->active
                || $current->revoked_at !== null || $current->outgoing_token !== null
                || $current->cancelling_at === null, 409);
            if ($outcome === 'registered') {
                $current->forceFill(['cancelling_at' => null])->save();
                return $this->status($current);
            }
            $current->delete();
            return ['active' => false, 'state' => 'unconnected'];
        });
    }

    public function authenticate(string $token): ?StoIntegration
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) return null;
        return StoIntegration::query()->where('incoming_token_hash', hash('sha256', $token))
            ->where('active', true)->whereNull('revoked_at')
            ->whereHas('organization', fn ($query) => $query->where('kind', OrganizationKind::Station->value))
            ->first();
    }

    public function current(User $user): array
    {
        $this->authorize($user);
        $row = StoIntegration::query()->where('organization_id', $user->organization_id)
            ->where('tenant_id', $user->tenantId())->first();
        return $row ? $this->status($row) : ['active' => false, 'state' => 'unconnected'];
    }

    public function check(User $user): array
    {
        $this->authorize($user);
        $row = StoIntegration::query()->where('organization_id', $user->organization_id)
            ->where('tenant_id', $user->tenantId())->first();
        if (!$row || !$row->active || $row->revoked_at !== null || !$row->outgoing_token) {
            return ['reachable' => false, 'checkedAt' => now()->toIso8601String()];
        }
        try {
            $reachable = $this->client->ping($row->connection_id, $row->outgoing_token);
        } catch (\Throwable) {
            $reachable = false;
        }
        return ['reachable' => $reachable, 'checkedAt' => now()->toIso8601String()];
    }

    public function revoke(User $user): array
    {
        $this->authorize($user);
        $row = DB::transaction(function () use ($user): StoIntegration {
            $row = StoIntegration::query()->where('organization_id', $user->organization_id)
                ->where('tenant_id', $user->tenantId())->lockForUpdate()->firstOrFail();
            $wasRevoked = $row->revoked_at !== null;
            $row->forceFill(['active' => false, 'revoked_at' => $row->revoked_at ?? now()])->save();
            if (!$wasRevoked) {
                DB::table('sto_revocation_outbox')->insertOrIgnore([
                    'connection_id' => $row->connection_id,
                    'next_attempt_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            return $row;
        });
        return $this->status($row);
    }

    public function receiveRevocation(string $connectionId, string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) return null;

        return DB::transaction(function () use ($connectionId, $token): ?array {
            $row = StoIntegration::query()->where('connection_id', $connectionId)
                ->where('incoming_token_hash', hash('sha256', $token))
                ->lockForUpdate()->first();
            if (!$row) return null;

            $row->forceFill(['active' => false, 'revoked_at' => $row->revoked_at ?? now()])->save();
            return ['connectionId' => $row->connection_id, 'state' => 'revoked'];
        });
    }

    private function status(StoIntegration $row): array
    {
        $event = $row->revoked_at !== null
            ? DB::table('sto_revocation_outbox')->where('connection_id', $row->connection_id)->first()
            : null;
        return [
            'revocationSync' => $row->revoked_at === null ? null : (!$event ? 'unknown' :
                ($event->delivered_at ? 'delivered' : ($event->failed_at ? 'failed' : 'pending'))),
            'connectionId' => $row->connection_id,
            'companyId' => $row->remote_company_id,
            'active' => $row->active,
            'canCancel' => !$row->active && $row->revoked_at === null && $row->outgoing_token === null,
            'state' => $row->revoked_at !== null ? 'revoked' : ($row->active ? 'active' : ($row->cancelling_at !== null ? 'cancelling' : 'pending')),
            'revokedAt' => $row->revoked_at?->toISOString(),
        ];
    }
}
