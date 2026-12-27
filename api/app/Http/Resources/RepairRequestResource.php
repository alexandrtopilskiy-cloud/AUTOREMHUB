<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\RepairStage;
use App\Enums\UserRole;
use App\Services\RepairRequestCalculator;
use App\Services\RepairRequestService;
use App\Services\StoReservationOutbox;
use App\Services\StoCustomerConfirmation;
use App\Services\Workflow;
use App\Services\WorkChangeService;
use App\Support\AgentDiscount;
use App\Support\TimeNormDescription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\DTO\UserDto;
use App\Support\ApiPresenter;
use App\Enums\AttachmentPurpose;
use App\Services\ClosingDocumentService;

final class RepairRequestResource extends JsonResource
{
    public static $wrap = 'request';

    public function toArray(Request $request): array
    {
        $user = $request->user();
        $dto = UserDto::fromUserModel($user);

        // Загружаем все необходимые связи (для избежания N+1)
        $this->resource->loadMissing([
            'vehicleRecord.organization',
            'vehicleRecord.modelReference',
            'contactRecord',
            'driverRecord',
            'stationRecord.organization',
            'reasonRecord',
            'reasonSubtype',
            // Без этих связей WorkResource не отдаёт workTypeId/timeNormId,
            // и при следующем сохранении сервер считает норму ручной.
            'workLines.workType',
            'workLines.timeNorm',
            'parts.catalogPart',
            'parts.supplier',
            'events',
            'periods',
            'attachments',
            'diagnoses',
            'approvals',
            'workOrder.items',
//            'invoice.documentAttachment',
//            'invoice.paidDocumentAttachment',
            'acceptanceAct.attachment',
            'documents.attachment',
            'documents.signedAttachment',
            ...array_map(
                static fn (string $relation): string => 'workLines.timeNorm.' . $relation,
                TimeNormDescription::RELATIONS,
            ),
        ]);

        $vehicle = $this->vehicleRecord;
        $contact = $this->contactRecord;
        $driver = $this->driverRecord;
        $station = $this->stationRecord;
        $timezone = (string) config('sto.service_timezone');
        $permissions = Workflow::permissions($this->resource, $dto);
        $reservationOutbox = app(StoReservationOutbox::class);
        $reservationTransition = $reservationOutbox->terminalTransitionSnapshot($this->resource);
        $confirmation = StoCustomerConfirmation::fromTransition($reservationTransition, $this->resource->stage);
        $permissions = StoCustomerConfirmation::permissions($permissions, $dto->role, $confirmation);
        if ($permissions['canReturn'] && $this->resource->stage === RepairStage::WaitingVehicle
            && $reservationOutbox->hasConfirmedReservation($this->resource)) {
            $permissions['canReturn'] = false;
        }
        // Presentation only; the selection endpoint still checks access, identity and revision.
        $canChooseTime = $user->hasPlatformAccess() && (
            ($permissions['canStationDecide'] && $station !== null
                && (int) $station->organization_id === (int) $user->organization_id
                && in_array('requests.station', $user->access_rights ?? [], true))
            || ($permissions['canCustomerSlotDecide']
                && (int) $this->customer_organization_id === (int) $user->organization_id
                && in_array('requests.view', $user->access_rights ?? [], true))
        );
        $timeRebookMode = null;
        if ($dto->role === UserRole::Customer && $confirmation !== null) {
            $timeRebookMode = 'blocked';
        } elseif ($canChooseTime) {
            $timeRebookMode = match (true) {
                $reservationTransition !== null => 'blocked',
                !$reservationOutbox->requiresDecisionRebook($this->resource) => 'legacy',
                StoReservationOutbox::flowEnabled() => 'select',
                default => 'blocked',
            };
        }

        // Stage 1 manager UI: show only sanitized local state, not the peer route or credentials.
        $stageOneTiming = null;
        if ($user->hasPlatformAccess() && $dto->role === UserRole::Manager
            && $this->resource->stage === RepairStage::ManagerRouting
            && in_array('requests.manage', $user->access_rights ?? [], true)
            && in_array('slot', $permissions['editableFields'], true)) {
            $snapshot = $reservationOutbox->statusSnapshot($this->resource);
            $mode = match (true) {
                $reservationTransition !== null || in_array($snapshot['state'], ['pending', 'needs_review', 'confirmed'], true) => 'blocked',
                !$reservationOutbox->requiresDecisionRebook($this->resource) => 'legacy',
                StoReservationOutbox::flowEnabled() && $station !== null => 'select',
                default => 'blocked',
            };
            $stageOneTiming = ['mode' => $mode, 'state' => $snapshot['state']];
            if ($mode === 'select') {
                $stageOneTiming['needsSelection'] = $snapshot['state'] !== 'held'
                    || !($reservationOutbox->verifiedTiming($this->resource)['matchesPlan'] ?? false);
            }
            if ($mode === 'select' && $snapshot['state'] !== 'held'
                && \App\Services\StoTechnologyRules::configuredFor((int) $this->resource->tenant_id)) {
                $stageOneTiming['planningMode'] = 'configured';
            }
        }

        $data = array_replace(
            array_fill_keys(Workflow::TEXT_FIELDS, ''),
            array_intersect_key($this->data ?? [], array_flip(Workflow::TEXT_FIELDS)),
        );

        // Считаем total (один раз)
        $total = (float) app(RepairRequestCalculator::class)->total($this->resource);

        // Текстовые поля ЗР (пробег, описание, комментарий маршрутизации и т.д.)
        // хранятся в data; без них после отправки ЗР поля в форме пустеют.
        return array_merge($data, [
            'id'                     => $this->uuid,
            'uuid'                   => $this->uuid,
            'systemId'               => $this->id,
            'number'                 => $this->number,
            'revision'               => $this->revision,
            'stage'                  => $this->stage->value,
            'stoReservationTransition' => $reservationTransition,
            'customerConfirmationAccepted' => $dto->role === UserRole::Customer && $confirmation !== null,
            'stoProduction' => $dto->role === UserRole::Customer ? null : app(\App\Services\StoProductionOutbox::class)->status($this->resource),
            'stoTimeRebookMode'       => $timeRebookMode,
            'stoStageOneTiming'       => $stageOneTiming,
            'createdAt'              => $this->created_at->toISOString(),
            'updatedAt'              => $this->updated_at->toISOString(),
            'estimateVersion'        => $this->estimate_version,
            'reviewContext'          => $this->review_context?->value,
            'declinedStationIds'     => $this->data['declinedStationIds'] ?? [],
            'statusLabel'            => $confirmation === null ? Workflow::statusLabel($this->resource) : StoCustomerConfirmation::label($dto->role, $confirmation),
            'ownerLabel'             => $confirmation === null ? Workflow::ownerLabel($this->resource) : 'УК',
            'workChange'             => app(WorkChangeService::class)->present($this->resource, $dto),
            'reviewBaselineVersion'  => $this->review_baseline_version,
            'estimateChangedSinceReview' => app(RepairRequestService::class)->estimateChangedSinceReview($this->resource),

            // Vehicle
            'vehicleId'              => $vehicle?->uuid ?? '',
            'vehicle'                => $vehicle?->name ?? '',
            'make'                   => $vehicle?->make ?? '',
            'model'                  => $vehicle?->model ?? '',
            'vehicleModelId'         => $vehicle?->modelReference?->uuid ?? '',
            'vin'                    => $vehicle?->vin ?? '',
            'plate'                  => $vehicle?->plate ?? '',
            'year'                   => $vehicle?->year,
            'company'                => $dto->role === UserRole::Station ? '' : ($vehicle?->organization?->name ?? ''),
            'previousServiceMileage' => $this->previous_service_mileage,
            'previousServiceAt'      => $this->previous_service_at?->toISOString(),

            // Rates
            'laborRateType' => ($data['laborRateType'] ?? '') ?: 'general',
            'laborRates' => $dto->role === UserRole::Manager ? [
                'general' => $vehicle?->laborRate('general'),
                'official' => $vehicle?->laborRate('official'),
                'other' => $vehicle?->laborRate('other'),
            ] : [],
            'laborHourRate' => $dto->role !== UserRole::Customer
                ? ($vehicle?->laborRate($data['laborRateType'] ?? 'general') !== null
                ? (float) $vehicle->laborRate($data['laborRateType'] ?? 'general') : null)
                : null,

            // Contact & Driver
            'contactId'              => $contact?->uuid ?? '',
            'contact'                => $this->formatContact($data),
            'contactDetails'         => $this->contact_snapshot ?? $contact?->snapshot(),
            'driverId'               => $driver?->uuid ?? '',
            'driver'                 => $this->formatDriver(),
            'driverDetails'          => $this->driver_snapshot ?? $driver?->snapshot(),

            // Station & Reason
            'stationId'              => $station?->uuid ?? '',
            'station'                => $this->formatStation($station),
            'stationDetails'         => $station?->referenceDetails(),
            'reasonId'               => $this->reasonRecord?->uuid ?? '',
            'reasonSubtypeId'        => $this->reasonSubtype?->uuid ?? '',
            'reason'                 => $this->reasonRecord?->name ?? '',
            'diagnostics'            => $this->reasonSubtype?->name ?? '',

            // Dates & Overdue
            'plannedCompletionAt'    => $this->planned_completion_at ? $this->planned_completion_at->setTimezone($timezone)->format('Y-m-d\TH:i') : '',
            'repairCompletedAt'      => $this->repair_completed_at?->toISOString(),
            'overdueSeconds'         => $this->calculateOverdueSeconds(),
            'slot'                   => $this->data['slot'] ?? '',
            'stationSlot'            => $this->data['stationSlot'] ?? '',

            // Relations (Resources)
            'statusPeriods'          => RepairRequestStatusPeriodResource::collection($this->periods),
            // Документ рекомендаций ТС (один на ТС) и число невыполненных строк.
            'recommendations'        => app(ApiPresenter::class)->recommendationSummary($this->resource, $dto),
            'works'                  => WorkResource::collection($this->workLines),
            'partMovements'          => [], // TODO: если нужно, вынести в PartMovementResource
            'parts'                  => PartResource::collection($this->parts),
            'total'                  => $total,
            // Агентская скидка СТО: только для ЛК УК и ЛК СТО.
            ...(AgentDiscount::visibleTo($dto->role)
                ? ['agentDiscount' => AgentDiscount::summary($this->resource)]
                : []),
            'history'                => RepairRequestEventResource::collection($this->events),
            'attachments'            => AttachmentResource::collection(
                $this->attachments->reject(fn ($attachment) => $attachment->purpose === AttachmentPurpose::GeneratedDocument)->values(),
            ),
            'currentPeriodId'        => $this->periods->first(fn($p) => $p->exited_at === null)?->uuid,
            'diagnosticReports'      => DiagnosticReportResource::collection($this->diagnoses),
            'approvals'              => RepairRequestApprovalResource::collection($this->approvals),
            'workOrder'              => $this->workOrder ? (new WorkOrderResource($this->resource))->toArray($request)['workOrder'] : null,
            'invoice'                => $this->invoice ? (new InvoiceResource($this->invoice))->toArray($request) : null,
            'acceptanceAct'          => $this->acceptanceAct ? (new AcceptanceActResource($this->acceptanceAct))->toArray($request) : null,
            'closing'                => app(ClosingDocumentService::class)->present($this->resource, $dto),
            // Склад: нехватка ЗЧ у СТО (этапы 4/5) и «ЗЧ от УК» (галочка, Перемещение).
            ...app(\App\Services\StockService::class)->presentRequest($this->resource, $dto->role),

            // Permissions
            'permissions' => array_merge($permissions, [
                'canViewRepairEstimate' => $dto->role !== UserRole::Customer || ($this->stage->value >= RepairStage::CustomerApproval->value && $this->stage !== RepairStage::NotPerformed)
                    || $this->periods->contains(fn ($period) => (int) $period->getRawOriginal('stage') >= RepairStage::CustomerApproval->value && $period->stage !== RepairStage::NotPerformed),
            ]),
        ]);
    }

    private function formatStation(?object $station): string
    {
        if ($station === null) {
            return '';
        }

        return implode(' · ', array_filter([$station->name, $station->address]));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function formatContact(array $data): string
    {
        $snapshot = $this->contact_snapshot;

        if (is_array($snapshot)) {
            return implode(' · ', array_filter([
                $snapshot['fullName'] ?? '',
                $snapshot['phone'] ?? '',
            ]));
        }

        return (string) ($data['contact'] ?? '');
    }

    private function formatDriver(): string
    {
        $snapshot = $this->driver_snapshot;

        if (!is_array($snapshot)) {
            return '';
        }

        return implode(' · ', array_filter([
            $snapshot['fullName'] ?? '',
            $snapshot['phone'] ?? '',
        ]));
    }

    private function calculateOverdueSeconds(): int
    {
        if ($this->planned_completion_at === null || $this->stage === RepairStage::NotPerformed || $this->stage->value < RepairStage::RepairInProgress->value) {
            return 0;
        }

        $end = $this->repair_completed_at ?? now();

        if (!$end->greaterThan($this->planned_completion_at)) {
            return 0;
        }

        return (int) $this->planned_completion_at->diffInSeconds($end);
    }
}

