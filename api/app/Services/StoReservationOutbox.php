<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\CustomerSlotDecisionDto;
use App\DTO\StationDecisionDto;
use App\DTO\UserDto;
use App\DTO\TransitionDto;
use App\DTO\UpdateRepairRequestDto;
use App\Enums\ApprovalDecision;
use App\Enums\OrganizationKind;
use App\Enums\RepairStage;
use App\Enums\ReviewContext;
use App\Enums\TransitionAction;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Exceptions\StoReservationException;
use App\Models\RepairRequest;
use App\Models\RequestEvent;
use App\Models\RequestStatusPeriod;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\WorkType;
use App\Models\User;
use App\Support\AgentDiscount;
use DateTimeImmutable;
use DateTimeZone;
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

    private static function isExpiry(?array $intent): bool
    {
        return ($intent['expiry'] ?? false) === true;
    }

    private static function allowedStage(string $action, int $stage, ?array $intent = null): bool
    {
        if (self::isExpiry($intent)) {
            return $action === 'release' && in_array($stage, [1, 2, 3], true);
        }
        return in_array($stage, match ($action) {
            'hold', 'release' => [1],
            'rebook' => [1, 2, 3],
            'confirm' => [3],
            default => [],
        }, true);
    }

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

    private function assignedStation(RepairRequest $request): ?Station
    {
        return Station::query()->where('tenant_id', $request->tenant_id)
            ->whereKey($request->assigned_station_id)->where('active', true)
            ->whereHas('organization', fn ($query) => $query
                ->where('tenant_id', $request->tenant_id)->where('kind', OrganizationKind::Station->value))
            ->first();
    }

    private function currentConnection(RepairRequest $request): ?StoIntegration
    {
        $station = $this->assignedStation($request);
        if (!$station) {
            return null;
        }
        return StoIntegration::query()->where('tenant_id', $request->tenant_id)
            ->where('organization_id', $station->organization_id)
            ->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->first();
    }

    private function genuinelyUnconnected(RepairRequest $request): bool
    {
        $station = $this->assignedStation($request);
        return $station !== null && !StoIntegration::query()->where('tenant_id', $request->tenant_id)
            ->where('organization_id', $station->organization_id)->exists();
    }

    /** Prefer the one live cycle (including an unacknowledged hold). Otherwise
     * return the newest released history row. Callers changing intent hold
     * the request row lock before selecting/locking its reservation history. */
    private function binding(RepairRequest $request, bool $lock = false): ?object
    {
        $query = DB::table(self::BINDINGS)->where('repair_request_id', $request->id)
            ->orderByRaw("CASE WHEN remote_state = 'RELEASED' THEN 1 ELSE 0 END")
            ->orderByDesc('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->first();
    }

    /** Used only to hide an invalid pre-arrival return in the editor. */
    public function hasConfirmedReservation(RepairRequest $request): bool
    {
        return $this->binding($request)?->remote_state === 'CONFIRMED';
    }

    private function hasUnresolved(RepairRequest $request): bool
    {
        return DB::table(self::COMMANDS)->where('repair_request_id', $request->id)
            ->where('status', '<>', 'delivered')->exists();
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
     * Caller holds the repair request row lock (same order as enqueue/complete).
     * No new binding for legacy requests: the write flow is not activated here.
     */
    public function assertRequestMutable(RepairRequest $request): void
    {
        if ($this->hasUnresolved($request)) {
            $this->conflict('STO_RESERVATION_PENDING_OR_REVIEW');
        }
    }

    /**
     * Fence changes which could abandon a verified reservation or consume the
     * request revision of a delivered terminal command before its transition.
     * Ordinary work/time edits while HELD may be reconciled by rebooking.
     */
    public function assertMutationResult(RepairRequest $request, RepairStage $from): void
    {
        $binding = $this->binding($request);
        if (!$binding) {
            return;
        }
        if (in_array($binding->remote_state, ['HELD', 'CONFIRMED'], true)
            && (int) $request->assigned_station_id !== (int) $binding->station_id) {
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }
        if (in_array($from, [RepairStage::ManagerRouting, RepairStage::StationApproval, RepairStage::CustomerApproval], true)
            && $from === $request->stage
            && (int) $binding->remote_revision === $request->revision
            && in_array($binding->remote_state, ['CONFIRMED', 'RELEASED'], true)) {
            // A verified release may be consumed either by return to draft
            // or by actual reassignment in stage 1. No unrelated patch may
            // consume its revision while the old cycle is being closed.
            if ($binding->remote_state === 'RELEASED' && $from === RepairStage::ManagerRouting
                && (int) $request->getOriginal('assigned_station_id') === (int) $binding->station_id
                && (int) $request->assigned_station_id !== (int) $binding->station_id) {
                $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], true);
                $intent = $this->deliveredReleaseIntent($binding);
                if ($intent !== null) {
                    $destination = $request->assigned_station_id === null ? '' : Station::query()
                        ->where('tenant_id', $request->tenant_id)->whereKey($request->assigned_station_id)->value('uuid');
                    if (!self::isReassignment($intent) || $destination !== $intent['stationId']) {
                        $this->conflict('STO_REASSIGNMENT_TARGET_CHANGED');
                    }
                }
                return;
            }
            $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
        }
    }

    /**
     * Server-derived preview identity for the exact current reservation.
     * Authorize the request before calling; never use a browser-supplied
     * reservation ID, remote revision, or arbitrary exclusion.
     */
    public function replacementContext(RepairRequest $request, ?string $connectionId): ?array
    {
        $this->assertRequestMutable($request);
        $binding = $this->binding($request);
        if (!$binding) {
            return null;
        }
        if ($binding->remote_state === 'RELEASED') {
            $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], false);
            return null;
        }
        $this->assertDeliveredEffect($request, $binding, 'HELD', ['hold', 'rebook'], false);
        if ((int) $request->assigned_station_id !== (int) $binding->station_id
            || $connectionId !== $binding->connection_id) {
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }
        $previous = DB::table(self::COMMANDS)->where('binding_id', $binding->id)
            ->where('revision', $binding->remote_revision)->whereIn('action', ['hold', 'rebook'])
            ->where('status', 'delivered')->first();
        if (!$previous) {
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }
        $payload = self::decode($previous->payload);
        return [
            'reference' => [
                'requestId' => $request->uuid, 'reservationId' => $binding->remote_reservation_id,
                'revision' => (int) $binding->remote_revision,
            ],
            'operations' => $payload['availability']['operations'],
            'matchesWork' => $previous->work_snapshot_hash === $this->workSnapshotHash($request),
            'route' => self::decode($binding->remote_route),
        ];
    }

    /** Internal selection policy, called under the locked stage-1 mutation. */
    public function selectionAction(RepairRequest $request, array $availability, array $route): string
    {
        $replacement = $this->replacementContext($request, $availability['connectionId']);
        if (!$replacement) {
            return 'hold';
        }
        // A server-derived plan replacement is only allowed in manager
        // routing. Ordinary time decisions keep the exact saved operation set.
        $replacePlan = ($availability['replacePlan'] ?? false) === true;
        if ($replacePlan && ($request->stage !== RepairStage::ManagerRouting
            || ($replacement['matchesWork'] && $replacement['operations'] === $availability['operations']))) {
            $this->conflict('STO_RESERVATION_OPERATION_SET_CHANGED');
        }
        if (!$replacePlan && ($replacement['operations'] !== $availability['operations']
            || array_column($replacement['route']['segments'], 'operationId') !== array_column($route['segments'], 'operationId'))) {
            $this->conflict('STO_RESERVATION_OPERATION_SET_CHANGED');
        }
        if (!$replacePlan && $replacement['route'] == $route) {
            $this->conflict('STO_RESERVATION_ROUTE_UNCHANGED');
        }
        return 'rebook';
    }

    /** Sanitized local journal status; caller has authorized and locked the
     * request. No peer HTTP, no command payload, tokens or raw receipts. */
    public function statusSnapshot(RepairRequest $request): array
    {
        $binding = $this->binding($request);
        $base = ['revision' => $request->revision, 'enabled' => self::flowEnabled()];
        if (!$binding) {
            return $base + ['state' => 'none', 'remoteState' => null, 'route' => null, 'command' => null];
        }
        $command = DB::table(self::COMMANDS)->where('repair_request_id', $request->id)
            ->orderByDesc('revision')->first();
        $state = match ($command?->status) {
            'pending' => 'pending',
            'needs_review' => 'needs_review',
            'delivered' => match ($binding->remote_state) {
                'HELD' => 'held', 'CONFIRMED' => 'confirmed', 'RELEASED' => 'released',
                default => 'needs_review',
            },
            default => 'needs_review',
        };
        $stationId = Station::query()->where('tenant_id', $request->tenant_id)
            ->whereKey($binding->station_id)->value('uuid');
        return $base + [
            'state' => $state, 'stationId' => $stationId,
            'remoteState' => $binding->remote_state,
            'remoteRevision' => $binding->remote_revision === null ? null : (int) $binding->remote_revision,
            'route' => self::decode($binding->remote_route),
            'command' => $command ? [
                'id' => $command->command_id, 'action' => $command->action,
                'status' => $command->status, 'revision' => (int) $command->revision,
            ] : null,
        ];
    }

    public static function flowEnabled(): bool
    {
        return (bool) config('sto_integration.reservation_flow') && (bool) config('sto_integration.reservation_worker');
    }

    /**
     * Only actual lifecycle decisions and stage-1 reassignment may create a
     * terminal intent. A verified terminal effect is consumed through the existing request
     * path, not by creating another command.
     */
    public function requiresTerminalIntent(RepairRequest $request, string $action): bool
    {
        if (!self::flowEnabled()) {
            return false;
        }
        $binding = $this->binding($request);
        if (!$binding || $binding->remote_state !== 'HELD') {
            return false;
        }
        $this->assertDeliveredEffect($request, $binding, 'HELD', ['hold', 'rebook'], false);
        if (!in_array($action, ['release', 'confirm'], true)
            || !self::allowedStage($action, $request->stage->value)) {
            $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
        }
        return true;
    }

    /** Manual reschedules cannot abandon a connected reservation. */
    public function requiresDecisionRebook(RepairRequest $request): bool
    {
        return $this->binding($request)?->remote_state === 'HELD'
            || (self::flowEnabled() && !$this->genuinelyUnconnected($request));
    }

    /** Only an exact delivered decision intent at the current revision may
     * bypass legacy manual-time validation in the normal decision handler. */
    public function verifiedDecisionRebook(RepairRequest $request, UserDto $actor, string $slot, string $comment): bool
    {
        $binding = $this->binding($request);
        if (!$binding || $binding->remote_state !== 'HELD' || (int) $binding->remote_revision !== $request->revision) {
            return false;
        }
        $row = DB::table(self::COMMANDS)->where('binding_id', $binding->id)->where('revision', $request->revision)
            ->where('source_stage', $request->stage->value)->where('action', 'rebook')->where('status', 'delivered')->first();
        $intent = self::decode($row?->transition_intent);
        if ($intent === null || ($intent['actorId'] ?? null) !== $actor->userId
            || ($intent['slot'] ?? null) !== $slot || ($intent['comment'] ?? null) !== $comment) {
            return false;
        }
        $this->assertDeliveredEffect($request, $binding, 'HELD', ['rebook'], true);
        $this->assertRouteSlot($slot, self::decode($binding->remote_route));
        return true;
    }

    /** Local-only status to accompany the regular authorized request resource.
     * A delivered intent is visible at its queued revision (e.g. response
     * racing with the worker); after the successful transition it disappears.
     */
    public function terminalTransitionSnapshot(RepairRequest $request): ?array
    {
        if (!in_array($request->stage, [RepairStage::ManagerRouting, RepairStage::StationApproval, RepairStage::CustomerApproval], true)) {
            return null;
        }
        $row = DB::table(self::COMMANDS)->where('repair_request_id', $request->id)
            ->whereNotNull('transition_intent')
            ->where(fn ($query) => $query->where('revision', $request->revision)->orWhere('status', '<>', 'delivered'))
            ->orderByDesc('revision')->first();
        if (!$row) {
            return null;
        }
        $intent = self::decode($row->transition_intent);
        $reassignment = self::isReassignment($intent);
        $managerAdvance = self::isManagerAdvance($intent);
        return [
            'action' => $row->action, 'status' => $row->status,
            'revision' => (int) $row->revision,
            'targetStage' => self::isExpiry($intent) ? RepairStage::NotPerformed->value : ($managerAdvance || $row->action === 'rebook' ? ($intent['targetStage'] ?? null) : ($reassignment ? 1 : ($row->action === 'release' ? 0 : 4))),
            'kind' => self::isExpiry($intent) ? 'expiry' : ($managerAdvance ? 'manager_advance' : ($row->action === 'rebook' ? 'time_rebook' : ($reassignment ? 'station_reassignment' : 'stage_transition'))),
        ];
    }

    private static function isManagerAdvance(?array $intent): bool
    {
        return $intent !== null && array_key_exists('confirmDeclinedStation', $intent);
    }

    private static function isReassignment(?array $intent): bool
    {
        return $intent !== null && array_key_exists('stationId', $intent);
    }

    /** Validate the intended destination independently of the old connection
     * used for release. Empty UUID means removing the assignment. */
    private function reassignmentTarget(RepairRequest $request, string $stationId): ?Station
    {
        $target = $stationId === '' ? null : Station::query()->where('tenant_id', $request->tenant_id)
            ->where('uuid', $stationId)->where('active', true)
            ->whereHas('organization', fn ($query) => $query
                ->where('tenant_id', $request->tenant_id)->where('kind', OrganizationKind::Station->value))
            ->first();
        if (($stationId !== '' && !$target) || (int) $target?->id === (int) $request->assigned_station_id) {
            $this->conflict('STO_REASSIGNMENT_TARGET_UNAVAILABLE');
        }
        return $target;
    }

    /**
     * Only the exact delivered reassignment intent may consume the release
     * revision as an assignment update. No extra database state or peer payload.
     */
    public function verifiedReassignment(RepairRequest $request, string $stationId): bool
    {
        if ($request->stage !== RepairStage::ManagerRouting) {
            return false;
        }
        $binding = $this->binding($request);
        if (!$binding || $binding->remote_state !== 'RELEASED' || (int) $binding->remote_revision !== $request->revision) {
            return false;
        }
        $intent = $this->deliveredReleaseIntent($binding);
        if (!self::isReassignment($intent)) {
            return false;
        }
        if ($intent['stationId'] !== $stationId) {
            $this->conflict('STO_REASSIGNMENT_TARGET_CHANGED');
        }
        $this->reassignmentTarget($request, $stationId);
        return true;
    }

    private function deliveredReleaseIntent(object $binding): ?array
    {
        $command = DB::table(self::COMMANDS)->where('binding_id', $binding->id)->where('revision', $binding->remote_revision)
            ->where('action', 'release')->where('status', 'delivered')->first();
        return self::decode($command?->transition_intent);
    }

    private static function assertTerminalIntent(string $action, int $stage, ?array $intent): void
    {
        if ($intent === null) {
            return;
        }
        if (self::isExpiry($intent)) {
            if (!self::allowedStage($action, $stage, $intent)
                || array_keys($intent) !== ['expiry', 'deadline']
                || StoAvailabilityContract::utcMillis($intent['deadline']) === null) {
                throw new InvalidArgumentException('Invalid reservation expiry intent.');
            }
            return;
        }
        if (self::isManagerAdvance($intent)) {
            if (!in_array($action, ['hold', 'rebook'], true) || $stage !== 1
                || array_keys($intent) !== ['actorId', 'targetStage', 'confirmDeclinedStation']
                || !is_int($intent['actorId']) || $intent['actorId'] <= 0
                || !in_array($intent['targetStage'], [2, 3], true)
                || !is_bool($intent['confirmDeclinedStation'])) {
                throw new InvalidArgumentException('Invalid manager advance intent.');
            }
            return;
        }
        if ($action === 'rebook') {
            if (array_keys($intent) !== ['actorId', 'comment', 'slot', 'targetStage']
                || !is_int($intent['actorId']) || $intent['actorId'] <= 0
                || !is_string($intent['comment']) || mb_strlen($intent['comment']) > 10000
                || !is_string($intent['slot']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $intent['slot'])
                || !in_array([$stage, $intent['targetStage']], [[2, 1], [2, 3], [3, 1]], true)) {
                throw new InvalidArgumentException('Invalid local rebook decision intent.');
            }
            return;
        }
        $reassignment = self::isReassignment($intent);
        if (!in_array([$action, $stage], [['release', 1], ['confirm', 3]], true)
            || array_keys($intent) !== ($reassignment ? ['actorId', 'stationId'] : ['actorId', 'comment'])
            || !is_int($intent['actorId']) || $intent['actorId'] <= 0
            || ($reassignment && ($action !== 'release' || !is_string($intent['stationId'])
                || ($intent['stationId'] !== '' && !Str::isUuid($intent['stationId']))))
            || (!$reassignment && (!is_string($intent['comment']) || mb_strlen($intent['comment']) > 10000))) {
            throw new InvalidArgumentException('Invalid local transition intent.');
        }
    }

    private static function intentHash(string $action, ?string $reservationId, array $payload, ?array $route, ?array $intent): string
    {
        $parts = [$action, $reservationId, $payload, $route];
        // Preserve the exact hash of all existing journal entries.
        if ($intent !== null) {
            $parts[] = $intent;
        }
        return hash('sha256', self::encode($parts));
    }

    /** Recheck author and source scenario before sending and before applying
     * the verified effect. The saved actor never comes from the peer. */
    private function terminalActor(RepairRequest $request, string $action, array $intent): User
    {
        $actor = User::query()->with('organization')->find($intent['actorId']);
        if (!$actor || !$actor->hasPlatformAccess() || $actor->tenantId() !== (int) $request->tenant_id) {
            $this->conflict('STO_TRANSITION_ACTOR_UNAVAILABLE');
        }
        if (self::isManagerAdvance($intent)) {
            if ($actor->role !== UserRole::Manager || !in_array('requests.manage', $actor->access_rights ?? [], true)
                || app(RepairRequestService::class)->prepareManagerAdvance($request, UserDto::fromUserModel($actor),
                    $intent['confirmDeclinedStation']) !== $intent) {
                $this->conflict('STO_TRANSITION_ACTOR_UNAVAILABLE');
            }
            return $actor;
        }
        if ($action === 'release' && ($actor->role !== UserRole::Manager
            || !in_array('requests.manage', $actor->access_rights ?? [], true)
            || $request->stage !== RepairStage::ManagerRouting
            || (!self::isReassignment($intent) && $request->review_context === ReviewContext::StationChanges))) {
            $this->conflict('STO_TRANSITION_ACTOR_UNAVAILABLE');
        }
        if ($action === 'confirm' && ($actor->role !== UserRole::Customer
            || !in_array('requests.view', $actor->access_rights ?? [], true)
            || (int) $actor->organization_id !== (int) $request->customer_organization_id
            || $request->stage !== RepairStage::CustomerApproval
            || empty($request->data['stationSlot']))) {
            $this->conflict('STO_TRANSITION_ACTOR_UNAVAILABLE');
        }
        if ($action === 'rebook') {
            $station = $this->assignedStation($request);
            $stageTwo = $request->stage === RepairStage::StationApproval;
            $authorized = $stageTwo
                ? $actor->role === UserRole::Station && $station !== null
                    && (int) $actor->organization_id === (int) $station->organization_id
                    && in_array('requests.station', $actor->access_rights ?? [], true)
                : $request->stage === RepairStage::CustomerApproval && $actor->role === UserRole::Customer
                    && (int) $actor->organization_id === (int) $request->customer_organization_id
                    && in_array('requests.view', $actor->access_rights ?? [], true);
            $permissions = Workflow::permissions($request, UserDto::fromUserModel($actor));
            $oldSlot = (string) ($request->data[$stageTwo ? 'slot' : 'stationSlot'] ?? '');
            if (!$authorized || !$permissions[$stageTwo ? 'canStationDecide' : 'canCustomerSlotDecide']
                || $oldSlot === $intent['slot']) {
                $this->conflict('STO_TRANSITION_ACTOR_UNAVAILABLE');
            }
        }
        if (self::isReassignment($intent)) {
            $this->reassignmentTarget($request, $intent['stationId']);
        }
        return $actor;
    }

    /** Use actual STO end time instead of the legacy norm-hour calculation
     * for a verified current plan. If work changed but the slot is still the
     * verified one, preserve its UTC start (including a 15-minute grid) when
     * calculating a tentative local completion. */
    public function verifiedTiming(RepairRequest $request): ?array
    {
        $binding = $this->binding($request);
        if (!$binding || !in_array($binding->remote_state, ['HELD', 'CONFIRMED'], true)
            || (int) $request->assigned_station_id !== (int) $binding->station_id) {
            return null;
        }
        $route = self::decode($binding->remote_route);
        try {
            $this->assertDeliveredEffect($request, $binding, $binding->remote_state,
                $binding->remote_state === 'HELD' ? ['hold', 'rebook'] : ['confirm'], false);
            $this->assertRouteTime($request, $route);
        } catch (ApiException) {
            return null;
        }
        $matchesPlan = true;
        try {
            $this->assertCurrentPlacement($request, $binding);
        } catch (ApiException) {
            $matchesPlan = false;
        }
        return ['start' => $route['start'], 'end' => $route['end'], 'matchesPlan' => $matchesPlan];
    }

    /**
     * Do not change the ARH stage until its preceding reservation effect is
     * verified. The hold survives stages 1–3, including every return for correction.
     * Confirm only on 3 -> 4; release for 1 -> 0, or explicit reassignment.
     */
    public function assertTransitionReady(RepairRequest $request, RepairStage $to): void
    {
        $binding = $this->binding($request);
        if (!$binding) {
            // The global flow switch remains off until the complete lifecycle
            // and UI are ready. When enabled, a connected station cannot
            // advance stages 1–3 via the old unreserved route.
            if (config('sto_integration.reservation_flow') && $request->stage->value >= RepairStage::ManagerRouting->value
                && $request->stage->value <= RepairStage::CustomerApproval->value
                && $to->value > $request->stage->value && !$this->genuinelyUnconnected($request)) {
                $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
            }
            return;
        }
        $this->assertRequestMutable($request);
        $from = $request->stage;

        if ($binding->remote_state === 'RELEASED') {
            $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], false);
            if ($from === RepairStage::Draft
                || ($from === RepairStage::ManagerRouting && $to === RepairStage::Draft)) {
                if ($from === RepairStage::ManagerRouting && (int) $binding->remote_revision === $request->revision
                    && self::isReassignment($this->deliveredReleaseIntent($binding))) {
                    $this->conflict('STO_REASSIGNMENT_TARGET_CHANGED');
                }
                return;
            }
            // Only a genuinely unconnected newly assigned station may
            // continue the legacy flow. A disabled/revoked connection is
            // not unconnected. Do not treat old history as a live booking.
            if ((int) $binding->remote_revision < $request->revision
                && ($this->genuinelyUnconnected($request)
                    || $from->value >= RepairStage::WaitingVehicle->value
                    || $to->value < $from->value)) {
                return;
            }
            $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
        }

        if ($from->value >= RepairStage::WaitingVehicle->value) {
            if ($to->value < RepairStage::WaitingVehicle->value) {
                $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
            }
            return;
        }

        if ($from === RepairStage::Draft) {
            // A live binding in draft indicates divergent lifecycle state.
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }

        if ((int) $request->assigned_station_id !== (int) $binding->station_id) {
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }

        // Returning for correction is not acceptance of a new time or work
        // plan. Keep the last verified hold, even when the proposed time or
        // work details have changed. The next forward transition must match
        // the actual placement (or a successfully rebooked placement).
        if ($to->value >= RepairStage::ManagerRouting->value && $to->value < $from->value) {
            $this->assertDeliveredEffect($request, $binding, 'HELD', ['hold', 'rebook'], false);
            return;
        }

        if ($to === RepairStage::Draft) {
            $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], true);
            return;
        }

        if (in_array($to, [RepairStage::ManagerRouting, RepairStage::StationApproval, RepairStage::CustomerApproval], true)) {
            // Forward acceptance requires the actual held time and work
            // snapshot, not an unprocessed proposal from a return.
            $this->assertDeliveredEffect($request, $binding, 'HELD', ['hold', 'rebook'], false);
        } elseif ($from === RepairStage::CustomerApproval && $to === RepairStage::WaitingVehicle) {
            $this->assertDeliveredEffect($request, $binding, 'CONFIRMED', ['confirm'], true);
        } else {
            $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
        }

        $connection = $this->currentConnection($request);
        if (!$connection || $connection->connection_id !== $binding->connection_id) {
            $this->conflict('STO_CONNECTION_UNAVAILABLE');
        }
        $this->assertCurrentPlacement($request, $binding);
    }

    private function assertDeliveredEffect(RepairRequest $request, object $binding, string $state, array $actions, bool $currentRevision): void
    {
        if ($binding->remote_state !== $state || $binding->remote_reservation_id === null
            || ($currentRevision && (int) $binding->remote_revision !== $request->revision)
            || (int) $binding->remote_revision > $request->revision
            || !DB::table(self::COMMANDS)->where('binding_id', $binding->id)
                ->where('revision', $binding->remote_revision)->whereIn('action', $actions)
                ->where('status', 'delivered')->exists()) {
            $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
        }
    }

    private function workSnapshotHash(RepairRequest $request): string
    {
        $lines = $request->workLines()->orderBy('id')->get(['uuid', 'work_type_id', 'quantity', 'norm_hours']);
        return hash('sha256', self::encode($lines->map(static fn ($line): array => [
            $line->uuid, (string) $line->work_type_id, (string) $line->quantity,
            $line->norm_hours === null ? null : (string) $line->norm_hours,
        ])->all()));
    }

    private function assertRouteTime(RepairRequest $request, array $route): void
    {
        $slot = (string) (($request->data['stationSlot'] ?? '') ?: ($request->data['slot'] ?? ''));
        $this->assertRouteSlot($slot, $route);
    }

    private function assertRouteSlot(string $slot, array $route): void
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $slot, new DateTimeZone((string) config('sto.service_timezone')));
        if ($start === false || $start->format('Y-m-d\TH:i') !== $slot
            || $start->getTimestamp() * 1000 !== StoAvailabilityContract::utcMillis($route['start'] ?? null)) {
            $this->conflict('STO_RESERVATION_SLOT_CHANGED');
        }
    }

    private function assertCurrentPlacement(RepairRequest $request, object $binding): void
    {
        $placement = DB::table(self::COMMANDS)->where('binding_id', $binding->id)
            ->whereIn('action', ['hold', 'rebook'])->where('status', 'delivered')
            ->orderByDesc('revision')->first();
        if (!$placement || $placement->work_snapshot_hash !== $this->workSnapshotHash($request)) {
            $this->conflict('STO_WORK_SET_CHANGED');
        }
        $this->assertCatalog($request, self::decode($placement->payload)['availability']);
        $this->assertRouteTime($request, self::decode($binding->remote_route));
    }

    /**
     * Persist intent under the same request row lock as normal ARH mutations.
     * The trusted caller supplies server-derived availability/selected route
     * only for hold/rebook. No HTTP, no stage transition, no token persisted.
     * Later lifecycle wiring must reserve a newer request revision before
     * preparing another command for an already delivered reservation.
     */
    private function reservationDetails(RepairRequest $request): ?array
    {
        $vehicle = $request->vehicleRecord;
        // Historical fixtures/requests lacking vehicle data retain the v1
        // scheduling-only envelope; never create a fictitious vehicle.
        if (!$vehicle || trim((string) $vehicle->make) === '' || trim((string) $vehicle->model) === ''
            || (trim((string) $vehicle->vin) === '' && trim((string) $vehicle->plate_normalized) === '')) {
            return null;
        }
        return [
            'requestNumber' => (string) $request->number,
            'amount' => (int) round(AgentDiscount::summary($request)['stationAmount'] * 100),
            'vehicle' => [
                'id' => $vehicle->uuid, 'make' => (string) $vehicle->make, 'model' => (string) $vehicle->model,
                'vin' => (string) $vehicle->vin, 'plate' => (string) $vehicle->plate_normalized, 'year' => $vehicle->year,
            ],
            'works' => $request->workLines()->orderBy('id')->get()->map(static fn ($work): array => [
                'operationId' => $work->uuid, 'name' => (string) $work->name,
                'normHours' => (string) ($work->norm_hours ?? '0.000'), 'quantity' => (string) $work->quantity,
            ])->all(),
        ];
    }

    public function enqueue(
        int $tenantId, string $requestUuid, int $revision, string $action,
        ?array $availability = null, ?array $route = null, ?array $transitionIntent = null,
    ): string {
        if (!in_array($action, ['hold', 'rebook', 'confirm', 'release'], true)) {
            throw new InvalidArgumentException('Invalid reservation action.');
        }
        return DB::transaction(function () use ($tenantId, $requestUuid, $revision, $action, $availability, $route, $transitionIntent): string {
            $request = RepairRequest::query()->where('tenant_id', $tenantId)->where('uuid', $requestUuid)
                ->lock(RepairRequest::ROW_LOCK)->firstOrFail();
            $stage = $request->stage->value;
            if ($request->revision !== $revision
                || !self::allowedStage($action, $stage, $transitionIntent)) {
                $this->conflict('STO_STALE_REQUEST');
            }
            self::assertTerminalIntent($action, $stage, $transitionIntent);
            if ($transitionIntent !== null && !self::isExpiry($transitionIntent)) {
                $this->terminalActor($request, $action, $transitionIntent);
            }
            $connection = $this->currentConnection($request);
            if (!$connection || !is_string($connection->outgoing_token)) {
                $this->conflict('STO_CONNECTION_UNAVAILABLE');
            }
            StoReservationContract::assertToken($connection->outgoing_token);
            $binding = $this->binding($request, true);
            if (self::isExpiry($transitionIntent)) {
                $this->assertExpiry($binding, $transitionIntent);
            }
            // Idempotency and the unresolved-command fence span every cycle,
            // not only the most recent binding.
            $previous = DB::table(self::COMMANDS)->where('repair_request_id', $request->id)
                ->where('revision', $revision)->first();
            if ($previous && ($previous->action !== $action || (int) $previous->binding_id !== (int) ($binding?->id))) {
                $this->conflict('STO_COMMAND_CONFLICT');
            }
            if (!$previous) {
                if ($action === 'confirm' && config('sto_integration.reservation_expiry')
                    && $this->expiredDeadline($binding) !== null) {
                    $this->conflict('STO_RESERVATION_EXPIRED');
                }
                $lastRevision = DB::table(self::COMMANDS)->where('repair_request_id', $request->id)->max('revision');
                if ($this->hasUnresolved($request) || ($lastRevision !== null && $revision <= (int) $lastRevision)) {
                    $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
                }
                if ($binding && $action === 'hold') {
                    if ($binding->remote_state !== 'RELEASED') {
                        $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
                    }
                    $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], false);
                    // Do not repoint or overwrite the old station/connection.
                    // The new cycle gets its own binding and exact journal.
                    $binding = null;
                } elseif ($binding && ($binding->remote_state !== 'HELD' || $revision <= (int) $binding->remote_revision)) {
                    $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
                }
            }
            if ($binding && ($binding->connection_id !== $connection->connection_id || (int) $binding->station_id !== (int) $request->assigned_station_id)) {
                $this->conflict('STO_RESERVATION_RECONCILIATION_REQUIRED');
            }
            if (!$binding && $action !== 'hold') {
                $this->conflict('STO_RESERVATION_REQUIRED');
            }
            $commandId = $previous?->command_id ?? (string) Str::uuid();
            $placement = in_array($action, ['hold', 'rebook'], true);
            if (($availability['replacePlan'] ?? false) && ($action !== 'rebook' || $stage !== 1
                || !self::isManagerAdvance($transitionIntent))) {
                $this->conflict('STO_RESERVATION_OPERATION_SET_CHANGED');
            }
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
            if ($action !== 'release') {
                // A repeated enqueue must preserve the original command envelope,
                // including historical scheduling-only commands.
                $details = $previous ? (self::decode($previous->payload)['details'] ?? null) : $this->reservationDetails($request);
                if ($details !== null) {
                    $payload['details'] = $details;
                }
            }
            // Strict shape and complete operation/route validation, even before the first DB write.
            StoReservationContract::command($action, $payload, $reservationId, $currentRoute);
            $workSnapshotHash = null;
            if ($placement) {
                $this->assertCatalog($request, $availability);
                if ($action === 'rebook' && $transitionIntent !== null && !self::isManagerAdvance($transitionIntent)) {
                    $this->assertRouteSlot($transitionIntent['slot'], $route);
                } else {
                    $this->assertRouteTime($request, $route);
                }
                $workSnapshotHash = $this->workSnapshotHash($request);
            } elseif ($action === 'confirm') {
                $this->assertCurrentPlacement($request, $binding);
            }
            $hash = self::intentHash($action, $reservationId, $payload, $currentRoute, $transitionIntent);
            if ($previous) {
                if ($previous->intent_hash !== $hash || $previous->work_snapshot_hash !== $workSnapshotHash) {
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
                'command_id' => $commandId, 'binding_id' => $bindingId, 'repair_request_id' => $request->id,
                'action' => $action, 'revision' => $revision,
                'source_stage' => $stage, 'reservation_id' => $reservationId,
                'payload' => self::encode($payload), 'current_route' => $currentRoute === null ? null : self::encode($currentRoute),
                'intent_hash' => $hash, 'work_snapshot_hash' => $workSnapshotHash,
                'transition_intent' => $transitionIntent === null ? null : self::encode($transitionIntent),
                'status' => 'pending', 'next_attempt_at' => now(),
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
            // One reservation command in flight per journal. The transaction
            // lock protects the claim even when two scheduler processes run.
            DB::select('SELECT pg_advisory_xact_lock(681204, 12)');
            if (DB::table(self::COMMANDS)->where('status', 'pending')->where('lease_until', '>', now())->exists()) {
                return null;
            }
            $row = DB::table(self::COMMANDS)->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                ->orderByRaw("CASE WHEN action IN ('release', 'confirm') THEN 0 ELSE 1 END")
                ->orderBy('repair_request_id')->orderBy('next_attempt_at')->orderBy('command_id')->lockForUpdate()->first();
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
        if (!$request || (int) $command->repair_request_id !== (int) $request->id
            || $request->uuid !== $binding->request_uuid || (int) $request->tenant_id !== (int) $binding->tenant_id
            || (int) $request->assigned_station_id !== (int) $binding->station_id
            || $request->revision !== (int) $command->revision || $request->stage->value !== (int) $command->source_stage
            || !self::allowedStage($command->action, $request->stage->value, self::decode($command->transition_intent))) {
            return false;
        }
        try {
            if (isset($payload['details']) && $payload['details'] != $this->reservationDetails($request)) {
                return false;
            }
            $intent = self::decode($command->transition_intent);
            if (self::isExpiry($intent)) {
                $this->assertExpiry($binding, $intent);
            } elseif ($intent !== null) {
                $actor = $this->terminalActor($request, $command->action, $intent);
                if ($command->action === 'rebook' && !self::isManagerAdvance($intent)
                    && app(RepairRequestService::class)->prepareRebookDecision(
                        $request, UserDto::fromUserModel($actor), $intent['slot'], $intent['comment'],
                    ) !== $intent) {
                    return false;
                }
            }
            if (in_array($command->action, ['hold', 'rebook'], true)) {
                $this->assertCatalog($request, $payload['availability']);
                if ($command->action === 'rebook' && $intent !== null && !self::isManagerAdvance($intent)) {
                    $this->assertRouteSlot($intent['slot'], $payload['route']);
                } else {
                    $this->assertRouteTime($request, $payload['route']);
                }
                if ($command->work_snapshot_hash !== $this->workSnapshotHash($request)) {
                    return false;
                }
            } elseif ($command->action === 'confirm') {
                $this->assertCurrentPlacement($request, $binding);
            }
        } catch (\Throwable) {
            return false;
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
     * mark delivered if the local intent is still current. For an authorized
     * terminal intent, consume the receipt and finish the normal transition. */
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
                || ($current->remote_revision !== null && (int) $current->remote_revision >= $receipt['revision'])
                || DB::table(self::BINDINGS)->where('connection_id', $current->connection_id)
                    ->where('remote_reservation_id', $receipt['reservationId'])->where('id', '<>', $current->id)->exists()) {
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
            if ($fresh && $command->transition_intent !== null) {
                $this->finishVerifiedIntent($request, $command);
            }
        });
    }

    private function finishVerifiedIntent(RepairRequest $request, object $command): void
    {
        try {
            // Nested savepoint: if normal workflow validation fails,
            // retain the remote receipt, but roll back every local
            // stage/approval/event side effect.
            DB::transaction(function () use ($request, $command): void {
                $intent = self::decode($command->transition_intent);
                if (self::isExpiry($intent)) {
                    $this->finishExpiry($request, $intent);
                    return;
                }
                $actor = $this->terminalActor($request, $command->action, $intent);
                $service = app(RepairRequestService::class);
                if (self::isManagerAdvance($intent)) {
                    $saved = $service->transition($actor, new TransitionDto(
                        $request->uuid, $request->revision, TransitionAction::Next, '',
                        confirmDeclinedStation: $intent['confirmDeclinedStation']));
                    if ($saved->stage->value !== $intent['targetStage']) {
                        $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
                    }
                } elseif (self::isReassignment($intent)) {
                    $destination = $this->reassignmentTarget($request, $intent['stationId']);
                    $saved = $service->update($actor, new UpdateRepairRequestDto(
                        $request->uuid, $request->revision, ['stationId' => $intent['stationId']],
                        stationId: $intent['stationId'],
                    ));
                    if ($saved->stage !== RepairStage::ManagerRouting
                        || (int) $saved->assigned_station_id !== (int) $destination?->id) {
                        $this->conflict('STO_REASSIGNMENT_TARGET_CHANGED');
                    }
                } elseif ($command->action === 'rebook') {
                    $saved = $request->stage === RepairStage::StationApproval
                        ? $service->stationDecision($actor, new StationDecisionDto(
                            $request->uuid, $request->revision, ApprovalDecision::Rescheduled, $intent['comment'], $intent['slot']))
                        : $service->customerSlotDecision($actor, new CustomerSlotDecisionDto(
                            $request->uuid, $request->revision, ApprovalDecision::Rescheduled, $intent['comment'], $intent['slot']));
                    if ($saved->stage->value !== $intent['targetStage']) {
                        $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
                    }
                } else {
                    $saved = $command->action === 'release'
                        ? $service->transition($actor, new TransitionDto(
                            $request->uuid, $request->revision, TransitionAction::Return, $intent['comment']))
                        : $service->customerSlotDecision($actor, new CustomerSlotDecisionDto(
                            $request->uuid, $request->revision, ApprovalDecision::Accepted, $intent['comment']));
                    $target = $command->action === 'release' ? RepairStage::Draft : RepairStage::WaitingVehicle;
                    if ($saved->stage !== $target) {
                        $this->conflict('STO_RESERVATION_TRANSITION_REQUIRED');
                    }
                }
            });
        } catch (\Throwable) {
            DB::table(self::COMMANDS)->where('command_id', $command->command_id)->update([
                'status' => 'needs_review', 'last_error_code' => 'local_transition_failed',
                'delivered_at' => null, 'updated_at' => now(),
            ]);
        }
    }

    /**
     * A new hold's request-ID lookup may return the old released cycle if a
     * transport failure happened before the new command committed. Only
     * retry on an exact previously verified release on this connection.
     */
    private function isPreviousReleasedEffect(object $binding, object $command, array $observed): bool
    {
        if ($command->action !== 'hold' || $binding->remote_reservation_id !== null
            || $observed['state'] !== 'RELEASED' || $observed['revision'] >= (int) $command->revision) {
            return false;
        }
        $old = DB::table(self::BINDINGS)->where('repair_request_id', $binding->repair_request_id)
            ->where('connection_id', $binding->connection_id)->where('remote_state', 'RELEASED')
            ->orderByDesc('remote_revision')->first();
        return $old !== null && $old->remote_reservation_id === $observed['reservationId']
            && (int) $old->remote_revision === $observed['revision'] && self::decode($old->remote_route) === $observed['route']
            && DB::table(self::COMMANDS)->where('binding_id', $old->id)->where('revision', $observed['revision'])
                ->where('action', 'release')->where('status', 'delivered')->exists();
    }

    /** Console-only review queue; no peer calls and no raw payload/receipt. */
    private function reviewQuery(int $tenantId)
    {
        return DB::table(self::COMMANDS.' as c')->join(self::BINDINGS.' as b', 'b.id', '=', 'c.binding_id')
            ->where('b.tenant_id', $tenantId)->where('c.status', 'needs_review');
    }

    private static function reviewCode(?string $code): ?string
    {
        return $code === null ? null : (in_array($code, [
            'binding_missing', 'invalid_saved_command', 'connection_unavailable', 'stale_local_request',
            'local_transition_failed', 'remote_diverged', 'transport_failure', 'reservation_not_found',
            'rate_limited', 'unauthorized', 'reservations_disabled', 'station_unavailable', 'missing_mapping',
            'no_capable_post', 'slot_conflict', 'idempotency_conflict', 'reservation_state_conflict',
            'reservation_exists', 'stale_revision', 'operation_snapshot_unavailable', 'operation_set_changed', 'details_conflict',
            'route_unchanged', 'invalid_request', 'payload_too_large', 'invalid_route',
            'reservation_unavailable', 'invalid_response',
        ], true) ? $code : 'unknown_error');
    }

    /** Tenant-scoped metadata only. Remote reads are explicitly per command. */
    public function reviewQueue(int $tenantId, int $limit = 20): array
    {
        return $this->reviewQuery($tenantId)->orderBy('c.updated_at')->orderBy('c.command_id')
            ->limit(max(1, min(100, $limit)))
            ->get(['c.command_id', 'b.request_uuid', 'c.action', 'c.revision', 'c.source_stage', 'c.last_error_code', 'c.attempts'])
            ->map(static fn ($row): array => [
                'commandId' => $row->command_id, 'requestId' => $row->request_uuid,
                'action' => $row->action, 'revision' => (int) $row->revision, 'sourceStage' => (int) $row->source_stage,
                'error' => self::reviewCode($row->last_error_code), 'attempts' => (int) $row->attempts,
            ])->all();
    }

    /** Validate the same immutable identities and intent hash for delivery and
     * for read-only operator diagnosis. Never trust a saved/peer route alone. */
    private function savedExpectation(object $command, object $binding): array
    {
        $payload = self::decode($command->payload);
        $route = self::decode($command->current_route);
        $intent = self::decode($command->transition_intent);
        self::assertTerminalIntent($command->action, (int) $command->source_stage, $intent);
        $expected = StoReservationContract::command($command->action, $payload, $command->reservation_id, $route);
        if (!self::allowedStage($command->action, (int) $command->source_stage, $intent)
            || (int) $command->repair_request_id !== (int) $binding->repair_request_id
            || $expected['connectionId'] !== $binding->connection_id || $expected['requestId'] !== $binding->request_uuid
            || $expected['revision'] !== (int) $command->revision || $payload['commandId'] !== $command->command_id
            || !hash_equals($command->intent_hash, self::intentHash($command->action, $command->reservation_id, $payload, $route, $intent))) {
            throw new InvalidArgumentException('Invalid saved STO reservation command.');
        }
        return [$payload, $route, $expected];
    }

    /** An explicit console repair can acknowledge an exact effect, never
     * replay the remote command. Require the previous binding to be verified
     * or the exact current receipt to have already been persisted. */
    private function recoverableBinding(object $binding, object $command, array $receipt): bool
    {
        if (DB::table(self::BINDINGS)->where('connection_id', $binding->connection_id)
            ->where('remote_reservation_id', $receipt['reservationId'])->where('id', '<>', $binding->id)->exists()) {
            return false;
        }
        if ($binding->remote_revision !== null && (int) $binding->remote_revision === $receipt['revision']) {
            return $binding->remote_reservation_id === $receipt['reservationId']
                && $binding->remote_state === $receipt['state'] && self::decode($binding->remote_route) === $receipt['route']
                && in_array($command->resolution, ['command', 'status'], true)
                && self::decode($command->receipt) === $receipt;
        }
        if ($command->action === 'hold') {
            return $binding->remote_reservation_id === null && $binding->remote_revision === null
                && $binding->remote_state === null && $binding->remote_route === null;
        }
        if ($binding->remote_state !== 'HELD' || $binding->remote_reservation_id !== $receipt['reservationId']
            || $binding->remote_revision === null || (int) $binding->remote_revision >= $receipt['revision']) {
            return false;
        }
        $previous = DB::table(self::COMMANDS)->where('binding_id', $binding->id)
            ->where('revision', $binding->remote_revision)->whereIn('action', ['hold', 'rebook'])
            ->where('status', 'delivered')->first();
        if (!$previous) {
            return false;
        }
        [, , $expected] = $this->savedExpectation($previous, $binding);
        $prior = [
            'version' => 1, 'connectionId' => $binding->connection_id, 'requestId' => $binding->request_uuid,
            'reservationId' => $binding->remote_reservation_id, 'revision' => (int) $binding->remote_revision,
            'state' => $binding->remote_state, 'route' => self::decode($binding->remote_route),
        ];
        return self::matches($prior, $expected) && self::decode($previous->receipt) === $prior
            && (!in_array($command->action, ['confirm', 'release'], true)
                || self::decode($command->current_route) === $prior['route']);
    }

    /** Console only. No peer mutation, no new command or invented decision.
     * Do not hold database locks during HTTP. Revalidate under the ordinary
     * request lock before consuming the exact verified effect. */
    public function recoverExactReview(int $tenantId, string $commandId, int $revision): array
    {
        $result = ['commandId' => $commandId, 'revision' => $revision];
        $command = $this->reviewQuery($tenantId)->where('c.command_id', $commandId)->first(['c.*']);
        if (!$command) {
            return $result + ['classification' => 'not_found'];
        }
        if ((int) $command->revision !== $revision) {
            return $result + ['classification' => 'revision_changed'];
        }
        $binding = DB::table(self::BINDINGS)->where('id', $command->binding_id)->where('tenant_id', $tenantId)->first();
        try {
            if (!$binding || ($command->transition_intent === null
                && (in_array($command->action, ['release', 'confirm'], true)
                    || ($command->action === 'rebook' && (int) $command->source_stage !== 1)))) {
                return $result + ['classification' => 'invalid_local'];
            }
            [$payload, , $expected] = $this->savedExpectation($command, $binding);
            $request = RepairRequest::query()->whereKey($binding->repair_request_id)->where('tenant_id', $tenantId)->first();
            if (!$this->fresh($request, $binding, $command, $payload)) {
                return $result + ['classification' => 'stale_local_request'];
            }
            $connection = $this->currentConnection($request);
            $token = $connection?->outgoing_token;
            StoReservationContract::assertToken($token);
        } catch (\Throwable) {
            return $result + ['classification' => 'invalid_local'];
        }
        try {
            $receipt = $this->client->reservationStatus($token, $binding->connection_id, $binding->request_uuid, $command->reservation_id);
        } catch (StoReservationException $error) {
            return $result + ['classification' => $error->kind === 'not_found' ? 'remote_not_found' : 'remote_unavailable'];
        }
        if (!self::matches($receipt, $expected)) {
            return $result + ['classification' => 'remote_mismatch'];
        }
        $classification = DB::transaction(function () use ($tenantId, $command, $binding, $payload, $receipt, $connection, $token): string {
            $request = RepairRequest::query()->whereKey($binding->repair_request_id)->where('tenant_id', $tenantId)
                ->lock(RepairRequest::ROW_LOCK)->first();
            $current = DB::table(self::BINDINGS)->where('id', $binding->id)->lockForUpdate()->first();
            $journal = DB::table(self::COMMANDS)->where('command_id', $command->command_id)->lockForUpdate()->first();
            if (!$request || $current != $binding || $journal != $command
                || $this->binding($request, true)?->id !== $binding->id
                || !$this->fresh($request, $binding, $command, $payload)
                || DB::table(self::COMMANDS)->where('repair_request_id', $request->id)
                    ->where('command_id', '<>', $command->command_id)
                    ->where(fn ($query) => $query->where('status', '<>', 'delivered')->orWhere('revision', '>=', $command->revision))->exists()) {
                return 'changed_during_check';
            }
            $active = StoIntegration::query()->whereKey($connection->getKey())->where('tenant_id', $tenantId)
                ->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->lockForUpdate()->first();
            if (!$active || $active->connection_id !== $binding->connection_id
                || $active->organization_id !== $connection->organization_id || $active->outgoing_token !== $token
                || $active->getRawOriginal('updated_at') !== $connection->getRawOriginal('updated_at')) {
                return 'changed_during_check';
            }
            try {
                if (!$this->recoverableBinding($binding, $command, $receipt)) {
                    return 'invalid_local';
                }
            } catch (\Throwable) {
                return 'invalid_local';
            }
            DB::table(self::BINDINGS)->where('id', $binding->id)->update([
                'remote_reservation_id' => $receipt['reservationId'], 'remote_state' => $receipt['state'],
                'remote_revision' => $receipt['revision'], 'remote_route' => self::encode($receipt['route']), 'updated_at' => now(),
            ]);
            DB::table(self::COMMANDS)->where('command_id', $command->command_id)->update([
                'status' => 'delivered', 'resolution' => 'status', 'receipt' => self::encode($receipt),
                'delivered_at' => now(), 'last_error_code' => null, 'lease_token' => null,
                'lease_until' => null, 'next_attempt_at' => null, 'updated_at' => now(),
            ]);
            if ($command->transition_intent !== null) {
                $this->finishVerifiedIntent($request, $command);
            }
            return DB::table(self::COMMANDS)->where('command_id', $command->command_id)->value('status') === 'delivered'
                ? 'recovered' : 'local_transition_failed';
        });
        return $result + ['classification' => $classification];
    }

    /** A previous effect is evidence only when the immutable prior command
     * AND its normalized delivered receipt match the observed binding.
     * This stricter console check does not change delivery/retry policy. */
    private function verifiedPreviousReviewEffect(object $binding, object $command, array $observed, bool $matchesBinding): bool
    {
        if ($observed['revision'] >= (int) $command->revision) {
            return false;
        }
        $priorBinding = $matchesBinding ? $binding : null;
        if (!$priorBinding && $this->isPreviousReleasedEffect($binding, $command, $observed)) {
            $priorBinding = DB::table(self::BINDINGS)->where('repair_request_id', $binding->repair_request_id)
                ->where('tenant_id', $binding->tenant_id)->where('connection_id', $binding->connection_id)
                ->where('remote_reservation_id', $observed['reservationId'])->where('remote_state', 'RELEASED')
                ->where('remote_revision', $observed['revision'])->first();
        }
        if (!$priorBinding) {
            return false;
        }
        $prior = DB::table(self::COMMANDS)->where('binding_id', $priorBinding->id)
            ->where('revision', $observed['revision'])->where('status', 'delivered')->first();
        if (!$prior || !in_array($prior->resolution, ['command', 'status'], true)) {
            return false;
        }
        [, , $expected] = $this->savedExpectation($prior, $priorBinding);
        return self::matches($observed, $expected) && self::decode($prior->receipt) === $observed;
    }

    /** Advisory only: never turns a status observation into replay authority. */
    public function inspectReview(int $tenantId, string $commandId): ?array
    {
        $result = $this->inspectReviewSnapshot($tenantId, $commandId);
        if ($result === null) {
            return null;
        }
        $action = match ($result['classification']) {
            'expected_effect' => !($result['localRecoveryCandidate'] ?? false)
                ? 'investigate_local_preconditions'
                : (($result['error'] ?? null) === 'local_transition_failed'
                    ? 'repair_local_workflow_then_inspect' : 'consider_exact_local_recovery'),
            'previous_effect' => 'investigate_unapplied_intent',
            'diverged' => 'compare_both_journals',
            'not_found' => 'verify_remote_history',
            'remote_unavailable' => 'restore_peer_access_then_inspect',
            'connection_unavailable' => 'verify_original_connection',
            'changed_during_check' => 'inspect_again',
            default => 'investigate_local_journal',
        };
        return $result + ['localRecoveryCandidate' => false, 'operatorAction' => $action, 'remoteReplayAllowed' => false];
    }

    /**
     * Read-only console diagnostic, not authorization to apply/retry. Compare
     * the complete normalized remote effect to the exact saved command or
     * the previously verified binding. No database lock spans the peer GET.
     * Raw payloads, actor/comment, route, credentials and peer IDs are omitted.
     */
    private function inspectReviewSnapshot(int $tenantId, string $commandId): ?array
    {
        $command = $this->reviewQuery($tenantId)->where('c.command_id', $commandId)->first(['c.*']);
        if (!$command) {
            return null;
        }
        $binding = DB::table(self::BINDINGS)->where('id', $command->binding_id)->where('tenant_id', $tenantId)->first();
        if (!$binding) {
            return ['commandId' => $commandId, 'classification' => 'invalid_local'];
        }
        $result = [
            'commandId' => $commandId, 'requestId' => $binding->request_uuid,
            'action' => $command->action, 'error' => self::reviewCode($command->last_error_code),
            'commandRevision' => (int) $command->revision, 'sourceStage' => (int) $command->source_stage,
            'boundRevision' => $binding->remote_revision === null ? null : (int) $binding->remote_revision,
            'boundState' => $binding->remote_state, 'classification' => 'invalid_local',
        ];
        try {
            [$payload, , $expected] = $this->savedExpectation($command, $binding);
            $result['expectedState'] = $expected['state'];
            $connection = StoIntegration::query()->where('connection_id', $binding->connection_id)
                ->where('tenant_id', $tenantId)->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->first();
            // Derive the original station organization, not the current
            // assignment; a reassignment may be the operation under review.
            $station = Station::query()->where('tenant_id', $tenantId)->whereKey($binding->station_id)->first();
            if (!$connection || !$station || (int) $connection->organization_id !== (int) $station->organization_id
                || !is_string($connection->outgoing_token)) {
                $result['classification'] = 'connection_unavailable';
                return $result;
            }
            $token = $connection->outgoing_token;
            StoReservationContract::assertToken($token);
            $request = RepairRequest::query()->whereKey($binding->repair_request_id)->where('tenant_id', $tenantId)->first();
            $result['localRevision'] = $request?->revision;
            $result['localStage'] = $request?->stage->value;
            $result['localSendPreconditions'] = $this->fresh($request, $binding, $command, $payload);
        } catch (\Throwable) {
            return $result;
        }
        try {
            $observed = $this->client->reservationStatus($token, $binding->connection_id, $binding->request_uuid, $command->reservation_id);
            $result['observedRevision'] = $observed['revision'];
            $result['observedState'] = $observed['state'];
            $matchesBinding = $binding->remote_reservation_id === $observed['reservationId']
                && $binding->remote_revision !== null && (int) $binding->remote_revision === $observed['revision']
                && $binding->remote_state === $observed['state'] && self::decode($binding->remote_route) === $observed['route'];
            $result['bindingMatchesObserved'] = $matchesBinding;
            $result['classification'] = self::matches($observed, $expected)
                ? 'expected_effect'
                : ($this->verifiedPreviousReviewEffect($binding, $command, $observed, $matchesBinding)
                    ? 'previous_effect' : 'diverged');
        } catch (StoReservationException $error) {
            $result['classification'] = $error->kind === 'not_found' ? 'not_found' : 'remote_unavailable';
            $result['peerError'] = self::reviewCode($error->reason);
        } catch (\Throwable) {
            $result['classification'] = 'invalid_local';
        }

        // If a concurrent operator/worker changed the journal or local source
        // during the GET, the diagnostic is not a coherent snapshot.
        $afterCommand = $this->reviewQuery($tenantId)->where('c.command_id', $commandId)->first(['c.*']);
        $afterBinding = DB::table(self::BINDINGS)->where('id', $binding->id)->where('tenant_id', $tenantId)->first();
        $afterRequest = RepairRequest::query()->whereKey($binding->repair_request_id)->where('tenant_id', $tenantId)->first();
        $afterConnection = StoIntegration::query()->where('connection_id', $binding->connection_id)
            ->where('tenant_id', $tenantId)->where('active', true)->whereNull('revoked_at')->whereNull('cancelling_at')->first();
        if ($afterCommand != $command || $afterBinding != $binding
            || !$afterConnection || $afterConnection->getKey() !== $connection->getKey()
            || $afterConnection->getRawOriginal('updated_at') !== $connection->getRawOriginal('updated_at')
            || $afterConnection->outgoing_token !== $token
            || $afterRequest?->revision !== $request?->revision || $afterRequest?->stage !== $request?->stage
            || $afterRequest?->assigned_station_id !== $request?->assigned_station_id
            || $this->fresh($afterRequest, $binding, $command, $payload) !== $result['localSendPreconditions']) {
            $result['classification'] = 'changed_during_check';
        }
        // Diagnostic does not lock or authorize apply. Check the same local
        // prerequisites as recovery, so an exact peer effect is not presented
        // as a candidate when its saved decision/history cannot be consumed.
        $result['localRecoveryCandidate'] = false;
        if ($result['classification'] === 'expected_effect' && $result['localSendPreconditions']) {
            try {
                $savedIntent = $command->transition_intent !== null
                    || ($command->action === 'hold' || ($command->action === 'rebook' && (int) $command->source_stage === 1));
                $result['localRecoveryCandidate'] = $savedIntent && $afterRequest !== null
                    && $this->binding($afterRequest)?->id === $binding->id
                    && !DB::table(self::COMMANDS)->where('repair_request_id', $afterRequest->id)
                        ->where('command_id', '<>', $command->command_id)
                        ->where(fn ($query) => $query->where('status', '<>', 'delivered')->orWhere('revision', '>=', $command->revision))->exists()
                    && $this->recoverableBinding($binding, $command, $observed);
            } catch (\Throwable) {
                // Refuse to recommend apply if local evidence is invalid.
            }
        }
        return $result;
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
            [$payload, $route, $expected] = $this->savedExpectation($command, $binding);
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
                if (($binding->remote_reservation_id === $observed['reservationId']
                    && (int) $binding->remote_revision === $observed['revision'] && $binding->remote_state === $observed['state']
                    && self::decode($binding->remote_route) === $observed['route'])
                    || $this->isPreviousReleasedEffect($binding, $command, $observed)) {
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

    /** The verified remote start, never the editable desired visit. */
    private function expiredDeadline(?object $binding): ?string
    {
        $start = self::decode($binding?->remote_route)['start'] ?? null;
        $millis = StoAvailabilityContract::utcMillis($start);
        return $millis !== null && $millis <= now()->getTimestampMs() ? $start : null;
    }

    private function assertExpiry(?object $binding, array $intent): void
    {
        if (!$binding || !in_array($binding->remote_state, ['HELD', 'RELEASED'], true)
            || $this->expiredDeadline($binding) !== $intent['deadline']) {
            $this->conflict('STO_RESERVATION_EXPIRY_CHANGED');
        }
    }

    /** Enqueue only verified, unresolved-free preliminary holds. A pending
     * confirmation accepted before the deadline is never cancelled in flight. */
    public function enqueueExpired(int $limit = 20): int
    {
        if (!self::flowEnabled() || !config('sto_integration.reservation_expiry')) {
            return 0;
        }
        $ids = DB::table(self::BINDINGS.' as b')->join('repair_requests as r', 'r.id', '=', 'b.repair_request_id')
            ->where('b.remote_state', 'HELD')->whereIn('r.stage', [1, 2, 3])
            ->whereRaw("(b.remote_route::jsonb->>'start')::timestamptz <= ?", [now()->utc()->toIso8601String()])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::COMMANDS.' as c')
                ->whereColumn('c.repair_request_id', 'r.id')->where('c.status', '<>', 'delivered'))
            ->orderBy('r.id')->limit(max(1, min(100, $limit)))->pluck('r.id');
        $count = 0;
        foreach ($ids as $id) {
            try {
                $queued = DB::transaction(function () use ($id): bool {
                    $request = RepairRequest::query()->whereKey($id)->lock(RepairRequest::ROW_LOCK)->first();
                    if (!$request || !in_array($request->stage->value, [1, 2, 3], true)
                        || $this->hasUnresolved($request)) {
                        return false;
                    }
                    $binding = $this->binding($request, true);
                    if ($binding?->remote_state !== 'HELD' || ($deadline = $this->expiredDeadline($binding)) === null
                        || !$this->currentConnection($request) || $request->documents()->exists()) {
                        return false;
                    }
                    $this->assertDeliveredEffect($request, $binding, 'HELD', ['hold', 'rebook'], false);
                    $request->revision++;
                    $request->save();
                    $this->enqueue($request->tenant_id, $request->uuid, $request->revision, 'release',
                        transitionIntent: ['expiry' => true, 'deadline' => $deadline]);
                    return true;
                });
                $count += (int) $queued;
            } catch (\Throwable $error) {
                report($error);
            }
        }
        return $count;
    }

    private function finishExpiry(RepairRequest $request, array $intent): void
    {
        $binding = $this->binding($request, true);
        $this->assertExpiry($binding, $intent);
        $this->assertDeliveredEffect($request, $binding, 'RELEASED', ['release'], true);
        if (!in_array($request->stage->value, [1, 2, 3], true) || $request->documents()->exists()) {
            $this->conflict('STO_RESERVATION_EXPIRY_CHANGED');
        }
        $from = $request->stage->value;
        $responsible = [1 => 'УК', 2 => 'СТО', 3 => 'Заказчик'][$from];
        $now = now();
        if ($request->periods()->whereNull('exited_at')->update(['exited_at' => $now]) !== 1) {
            $this->conflict('STO_RESERVATION_EXPIRY_CHANGED');
        }
        $request->stage = RepairStage::NotPerformed;
        $request->revision++;
        $request->save();
        RequestStatusPeriod::query()->create([
            'repair_request_id' => $request->id, 'stage' => RepairStage::NotPerformed->value,
            'entered_at' => $now, 'exited_at' => $now, 'actor_id' => null,
        ]);
        RequestEvent::query()->create([
            'repair_request_id' => $request->id, 'actor_id' => null, 'actor_label' => 'Система',
            'action' => 'sto_reservation_expired', 'comment' => 'Не согласовано до начала работ: '.$responsible,
            'details' => ['from' => $from, 'deadline' => $intent['deadline'], 'responsible' => $responsible],
            'stage' => RepairStage::NotPerformed->value, 'revision' => $request->revision, 'occurred_at' => $now,
        ]);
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

