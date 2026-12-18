<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\UserDto;
use App\Enums\OrganizationKind;
use App\Enums\RepairStage;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\RepairRequest;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\User;
use App\Models\WorkType;

final class StoAvailabilityService
{
    public function __construct(
        private readonly StoIntegrationApiClient $client,
        private readonly StoReservationOutbox $outbox,
    ) {}

    /** Read-only preview for the authorized owner of stages 1–3. No lifecycle changes. */
    public function preview(User $user, string $uuid, int $revision, array $input): array
    {
        [$snapshot, $result] = $this->queryPreview($user, $uuid, $revision, $input);
        if ($result === null) {
            return ['state' => 'unconnected', 'revision' => $revision, 'stationId' => $snapshot['stationId']];
        }
        // The key identifies the exact sanitized option, not its list index
        // or merely its start time. It is not an authorization credential.
        $result['routes'] = array_map(static fn (array $route): array =>
            $route + ['selectionKey' => self::routeKey($route, $snapshot['payload']['operations'])], $result['routes']);

        return ['state' => 'connected', 'revision' => $revision, 'stationId' => $snapshot['stationId']] + $result;
    }

    /** Read-only fresh availability, followed by exact selection matching.
     * Return only server-derived placement, never credentials to the caller. */
    public function prepareSelection(User $user, string $uuid, int $revision, array $input, bool $forDecision = false): array
    {
        [$snapshot, $result] = $this->queryPreview($user, $uuid, $revision, $input, true, $forDecision);
        if ($result === null) {
            throw new ApiException(409, 'STO_STATION_UNCONNECTED', 'Для неподключённой СТО используется обычный выбор времени.');
        }
        foreach ($result['routes'] as $route) {
            if (hash_equals(self::routeKey($route, $snapshot['payload']['operations']), $input['selectionKey'])) {
                return ['availability' => $snapshot['payload'], 'route' => $route,
                    'fingerprint' => self::fingerprint($snapshot)];
            }
        }
        throw new ApiException(409, 'STO_SELECTION_CHANGED', 'Выбранный маршрут изменился. Получите доступное время повторно.');
    }

    /** Called under the request row lock. Rebuild local authorization,
     * catalog, station and work snapshot without any peer HTTP. */
    public function assertSelectionCurrent(User $user, string $uuid, int $revision, array $input, array $selection, bool $forDecision = false): void
    {
        $current = $this->snapshot($user, $uuid, $revision, $input, true, $forDecision);
        if (!hash_equals($selection['fingerprint'], self::fingerprint($current))) {
            throw new ApiException(409, 'STO_STALE_PREVIEW', 'Заявка или подключение изменились. Обновите заявку.');
        }
    }

    private static function routeKey(array $route, array $operations): string
    {
        return hash('sha256', json_encode([
            $route['start'], $route['end'], $operations,
            array_map(static fn (array $segment): array => [
                $segment['operationId'], $segment['workplaceId'], $segment['start'], $segment['end'],
                $segment['durationMinutes'], $segment['reservedMinutes'],
            ], $route['segments']),
        ], JSON_THROW_ON_ERROR));
    }

    private static function fingerprint(array $snapshot): string
    {
        // Internal comparison only; the secret-containing snapshot never
        // becomes part of a public response or a persisted command.
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function queryPreview(User $user, string $uuid, int $revision, array $input, bool $forSelection = false, bool $forDecision = false): array
    {
        StoAvailabilityContract::validateHorizon($input['from'], $input['to']);
        $before = $this->snapshot($user, $uuid, $revision, $input, $forSelection, $forDecision);
        if ($before['payload'] === null) {
            return [$before, null];
        }

        // The extra identity is preview-only. prepareSelection returns the
        // base availability, never the exclusion metadata for mutation.
        $peerPayload = $before['payload'];
        if ($before['replacement'] !== null) {
            $peerPayload['replacement'] = $before['replacement']['reference'];
        }
        StoAvailabilityContract::assertPayloadSize($peerPayload);
        try {
            $response = $this->client->availability($before['token'], $peerPayload);
        } catch (\Throwable) {
            throw new ApiException(503, 'STO_AVAILABILITY_UNAVAILABLE', 'Не удалось получить доступность подключённой СТО.');
        }
        $result = StoAvailabilityContract::decode($response, $before['payload']);
        if ($before['replacement'] !== null) {
            $prior = $before['replacement']['route'];
            $order = array_column($prior['segments'], 'operationId');
            foreach ($result['routes'] as $candidate) {
                if (array_column($candidate['segments'], 'operationId') !== $order || $candidate == $prior) {
                    throw new ApiException(502, 'STO_INVALID_RESPONSE', 'Некорректный вариант переноса резерва СТО.');
                }
            }
        }

        // No DB locks are held during remote HTTP. Rebuild the entire
        // authorization/catalog snapshot, not only the connection flag.
        $freshUser = User::query()->findOrFail($user->id);
        $after = $this->snapshot($freshUser, $uuid, $revision, $input, $forSelection, $forDecision);
        if ($before !== $after) {
            throw new ApiException(409, 'STO_STALE_PREVIEW', 'Заявка или подключение изменились. Обновите заявку.');
        }

        return [$before, $result];
    }

    private function snapshot(User $user, string $uuid, int $revision, array $input, bool $forSelection, bool $forDecision = false): array
    {
        $requiredRight = match ($user->role) {
            UserRole::Manager => 'requests.manage',
            UserRole::Station => 'requests.station',
            UserRole::Customer => 'requests.view',
        };
        abort_unless($user->hasPlatformAccess() && in_array($requiredRight, $user->access_rights ?? [], true), 403);
        // A stage 2/3 selection must explicitly represent a rescheduled
        // decision, not a standalone placement edit. Stage 1 remains manager-only.
        abort_if($forSelection && (($user->role === UserRole::Manager) === $forDecision), 403);
        $tenantId = $user->tenantId();
        $actor = UserDto::fromUserModel($user);
        $request = RepairRequest::resolveFor($actor, $uuid);
        $expectedStage = match ($user->role) {
            UserRole::Manager => RepairStage::ManagerRouting,
            UserRole::Station => RepairStage::StationApproval,
            UserRole::Customer => RepairStage::CustomerApproval,
        };
        abort_unless($request->stage === $expectedStage, $user->role === UserRole::Manager ? 409 : 403,
            'Выбор времени недоступен на текущем этапе заявки.');
        $permissions = Workflow::permissions($request, $actor);
        abort_unless(match ($user->role) {
            UserRole::Manager => in_array('slot', $permissions['editableFields'], true),
            UserRole::Station => $permissions['canStationDecide'],
            UserRole::Customer => $permissions['canCustomerSlotDecide'],
        }, 403);
        if ($request->revision !== $revision) {
            throw new ApiException(409, 'STO_STALE_PREVIEW', 'Заявка изменилась. Обновите заявку.');
        }

        $station = Station::query()->where('tenant_id', $tenantId)
            ->whereKey($request->assigned_station_id)->where('active', true)
            ->whereHas('organization', fn ($query) => $query
                ->where('tenant_id', $tenantId)->where('kind', OrganizationKind::Station->value))
            ->first();
        if (!$station) {
            throw new ApiException(422, 'STO_STATION_REQUIRED', 'Сохраните назначение доступной СТО в заявке.');
        }

        // A station-created request can remain visible after reassignment,
        // but only the currently assigned organization may preview its slots.
        abort_if($user->role === UserRole::Station && (int) $station->organization_id !== (int) $user->organization_id, 403);
        $this->outbox->assertRequestMutable($request);
        $connection = StoIntegration::query()->where('tenant_id', $tenantId)
            ->where('organization_id', $station->organization_id)->first();
        if (!$connection) {
            // Only a genuinely unconnected station may use the legacy flow.
            $this->outbox->replacementContext($request, null);
            return ['stationId' => $station->uuid, 'token' => null, 'payload' => null, 'replacement' => null];
        }
        if (!$connection->active || $connection->revoked_at !== null || $connection->cancelling_at !== null) {
            throw new ApiException(409, 'STO_CONNECTION_UNAVAILABLE', 'Подключение СТО недоступно.');
        }
        $token = $connection->outgoing_token;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) {
            throw new ApiException(409, 'STO_CONNECTION_UNAVAILABLE', 'Подключение СТО недоступно.');
        }

        $replacement = $this->outbox->replacementContext($request, $connection->connection_id);
        if ($request->stage !== RepairStage::ManagerRouting && $replacement === null) {
            throw new ApiException(409, 'STO_RESERVATION_REQUIRED', 'Для переноса времени требуется действующий резерв СТО.');
        }
        $lines = $request->workLines()->orderBy('id')->limit(51)->get(['uuid', 'work_type_id', 'quantity', 'norm_hours']);
        if ($lines->isEmpty() || $lines->count() > 50) {
            throw new ApiException(422, 'STO_PLANNING_LIMIT', 'Для планирования сохраните от 1 до 50 работ.');
        }
        // An existing hold has an authoritative elapsed-time plan. The
        // station/customer need not resubmit it just to change the time.
        $submitted = $input['operations'] ?? ($replacement === null ? [] : array_map(
            static fn (array $op): array => array_intersect_key($op, array_flip(['operationId', 'durationMinutes', 'dependsOn'])),
            $replacement['operations'],
        ));
        if (!array_is_list($submitted) || count($submitted) !== $lines->count()
            || count(array_unique(array_column($submitted, 'operationId'))) !== count($submitted)) {
            throw new ApiException(422, 'STO_WORK_LINES_REQUIRED', 'Укажите длительность каждой сохранённой работы.');
        }
        $byId = array_column($submitted, null, 'operationId');
        $types = WorkType::query()->where('tenant_id', $tenantId)->where('active', true)
            ->whereNull('archived_at')->whereIn('id', $lines->pluck('work_type_id')->filter()->unique()->values())
            ->get(['id', 'code', 'group_code', 'group_name'])->keyBy('id');

        // Validate every line's catalog before evaluating tenant rules.
        $codesByLine = [];
        foreach ($lines as $line) {
            $type = $types->get($line->work_type_id);
            if (!$type || !preg_match('/^[A-Z]{2}$/D', (string) $type->group_code)
                || trim((string) $type->group_name) === '' || mb_strlen((string) $type->group_name) > 255) {
                throw new ApiException(422, 'STO_WORK_CATALOG_REQUIRED', 'Выберите действующую работу из справочника ARH.',
                    ['operationId' => $line->uuid]);
            }
            $codesByLine[$line->uuid] = $type->code;
        }
        // The saved plan remains authoritative for a replacement. For a first
        // hold, configured precedence is always server-derived.
        $automatic = $replacement === null ? StoTechnologyRules::dependencies($tenantId, $codesByLine) : null;
        $operations = [];
        foreach ($lines as $line) {
            $estimate = $byId[$line->uuid] ?? null;
            if ($estimate === null || !is_int($estimate['durationMinutes'])
                || $estimate['durationMinutes'] < 1 || $estimate['durationMinutes'] > 1440) {
                throw new ApiException(422, 'STO_WORK_LINES_REQUIRED', 'Укажите длительность каждой сохранённой работы.');
            }
            $type = $types->get($line->work_type_id);
            $deps = $estimate['dependsOn'] ?? [];
            if ($automatic !== null) {
                if ($deps !== [] && $deps !== $automatic[$line->uuid]) {
                    throw new ApiException(422, 'STO_TECH_DEPENDENCIES_CHANGED', 'Технологическую последовательность определяет настроенное правило СТО.');
                }
                $deps = $automatic[$line->uuid];
            }
            if (!array_is_list($deps) || count(array_unique($deps)) !== count($deps)
                || in_array($line->uuid, $deps, true) || array_diff($deps, array_keys($byId)) !== []) {
                throw new ApiException(422, 'STO_INVALID_DEPENDENCIES', 'Некорректная последовательность работ.');
            }
            // Only authoritative server-side catalog identity goes to STO.
            // Explicit elapsed minutes cover the whole line (including quantity).
            $operations[] = [
                'operationId' => $line->uuid, 'workTypeId' => (string) $type->id,
                'groupCode' => $type->group_code, 'groupName' => $type->group_name,
                'durationMinutes' => $estimate['durationMinutes'], 'dependsOn' => $deps,
            ];
        }
        $done = [];
        while (count($done) < count($operations)) {
            $count = count($done);
            foreach ($operations as $operation) {
                if (array_diff($operation['dependsOn'], array_keys($done)) === []) {
                    $done[$operation['operationId']] = true;
                }
            }
            if ($count === count($done)) {
                throw new ApiException(422, 'STO_INVALID_DEPENDENCIES', 'Цикл в последовательности работ.');
            }
        }

        if ($replacement !== null && $operations !== $replacement['operations']) {
            throw new ApiException(409, 'STO_RESERVATION_OPERATION_SET_CHANGED', 'Состав работ резерва изменился. Перенос времени невозможен.');
        }
        return [
            'stationId' => $station->uuid, 'token' => $token,
            'sourceStage' => $request->stage->value, 'replacement' => $replacement,
            'workSnapshot' => $lines->map(static fn ($line): array => [
                $line->uuid, (string) $line->work_type_id, (string) $line->quantity,
                $line->norm_hours === null ? null : (string) $line->norm_hours,
            ])->all(),
            'payload' => [
                'connectionId' => $connection->connection_id,
                'from' => $input['from'], 'to' => $input['to'], 'limit' => (int) ($input['limit'] ?? 10),
                'operations' => $operations,
            ],
        ];
    }
}
