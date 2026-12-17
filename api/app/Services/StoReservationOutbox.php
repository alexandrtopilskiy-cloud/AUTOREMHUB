<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrganizationKind;
use App\Exceptions\ApiException;
use App\Exceptions\StoReservationException;
use App\Models\RepairRequest;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\WorkType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Internal command journal. Only authorized server-side lifecycle flows may
 * enqueue; never route browser payloads directly to this service. */
final class StoReservationOutbox
{
    private const BINDINGS = 'sto_request_reservations';
    private const COMMANDS = 'sto_reservation_outbox';

    public function __construct(private readonly StoIntegrationApiClient $client) {}

    private function conflict(string $code): never
    {
        throw new ApiException(409, $code, 'Не удалось подготовить команду резервирования СТО. Проверьте состояние заявки.');
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private static function decode(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true, 64, JSON_THROW_ON_ERROR);
    }

    private function currentConnection(RepairRequest $request): ?StoIntegration
    {
        $station = Station::query()->where('tenant_id', $request->tenant_id)
            ->whereKey($request->assigned_station_id)->where('active', true)
            ->whereHas('organization', fn ($query) => $query
                ->where('tenant_id', $request->tenant_id)->where('kind', OrganizationKind::Station->value))
            ->first();
        if (!$station) {
            return null;
        }
        return StoIntegration::query()->where('tenant_id', $request->tenant_id)
            ->where('organization_id', $station->organization_id)
            ->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->first();
    }

    private function assertCatalog(RepairRequest $request, array $availability): void
    {
        $lines = $request->workLines()->orderBy('id')->limit(51)->get(['uuid', 'work_type_id']);
        $operations = $availability['operations'] ?? [];
        if ($lines->isEmpty() || $lines->count() > 50 || array_column($operations, 'operationId') !== $lines->pluck('uuid')->all()) {
            $this->conflict('STO_WORK_SET_CHANGED');
        }
        $types = WorkType::query()->where('tenant_id', $request->tenant_id)->where('active', true)
            ->whereNull('archived_at')->whereIn('id', $lines->pluck('work_type_id')->filter()->unique()->values())
            ->get(['id', 'group_code', 'group_name'])->keyBy('id');
        foreach ($lines as $index => $line) {
            $operation = $operations[$index];
            $type = $types->get($line->work_type_id);
            if (!$type || $operation['workTypeId'] !== (string) $type->id
                || $operation['groupCode'] !== $type->group_code || $operation['groupName'] !== $type->group_name) {
                $this->conflict('STO_WORK_SET_CHANGED');
            }
        }
    }

    /**
     * Persist intent under the same request row lock as normal ARH mutations.
     * The trusted caller supplies server-derived availability/selected route
     * only for hold/rebook. No HTTP, no stage transition, no token persisted.
     * Later lifecycle wiring must reserve a newer request revision before
     * preparing another command for an already delivered reservation.
     */
    public function enqueue(
        int $tenantId, string $requestUuid, int $revision, string $action,
        ?array $availability = null, ?array $route = null,
    ): string {
        if (!in_array($action, ['hold', 'rebook', 'confirm', 'release'], true)) {
            throw new InvalidArgumentException('Invalid reservation action.');
        }
        return DB::transaction(function () use ($tenantId, $requestUuid, $revision, $action, $availability, $route): string {
            $request = RepairRequest::query()->where('tenant_id', $tenantId)->where('uuid', $requestUuid)
                ->lock(RepairRequest::ROW_LOCK)->firstOrFail();
            $stage = $request->stage->value;
            if ($request->revision !== $revision
                || !in_array($stage, match ($action) { 'hold', 'rebook' => [1], 'confirm' => [2], 'release' => [1, 2] }, true)) {
                $this->conflict('STO_STALE_REQUEST');
            }
            $connection = $this->currentConnection($request);
            if (!$connection || !is_string($connection->outgoing_token)) {
                $this->conflict('STO_CONNECTION_UNAVAILABLE');
            }
            StoReservationContract::assertToken($connection->outgoing_token);
            $binding = DB::table(self::BINDINGS)->where('repair_request_id', $request->id)->lockForUpdate()->first();
            if ($binding && ($binding->connection_id !== $connection->connection_id || (int) $binding->station_id !== (int) $request->assigned_station_id)) {
                $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
            }
            if (!$binding && $action !== 'hold') {
                $this->conflict('STO_RESERVATION_REQUIRED');
            }
            $previous = $binding ? DB::table(self::COMMANDS)->where('binding_id', $binding->id)->where('revision', $revision)->first() : null;
            if ($previous && $previous->action !== $action) {
                $this->conflict('STO_COMMAND_CONFLICT');
            }
            if ($binding && !$previous && (DB::table(self::COMMANDS)->where('binding_id', $binding->id)->where('status', '<>', 'delivered')->exists()
                || $action === 'hold' || $binding->remote_state !== 'HELD' || $revision <= $binding->remote_revision)) {
                $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
            }
            $commandId = $previous?->command_id ?? (string) Str::uuid();
            $placement = in_array($action, ['hold', 'rebook'], true);
            $reservationId = $previous ? $previous->reservation_id : ($action === 'hold' ? null : $binding?->remote_reservation_id);
            $currentRoute = $placement ? null : ($previous ? self::decode($previous->current_route) : self::decode($binding?->remote_route));
            if ($placement) {
                if (!$availability || !$route || ($availability['connectionId'] ?? null) !== $connection->connection_id) {
                    $this->conflict('STO_INVALID_PLAN');
                }
                $payload = ['requestId' => $requestUuid, 'commandId' => $commandId, 'revision' => $revision,
                    'availability' => $availability, 'route' => $route];
            } else {
                if ($availability !== null || $route !== null) {
                    throw new InvalidArgumentException('Unexpected reservation placement.');
                }
                $payload = ['connectionId' => $connection->connection_id, 'requestId' => $requestUuid,
                    'commandId' => $commandId, 'revision' => $revision];
            }
            // Strict shape and complete operation/route validation, even before the first DB write.
            StoReservationContract::command($action, $payload, $reservationId, $currentRoute);
            if ($placement) {
                $this->assertCatalog($request, $availability);
            }
            $hash = hash('sha256', self::encode([$action, $reservationId, $payload, $currentRoute]));
            if ($previous) {
                if ($previous->intent_hash !== $hash) {
                    $this->conflict('STO_COMMAND_CONFLICT');
                }
                return $previous->command_id;
            }
            if ($binding) {
                $bindingId = $binding->id;
            } else {
                $bindingId = DB::table(self::BINDINGS)->insertGetId([
                    'tenant_id' => $tenantId, 'repair_request_id' => $request->id, 'request_uuid' => $requestUuid,
                    'station_id' => $request->assigned_station_id, 'connection_id' => $connection->connection_id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table(self::COMMANDS)->insert([
                'command_id' => $commandId, 'binding_id' => $bindingId, 'action' => $action, 'revision' => $revision,
                'source_stage' => $stage, 'reservation_id' => $reservationId,
                'payload' => self::encode($payload), 'current_route' => $currentRoute === null ? null : self::encode($currentRoute),
                'intent_hash' => $hash, 'status' => 'pending', 'next_attempt_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $commandId;
        });
    }

    /** Short DB-only claim; competing workers skip locked rows. Lease covers
     * both the fixed-timeout command and one status request. */
    private function claim(): ?object
    {
        return DB::transaction(function (): ?object {
            $row = DB::table(self::COMMANDS)->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                ->orderBy('next_attempt_at')->orderBy('command_id')->lock('for update skip locked')->first();
            if (!$row) {
                return null;
            }
            $row->lease_token = (string) Str::uuid();
            $row->attempts = (int) $row->attempts + 1;
            DB::table(self::COMMANDS)->where('command_id', $row->command_id)->update([
                'lease_token' => $row->lease_token, 'lease_until' => now()->addMinutes(2),
                'attempts' => $row->attempts, 'updated_at' => now(),
            ]);
            return $row;
        });
    }

    private function fresh(?RepairRequest $request, object $binding, object $command, array $payload): bool
    {
        if (!$request || $request->uuid !== $binding->request_uuid || (int) $request->tenant_id !== (int) $binding->tenant_id
            || (int) $request->assigned_station_id !== (int) $binding->station_id
            || $request->revision !== (int) $command->revision || $request->stage->value !== (int) $command->source_stage) {
            return false;
        }
        if (in_array($command->action, ['hold', 'rebook'], true)) {
            try {
                $this->assertCatalog($request, $payload['availability']);
            } catch (\Throwable) {
                return false;
            }
        }
        $connection = $this->currentConnection($request);
        return $connection && $connection->connection_id === $binding->connection_id;
    }

    private function leaseQuery(object $command)
    {
        return DB::table(self::COMMANDS)->where('command_id', $command->command_id)
            ->where('lease_token', $command->lease_token)->where('status', 'pending');
    }

    private function review(object $command, string $reason, ?array $observed = null): void
    {
        $this->leaseQuery($command)->update([
            'status' => 'needs_review', 'last_error_code' => $reason, 'next_attempt_at' => null,
            'lease_token' => null, 'lease_until' => null, 'receipt' => $observed === null ? null : self::encode($observed),
            'updated_at' => now(),
        ]);
    }

    private function retry(object $command, StoReservationException $error): void
    {
        $delay = max($error->retryAfterSeconds ?? 0, min(3600, 15 * (2 ** min($command->attempts, 8))));
        $this->leaseQuery($command)->update([
            'last_error_code' => $error->reason, 'next_attempt_at' => now()->addSeconds($delay),
            'lease_token' => null, 'lease_until' => null, 'updated_at' => now(),
        ]);
    }

    private static function matches(array $state, array $expected): bool
    {
        return $state['connectionId'] === $expected['connectionId'] && $state['requestId'] === $expected['requestId']
            && ($expected['reservationId'] === null || $state['reservationId'] === $expected['reservationId'])
            && $state['revision'] === $expected['revision'] && $state['state'] === $expected['state']
            && $state['route'] === $expected['route'];
    }

    /** Persist the verified remote effect even if ARH moved meanwhile. Only
     * mark delivered if the local intent is still current; never change stage. */
    private function complete(object $command, object $binding, array $payload, array $receipt, string $resolution): void
    {
        DB::transaction(function () use ($command, $binding, $payload, $receipt, $resolution): void {
            $request = RepairRequest::query()->whereKey($binding->repair_request_id)
                ->where('tenant_id', $binding->tenant_id)->lock(RepairRequest::ROW_LOCK)->first();
            $current = DB::table(self::BINDINGS)->where('id', $binding->id)->lockForUpdate()->first();
            if (!$current || !$this->leaseQuery($command)->lockForUpdate()->first()) {
                return; // A later leased attempt owns completion.
            }
            if (($current->remote_reservation_id !== null && $current->remote_reservation_id !== $receipt['reservationId'])
                || ($current->remote_revision !== null && (int) $current->remote_revision >= $receipt['revision'])) {
                $this->review($command, 'remote_diverged', $receipt);
                return;
            }
            DB::table(self::BINDINGS)->where('id', $binding->id)->update([
                'remote_reservation_id' => $receipt['reservationId'], 'remote_state' => $receipt['state'],
                'remote_revision' => $receipt['revision'], 'remote_route' => self::encode($receipt['route']), 'updated_at' => now(),
            ]);
            $fresh = $this->fresh($request, $current, $command, $payload);
            $this->leaseQuery($command)->update([
                'status' => $fresh ? 'delivered' : 'needs_review',
                'resolution' => $resolution, 'receipt' => self::encode($receipt),
                'delivered_at' => $fresh ? now() : null, 'last_error_code' => $fresh ? null : 'stale_local_request',
                'lease_token' => null, 'lease_until' => null, 'next_attempt_at' => null, 'updated_at' => now(),
            ]);
        });
    }

    /** No database transaction spanning HTTP. Ambiguity retains the same
     * command UUID; status may prove an identical remote effect, not UUID execution. */
    private function deliver(object $command): void
    {
        $binding = DB::table(self::BINDINGS)->where('id', $command->binding_id)->first();
        if (!$binding) {
            $this->review($command, 'binding_missing');
            return;
        }
        try {
            $payload = self::decode($command->payload);
            $route = self::decode($command->current_route);
            $expected = StoReservationContract::command($command->action, $payload, $command->reservation_id, $route);
            if ($expected['connectionId'] !== $binding->connection_id || $expected['requestId'] !== $binding->request_uuid
                || $expected['revision'] !== (int) $command->revision || $payload['commandId'] !== $command->command_id
                || !hash_equals($command->intent_hash, hash('sha256', self::encode([$command->action, $command->reservation_id, $payload, $route])))) {
                $this->review($command, 'invalid_saved_command');
                return;
            }
            $connection = StoIntegration::query()->where('connection_id', $binding->connection_id)
                ->where('tenant_id', $binding->tenant_id)->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->first();
            if (!$connection || !is_string($connection->outgoing_token)) {
                $this->review($command, 'connection_unavailable');
                return;
            }
            $token = $connection->outgoing_token;
            StoReservationContract::assertToken($token);
        } catch (\Throwable) {
            $this->review($command, 'invalid_saved_command');
            return;
        }
        $request = RepairRequest::query()->whereKey($binding->repair_request_id)->where('tenant_id', $binding->tenant_id)->first();
        $fresh = $this->fresh($request, $binding, $command, $payload);

        if (!$fresh) {
            // If this claim follows a possibly interrupted attempt, reconcile
            // read-only. Never submit a stale mutation to STO.
            if ($command->attempts > 1) {
                try {
                    $observed = $this->client->reservationStatus($token, $binding->connection_id, $binding->request_uuid, $command->reservation_id);
                    if (self::matches($observed, $expected)) {
                        $this->complete($command, $binding, $payload, $observed, 'status');
                        return;
                    }
                    $this->review($command, 'stale_local_request', $observed);
                    return;
                } catch (StoReservationException) {
                    // Preserve unresolved intent for review.
                }
            }
            $this->review($command, 'stale_local_request');
            return;
        }
        try {
            $receipt = $this->client->reservationCommand($token, $command->action, $payload, $command->reservation_id, $route);
        } catch (StoReservationException $error) {
            if ($error->kind === 'retryable') {
                $this->retry($command, $error);
                return;
            }
            if (in_array($error->kind, ['ambiguous', 'conflict', 'not_found'], true)) {
                try {
                    $observed = $this->client->reservationStatus($token, $binding->connection_id, $binding->request_uuid, $command->reservation_id);
                } catch (StoReservationException $statusError) {
                    if ($error->kind === 'ambiguous' && ($statusError->kind === 'ambiguous' || $statusError->kind === 'retryable'
                        || ($command->action === 'hold' && $statusError->kind === 'not_found'))) {
                        $this->retry($command, $error);
                    } else {
                        $this->review($command, $error->reason);
                    }
                    return;
                }
                if (self::matches($observed, $expected)) {
                    $this->complete($command, $binding, $payload, $observed, 'status');
                    return;
                }
                // Retry a transport-ambiguous follow-up only if the previous
                // authoritative state is still present, not a divergent route.
                if ($binding->remote_reservation_id === $observed['reservationId']
                    && (int) $binding->remote_revision === $observed['revision'] && $binding->remote_state === $observed['state']
                    && self::decode($binding->remote_route) === $observed['route']) {
                    if ($error->kind === 'ambiguous') {
                        $this->retry($command, $error);
                    } else {
                        $this->review($command, $error->reason, $observed);
                    }
                    return;
                }
                $this->review($command, 'remote_diverged', $observed);
                return;
            }
            $this->review($command, $error->reason);
            return;
        }
        $this->complete($command, $binding, $payload, $receipt, 'command');
    }

    public function deliverDue(int $limit = 20): int
    {
        $count = 0;
        while ($count < max(1, min(20, $limit)) && ($command = $this->claim())) {
            $this->deliver($command);
            $count++;
        }
        return $count;
    }
}
