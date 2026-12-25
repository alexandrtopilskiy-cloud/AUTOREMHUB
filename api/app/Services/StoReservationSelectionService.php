<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\UserDto;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\RepairRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StoReservationSelectionService
{
    public function __construct(
        private readonly StoAvailabilityService $availability,
        private readonly RepairRequestService $requests,
        private readonly StoReservationOutbox $outbox,
    ) {}

    private function assertEnabled(): void
    {
        if (!StoReservationOutbox::flowEnabled()) {
            throw new ApiException(503, 'STO_RESERVATION_FLOW_DISABLED', 'Резервирование времени в СТО пока недоступно.');
        }
    }

    /**
     * Stage-1 manager selection or explicit stage-2/3 rescheduled decision.
     * Re-fetch the exact advisory route before taking the request lock.
     * Under that lock, recheck authorization and persist the command with
     * the new revision. Decisions retain the previous local time until receipt. The worker alone contacts STO for a
     * mutation. A selection response never claims that capacity is held.
     */
    public function select(User $user, string $uuid, int $revision, array $input): array
    {
        $this->assertEnabled();
        if ($revision >= 2147483647) {
            throw new ApiException(409, 'STO_STALE_REQUEST', 'Невозможно создать следующую ревизию заявки.');
        }
        $forDecision = ($input['decision'] ?? null) === 'rescheduled';
        $routing = (bool) ($input['routing'] ?? false);
        abort_if(($routing && ($forDecision || $user->role !== UserRole::Manager))
            || (!$forDecision && array_key_exists('comment', $input))
            || (!$routing && array_key_exists('confirmDeclinedStation', $input)), 422);
        $selection = $this->availability->prepareSelection($user, $uuid, $revision, $input, $forDecision);
        $route = $selection['route'];
        $slot = CarbonImmutable::parse($route['start'])->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i');
        $commandId = null;
        $actor = UserDto::fromUserModel(User::query()->findOrFail($user->id));

        $saved = $this->requests->mutate($actor, $uuid, $revision, 'sto_reservation_selection',
            function (RepairRequest $request) use ($user, $uuid, $revision, $input, $selection, $route, $slot, $forDecision, $routing, &$commandId): array {
                $this->assertEnabled();
                $currentUser = User::query()->findOrFail($user->id);
                $this->availability->assertSelectionCurrent($currentUser, $uuid, $revision, $input, $selection, $forDecision);
                $permissions = Workflow::permissions($request, UserDto::fromUserModel($currentUser));
                $action = $this->outbox->selectionAction($request, $selection['availability'], $route);
                if ($forDecision) {
                    if ($action !== 'rebook') {
                        throw new ApiException(409, 'STO_RESERVATION_REQUIRED', 'Для переноса требуется действующий резерв.');
                    }
                    $intent = $this->requests->prepareRebookDecision($request, UserDto::fromUserModel($currentUser), $slot, $input['comment'] ?? '');
                    return [
                        'eventAction' => 'sto_reservation_transition_pending',
                        'comment' => 'Ожидается перенос резерва СТО',
                        'details' => ['action' => 'rebook', 'from' => $request->stage->value, 'target' => $intent['targetStage']],
                        'after' => function () use ($request, $selection, $route, $intent, &$commandId): void {
                            $commandId = $this->outbox->enqueue($request->tenant_id, $request->uuid, $request->revision,
                                'rebook', $selection['availability'], $route, $intent);
                        },
                    ];
                }
                abort_unless(in_array('slot', $permissions['editableFields'], true), 403);
                $request->data = array_replace($request->data, ['slot' => $slot, 'stationSlot' => '']);
                // This is the tentative plan. It becomes a verified route
                // only after delivery; pending/review prevents advancement.
                $request->planned_completion_at = CarbonImmutable::parse($route['end']);
                $intent = $routing ? $this->requests->prepareManagerAdvance($request,
                    UserDto::fromUserModel($currentUser), (bool) ($input['confirmDeclinedStation'] ?? false)) : null;
                // A revised estimate goes directly from UK to the customer.
                // Keep the new STO-proposed time on that approval; otherwise
                // the customer would have no stationSlot to accept.
                if (($intent['targetStage'] ?? null) === 3) {
                    $request->data = array_replace($request->data, ['stationSlot' => $slot]);
                }
                return [
                    'comment' => 'Выбрано время СТО; ожидается резервирование',
                    'after' => function () use ($request, $action, $selection, $route, $intent, &$commandId): void {
                        $commandId = $this->outbox->enqueue($request->tenant_id, $request->uuid, $request->revision,
                            $action, $selection['availability'], $route, $intent);
                    },
                ];
            });
        return [
            'state' => 'pending', 'revision' => $saved->revision,
            'commandId' => $commandId, 'selectedRoute' => $route,
        ];
    }

    /** Stage-independent read-only manager status for polling, including
     * existing reservations while technical writes are switched off. */
    public function status(User $user, string $uuid): array
    {
        return DB::transaction(function () use ($user, $uuid): array {
            $freshUser = User::query()->findOrFail($user->id);
            abort_unless($freshUser->hasPlatformAccess() && $freshUser->role === UserRole::Manager
                && (in_array('requests.view', $freshUser->access_rights ?? [], true)
                    || in_array('requests.manage', $freshUser->access_rights ?? [], true)), 403);
            $request = RepairRequest::resolveFor(UserDto::fromUserModel($freshUser), $uuid, true);
            return $this->outbox->statusSnapshot($request);
        });
    }
}
