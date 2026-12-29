<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\DTO\CustomerSlotDecisionDto;
use App\DTO\TransitionDto;
use App\DTO\UpdateRepairRequestDto;
use App\DTO\UserDto;
use App\Enums\ApprovalDecision;
use App\Enums\RepairStage;
use App\Enums\ReviewContext;
use App\Enums\TransitionAction;
use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Models\RepairRequest;
use App\Models\RequestStatusPeriod;
use App\Models\RequestWork;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkType;
use App\Services\RepairRequestService;
use App\Services\StoReservationOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class StoReservationOutboxTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = 'https://sto.test/api/integrations/v1/reservations';

    private function fixture(): array
    {
        config(['sto_integration.base_url' => 'https://sto.test/api/integrations/v1']);
        $tenant = Tenant::query()->create(['name' => 'Test STO outbox']);
        $managerOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'manager', 'name' => 'UK']);
        $manager = User::factory()->manager()->create(['organization_id' => $managerOrg->id, 'access_rights' => ['requests.view', 'requests.manage']]);
        $customerOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'customer', 'name' => 'Customer']);
        $stationOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'station', 'name' => 'STO']);
        $customer = User::factory()->customer()->create(['organization_id' => $customerOrg->id]);
        $station = Station::factory()->create(['tenant_id' => $tenant->id, 'organization_id' => $stationOrg->id]);
        $repair = RepairRequest::factory()->create([
            'tenant_id' => $tenant->id, 'customer_organization_id' => $customerOrg->id,
            'created_by' => $customer->id, 'stage' => 1, 'revision' => 3, 'assigned_station_id' => $station->id,
        ]);
        $type = WorkType::query()->create([
            'tenant_id' => $tenant->id, 'name' => 'Catalog work', 'code' => 'LG-00001',
            'active' => true, 'group_code' => 'LG', 'group_name' => 'Двигатель',
        ]);
        $line = RequestWork::query()->create([
            'repair_request_id' => $repair->id, 'name' => 'Work name',
            'work_type_id' => $type->id, 'quantity' => '1', 'norm_hours' => '1',
        ]);
        $connection = new StoIntegration();
        $connection->forceFill([
            'tenant_id' => $tenant->id, 'organization_id' => $stationOrg->id,
            'connection_id' => (string) Str::uuid(), 'incoming_token_hash' => hash('sha256', Str::random(43)),
            'outgoing_token' => str_repeat('z', 43), 'remote_company_id' => 'sto-company-'.$tenant->id, 'active' => true,
        ])->save();
        $from = now()->utc()->addDays(2)->startOfDay()->addHours(9);
        $localSlot = $from->copy()->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i');
        $repair->forceFill(['data' => array_replace($repair->data, ['slot' => $localSlot, 'stationSlot' => ''])])->save();
        $start = $from->format('Y-m-d\TH:i:s.v\Z');
        $end = $from->copy()->addMinutes(45)->format('Y-m-d\TH:i:s.v\Z');
        $availability = [
            'connectionId' => $connection->connection_id, 'from' => $start,
            'to' => $from->copy()->addHours(3)->format('Y-m-d\TH:i:s.v\Z'), 'limit' => 3,
            'operations' => [['operationId' => $line->uuid, 'workTypeId' => (string) $type->id,
                'groupCode' => 'LG', 'groupName' => 'Двигатель', 'durationMinutes' => 31, 'dependsOn' => []]],
        ];
        $route = ['start' => $start, 'end' => $end, 'segments' => [[
            'operationId' => $line->uuid, 'workplaceId' => 'post-1', 'start' => $start,
            'end' => $end, 'durationMinutes' => 31, 'reservedMinutes' => 45,
        ]]];
        $receipt = ['version' => 1, 'connectionId' => $connection->connection_id, 'requestId' => $repair->uuid,
            'reservationId' => 'reservation-'.$tenant->id, 'revision' => 3, 'state' => 'HELD', 'route' => $route];
        return compact('tenant', 'manager', 'customer', 'repair', 'line', 'type', 'connection', 'availability', 'route', 'receipt');
    }

    private function outbox(): StoReservationOutbox
    {
        return app(StoReservationOutbox::class);
    }

    private function enqueue(array $f): string
    {
        return $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 3, 'hold', $f['availability'], $f['route']);
    }

    private function row(string $id): object
    {
        return DB::table('sto_reservation_outbox')->where('command_id', $id)->first();
    }

    private function binding(array $f): object
    {
        return DB::table('sto_request_reservations')->where('repair_request_id', $f['repair']->id)->first();
    }

    public function test_persists_one_exact_intent_without_http_and_rejects_changed_duplicate(): void
    {
        $f = $this->fixture();
        Http::fake();
        $id = $this->enqueue($f);
        $this->assertSame($id, $this->enqueue($f));
        $row = $this->row($id);
        $this->assertSame('pending', $row->status);
        $payload = json_decode($row->payload, true);
        $this->assertSame($id, $payload['commandId']);
        $this->assertSame($f['availability'], $payload['availability']);
        $this->assertStringNotContainsString(str_repeat('z', 43), $row->payload);
        $changed = $f;
        $changed['route']['segments'][0]['workplaceId'] = 'post-2';
        try {
            $this->enqueue($changed);
            $this->fail('Changed duplicate intent accepted');
        } catch (ApiException $error) {
            $this->assertSame('STO_COMMAND_CONFLICT', $error->errorCode);
        }
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('binding_id', $row->binding_id)->count());
        Http::assertNothingSent();
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
    }

    public function test_prevents_forged_catalog_and_second_unresolved_command(): void
    {
        $f = $this->fixture();
        Http::fake();
        $changed = $f;
        $changed['availability']['operations'][0]['workTypeId'] = '999999';
        try {
            $this->enqueue($changed);
            $this->fail('Forged catalog accepted');
        } catch (ApiException $error) {
            $this->assertSame('STO_WORK_SET_CHANGED', $error->errorCode);
        }
        $id = $this->enqueue($f);
        $f['repair']->forceFill(['revision' => 4])->save();
        try {
            $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'rebook', $f['availability'], $f['route']);
            $this->fail('Unresolved command bypassed');
        } catch (ApiException $error) {
            $this->assertSame('STO_RESERVATION_RECONCILIATION_REQUIRED', $error->errorCode);
        }
        $this->assertSame('pending', $this->row($id)->status);
        Http::assertNothingSent();
    }

    public function test_claim_delivers_once_and_persists_remote_reference_without_advancing_stage(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $nested = null;
        Http::fake([self::BASE => function () use ($f, &$nested) {
            $nested = $this->outbox()->deliverDue();
            return Http::response($f['receipt']);
        }]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(0, $nested);
        $this->assertSame(0, $this->outbox()->deliverDue());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['commandId'] === $id
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('z', 43)));
        $row = $this->row($id);
        $this->assertSame('delivered', $row->status);
        $this->assertSame('command', $row->resolution);
        $this->assertNull($row->lease_token);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->assertSame(3, $f['repair']->revision);
    }

    public function test_ready_holds_prioritize_lower_request_number_over_enqueue_order(): void
    {
        $lower = $this->fixture();
        $higher = $this->fixture();
        $highCommand = $this->enqueue($higher);
        $lowCommand = $this->enqueue($lower);
        $this->assertLessThan($higher['repair']->id, $lower['repair']->id);
        DB::table('sto_reservation_outbox')->where('command_id', $highCommand)
            ->update(['next_attempt_at' => now()->subMinute()]);
        $sent = [];
        Http::fake([self::BASE => function (ClientRequest $request) use ($lower, $higher, &$sent) {
            $sent[] = $request->data()['requestId'];
            return Http::response($request->data()['requestId'] === $lower['repair']->uuid
                ? $lower['receipt'] : $higher['receipt']);
        }]);
        $this->assertSame(2, $this->outbox()->deliverDue());
        $this->assertSame([$lower['repair']->uuid, $higher['repair']->uuid], $sent);
        $this->assertSame('delivered', $this->row($lowCommand)->status);
        $this->assertSame('delivered', $this->row($highCommand)->status);
    }

    public function test_ambiguous_transport_retries_same_command_when_status_not_found(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $posted = [];
        Http::fake(function (ClientRequest $request) use ($f, &$posted) {
            if ($request->method() === 'GET') {
                return Http::response(['error' => 'reservation_not_found'], 404);
            }
            $posted[] = $request->data();
            if (count($posted) === 1) {
                throw new \RuntimeException('timeout after possible delivery');
            }
            return Http::response($f['receipt']);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('pending', $this->row($id)->status);
        $this->assertSame('transport_failure', $this->row($id)->last_error_code);
        $this->assertSame(0, $this->outbox()->deliverDue());
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['next_attempt_at' => now()->subSecond()]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertCount(2, $posted);
        $this->assertSame($posted[0], $posted[1]);
        $this->assertSame($id, $posted[0]['commandId']);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame(2, (int) $this->row($id)->attempts);
    }

    public function test_lost_receipt_can_be_reconciled_by_request_uuid_without_second_mutation(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $posts = 0;
        Http::fake(function (ClientRequest $request) use ($f, &$posts) {
            if ($request->method() === 'POST') {
                $posts++;
                throw new \RuntimeException('connection dropped');
            }
            return Http::response($f['receipt']);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(1, $posts);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame('status', $this->row($id)->resolution);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::BASE.'?requestId='.$f['repair']->uuid);
    }

    public function test_divergent_remote_state_is_recorded_for_review_not_overwritten(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $other = array_replace($f['receipt'], ['revision' => 5]);
        Http::fake([
            self::BASE => Http::response(['error' => 'reservation_exists'], 409),
            self::BASE.'?requestId='.$f['repair']->uuid => Http::response($other),
        ]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $row = $this->row($id);
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('remote_diverged', $row->last_error_code);
        $this->assertSame(5, json_decode($row->receipt, true)['revision']);
        $this->assertNull($this->binding($f)->remote_reservation_id);
        $this->assertSame(0, $this->outbox()->deliverDue());
        Http::assertSentCount(2);
    }

    public function test_stale_local_request_is_not_sent(): void
    {
        $a = $this->fixture();
        $firstId = $this->enqueue($a);
        $a['repair']->forceFill(['revision' => 4])->save();
        Http::fake();
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($firstId)->status);
        $this->assertSame('stale_local_request', $this->row($firstId)->last_error_code);
        Http::assertNothingSent();
    }

    public function test_inflight_change_retains_remote_effect_for_review(): void
    {
        $b = $this->fixture();
        $secondId = $this->enqueue($b);
        Http::fake([self::BASE => function () use ($b) {
            $b['repair']->forceFill(['revision' => 4])->save();
            return Http::response($b['receipt']);
        }]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($secondId)->status);
        $this->assertSame('stale_local_request', $this->row($secondId)->last_error_code);
        $this->assertSame($b['receipt']['reservationId'], $this->binding($b)->remote_reservation_id);
        $this->assertSame(4, $b['repair']->refresh()->revision);
        $this->assertSame(1, $b['repair']->stage->value);
    }

    public function test_confirmation_uses_newer_saved_revision_and_remote_identity_never_changes_local_stage(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $confirmed = array_replace($f['receipt'], ['revision' => 4, 'state' => 'CONFIRMED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/confirm';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($confirmed)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4, 'stage' => 3])->save();
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'confirm');
        $this->assertSame(1, $this->outbox()->deliverDue());
        Http::assertSent(fn (ClientRequest $request) => $request->url() === $path
            && $request->data()['commandId'] === $id && $request->data()['revision'] === 4);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame('CONFIRMED', $this->binding($f)->remote_state);
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
    }
    public function test_expired_worker_lease_reclaims_same_durable_command(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update([
            'attempts' => 1, 'lease_token' => (string) Str::uuid(), 'lease_until' => now()->subSecond(),
        ]);
        Http::fake([self::BASE => Http::response($f['receipt'])]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        Http::assertSent(fn (ClientRequest $request) => $request->data()['commandId'] === $id);
        $this->assertSame(2, (int) $this->row($id)->attempts);
        $this->assertSame('delivered', $this->row($id)->status);
    }

    public function test_revoked_connection_does_not_send_and_preserves_intent(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $f['connection']->forceFill(['active' => false, 'revoked_at' => now()])->save();
        Http::fake();
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertSame('connection_unavailable', $this->row($id)->last_error_code);
        Http::assertNothingSent();
    }


    private function expectConflict(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected STO conflict: '.$code);
        } catch (ApiException $error) {
            $this->assertSame($code, $error->errorCode);
        }
    }

    public function test_pending_intent_fences_normal_mutate_and_stage_transition(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $called = false;
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW', function () use ($f, &$called): void {
            app(RepairRequestService::class)->mutate(UserDto::fromUserModel($f['manager']), $f['repair']->uuid, 3, 'patch',
                function () use (&$called): array {
                    $called = true;
                    return [];
                });
        });
        $this->assertFalse($called);
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval));
    }

    public function test_held_reservation_survives_station_review_and_return_to_manager(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        Http::fake([self::BASE => Http::response($f['receipt'])]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval);
        // 1 -> 2 and 2 -> 1 increment the ARH revision without altering the hold.
        $f['repair']->forceFill(['stage' => 2, 'revision' => 4])->save();
        $this->expectConflict('STO_STALE_REQUEST',
            fn () => $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release'));
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::ManagerRouting);
        $f['repair']->forceFill(['stage' => 1, 'revision' => 5])->save();
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(3, (int) $this->binding($f)->remote_revision);
        Http::assertSentCount(1);
    }

    public function test_expired_preliminary_hold_is_closed_only_after_verified_release(): void
    {
        $f = $this->fixture();
        config(['sto_integration.reservation_flow' => true, 'sto_integration.reservation_worker' => true,
            'sto_integration.reservation_expiry' => true]);
        $this->enqueue($f);
        $released = array_replace($f['receipt'], ['revision' => 5, 'state' => 'RELEASED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/release';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($released)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['stage' => 2, 'revision' => 4])->save();
        $f['repair']->periods()->delete();
        RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => 2,
            'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        $this->assertSame(0, $this->outbox()->enqueueExpired());
        $this->travelTo(CarbonImmutable::parse($f['route']['start'])->addSecond());
        try {
            $this->assertSame(1, $this->outbox()->enqueueExpired());
            $this->assertSame(0, $this->outbox()->enqueueExpired());
            $this->assertSame(RepairStage::StationApproval, $f['repair']->refresh()->stage);
            $this->assertSame('HELD', $this->binding($f)->remote_state);
            $this->assertSame(1, $this->outbox()->deliverDue());
            $this->assertSame('RELEASED', $this->binding($f)->remote_state);
            $this->assertSame(RepairStage::NotPerformed, $f['repair']->refresh()->stage);
            $this->assertTrue($f['repair']->stage->isClosed());
            $this->assertNotContains($f['repair']->stage->value, RepairStage::reportStageValues());
            $this->assertFalse($f['repair']->documents()->exists());
            $this->assertDatabaseHas('request_events', [
                'repair_request_id' => $f['repair']->id, 'action' => 'sto_reservation_expired',
                'actor_id' => null, 'comment' => 'Не согласовано до начала работ: СТО',
            ]);
            $this->assertSame(0, $this->outbox()->enqueueExpired());
        } finally {
            $this->travelBack();
        }
    }

    public function test_return_to_draft_requires_verified_release(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $released = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/release';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($released)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::Draft));
        $f['repair']->forceFill(['revision' => 4])->save();
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::Draft);
        $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval));
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
    }

    public function test_hold_survives_direct_manager_to_customer_and_confirms_only_on_customer_acceptance(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $confirmed = array_replace($f['receipt'], ['revision' => 4, 'state' => 'CONFIRMED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/confirm';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($confirmed)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::CustomerApproval);
        $f['repair']->forceFill(['revision' => 4, 'stage' => 2])->save();
        $this->expectConflict('STO_STALE_REQUEST',
            fn () => $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'confirm'));
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::CustomerApproval);
        $f['repair']->forceFill(['stage' => 3])->save();
        $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::WaitingVehicle));
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'confirm');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::WaitingVehicle);
        $f['repair']->forceFill(['stage' => 4, 'revision' => 5])->save();
        $this->expectConflict('STO_RESERVATION_RECONCILIATION_REQUIRED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::ManagerRouting));
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::RepairInProgress);
        Http::assertSentCount(2);
    }

    public static function rebookTransitions(): array
    {
        return [
            'manager changes time' => [1, RepairStage::StationApproval],
            'station changes time' => [2, RepairStage::CustomerApproval],
            'customer changes time' => [3, RepairStage::ManagerRouting],
        ];
    }

    #[DataProvider('rebookTransitions')]
    public function test_time_change_rebooks_held_capacity_without_releasing_it(int $stage, RepairStage $target): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $moved = $f['route'];
        $start = (new \DateTimeImmutable($moved['start']))->modify('+1 hour');
        $end = $start->modify('+45 minutes');
        $moved['start'] = $moved['segments'][0]['start'] = $start->format('Y-m-d\TH:i:s.v\Z');
        $moved['end'] = $moved['segments'][0]['end'] = $end->format('Y-m-d\TH:i:s.v\Z');
        $receipt = array_replace($f['receipt'], ['revision' => 4, 'route' => $moved]);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/rebook';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($receipt)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $slot = $start->setTimezone(new \DateTimeZone((string) config('sto.service_timezone')))->format('Y-m-d\TH:i');
        $f['repair']->forceFill(['stage' => $stage, 'revision' => 4, 'data' => array_replace($f['repair']->data, ['slot' => $slot])])->save();
        if ($target->value < $stage) {
            // A return for correction may precede the actual new booking.
            $this->outbox()->assertTransitionReady($f['repair'], $target);
        } else {
            $this->expectConflict('STO_RESERVATION_SLOT_CHANGED',
                fn () => $this->outbox()->assertTransitionReady($f['repair'], $target));
        }
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'rebook', $f['availability'], $moved);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], $target);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        Http::assertSentCount(2);
    }


    public static function correctionReturns(): array
    {
        return [
            'station to manager' => [2, RepairStage::ManagerRouting, RepairStage::StationApproval],
            'customer to station' => [3, RepairStage::StationApproval, RepairStage::CustomerApproval],
            'customer to manager' => [3, RepairStage::ManagerRouting, RepairStage::CustomerApproval],
        ];
    }

    #[DataProvider('correctionReturns')]
    public function test_returns_for_correction_keep_existing_hold_until_new_plan_is_accepted(int $stage, RepairStage $target, RepairStage $forward): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        Http::fake([self::BASE => Http::response($f['receipt'])]);
        $this->assertSame(1, $this->outbox()->deliverDue());

        $f['repair']->forceFill(['stage' => $stage, 'revision' => 4])->save();
        // Merely requesting a correction never requires a new route.
        $this->outbox()->assertTransitionReady($f['repair'], $target);

        // A changed suggested time is not an authoritative new booking.
        $original = $f['repair']->data;
        $different = (new \DateTimeImmutable($f['route']['start']))->modify('+1 day')
            ->setTimezone(new \DateTimeZone((string) config('sto.service_timezone')))->format('Y-m-d\TH:i');
        $f['repair']->data = array_replace($original, ['slot' => $different, 'stationSlot' => '']);
        $this->outbox()->assertTransitionReady($f['repair'], $target);

        // Changes to the estimate may also be the reason for the return.
        $f['line']->forceFill(['quantity' => '3'])->save();
        $this->outbox()->assertTransitionReady($f['repair'], $target);
        $f['repair']->forceFill(['stage' => $target->value, 'revision' => 5])->save();

        // But an unchanged remote placement cannot approve the changed plan.
        $this->expectConflict('STO_WORK_SET_CHANGED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], $forward));
        $f['line']->forceFill(['quantity' => '1'])->save();
        $this->expectConflict('STO_RESERVATION_SLOT_CHANGED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], $forward));

        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(3, (int) $this->binding($f)->remote_revision);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        Http::assertSentCount(1);
    }

    public function test_held_snapshot_cannot_approve_changed_time_quantity_or_station(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        Http::fake([self::BASE => Http::response($f['receipt'])]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $data = $f['repair']->data;
        $f['repair']->data = array_replace($data, ['slot' => '2027-01-01T10:00']);
        $this->expectConflict('STO_RESERVATION_SLOT_CHANGED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval));
        $f['repair']->data = $data;
        $f['line']->forceFill(['quantity' => '3'])->save();
        $this->expectConflict('STO_WORK_SET_CHANGED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval));
        $f['repair']->assigned_station_id = null;
        $this->expectConflict('STO_RESERVATION_RECONCILIATION_REQUIRED',
            fn () => $this->outbox()->assertMutationResult($f['repair'], RepairStage::ManagerRouting));
        Http::assertSentCount(1);
    }

    public function test_new_cycle_after_draft_keeps_history_and_retries_only_exact_new_command(): void
    {
        $f = $this->fixture();
        $firstId = $this->enqueue($f);
        $released = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        $second = array_replace($f['receipt'], ['reservationId' => 'second-'.$f['tenant']->id, 'revision' => 6]);
        $posts = [];
        Http::fake(function (ClientRequest $request) use ($f, $released, $second, &$posts) {
            if ($request->method() === 'GET') {
                return Http::response($released);
            }
            if (str_ends_with($request->url(), '/release')) {
                return Http::response($released);
            }
            if ($request->data()['revision'] === 3) {
                return Http::response($f['receipt']);
            }
            $posts[] = $request->data();
            if (count($posts) === 1) {
                throw new \RuntimeException('timeout before new hold');
            }
            return Http::response($second);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $original = $this->binding($f);
        $f['repair']->forceFill(['revision' => 4])->save();
        $releaseId = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::Draft);
        $f['repair']->forceFill(['stage' => 0, 'revision' => 5])->save();
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::ManagerRouting);
        $f['repair']->forceFill(['stage' => 1, 'revision' => 6])->save();
        $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
            fn () => $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval));
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 6, 'hold', $f['availability'], $f['route']);
        $this->assertSame($id, $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 6, 'hold', $f['availability'], $f['route']));
        $this->assertNotSame((int) $original->id, (int) $this->row($id)->binding_id);
        $this->assertSame((int) $f['repair']->id, (int) $this->row($id)->repair_request_id);

        // A second binding with unknown remote state is live, not historical.
        $duplicate = (array) DB::table('sto_request_reservations')->where('id', $this->row($id)->binding_id)->first();
        unset($duplicate['id']);
        try {
            DB::transaction(fn () => DB::table('sto_request_reservations')->insert($duplicate));
            $this->fail('Second live cycle accepted by database');
        } catch (QueryException $error) {
            $this->assertStringContainsString('sto_res_one_live_request', $error->getMessage());
        }

        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('pending', $this->row($id)->status);
        // Lookup reported the exact known RELEASED cycle. Retry the same UUID.
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['next_attempt_at' => now()->subSecond()]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0], $posts[1]);
        $this->assertSame($id, $posts[0]['commandId']);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame('delivered', $this->row($releaseId)->status);
        $this->assertSame((int) $original->id, (int) $this->row($firstId)->binding_id);
        $historical = DB::table('sto_request_reservations')->where('id', $original->id)->first();
        $this->assertSame('RELEASED', $historical->remote_state);
        $this->assertSame($released['reservationId'], $historical->remote_reservation_id);
        $this->assertSame(4, (int) $historical->remote_revision);
        $live = DB::table('sto_request_reservations')->where('id', $this->row($id)->binding_id)->first();
        $this->assertSame('HELD', $live->remote_state);
        $this->assertSame($second['reservationId'], $live->remote_reservation_id);
        $this->outbox()->assertTransitionReady($f['repair'], RepairStage::StationApproval);
    }

    private function alternateStation(array $f, bool $connected): array
    {
        $org = Organization::query()->create(['tenant_id' => $f['tenant']->id, 'kind' => 'station', 'name' => 'New STO']);
        $station = Station::factory()->create(['tenant_id' => $f['tenant']->id, 'organization_id' => $org->id]);
        $connection = null;
        if ($connected) {
            $connection = new StoIntegration();
            $connection->forceFill([
                'tenant_id' => $f['tenant']->id, 'organization_id' => $org->id,
                'connection_id' => (string) Str::uuid(), 'incoming_token_hash' => hash('sha256', Str::random(43)),
                'outgoing_token' => str_repeat('y', 43), 'remote_company_id' => 'new-company-'.$f['tenant']->id, 'active' => true,
            ])->save();
        }
        return [$station, $connection];
    }

    public static function reassignmentTargets(): array
    {
        return ['connected' => [true], 'unconnected' => [false]];
    }

    #[DataProvider('reassignmentTargets')]
    public function test_switch_station_only_after_verified_release_then_preserve_history(bool $connected): void
    {
        $f = $this->fixture();
        [$station, $connection] = $this->alternateStation($f, $connected);
        $firstId = $this->enqueue($f);
        $release = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        $newReceipt = array_replace($f['receipt'], [
            'connectionId' => $connection?->connection_id, 'revision' => 5,
            'reservationId' => 'new-station-'.$f['tenant']->id,
        ]);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/release';
        Http::fake(function (ClientRequest $request) use ($f, $release, $path, $newReceipt) {
            if ($request->url() === $path) {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.str_repeat('z', 43)));
                return Http::response($release);
            }
            if ($request->data()['revision'] === 3) {
                return Http::response($f['receipt']);
            }
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.str_repeat('y', 43)));
            return Http::response($newReceipt);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $change = static function (RepairRequest $req) use ($station): array {
            $req->assigned_station_id = $station->id;
            return [];
        };
        $service = app(RepairRequestService::class);
        $actor = UserDto::fromUserModel($f['manager']);
        $this->expectConflict('STO_RESERVATION_RECONCILIATION_REQUIRED',
            fn () => $service->mutate($actor, $f['repair']->uuid, 3, 'patch', $change));
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $initialStation = $f['repair']->assigned_station_id;
        $f['repair']->forceFill(['revision' => 4])->save();
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW',
            fn () => $service->mutate($actor, $f['repair']->uuid, 4, 'patch', $change));
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
            fn () => $service->mutate($actor, $f['repair']->uuid, 4, 'patch', static fn () => []));
        $saved = $service->mutate($actor, $f['repair']->uuid, 4, 'patch', $change);
        $this->assertSame(5, $saved->revision);
        $this->assertSame((int) $station->id, (int) $saved->assigned_station_id);

        if ($connected) {
            $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
                fn () => $this->outbox()->assertTransitionReady($saved, RepairStage::StationApproval));
            $connection->forceFill(['active' => false])->save();
            $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
                fn () => $this->outbox()->assertTransitionReady($saved, RepairStage::StationApproval));
            $connection->forceFill(['active' => true])->save();
            $availability = array_replace($f['availability'], ['connectionId' => $connection->connection_id]);
            $newId = $this->outbox()->enqueue($f['tenant']->id, $saved->uuid, 5, 'hold', $availability, $f['route']);
            $this->assertSame(1, $this->outbox()->deliverDue());
            $newBinding = DB::table('sto_request_reservations')->where('id', $this->row($newId)->binding_id)->first();
            $this->assertSame($connection->connection_id, $newBinding->connection_id);
            $this->assertSame((int) $station->id, (int) $newBinding->station_id);
            $this->assertSame('HELD', $newBinding->remote_state);
            Http::assertSentCount(3);
        } else {
            // A station with no connection row keeps the existing workflow.
            Http::assertSentCount(2);
        }
        $this->outbox()->assertTransitionReady($saved, RepairStage::StationApproval);
        $old = DB::table('sto_request_reservations')->where('id', $this->row($firstId)->binding_id)->first();
        $this->assertSame('RELEASED', $old->remote_state);
        $this->assertSame((int) $initialStation, (int) $old->station_id);
        $this->assertSame($f['connection']->connection_id, $old->connection_id);
    }

    public function test_released_but_unresolved_cycle_still_fences_a_new_cycle(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $release = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/release';
        Http::fake([
            self::BASE => Http::response($f['receipt']),
            $path => function () use ($f, $release) {
                $f['repair']->forceFill(['revision' => 5])->save();
                return Http::response($release);
            },
        ]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4])->save();
        $releaseId = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('RELEASED', $this->binding($f)->remote_state);
        $this->assertSame('needs_review', $this->row($releaseId)->status);
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW',
            fn () => $this->outbox()->assertRequestMutable($f['repair']->refresh()));
        $this->expectConflict('STO_RESERVATION_RECONCILIATION_REQUIRED',
            fn () => $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 5, 'hold', $f['availability'], $f['route']));
        $this->assertSame(1, DB::table('sto_request_reservations')->where('repair_request_id', $f['repair']->id)->count());
    }

    public function test_new_hold_cannot_reuse_a_released_remote_identity(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $release = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        $divergent = array_replace($f['receipt'], ['revision' => 5]);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/release';
        Http::fake([self::BASE => Http::sequence()->push($f['receipt'])->push($divergent), $path => Http::response($release)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4])->save();
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 5])->save();
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 5, 'hold', $f['availability'], $f['route']);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertSame('remote_diverged', $this->row($id)->last_error_code);
        $this->assertNull(DB::table('sto_request_reservations')->where('id', $this->row($id)->binding_id)->value('remote_reservation_id'));
        $this->assertSame(1, DB::table('sto_request_reservations')->where('repair_request_id', $f['repair']->id)->where('remote_state', 'RELEASED')->count());
    }

    private function terminalFixture(string $action, bool $loseReceipt = false, bool $localFailure = false, ?callable $beforeReceipt = null): array
    {
        $f = $this->fixture();
        config(['sto_integration.reservation_flow' => true, 'sto_integration.reservation_worker' => true]);
        $this->enqueue($f);
        $source = $action === 'release' ? 1 : 3;
        $receipt = array_replace($f['receipt'], [
            'revision' => 4, 'state' => $action === 'release' ? 'RELEASED' : 'CONFIRMED',
        ]);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/'.$action;
        // Laravel records completed HTTP exchanges, not attempts whose fake
        // throws a transport exception. Record every attempt independently.
        $f['attempts'] = (object) ['hold' => 0, 'terminal' => [], 'status' => 0];
        Http::fake(function (ClientRequest $request) use ($f, $path, $receipt, $loseReceipt, $localFailure, $beforeReceipt) {
            if ($request->method() === 'GET') {
                $f['attempts']->status++;
                return Http::response($receipt);
            }
            if ($request->url() === $path) {
                $f['attempts']->terminal[] = [
                    'stage' => $f['repair']->refresh()->stage->value,
                    'revision' => $f['repair']->revision,
                    'payload' => $request->data(),
                ];
                if ($beforeReceipt !== null) {
                    $beforeReceipt();
                }
                if ($localFailure) {
                    // Simulate corrupted local workflow after the remote mutation.
                    $f['repair']->periods()->delete();
                }
                if ($loseReceipt) {
                    throw new \RuntimeException('transport disconnected after mutation');
                }
                return Http::response($receipt);
            }
            $f['attempts']->hold++;
            return Http::response($f['receipt']);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        if ($source === 3) {
            $f['repair']->forceFill([
                'stage' => 3,
                'data' => array_replace($f['repair']->data, ['stationSlot' => $f['repair']->data['slot']]),
            ])->save();
        }
        RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => $source,
            'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        return $f;
    }

    private function requestTerminalDecision(array $f, string $action): RepairRequest
    {
        $service = app(RepairRequestService::class);
        return $action === 'release'
            ? $service->transition($f['manager'], new TransitionDto($f['repair']->uuid, 3, TransitionAction::Return, 'Возвращаем в черновик'))
            : $service->customerSlotDecision($f['customer'], new CustomerSlotDecisionDto(
                $f['repair']->uuid, 3, ApprovalDecision::Accepted, 'Время согласовано'));
    }

    private function terminalRow(array $f): object
    {
        return DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)
            ->where('revision', 4)->first();
    }

    public static function lifecycleDecisions(): array
    {
        return [
            'release to draft' => ['release', 1, 0, 'RELEASED', false],
            'accept reserved time' => ['confirm', 3, 4, 'CONFIRMED', false],
            'confirm via status after lost response' => ['confirm', 3, 4, 'CONFIRMED', true],
        ];
    }

    #[DataProvider('lifecycleDecisions')]
    public function test_terminal_decision_waits_for_receipt_and_finishes_normal_workflow(
        string $action, int $source, int $target, string $remoteState, bool $loseReceipt,
    ): void {
        $f = $this->terminalFixture($action, $loseReceipt);
        $saved = $this->requestTerminalDecision($f, $action);
        $row = $this->terminalRow($f);
        $actor = $action === 'release' ? $f['manager'] : $f['customer'];
        $this->assertSame($source, $saved->stage->value);
        $this->assertSame(4, $saved->revision);
        $this->assertSame('pending', $row->status);
        $this->assertSame($actor->id, json_decode($row->transition_intent, true)['actorId']);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame('pending', $this->outbox()->terminalTransitionSnapshot($saved)['status']);
        $this->assertSame(0, $saved->approvals()->count());
        $this->assertSame(1, $saved->events()->where('action', 'sto_reservation_transition_pending')->count());
        Http::assertSentCount(1); // only the original hold
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW',
            fn () => app(RepairRequestService::class)->mutate(UserDto::fromUserModel($actor), $saved->uuid, 4, 'patch', static fn () => []));

        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(0, $this->outbox()->deliverDue());
        $saved->refresh();
        $row = $this->terminalRow($f);
        $this->assertSame($target, $saved->stage->value);
        $this->assertSame(5, $saved->revision);
        $this->assertSame($remoteState, $this->binding($f)->remote_state);
        $this->assertSame('delivered', $row->status);
        $this->assertSame($loseReceipt ? 'status' : 'command', $row->resolution);
        $this->assertNull($this->outbox()->terminalTransitionSnapshot($saved));
        $this->assertSame(1, $saved->approvals()->count());
        $approval = $saved->approvals()->firstOrFail();
        $this->assertSame($actor->id, $approval->actor_id);
        $this->assertSame(json_decode($row->transition_intent, true)['comment'], $approval->comment);
        $this->assertSame(1, $saved->periods()->whereNull('exited_at')->where('stage', $target)->count());
        $this->assertSame(2, $saved->events()->count());
        $this->assertSame(1, $f['attempts']->hold);
        $this->assertCount(1, $f['attempts']->terminal);
        $this->assertSame($loseReceipt ? 1 : 0, $f['attempts']->status);
        $attempt = $f['attempts']->terminal[0];
        $this->assertSame($source, $attempt['stage']);
        $this->assertSame(4, $attempt['revision']);
        $this->assertSame($row->command_id, $attempt['payload']['commandId']);
        $this->assertSame(4, $attempt['payload']['revision']);
        $this->assertArrayNotHasKey('comment', $attempt['payload']);
        $this->assertArrayNotHasKey('actorId', $attempt['payload']);
        // Hold + terminal response, or hold + reconciliation response.
        Http::assertSentCount(2);
    }

    public function test_local_workflow_failure_preserves_verified_terminal_receipt_and_fences_request(): void
    {
        $f = $this->terminalFixture('release', localFailure: true);
        $this->requestTerminalDecision($f, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $row = $this->terminalRow($f);
        $this->assertSame('RELEASED', $this->binding($f)->remote_state);
        $this->assertSame('RELEASED', json_decode($row->receipt, true)['state']);
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('local_transition_failed', $row->last_error_code);
        $this->assertNull($row->delivered_at);
        $saved = $f['repair']->refresh();
        $this->assertSame(1, $saved->stage->value);
        $this->assertSame(4, $saved->revision);
        $this->assertSame(0, $saved->approvals()->count());
        $this->assertSame('needs_review', $this->outbox()->terminalTransitionSnapshot($saved)['status']);
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW', fn () => $this->outbox()->assertRequestMutable($saved));
        $this->assertSame(0, $this->outbox()->deliverDue());
        Http::assertSentCount(2);
    }

    public function test_revoked_actor_cannot_send_saved_terminal_decision(): void
    {
        $f = $this->terminalFixture('confirm');
        $this->requestTerminalDecision($f, 'confirm');
        $f['customer']->forceFill(['active' => false])->save();
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->terminalRow($f)->status);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
        Http::assertSentCount(1);
    }

    public function test_tampered_local_terminal_intent_is_not_delivered(): void
    {
        $f = $this->terminalFixture('release');
        $this->requestTerminalDecision($f, 'release');
        $row = $this->terminalRow($f);
        $intent = json_decode($row->transition_intent, true);
        $intent['comment'] = 'another decision';
        DB::table('sto_reservation_outbox')->where('command_id', $row->command_id)
            ->update(['transition_intent' => json_encode($intent)]);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('invalid_saved_command', $this->terminalRow($f)->last_error_code);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        Http::assertSentCount(1);
    }

    public function test_manager_return_for_station_changes_keeps_hold_without_terminal_command(): void
    {
        $f = $this->terminalFixture('release');
        $f['repair']->forceFill(['review_context' => 'station_changes'])->save();
        $saved = $this->requestTerminalDecision($f, 'release');
        $this->assertSame(2, $saved->stage->value);
        $this->assertSame(4, $saved->revision);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertNull($this->outbox()->terminalTransitionSnapshot($saved));
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $saved->id)->count());
        Http::assertSentCount(1);
    }

    public function test_customer_http_202_then_get_observes_normal_confirmed_transition(): void
    {
        $f = $this->terminalFixture('confirm');
        $url = '/api/requests/'.$f['repair']->uuid;
        $this->actingAs($f['customer']);
        $this->getJson('/api/requests?scope=action')->assertOk()->assertJsonPath('counts.action', 1);
        $this->postJson($url.'/customer-slot-decision', [
            'revision' => 3, 'decision' => ApprovalDecision::Accepted->value, 'comment' => 'Время согласовано',
        ])->assertStatus(202)
            ->assertJsonPath('request.stage', 3)
            ->assertJsonPath('request.revision', 4)
            ->assertJsonPath('request.stoReservationTransition.status', 'pending')
            ->assertJsonPath('request.stoReservationTransition.targetStage', 4)
            ->assertJsonPath('request.customerConfirmationAccepted', true)
            ->assertJsonPath('request.permissions.requiresAction', false)
            ->assertJsonPath('request.permissions.canCustomerSlotDecide', false)
            ->assertJsonPath('request.statusLabel', 'Время визита согласовано');
        $this->getJson('/api/requests?scope=action')->assertOk()->assertJsonPath('counts.action', 0)->assertJsonCount(0, 'requests');
        $this->getJson('/api/requests?scope=all&status='.urlencode('Время визита согласовано'))
            ->assertOk()->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.permissions.requiresAction', false);
        $this->getJson($url)->assertOk()->assertJsonPath('request.stoReservationTransition.status', 'pending');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->getJson($url)->assertOk()->assertJsonPath('request.stage', 4)
            ->assertJsonPath('request.revision', 5)->assertJsonPath('request.stoReservationTransition', null)
            ->assertJsonPath('request.customerConfirmationAccepted', false);
        $this->getJson('/api/requests?scope=action')->assertOk()->assertJsonCount(0, 'requests');
        $this->expectConflict('STO_RESERVATION_RECONCILIATION_REQUIRED', fn () =>
            $this->outbox()->assertTransitionReady($f['repair']->refresh(), RepairStage::CustomerApproval));
    }

    public function test_customer_confirmation_review_is_manager_action_not_customer_action(): void
    {
        $f = $this->terminalFixture('confirm', localFailure: true);
        $this->requestTerminalDecision($f, 'confirm');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->terminalRow($f)->status);
        $this->assertSame(3, $f['repair']->refresh()->stage->value);

        $url = '/api/requests/'.$f['repair']->uuid;
        $this->actingAs($f['customer']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('request.customerConfirmationAccepted', true)
            ->assertJsonPath('request.permissions.requiresAction', false);
        $this->getJson('/api/requests?scope=action')->assertOk()->assertJsonPath('counts.action', 0);

        $this->actingAs($f['manager']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('request.stoReservationTransition.status', 'needs_review')
            ->assertJsonPath('request.permissions.requiresAction', true);
        $this->getJson('/api/requests?scope=action')->assertOk()
            ->assertJsonPath('counts.action', 1)
            ->assertJsonPath('requests.0.id', $f['repair']->uuid)
            ->assertJsonPath('requests.0.statusLabel', 'Требуется сверка записи СТО')
            ->assertJsonPath('requests.0.permissions.requiresAction', true);
    }

    private function patchStation(array $f, string $stationId, array $extra = []): RepairRequest
    {
        return app(RepairRequestService::class)->update($f['manager'], new UpdateRepairRequestDto(
            $f['repair']->uuid, $f['repair']->revision, ['stationId' => $stationId] + $extra, stationId: $stationId,
        ));
    }

    public static function reassignmentDestinations(): array
    {
        return ['connected' => ['connected'], 'unconnected' => ['unconnected'], 'remove assignment' => ['none']];
    }

    #[DataProvider('reassignmentDestinations')]
    public function test_reassignment_finishes_only_after_release_of_old_station(string $destination): void
    {
        $f = $this->terminalFixture('release');
        $station = $destination === 'none' ? null : $this->alternateStation($f, $destination === 'connected')[0];
        $original = $this->binding($f);
        $oldSlot = $f['repair']->data['slot'];
        $f['repair']->forceFill([
            'review_context' => ReviewContext::StationChanges,
            'data' => array_replace($f['repair']->data, ['stationSlot' => $oldSlot]),
        ])->save();
        $saved = $this->patchStation($f, $station?->uuid ?? '');
        $row = $this->terminalRow($f);
        $this->assertSame(1, $saved->stage->value);
        $this->assertSame(4, $saved->revision);
        $this->assertSame((int) $original->station_id, (int) $saved->assigned_station_id);
        $this->assertSame($oldSlot, $saved->data['stationSlot']);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame('pending', $row->status);
        $this->assertSame(['actorId' => $f['manager']->id, 'stationId' => $station?->uuid ?? ''],
            json_decode($row->transition_intent, true));
        $status = $this->outbox()->terminalTransitionSnapshot($saved);
        $this->assertSame('station_reassignment', $status['kind']);
        $this->assertSame(1, $status['targetStage']);
        Http::assertSentCount(1);

        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(0, $this->outbox()->deliverDue());
        $saved->refresh();
        $row = $this->terminalRow($f);
        $this->assertSame('delivered', $row->status);
        $this->assertSame(1, $saved->stage->value);
        $this->assertSame(5, $saved->revision);
        $this->assertSame($station?->id, $saved->assigned_station_id);
        $this->assertSame('', $saved->data['stationSlot']);
        $this->assertSame($oldSlot, $saved->data['slot']);
        $this->assertSame(ReviewContext::Initial, $saved->review_context);
        $this->assertSame(0, $saved->approvals()->count());
        $this->assertNull($this->outbox()->terminalTransitionSnapshot($saved));
        $history = $this->binding($f);
        $this->assertSame('RELEASED', $history->remote_state);
        $this->assertSame($original->station_id, $history->station_id);
        $this->assertSame($original->connection_id, $history->connection_id);
        $this->assertSame($original->remote_reservation_id, $history->remote_reservation_id);
        $this->assertSame(1, DB::table('sto_request_reservations')->where('repair_request_id', $saved->id)->count());
        $this->assertCount(1, $f['attempts']->terminal);
        $this->assertArrayNotHasKey('stationId', $f['attempts']->terminal[0]['payload']);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::BASE.'/'.$original->remote_reservation_id.'/release'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('z', 43)));
        Http::assertSentCount(2);

        if ($destination === 'unconnected') {
            $this->outbox()->assertTransitionReady($saved, RepairStage::StationApproval);
        } else {
            // New connected station requires its own reservation. With no
            // station assigned, routing also cannot continue.
            $this->expectConflict('STO_RESERVATION_TRANSITION_REQUIRED',
                fn () => $this->outbox()->assertTransitionReady($saved, RepairStage::StationApproval));
        }
    }

    public function test_combined_station_patch_requires_separate_save_without_releasing(): void
    {
        $f = $this->terminalFixture('release');
        [$target] = $this->alternateStation($f, false);
        $this->expectConflict('STO_REASSIGNMENT_SEPARATE_PATCH',
            fn () => $this->patchStation($f, $target->uuid, ['routeComment' => 'Другая правка']));
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->count());
        Http::assertSentCount(1);
    }

    public function test_same_station_does_not_release_the_reservation(): void
    {
        $f = $this->terminalFixture('release');
        $saved = $this->patchStation($f, $f['repair']->stationRecord->uuid);
        $this->assertSame(4, $saved->revision);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertNull($this->outbox()->terminalTransitionSnapshot($saved));
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $saved->id)->count());
        Http::assertSentCount(1);
    }

    public function test_destination_deactivated_before_send_preserves_old_hold(): void
    {
        $f = $this->terminalFixture('release');
        [$target] = $this->alternateStation($f, false);
        $oldStation = $f['repair']->assigned_station_id;
        $this->patchStation($f, $target->uuid);
        $target->forceFill(['active' => false])->save();
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->terminalRow($f)->status);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($oldStation, $f['repair']->refresh()->assigned_station_id);
        Http::assertSentCount(1);
    }

    public function test_station_patch_http_202_then_get_observes_new_assignment(): void
    {
        $f = $this->terminalFixture('release');
        [$target] = $this->alternateStation($f, false);
        $oldStation = $f['repair']->stationRecord->uuid;
        $url = '/api/requests/'.$f['repair']->uuid;
        $this->actingAs($f['manager']);
        $this->patchJson($url, ['revision' => 3, 'stationId' => $target->uuid])
            ->assertStatus(202)->assertJsonPath('request.stage', 1)
            ->assertJsonPath('request.stationId', $oldStation)
            ->assertJsonPath('request.stoReservationTransition.kind', 'station_reassignment')
            ->assertJsonPath('request.stoReservationTransition.status', 'pending');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->getJson($url)->assertOk()->assertJsonPath('request.stage', 1)
            ->assertJsonPath('request.revision', 5)
            ->assertJsonPath('request.stationId', $target->uuid)
            ->assertJsonPath('request.stoReservationTransition', null);
    }

    public function test_other_tenant_destination_is_rejected_without_release(): void
    {
        $f = $this->terminalFixture('release');
        $other = $this->fixture();
        $this->actingAs($f['manager']);
        $this->patchJson('/api/requests/'.$f['repair']->uuid, [
            'revision' => 3, 'stationId' => $other['repair']->stationRecord->uuid,
        ])->assertStatus(422);
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->count());
        Http::assertSentCount(1);
    }

    public function test_destination_lost_during_release_keeps_verified_receipt_for_review(): void
    {
        $target = null;
        $f = $this->terminalFixture('release', beforeReceipt: function () use (&$target): void {
            $target->forceFill(['active' => false])->save();
        });
        [$target] = $this->alternateStation($f, false);
        $oldStation = $f['repair']->assigned_station_id;
        $this->patchStation($f, $target->uuid);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $row = $this->terminalRow($f);
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('RELEASED', json_decode($row->receipt, true)['state']);
        $this->assertSame('RELEASED', $this->binding($f)->remote_state);
        $this->assertSame($oldStation, $f['repair']->refresh()->assigned_station_id);
        $this->assertSame(4, $f['repair']->revision);
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW',
            fn () => $this->outbox()->assertRequestMutable($f['repair']));
        $this->assertSame(0, $this->outbox()->deliverDue());
        Http::assertSentCount(2);
    }

    public function test_reassignment_completes_after_status_reconciliation_without_second_release(): void
    {
        $f = $this->terminalFixture('release', loseReceipt: true);
        [$target] = $this->alternateStation($f, false);
        $this->patchStation($f, $target->uuid);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(0, $this->outbox()->deliverDue());
        $this->assertSame('status', $this->terminalRow($f)->resolution);
        $this->assertSame('delivered', $this->terminalRow($f)->status);
        $this->assertSame($target->id, $f['repair']->refresh()->assigned_station_id);
        $this->assertCount(1, $f['attempts']->terminal);
        $this->assertSame(1, $f['attempts']->status);
        Http::assertSentCount(2);
    }

    /** Exact overlapping alternative, no second reservation or release. */
    private function decisionRebookFixture(int $source, bool $estimateChanged = false, string $outcome = 'success'): array
    {
        $f = $this->fixture();
        config(['sto_integration.reservation_flow' => true, 'sto_integration.reservation_worker' => true]);
        $f['stationUser'] = User::factory()->station()->create(['organization_id' => $f['repair']->stationRecord->organization_id]);
        $f['line']->forceFill(['hourly_rate' => '1000', 'line_amount' => '1000'])->save();
        $new = $f['route'];
        $start = CarbonImmutable::parse($new['start'])->addMinutes(15);
        $end = $start->addMinutes(45);
        $new['start'] = $new['segments'][0]['start'] = $start->format('Y-m-d\TH:i:s.v\Z');
        $new['end'] = $new['segments'][0]['end'] = $end->format('Y-m-d\TH:i:s.v\Z');
        $f['newRoute'] = $new;
        $f['newSlot'] = $start->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i');
        $f['attempts'] = (object) ['preview' => 0, 'rebook' => [], 'status' => 0];
        $newReceipt = array_replace($f['receipt'], ['revision' => 6, 'route' => $new]);
        $holdId = $this->enqueue($f);
        Http::fake(function (ClientRequest $request) use ($f, $new, $newReceipt, $outcome) {
            if ($request->url() === 'https://sto.test/api/integrations/v1/schedule/availability') {
                $f['attempts']->preview++;
                $this->assertSame([
                    'requestId' => $f['repair']->uuid, 'reservationId' => $f['receipt']['reservationId'], 'revision' => 3,
                ], $request->data()['replacement']);
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'generatedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                    'utcOffset' => 180, 'advisory' => true, 'routes' => [$new],
                ]);
            }
            if ($request->method() === 'GET') {
                $f['attempts']->status++;
                return Http::response($outcome === 'conflict' ? $f['receipt'] : $newReceipt);
            }
            if ($request->url() === self::BASE.'/'.$f['receipt']['reservationId'].'/rebook') {
                $f['attempts']->rebook[] = $request->data();
                if ($outcome === 'lost') {
                    throw new \RuntimeException('transport disconnected after replacement');
                }
                if ($outcome === 'conflict') {
                    return Http::response(['error' => 'slot_conflict'], 409);
                }
                if ($outcome === 'local_failure') {
                    $f['repair']->periods()->delete();
                }
                return Http::response($newReceipt);
            }
            $this->assertSame(self::BASE, $request->url()); // no release or confirm
            return Http::response($f['receipt']);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('delivered', $this->row($holdId)->status);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        $original = $f['repair']->data['slot'];
        $f['repair']->forceFill([
            'stage' => $source, 'revision' => 5,
            'estimate_version' => $estimateChanged ? 1 : 0,
            'data' => array_replace($f['repair']->data, ['stationSlot' => $source === 3 ? $original : '']),
        ])->save();
        RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => $source,
            'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        $f['actor'] = $source === 2 ? $f['stationUser'] : $f['customer'];
        $f['planning'] = array_intersect_key($f['availability'], array_flip(['from', 'to', 'limit'])) + ['revision' => 5];
        return $f;
    }

    private function selectDecisionRebook(array $f): string
    {
        $this->actingAs($f['actor']);
        $url = '/api/requests/'.$f['repair']->uuid;
        $key = $this->postJson($url.'/sto-availability', $f['planning'])->assertOk()->json('routes.0.selectionKey');
        return $this->postJson($url.'/sto-reservation', $f['planning'] + [
            'selectionKey' => $key, 'decision' => 'rescheduled', 'comment' => 'Другое время визита',
        ])->assertStatus(202)->assertJsonPath('revision', 6)->assertJsonPath('selectedRoute.start', $f['newRoute']['start'])
            ->json('commandId');
    }

    public static function decisionRebooks(): array
    {
        return [
            'station to customer' => [2, false, 3, 'success'],
            'station to manager for estimate review' => [2, true, 1, 'success'],
            'customer to manager' => [3, false, 1, 'success'],
            'lost response reconciled' => [3, false, 1, 'lost'],
        ];
    }

    #[DataProvider('decisionRebooks')]
    public function test_selected_time_decision_keeps_old_hold_until_verified_rebook(
        int $source, bool $estimateChanged, int $target, string $outcome,
    ): void {
        $f = $this->decisionRebookFixture($source, $estimateChanged, $outcome);
        $original = $f['repair']->data;
        $this->actingAs($f['actor']);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()->assertJsonPath('request.stoTimeRebookMode', 'select');
        $id = $this->selectDecisionRebook($f);
        $row = $this->row($id);
        $saved = $f['repair']->refresh();
        $this->assertSame(6, $saved->revision);
        $this->assertSame($source, $saved->stage->value);
        $this->assertSame($original, $saved->data);
        $this->assertSame('pending', $row->status);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($f['route'], json_decode($this->binding($f)->remote_route, true));
        $this->assertSame(0, $saved->approvals()->count());
        $this->assertSame([
            'actorId' => $f['actor']->id, 'comment' => 'Другое время визита',
            'slot' => $f['newSlot'], 'targetStage' => $target,
        ], json_decode($row->transition_intent, true));
        $url = '/api/requests/'.$saved->uuid;
        $this->getJson($url)->assertOk()->assertJsonPath('request.stoReservationTransition.kind', 'time_rebook')
            ->assertJsonPath('request.stoReservationTransition.targetStage', $target)
            ->assertJsonPath('request.stoTimeRebookMode', 'blocked');
        $this->assertCount(0, $f['attempts']->rebook);
        $this->assertSame(2, $f['attempts']->preview);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame(0, $this->outbox()->deliverDue());
        $saved->refresh();
        $this->assertSame($target, $saved->stage->value);
        $this->assertSame(7, $saved->revision);
        $this->assertSame($f['newSlot'], $saved->data[$source === 2 ? 'stationSlot' : 'slot']);
        $this->assertSame($f['newRoute'], json_decode($this->binding($f)->remote_route, true));
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($f['receipt']['reservationId'], $this->binding($f)->remote_reservation_id);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame($outcome === 'lost' ? 'status' : 'command', $this->row($id)->resolution);
        $this->assertNull($this->outbox()->terminalTransitionSnapshot($saved));
        $this->assertSame(1, $saved->approvals()->count());
        $this->assertSame('Другое время визита', $saved->approvals()->firstOrFail()->comment);
        $this->assertSame($f['actor']->id, $saved->approvals()->firstOrFail()->actor_id);
        $this->assertCount(1, $f['attempts']->rebook);
        $payload = $f['attempts']->rebook[0];
        $this->assertArrayNotHasKey('comment', $payload);
        $this->assertArrayNotHasKey('actorId', $payload);
        $this->assertArrayNotHasKey('replacement', $payload['availability']);
        $this->assertSame($id, $payload['commandId']);
        $this->assertSame($outcome === 'lost' ? 1 : 0, $f['attempts']->status);
    }

    public function test_time_rebook_mode_is_blocked_for_held_request_when_flow_disabled(): void
    {
        $f = $this->decisionRebookFixture(3);
        config(['sto_integration.reservation_flow' => false]);
        $this->actingAs($f['actor']);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoTimeRebookMode', 'blocked');
        $this->assertSame(0, $f['attempts']->preview);
        $this->assertCount(0, $f['attempts']->rebook);
    }

    public function test_time_rebook_mode_preserves_legacy_for_unconnected_station(): void
    {
        $f = $this->fixture();
        $f['connection']->delete();
        $f['repair']->forceFill(['stage' => 3])->save();
        config(['sto_integration.reservation_flow' => true, 'sto_integration.reservation_worker' => true]);
        $url = '/api/requests/'.$f['repair']->uuid;
        $this->actingAs($f['customer']);
        $this->getJson($url)->assertOk()->assertJsonPath('request.stoTimeRebookMode', 'legacy');
        $this->actingAs($f['manager']);
        $this->getJson($url)->assertOk()->assertJsonPath('request.stoTimeRebookMode', null);
    }

    public function test_rebook_conflict_preserves_old_hold_and_fences_decision(): void
    {
        $f = $this->decisionRebookFixture(3, outcome: 'conflict');
        $id = $this->selectDecisionRebook($f);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
        $this->assertSame(0, $f['repair']->approvals()->count());
        $this->assertSame($f['route'], json_decode($this->binding($f)->remote_route, true));
        $this->assertSame(0, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->outbox()->terminalTransitionSnapshot($f['repair'])['status']);
    }

    public function test_rebook_actor_revoked_before_delivery_never_moves_capacity(): void
    {
        $f = $this->decisionRebookFixture(2);
        $id = $this->selectDecisionRebook($f);
        $f['actor']->forceFill(['access_revoked_at' => now()])->save();
        $this->assertSame(1, $this->outbox()->deliverDue());
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertCount(0, $f['attempts']->rebook);
        $this->assertSame(2, $f['repair']->refresh()->stage->value);
        $this->assertSame($f['route'], json_decode($this->binding($f)->remote_route, true));
    }

    public function test_rebook_verified_receipt_retained_if_local_decision_cannot_finish(): void
    {
        $f = $this->decisionRebookFixture(3, outcome: 'local_failure');
        $id = $this->selectDecisionRebook($f);
        $this->assertSame(1, $this->outbox()->deliverDue());
        $row = $this->row($id);
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('local_transition_failed', $row->last_error_code);
        $this->assertSame($f['newRoute'], json_decode($this->binding($f)->remote_route, true));
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
        $this->assertSame(0, $f['repair']->approvals()->count());
    }

    public static function manualTimeDecisionStages(): array
    {
        return ['station' => [2], 'customer' => [3]];
    }

    #[DataProvider('manualTimeDecisionStages')]
    public function test_connected_manual_time_decision_cannot_bypass_selected_rebook(int $source): void
    {
        // Each case gets its own Laravel HTTP fake and DB transaction.
        // Reinstalling a wildcard fake in a loop can retain the first
        // fixture's response and make the second hold require review.
        $f = $this->decisionRebookFixture($source);
        $this->actingAs($f['actor']);
        $path = $source === 2 ? 'station-decision' : 'customer-slot-decision';
        $field = $source === 2 ? 'stationSlot' : 'slot';
        $this->postJson('/api/requests/'.$f['repair']->uuid.'/'.$path, [
            'revision' => 5, 'decision' => 'rescheduled', $field => $f['newSlot'],
        ])->assertStatus(409)->assertJsonPath('error.code', 'STO_RESERVATION_SELECTION_REQUIRED');
        $this->assertSame(5, $f['repair']->refresh()->revision);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame($f['route'], json_decode($this->binding($f)->remote_route, true));
        $this->assertSame(0, $f['attempts']->preview);
        $this->assertCount(0, $f['attempts']->rebook);
    }

    private function markReview(string $id): void
    {
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update([
            'status' => 'needs_review', 'last_error_code' => 'transport_failure',
            'next_attempt_at' => null, 'lease_token' => null, 'lease_until' => null,
        ]);
    }

    public function test_review_queue_and_console_are_tenant_scoped_and_do_not_send_requests(): void
    {
        $f = $this->fixture();
        $g = $this->fixture();
        $id = $this->enqueue($f);
        $other = $this->enqueue($g);
        $this->markReview($id);
        $this->markReview($other);
        Http::fake();
        $rows = $this->outbox()->reviewQueue($f['tenant']->id);
        $this->assertSame([$id], array_column($rows, 'commandId'));
        $this->assertSame($f['repair']->uuid, $rows[0]['requestId']);
        $this->assertArrayNotHasKey('payload', $rows[0]);
        $this->assertNull($this->outbox()->inspectReview($f['tenant']->id, $other));
        $this->artisan('sto:review-reservations', ['tenant' => $f['tenant']->id])
            ->assertExitCode(0);
        $this->artisan('sto:review-reservations', ['tenant' => $f['tenant']->id, '--command' => $other])
            ->assertExitCode(1);
        $this->artisan('sto:review-reservations', ['tenant' => '0'])
            ->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_review_exact_remote_effect_is_reported_without_persisting_receipt_or_unfencing(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        $before = $this->row($id);
        $binding = $this->binding($f);
        Http::fake(function (ClientRequest $request) use ($f) {
            $this->assertSame('GET', $request->method());
            $this->assertSame(self::BASE.'?requestId='.$f['repair']->uuid, $request->url());
            return Http::response($f['receipt'] + ['ignoredSecret' => 'never-echo']);
        });
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('expected_effect', $result['classification']);
        $this->assertTrue($result['localRecoveryCandidate']);
        $this->assertSame('consider_exact_local_recovery', $result['operatorAction']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertSame('HELD', $result['observedState']);
        $this->assertSame(3, $result['observedRevision']);
        $this->assertTrue($result['localSendPreconditions']);
        $this->assertFalse($result['bindingMatchesObserved']);
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['never-echo', str_repeat('z', 43), $f['connection']->connection_id, $f['receipt']['reservationId'], 'post-1'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertEquals($before, $this->row($id));
        $this->assertEquals($binding, $this->binding($f));
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->expectConflict('STO_RESERVATION_PENDING_OR_REVIEW', fn () => $this->outbox()->assertRequestMutable($f['repair']));
        Http::assertSentCount(1);
    }

    public function test_review_classifies_previous_effect_without_replaying_terminal_command(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $methods = [];
        Http::fake(function (ClientRequest $request) use ($f, &$methods) {
            $methods[] = $request->method();
            return Http::response($f['receipt']);
        });
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4])->save();
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->markReview($id);
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame(['POST', 'GET'], $methods);
        $this->assertSame('previous_effect', $result['classification']);
        $this->assertSame('investigate_unapplied_intent', $result['operatorAction']);
        $this->assertFalse($result['localRecoveryCandidate']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertSame('RELEASED', $result['expectedState']);
        $this->assertSame('HELD', $result['observedState']);
        $this->assertTrue($result['bindingMatchesObserved']);
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
    }

    public function test_review_distinguishes_diverged_missing_and_unavailable_remote_effects(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        Http::fakeSequence()
            ->push(array_replace($f['receipt'], ['revision' => 6]))
            ->push(['error' => 'reservation_not_found'], 404)
            ->push(['error' => 'reservations_disabled'], 503);
        $before = $this->row($id);
        $diverged = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('diverged', $diverged['classification']);
        $this->assertSame('compare_both_journals', $diverged['operatorAction']);
        $missing = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('not_found', $missing['classification']);
        $this->assertSame('verify_remote_history', $missing['operatorAction']);
        foreach ([$diverged, $missing] as $result) {
            $this->assertFalse($result['remoteReplayAllowed']);
            $this->assertFalse($result['localRecoveryCandidate']);
        }
        $last = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('remote_unavailable', $last['classification']);
        $this->assertSame('reservations_disabled', $last['peerError']);
        $this->assertSame('restore_peer_access_then_inspect', $last['operatorAction']);
        $this->assertFalse($last['remoteReplayAllowed']);
        $this->assertEquals($before, $this->row($id));
        Http::assertSentCount(3);
        Http::assertNotSent(fn (ClientRequest $request) => $request->method() !== 'GET');
    }

    public function test_review_refuses_tampered_command_and_revoked_connection_without_peer_get(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        Http::fake();
        $hash = $this->row($id)->intent_hash;
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['intent_hash' => str_repeat('0', 64)]);
        $this->assertSame('invalid_local', $this->outbox()->inspectReview($f['tenant']->id, $id)['classification']);
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['intent_hash' => $hash]);
        $f['connection']->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->assertSame('connection_unavailable', $this->outbox()->inspectReview($f['tenant']->id, $id)['classification']);
        Http::assertNothingSent();
    }

    public function test_review_reports_concurrent_source_change_during_peer_read(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        Http::fake(function (ClientRequest $request) use ($f) {
            $this->assertSame('GET', $request->method());
            $f['repair']->forceFill(['revision' => 4])->save();
            return Http::response($f['receipt']);
        });
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('changed_during_check', $result['classification']);
        $this->assertSame('inspect_again', $result['operatorAction']);
        $this->assertFalse($result['localRecoveryCandidate']);
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertNull($this->binding($f)->remote_reservation_id);
    }

    public function test_review_of_persisted_receipt_does_not_finish_failed_local_transition(): void
    {
        $f = $this->terminalFixture('release', localFailure: true);
        $this->requestTerminalDecision($f, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $row = $this->terminalRow($f);
        $this->assertSame('local_transition_failed', $row->last_error_code);
        $result = $this->outbox()->inspectReview($f['tenant']->id, $row->command_id);
        $this->assertSame('expected_effect', $result['classification']);
        $this->assertSame('repair_local_workflow_then_inspect', $result['operatorAction']);
        $this->assertTrue($result['localRecoveryCandidate']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertTrue($result['bindingMatchesObserved']);
        $this->assertSame('RELEASED', $result['observedState']);
        $this->assertSame('needs_review', $this->row($row->command_id)->status);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->assertCount(1, $f['attempts']->terminal);
        $this->assertSame(1, $f['attempts']->status);
    }


    public function test_review_does_not_trust_previous_binding_without_matching_delivered_receipt(): void
    {
        $f = $this->fixture();
        $hold = $this->enqueue($f);
        Http::fake(fn () => Http::response($f['receipt']));
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4])->save();
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->markReview($id);
        $before = $this->row($id);
        DB::table('sto_reservation_outbox')->where('command_id', $hold)->update([
            'receipt' => json_encode(array_replace($f['receipt'], ['revision' => 2]), JSON_THROW_ON_ERROR),
        ]);
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('diverged', $result['classification']);
        $this->assertTrue($result['bindingMatchesObserved']);
        $this->assertSame('compare_both_journals', $result['operatorAction']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertEquals($before, $this->row($id));
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        Http::assertSentCount(2);
    }

    public function test_review_exact_effect_with_stale_local_source_is_not_recovery_candidate(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        $before = $this->row($id);
        $f['repair']->forceFill(['revision' => 4])->save();
        Http::fake(fn () => Http::response($f['receipt']));
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('expected_effect', $result['classification']);
        $this->assertFalse($result['localRecoveryCandidate']);
        $this->assertSame('investigate_local_preconditions', $result['operatorAction']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertEquals($before, $this->row($id));
        $this->assertNull($this->binding($f)->remote_reservation_id);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $request) => $request->method() !== 'GET');
    }

    public function test_review_exact_terminal_effect_without_saved_decision_is_not_recovery_candidate(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $receipt = array_replace($f['receipt'], ['revision' => 4, 'state' => 'RELEASED']);
        Http::fake(fn (ClientRequest $request) => Http::response($request->method() === 'GET' ? $receipt : $f['receipt']));
        $this->assertSame(1, $this->outbox()->deliverDue());
        $f['repair']->forceFill(['revision' => 4])->save();
        $id = $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'release');
        $this->markReview($id);
        $before = $this->row($id);
        $result = $this->outbox()->inspectReview($f['tenant']->id, $id);
        $this->assertSame('expected_effect', $result['classification']);
        $this->assertFalse($result['localRecoveryCandidate']);
        $this->assertSame('investigate_local_preconditions', $result['operatorAction']);
        $this->assertFalse($result['remoteReplayAllowed']);
        $this->assertEquals($before, $this->row($id));
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        Http::assertSentCount(2);
    }

    public function test_recover_exact_hold_once_and_only_with_explicit_tenant_revision_and_apply(): void
    {
        $f = $this->fixture();
        $g = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        Http::fake(fn () => Http::response($f['receipt']));
        $this->artisan('sto:recover-reservation', ['tenant' => $f['tenant']->id, 'command_uuid' => $id, 'revision' => 3])
            ->assertExitCode(2);
        $this->assertSame('not_found', $this->outbox()->recoverExactReview($g['tenant']->id, $id, 3)['classification']);
        $this->assertSame('revision_changed', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 2)['classification']);
        Http::assertNothingSent();
        $this->artisan('sto:recover-reservation', [
            'tenant' => $f['tenant']->id, 'command_uuid' => $id, 'revision' => 3, '--apply' => true,
        ])->assertExitCode(0);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame('status', $this->row($id)->resolution);
        $this->assertSame('HELD', $this->binding($f)->remote_state);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->assertSame('not_found', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $request) => $request->method() !== 'GET');
    }

    public function test_recovery_refuses_mismatch_missing_and_concurrent_local_change(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        $before = $this->row($id);
        $calls = 0;
        Http::fake(function (ClientRequest $request) use ($f, &$calls) {
            ++$calls;
            if ($calls === 1) {
                return Http::response(array_replace($f['receipt'], ['revision' => 9]));
            }
            if ($calls === 2) {
                return Http::response(['error' => 'reservation_not_found'], 404);
            }
            $f['repair']->forceFill(['revision' => 4])->save();
            return Http::response($f['receipt']);
        });
        $this->assertSame('remote_mismatch', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        $this->assertSame('remote_not_found', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        $this->assertSame('changed_during_check', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        $this->assertSame(3, $calls);
        Http::assertSentCount(3);
        $this->assertSame(4, $f['repair']->refresh()->revision);
        $this->assertEquals($before, $this->row($id));
        $this->assertNull($this->binding($f)->remote_reservation_id);
        Http::assertNotSent(fn (ClientRequest $request) => $request->method() !== 'GET');
    }

    public function test_recovery_finishes_saved_terminal_intent_from_exact_get_without_remote_replay(): void
    {
        $f = $this->terminalFixture('release');
        $this->requestTerminalDecision($f, 'release');
        $id = $this->terminalRow($f)->command_id;
        $this->markReview($id);
        $this->assertSame('recovered', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 4)['classification']);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame('RELEASED', $this->binding($f)->remote_state);
        $this->assertSame(0, $f['repair']->refresh()->stage->value);
        $this->assertSame(5, $f['repair']->revision);
        $this->assertCount(0, $f['attempts']->terminal);
        $this->assertSame(1, $f['attempts']->status);
    }

    public function test_recovery_reuses_persisted_receipt_and_keeps_fence_until_local_workflow_is_repaired(): void
    {
        $f = $this->terminalFixture('release', localFailure: true);
        $this->requestTerminalDecision($f, 'release');
        $this->assertSame(1, $this->outbox()->deliverDue());
        $id = $this->terminalRow($f)->command_id;
        $this->assertSame('local_transition_failed', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 4)['classification']);
        $this->assertSame('needs_review', $this->row($id)->status);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => 1,
            'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        $this->assertSame('recovered', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 4)['classification']);
        $this->assertSame('delivered', $this->row($id)->status);
        $this->assertSame(0, $f['repair']->refresh()->stage->value);
        $this->assertCount(1, $f['attempts']->terminal);
        $this->assertSame(2, $f['attempts']->status);
    }


    public function test_recovery_refuses_tampered_intent_and_inactive_connection(): void
    {
        $f = $this->fixture();
        $id = $this->enqueue($f);
        $this->markReview($id);
        Http::fake();
        $hash = $this->row($id)->intent_hash;
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['intent_hash' => str_repeat('0', 64)]);
        $this->assertSame('invalid_local', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        DB::table('sto_reservation_outbox')->where('command_id', $id)->update(['intent_hash' => $hash]);
        $f['connection']->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->assertSame('stale_local_request', $this->outbox()->recoverExactReview($f['tenant']->id, $id, 3)['classification']);
        $this->assertSame('needs_review', $this->row($id)->status);
        Http::assertNothingSent();
    }



    public function test_production_readiness_blocks_completion_and_rechecks_snapshot_under_lock(): void
    {
        $f = $this->fixture();
        $this->enqueue($f);
        $confirmed = array_replace($f['receipt'], ['revision' => 4, 'state' => 'CONFIRMED']);
        $path = self::BASE.'/'.$f['receipt']['reservationId'].'/confirm';
        Http::fake([self::BASE => Http::response($f['receipt']), $path => Http::response($confirmed)]);
        $this->outbox()->deliverDue();
        $f['repair']->forceFill(['revision' => 4, 'stage' => 3])->save();
        $this->outbox()->enqueue($f['tenant']->id, $f['repair']->uuid, 4, 'confirm');
        $this->outbox()->deliverDue();
        config(['sto_integration.production_flow' => true]);
        $r = $f['repair']->refresh();
        $r->forceFill(['stage' => 5, 'revision' => 5])->save();
        $production = app(\App\Services\StoProductionOutbox::class);
        $production->enqueue($r, RepairStage::WaitingVehicle);
        $row = DB::table('sto_production_outbox')->where('repair_request_id', $r->id)->first();
        $this->expectConflict('STO_PRODUCTION_PENDING', fn () => $production->prepareReadiness($r));
        DB::table('sto_production_outbox')->where('id', $row->id)->update(['status' => 'delivered']);
        $payload = json_decode($row->payload, true);
        $receipt = ['version' => 1, 'ready' => true, 'reservationId' => $confirmed['reservationId'],
            'connectionId' => $payload['connectionId'], 'requestId' => $payload['requestId'],
            'commandId' => $payload['commandId'], 'revision' => $payload['revision'], 'stage' => $payload['stage']];
        $readinessPath = self::BASE.'/'.$confirmed['reservationId'].'/production/readiness';
        Http::fake([$readinessPath => Http::sequence()->push(['error' => 'manager_required'], 409)->push($receipt)]);
        $this->expectConflict('STO_PRODUCTION_NOT_READY', fn () => $production->prepareReadiness($r));
        $proof = $production->prepareReadiness($r);
        $r->stage = RepairStage::Ready;
        $this->expectConflict('STO_PRODUCTION_NOT_READY', fn () => $production->assertTransition($r, RepairStage::RepairInProgress));
        $production->assertTransition($r, RepairStage::RepairInProgress, $proof);
        $r->data = array_replace($r->data, ['mileage' => '123456789']);
        $this->expectConflict('STO_PRODUCTION_NOT_READY', fn () => $production->assertTransition($r, RepairStage::RepairInProgress, $proof));
        $this->assertSame(5, $r->refresh()->stage->value);
        $this->assertSame(1, DB::table('sto_production_outbox')->where('repair_request_id', $r->id)->count());
    }

}

