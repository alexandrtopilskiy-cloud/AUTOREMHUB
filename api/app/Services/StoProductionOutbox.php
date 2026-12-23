<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RepairStage;
use App\Enums\RequestDocumentType;
use App\Exceptions\ApiException;
use App\Models\RepairRequest;
use App\Models\StoIntegration;
use App\Support\AgentDiscount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Independent journal for production projection. ARH owns the actual handover;
 * accounting confirmation is asynchronous, durable, ordered and idempotent.
 */
final class StoProductionOutbox
{
    private const TABLE = 'sto_production_outbox';

    public function __construct(private readonly StoIntegrationApiClient $client) {}

    private function binding(RepairRequest $request): ?object
    {
        return DB::table('sto_request_reservations')
            ->where('tenant_id', $request->tenant_id)
            ->where('repair_request_id', $request->id)
            ->where('station_id', $request->assigned_station_id)
            ->where('remote_state', 'CONFIRMED')
            ->whereNotNull('remote_reservation_id')->orderByDesc('id')->first();
    }

    private function latest(RepairRequest $request): ?object
    {
        return DB::table(self::TABLE)->where('tenant_id', $request->tenant_id)
            ->where('repair_request_id', $request->id)->orderByDesc('id')->first();
    }

    private function conflict(string $code, string $message): never
    {
        throw new ApiException(409, $code, $message);
    }

    public static function diagnostic(?string $code): string
    {
        return match ($code) {
            'manager_required' => 'Назначьте ответственного менеджера в записи на СТО.',
            'mechanic_time_required' => 'Назначьте механиков и укажите фактическое время каждой работы в записи на СТО.',
            'part_mapping_required' => 'Сопоставьте запчасти СТО с номенклатурой в записи на СТО.',
            'invalid_manager' => 'Проверьте действующего ответственного менеджера на СТО.',
            'invalid_mechanic' => 'Проверьте действующих механиков на СТО.',
            'invalid_part_mapping' => 'Проверьте номенклатуру и единицы измерения на СТО.',
            'missing_vehicle_details' => 'Требуется сверка автомобиля на СТО.',
            'invalid_acceptance_time' => 'Требуется сверка даты приёмки автомобиля.',
            'invalid_work_amount', 'norm_out_of_range' => 'Требуется сверка нормы и суммы работ.',
            'invalid_part_amount', 'invalid_part_quantity' => 'Требуется сверка количества и стоимости запчастей.',
            'amount_mismatch' => 'Сумма заявки не совпадает с суммой строк. Требуется сверка.',
            'payment_amount_mismatch', 'payment_order_mismatch', 'payment_already_exists' => 'Требуется сверка счёта, заказ-наряда и оплаты на СТО.',
            'production_snapshot_stale' => 'Сохраните изменения заявки и дождитесь синхронизации состава работ и запчастей с СТО.',
            'connection_unavailable', 'unauthorized', 'station_unavailable', 'production_disabled' => 'Связь с системой учёта СТО недоступна. Обратитесь к УК.',
            'order_validation_failed' => 'Не удалось провести заказ-наряд на СТО. Требуется сверка.',
            default => 'Не получено подтверждение от СТО. Проверьте соединение и повторите действие.',
        };
    }

    /**
     * Read-only remote preflight outside the request transaction. The locked
     * mutation below must still match this binding, outbox row and snapshot.
     */
    public function prepareReadiness(RepairRequest $request): ?array
    {
        if (!config('sto_integration.production_flow') || !in_array($request->stage->value, [5, 6], true)) {
            return null;
        }
        $binding = $this->binding($request);
        if (!$binding) {
            return null;
        }
        $latest = $this->latest($request);
        if (!$latest || (int) $latest->binding_id !== (int) $binding->id || (int) $latest->stage !== $request->stage->value || $latest->status !== 'delivered') {
            $this->conflict('STO_PRODUCTION_PENDING', $latest?->last_error_code ? self::diagnostic($latest->last_error_code) : 'Ожидается синхронизация с системой учёта СТО. Обновите заявку.');
        }
        $payload = json_decode($latest->payload, true, 64, JSON_THROW_ON_ERROR);
        if ($payload['snapshot'] !== self::snapshot($request)) {
            $this->conflict('STO_PRODUCTION_STALE_ESTIMATE', self::diagnostic('production_snapshot_stale'));
        }
        $connection = StoIntegration::query()->where('tenant_id', $request->tenant_id)
            ->where('connection_id', $binding->connection_id)->where('active', true)
            ->whereNull('revoked_at')->whereNull('cancelling_at')->first();
        if (!$connection || !is_string($connection->outgoing_token)) {
            $this->conflict('STO_PRODUCTION_NOT_READY', self::diagnostic('connection_unavailable'));
        }
        $result = $this->client->productionReadiness($connection->outgoing_token, $binding->remote_reservation_id, $payload);
        if (!$result['ok']) {
            $this->conflict('STO_PRODUCTION_NOT_READY', self::diagnostic($result['error'] ?? null));
        }
        return ['binding' => (int) $binding->id, 'outbox' => (int) $latest->id, 'snapshot' => $payload['snapshot']];
    }

    /** Called under the request lock before saving a workflow change. */
    public function assertTransition(RepairRequest $request, RepairStage $from, ?array $readiness = null): void
    {
        $to = $request->stage->value;
        if ($from->value < 5 || $from->value === $to) {
            return;
        }
        $latest = $this->latest($request);
        if ($from->value === 10 && $to < 10 && (int) ($latest?->stage ?? 0) === 10) {
            $this->conflict('STO_PAYMENT_RETURN_REQUIRED', 'Оплата передана на СТО. Возврат требует отдельной процедуры корректировки.');
        }
        if ($from->value >= 7 && $to < 7 && (int) ($latest?->stage ?? 0) >= 7) {
            $this->conflict('STO_PRODUCTION_RETURN_REQUIRED', 'Заказ-наряд передан на СТО. Возврат требует отдельной процедуры корректировки.');
        }
        if ($from->value === 7 && $to > 7 && $latest && (int) $latest->stage === 7 && $latest->status !== 'delivered') {
            $this->conflict('STO_PRODUCTION_PENDING', 'Ожидается проведение заказ-наряда на СТО. '.self::diagnostic($latest->last_error_code));
        }
        if ($from->value === 9 && $to === 10 && $latest && (!config('sto_integration.production_flow') || (int) $latest->stage !== 7 || $latest->status !== 'delivered')) {
            $this->conflict('STO_PRODUCTION_PENDING', 'Перед закрытием заявки необходимо подтверждение проведения заказ-наряда на СТО.');
        }
        if ($from->value === 6 && $to === 7 && $latest && !config('sto_integration.production_flow')) {
            $this->conflict('STO_PRODUCTION_DISABLED', 'Производственная интеграция выключена. Включите её для завершения заявки.');
        }
        if (in_array($from->value, [5, 6], true) && $to === $from->value + 1
            && config('sto_integration.production_flow') && ($binding = $this->binding($request))) {
            if (!$latest || (int) $latest->stage !== $from->value || $latest->status !== 'delivered') {
                $this->conflict('STO_PRODUCTION_PENDING', $latest?->last_error_code ? self::diagnostic($latest->last_error_code) : 'Ожидается синхронизация с системой учёта СТО. Обновите заявку.');
            }
            if ($readiness === null || $readiness['binding'] !== (int) $binding->id || $readiness['outbox'] !== (int) $latest->id
                || $readiness['snapshot'] !== self::snapshot($request)) {
                $this->conflict('STO_PRODUCTION_NOT_READY', 'Производственные данные изменились. Сохраните изменения, обновите заявку и повторите проверку.');
            }
        }
    }

    private static function money(float|string|int $value): int
    {
        return (int) round((float) $value * 100);
    }

    public static function snapshot(RepairRequest $request): array
    {
        // Reload relations: mutations can replace line rows and parts in this transaction.
        $request->load(['workLines', 'parts', 'stationRecord']);
        $works = $request->workLines->sortBy('id')->values()->map(static function ($work): array {
            $fields = AgentDiscount::workFields($work);
            $gross = $work->line_amount ?? ($work->price !== null ? bcadd(bcmul((string) $work->quantity, (string) $work->price, 5), '0.005', 2) : null);
            $amount = $fields['stationAmount'] ?? $gross;
            return [
                'operationId' => (string) $work->uuid, 'name' => (string) $work->name,
                'normHours' => (string) ($work->norm_hours ?? '0.000'), 'quantity' => (string) $work->quantity,
                'hourlyRate' => $work->hourly_rate === null ? null : self::money($work->hourly_rate),
                'amount' => $amount === null ? null : self::money($amount),
            ];
        })->all();
        $awaits = $request->awaitsManagerParts();
        $parts = $request->parts->sortBy('id')->values()->map(static function ($part) use ($awaits): ?array {
            $quantity = bcsub((string) $part->quantity, (string) $part->returned_quantity, 3);
            if (bccomp($quantity, '0', 3) <= 0) {
                return null;
            }
            $fromManager = (bool) $part->from_manager || $awaits;
            $gross = bcadd(bcmul($quantity, (string) $part->price, 5), '0.005', 2);
            $fields = AgentDiscount::partFields($part);
            return [
                'lineId' => (string) $part->uuid, 'name' => (string) $part->name,
                'article' => (string) $part->article, 'brand' => (string) $part->manufacturer_snapshot,
                'unit' => (string) $part->unit, 'quantity' => $quantity,
                'price' => self::money($part->price), 'amount' => $fromManager ? 0 : self::money($fields['stationAmount'] ?? $gross),
                'fromManager' => $fromManager,
            ];
        })->filter()->values()->all();
        $accepted = $request->periods()->where('stage', 5)->orderBy('entered_at')->value('entered_at');
        $mileage = (string) ($request->data['mileage'] ?? '');
        return [
            'requestNumber' => (string) $request->number,
            'partsFromManager' => (bool) $request->parts_from_manager,
            'amount' => self::money(AgentDiscount::summary($request)['stationAmount']),
            'acceptedAt' => $accepted === null ? null : \Illuminate\Support\Carbon::parse($accepted)->toISOString(),
            'mileage' => preg_match('/^\d{1,9}$/D', $mileage) ? (int) $mileage : null,
            'works' => $works, 'parts' => $parts,
        ];
    }

    /** No network here. Called after all normal mutation effects, same transaction. */
    public function enqueue(RepairRequest $request, RepairStage $from): void
    {
        $stage = $request->stage->value;
        if (config('sto_integration.production_flow') && $stage === 10 && $from->value === 9) {
            $this->enqueuePayment($request);
            return;
        }
        if (!config('sto_integration.production_flow') || $stage < 4 || $stage > 7 || ($stage === 7 && $from->value !== 6)) {
            return;
        }
        $binding = $this->binding($request);
        if (!$binding) {
            return; // Unconnected and pre-integration legacy requests retain their original workflow.
        }
        $snapshot = self::snapshot($request);
        $previous = $this->latest($request);
        if ($stage === 7 && (!$previous || (int) $previous->stage !== 6 || json_decode($previous->payload, true, 64, JSON_THROW_ON_ERROR)['snapshot'] !== $snapshot)) {
            $this->conflict('STO_PRODUCTION_STALE_ESTIMATE', 'Состав заявки изменился после синхронизации. Сохраните изменения на этапе готовности и дождитесь сверки с СТО.');
        }
        if ($previous && (int) $previous->stage === $stage && json_decode($previous->payload, true, 64, JSON_THROW_ON_ERROR)['snapshot'] === $snapshot) {
            return;
        }
        $command = (string) Str::uuid();
        $payload = [
            'connectionId' => $binding->connection_id, 'requestId' => $request->uuid,
            'commandId' => $command, 'revision' => (int) $request->revision, 'stage' => $stage,
            'occurredAt' => now()->toISOString(), 'snapshot' => $snapshot,
        ];
        DB::table(self::TABLE)->insert([
            'tenant_id' => $request->tenant_id, 'repair_request_id' => $request->id, 'binding_id' => $binding->id,
            'command_id' => $command, 'revision' => $request->revision, 'stage' => $stage,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'status' => 'pending', 'next_attempt_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The caller holds the request lock. A closed legacy request can be recovered explicitly. */
    public function enqueuePayment(RepairRequest $request): void
    {
        if (!config('sto_integration.production_flow') || $request->stage !== RepairStage::Closed) {
            $this->conflict('STO_PAYMENT_NOT_READY', 'Оплата синхронизируется только для закрытой заявки при включённой интеграции.');
        }
        $previous = $this->latest($request);
        if (!$previous) {
            return; // Legacy or unconnected request: do not create an order or payment.
        }
        if ((int) $previous->stage === 10) {
            return; // Immutable payment command already queued, even if delivery is pending.
        }
        $binding = $this->binding($request);
        if (!$binding || (int) $previous->binding_id !== (int) $binding->id || (int) $previous->stage !== 7
            || $previous->status !== 'delivered' || !$previous->order_id || (int) $request->revision <= (int) $previous->revision) {
            $this->conflict('STO_PAYMENT_NOT_READY', 'Требуется подтверждённый заказ-наряд на СТО.');
        }
        $snapshot = json_decode($previous->payload, true, 64, JSON_THROW_ON_ERROR)['snapshot'];
        $invoice = $request->document(RequestDocumentType::StationInvoice);
        if (!$invoice || !$invoice->paid_at || $invoice->amount === null || $invoice->paid_amount === null
            || self::money($invoice->amount) !== $snapshot['amount']
            || self::money($invoice->paid_amount) < $snapshot['amount']
            || self::money($invoice->paid_amount) <= 0 || self::money($invoice->paid_amount) > 2147483647) {
            $this->conflict('STO_PAYMENT_AMOUNT_MISMATCH', 'Проверьте сумму и дату оплаты счёта СТО и сумму проведённого заказ-наряда.');
        }
        $command = (string) Str::uuid();
        $payload = [
            'connectionId' => $binding->connection_id, 'requestId' => $request->uuid,
            'commandId' => $command, 'revision' => (int) $request->revision, 'stage' => 10,
            'occurredAt' => now()->toISOString(), 'snapshot' => $snapshot,
            'payment' => ['orderId' => $previous->order_id, 'invoiceNumber' => (string) $invoice->number,
                'amount' => self::money($invoice->paid_amount), 'paidAt' => $invoice->paid_at->toDateString()],
        ];
        DB::table(self::TABLE)->insert([
            'tenant_id' => $request->tenant_id, 'repair_request_id' => $request->id, 'binding_id' => $binding->id,
            'command_id' => $command, 'revision' => $request->revision, 'stage' => 10,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'status' => 'pending', 'next_attempt_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function status(RepairRequest $request): ?array
    {
        $row = $this->latest($request);
        if (!$row) {
            return null;
        }
        $oldest = DB::table(self::TABLE)->where('binding_id', $row->binding_id)->where('status', 'pending')->orderBy('revision')->first();
        return [
            'stage' => (int) $row->stage, 'status' => $oldest ? 'pending' : $row->status,
            'error' => $oldest?->last_error_code, 'errorMessage' => $oldest?->last_error_code ? self::diagnostic($oldest->last_error_code) : null, 'orderId' => $row->order_id,
        ];
    }

    public function deliverDue(): void
    {
        if (!config('sto_integration.production_flow')) {
            return;
        }
        $rows = DB::table(self::TABLE.' as p')->select('p.*')
            ->where('p.status', 'pending')->where('p.next_attempt_at', '<=', now())
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from(self::TABLE.' as earlier')
                    ->whereColumn('earlier.binding_id', 'p.binding_id')->whereColumn('earlier.revision', '<', 'p.revision')
                    ->where('earlier.status', 'pending');
            })->orderBy('p.id')->limit(20)->get();
        foreach ($rows as $row) {
            $error = 'transport_failure';
            $orderId = null;
            $ok = false;
            try {
                $binding = DB::table('sto_request_reservations')->where('id', $row->binding_id)
                    ->where('tenant_id', $row->tenant_id)->where('repair_request_id', $row->repair_request_id)
                    ->where('remote_state', 'CONFIRMED')->first();
                $connection = $binding ? StoIntegration::query()->where('tenant_id', $row->tenant_id)
                    ->where('connection_id', $binding->connection_id)->where('active', true)
                    ->whereNull('revoked_at')->whereNull('cancelling_at')->first() : null;
                if (!$connection || !$binding || !is_string($connection->outgoing_token)) {
                    $error = 'connection_unavailable';
                } else {
                    $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
                    $result = $this->client->productionCommand($connection->outgoing_token, $binding->remote_reservation_id, $payload);
                    $ok = $result['ok'];
                    $error = $result['error'] ?? null;
                    $orderId = $result['orderId'] ?? null;
                }
            } catch (\Throwable) {
                // Transport may fail after commit: keep the exact immutable command ID.
                $error = 'transport_failure';
            }
            DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update([
                'status' => $ok ? 'delivered' : 'pending',
                'attempts' => DB::raw('attempts + 1'),
                'last_error_code' => $ok ? null : $error,
                'order_id' => $ok ? $orderId : null,
                'delivered_at' => $ok ? now() : null,
                'next_attempt_at' => $ok ? null : now()->addMinute(),
                'updated_at' => now(),
            ]);
        }
    }
}
