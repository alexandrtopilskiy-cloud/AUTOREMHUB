<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\RepairStage;
use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Models\RepairRequest;
use App\Models\RequestWork;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkType;
use App\Services\RepairRequestService;
use App\Services\StoReservationOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StoAvailabilityTest extends TestCase
{
    use DatabaseTransactions;

    private const PEER = 'https://sto.test/api/integrations/v1/schedule/availability';

    private function fixture(bool $connected = true): array
    {
        config(['sto_integration.base_url' => 'https://sto.test/api/integrations/v1']);
        $tenant = Tenant::query()->create(['name' => 'Test tenant']);
        $managerOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'manager', 'name' => 'UK']);
        $customerOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'customer', 'name' => 'Customer']);
        $stationOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'station', 'name' => 'STO']);
        $manager = User::factory()->manager()->create(['organization_id' => $managerOrg->id, 'access_rights' => ['requests.view', 'requests.manage']]);
        $customer = User::factory()->customer()->create(['organization_id' => $customerOrg->id]);
        $stationUser = User::factory()->station()->create(['organization_id' => $stationOrg->id]);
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
            'repair_request_id' => $repair->id, 'name' => 'Not a canonical group',
            'work_type_id' => $type->id, 'quantity' => '2', 'norm_hours' => '0.258',
        ]);
        $connection = null;
        if ($connected) {
            $connection = new StoIntegration();
            $connection->forceFill([
                'tenant_id' => $tenant->id, 'organization_id' => $stationOrg->id,
                'connection_id' => (string) Str::uuid(), 'incoming_token_hash' => hash('sha256', Str::random(43)),
                'outgoing_token' => str_repeat('z', 43), 'remote_company_id' => 'sto-company-'.$tenant->id, 'active' => true,
            ])->save();
        }
        $from = now()->utc()->addDays(2)->startOfDay()->addHours(9);
        $payload = [
            'revision' => 3,
            'from' => $from->format('Y-m-d\TH:i:s.v\Z'),
            'to' => $from->copy()->addHours(3)->format('Y-m-d\TH:i:s.v\Z'),
            'limit' => 2,
            'operations' => [['operationId' => $line->uuid, 'durationMinutes' => 31, 'dependsOn' => []]],
        ];
        return compact('tenant', 'manager', 'customer', 'stationUser', 'station', 'repair', 'type', 'line', 'connection', 'payload');
    }

    private function path(array $f): string
    {
        return '/api/requests/'.$f['repair']->uuid.'/sto-availability';
    }

    private function response(array $f): array
    {
        $at = new \DateTimeImmutable($f['payload']['from']);
        $end = $at->modify('+45 minutes')->format('Y-m-d\TH:i:s.v\Z');
        return [
            'version' => 1, 'connectionId' => $f['connection']->connection_id,
            'generatedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'utcOffset' => 180, 'advisory' => true,
            'routes' => [[
                'start' => $f['payload']['from'], 'end' => $end,
                'segments' => [[
                    'operationId' => $f['line']->uuid, 'workplaceId' => 'post-1',
                    'start' => $f['payload']['from'], 'end' => $end,
                    'durationMinutes' => 31, 'reservedMinutes' => 45, 'clientPhone' => 'should-not-leak',
                ]],
            ]],
            'secret' => 'should-not-leak',
        ];
    }

    public function test_manager_previews_saved_lines_using_authoritative_catalog_and_elapsed_duration(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => Http::response($this->response($f))]);
        $response = $this->postJson($this->path($f), $f['payload'])
            ->assertOk()->assertJsonPath('state', 'connected')->assertJsonPath('advisory', true)
            ->assertJsonPath('revision', 3)->assertJsonPath('routes.0.segments.0.workplaceId', 'post-1');
        $this->assertStringNotContainsString('should-not-leak', $response->getContent());
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::PEER
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('z', 43))
            && $request->data() === [
                'connectionId' => $f['connection']->connection_id, 'from' => $f['payload']['from'],
                'to' => $f['payload']['to'], 'limit' => 2, 'operations' => [[
                    'operationId' => $f['line']->uuid, 'workTypeId' => (string) $f['type']->id,
                    'groupCode' => 'LG', 'groupName' => 'Двигатель', 'durationMinutes' => 31, 'dependsOn' => [],
                ]],
            ]);
        Http::assertSentCount(1);
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertSame(1, $f['repair']->stage->value);
    }

    public function test_first_hold_derives_minutes_and_default_sequence_without_browser_plan(): void
    {
        $f = $this->fixture();
        $f['line']->update(['norm_hours' => '0.100', 'quantity' => '2']);
        $second = RequestWork::query()->create([
            'repair_request_id' => $f['repair']->id, 'name' => 'Second work',
            'work_type_id' => $f['type']->id, 'quantity' => '1', 'norm_hours' => '0.100',
        ]);
        $peer = $this->response($f);
        $start = CarbonImmutable::parse($peer['routes'][0]['start']);
        $middle = $start->addMinutes(15)->format('Y-m-d\TH:i:s.v\Z');
        $end = $start->addMinutes(30)->format('Y-m-d\TH:i:s.v\Z');
        $segment = array_replace($peer['routes'][0]['segments'][0], [
            'durationMinutes' => 12, 'reservedMinutes' => 15, 'end' => $middle,
        ]);
        $peer['routes'][0]['end'] = $end;
        $peer['routes'][0]['segments'] = [$segment, array_replace($segment, [
            'operationId' => $second->uuid, 'start' => $middle, 'end' => $end, 'durationMinutes' => 6,
        ])];
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => Http::response($peer)]);
        $input = $f['payload'];
        unset($input['operations']);
        $this->postJson($this->path($f), $input)->assertOk()
            ->assertJsonPath('routes.0.segments.0.durationMinutes', 12)
            ->assertJsonPath('routes.0.segments.1.durationMinutes', 6);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['operations'][0]['durationMinutes'] === 12
            && $request->data()['operations'][1]['durationMinutes'] === 6
            && $request->data()['operations'][1]['dependsOn'] === [$f['line']->uuid]);
        $input['operations'] = [
            ['operationId' => $f['line']->uuid, 'durationMinutes' => 1, 'dependsOn' => []],
            ['operationId' => $second->uuid, 'durationMinutes' => 6, 'dependsOn' => []],
        ];
        $this->postJson($this->path($f), $input)->assertUnprocessable()->assertJsonPath('error.code', 'STO_WORK_NORM_CHANGED');
        Http::assertSentCount(1);
    }

    public function test_ordinary_routing_transfers_only_after_verified_hold(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $vehicle = \App\Models\Vehicle::factory()->create([
            'tenant_id' => $f['tenant']->id, 'organization_id' => $f['repair']->customer_organization_id,
            'make' => 'Toyota', 'model' => 'Camry', 'vin' => 'XW7BF4FK20S000098', 'plate_normalized' => 'У114СТ198',
        ]);
        $reason = \App\Models\ServiceReason::query()->create([
            'tenant_id' => $f['tenant']->id, 'name' => 'Test reason', 'code' => 'test-reason', 'active' => true,
        ]);
        $f['repair']->forceFill([
            'vehicle_id' => $vehicle->id, 'reason_id' => $reason->id,
            'contact_snapshot' => ['fullName' => 'Contact', 'phone' => '+70000000000'],
            'data' => ['mileage' => '1000', 'slot' => CarbonImmutable::parse($f['payload']['from'])
                ->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i'), 'stationSlot' => ''],
        ])->save();
        $f['line']->update(['hourly_rate' => '100', 'line_amount' => '51.60']);
        \App\Models\RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => 1, 'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        Sanctum::actingAs($f['manager']);
        Http::fake([
            self::PEER => Http::response($this->response($f)),
            self::RESERVATIONS => function (ClientRequest $request) use ($f) {
                $this->assertSame(1, $f['repair']->refresh()->stage->value);
                $details = $request->data()['details'];
                $this->assertSame($f['repair']->number, $details['requestNumber']);
                $this->assertSame('XW7BF4FK20S000098', $details['vehicle']['vin']);
                $this->assertSame('У114СТ198', $details['vehicle']['plate']);
                $this->assertSame('Not a canonical group', $details['works'][0]['name']);
                $this->assertSame($f['line']->uuid, $details['works'][0]['operationId']);
                $this->assertSame((int) round(\App\Support\AgentDiscount::summary($f['repair']->refresh())['stationAmount'] * 100), $details['amount']);
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-routing',
                    'revision' => $request->data()['revision'], 'state' => 'HELD', 'route' => $request->data()['route'],
                ]);
            },
        ]);
        $input = $f['payload'] + ['routing' => true];
        unset($input['operations']);
        $preview = $this->postJson($this->path($f), $input)->assertOk();
        $this->assertSame(CarbonImmutable::parse($f['payload']['from'])->getTimestamp(),
            CarbonImmutable::parse($preview->json('preferredStart'))->getTimestamp());
        $queued = $this->postJson($this->reservationPath($f), $input + [
            'selectionKey' => $preview->json('routes.0.selectionKey'), 'confirmDeclinedStation' => false,
        ])->assertStatus(202);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->assertSame(4, $f['repair']->revision);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoReservationTransition.kind', 'manager_advance')
            ->assertJsonPath('request.stoReservationTransition.targetStage', 2);
        Http::assertSentCount(2);
        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        $this->assertSame(2, $f['repair']->refresh()->stage->value);
        $this->assertSame(5, $f['repair']->revision);
        $this->assertSame('delivered', DB::table('sto_reservation_outbox')->where('command_id', $queued->json('commandId'))->value('status'));
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'held');
        $this->assertSame(0, app(StoReservationOutbox::class)->deliverDue());
        Http::assertSentCount(3);
    }

    public function test_station_added_works_replace_held_route_before_customer_acceptance(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $f['stationUser']->forceFill(['access_rights' => ['requests.view', 'requests.station']])->save();
        $f['customer']->forceFill(['access_rights' => ['requests.view']])->save();
        $vehicle = \App\Models\Vehicle::factory()->create([
            'tenant_id' => $f['tenant']->id, 'organization_id' => $f['repair']->customer_organization_id,
            'make' => 'Toyota', 'model' => 'Camry', 'vin' => 'XW7BF4FK20S000098', 'plate_normalized' => 'У114СТ198',
        ]);
        $reason = \App\Models\ServiceReason::query()->create([
            'tenant_id' => $f['tenant']->id, 'name' => 'Test reason', 'code' => 'test-reason', 'active' => true,
        ]);
        $start = CarbonImmutable::parse($f['payload']['from']);
        $slot = $start->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i');
        $f['repair']->forceFill([
            'vehicle_id' => $vehicle->id, 'reason_id' => $reason->id,
            'contact_snapshot' => ['fullName' => 'Contact', 'phone' => '+70000000000'],
            'data' => ['mileage' => '1000', 'slot' => $slot, 'stationSlot' => ''],
        ])->save();
        $f['line']->update(['norm_hours' => '2', 'quantity' => '1', 'hourly_rate' => '100', 'line_amount' => '200']);
        \App\Models\RequestStatusPeriod::query()->create([
            'repair_request_id' => $f['repair']->id, 'stage' => 1, 'entered_at' => now(), 'actor_id' => $f['manager']->id,
        ]);
        $lastRoute = null;
        Http::fake(function (ClientRequest $request) use ($f, $start, &$lastRoute) {
            $body = $request->data();
            if ($request->url() === self::PEER) {
                $operations = $body['operations'];
                $revised = count($operations) === 4;
                $this->assertSame($revised, $body['replacePlan'] ?? false);
                if ($revised) {
                    $this->assertSame('hold-review', $body['replacement']['reservationId']);
                }
                $segments = [];
                foreach ($operations as $i => $op) {
                    $this->assertSame(120, $op['durationMinutes']);
                    $segments[] = [
                        'operationId' => $op['operationId'], 'workplaceId' => $revised ? 'post-2' : 'post-1',
                        'start' => $start->addHours($i * 2)->format('Y-m-d\TH:i:s.v\Z'),
                        'end' => $start->addHours(($i + 1) * 2)->format('Y-m-d\TH:i:s.v\Z'),
                        'durationMinutes' => 120, 'reservedMinutes' => 120,
                    ];
                }
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'generatedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'utcOffset' => 180, 'advisory' => true,
                    'routes' => [['start' => $segments[0]['start'], 'end' => $segments[count($segments) - 1]['end'], 'segments' => $segments]],
                ]);
            }
            $confirmed = str_ends_with($request->url(), '/confirm');
            if (!$confirmed) {
                $lastRoute = $body['route'];
                if (str_ends_with($request->url(), '/rebook')) {
                    $this->assertTrue($body['availability']['replacePlan']);
                    $this->assertCount(4, $body['details']['works']);
                }
            }
            return Http::response([
                'version' => 1, 'connectionId' => $f['connection']->connection_id,
                'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-review',
                'revision' => $body['revision'], 'state' => $confirmed ? 'CONFIRMED' : 'HELD', 'route' => $lastRoute,
            ]);
        });
        Sanctum::actingAs($f['manager']);
        $input = $f['payload'] + ['routing' => true];
        unset($input['operations']);
        $key = $this->postJson($this->path($f), $input)->assertOk()->json('routes.0.selectionKey');
        $this->postJson($this->reservationPath($f), $input + ['selectionKey' => $key])->assertStatus(202);
        $outbox = app(StoReservationOutbox::class);
        $this->assertSame(1, $outbox->deliverDue());
        $this->assertSame(2, $f['repair']->refresh()->stage->value);

        // Three additional work lines, not a change to the original norm.
        for ($i = 0; $i < 3; $i++) {
            RequestWork::query()->create([
                'repair_request_id' => $f['repair']->id, 'name' => 'Additional work '.($i + 1),
                'work_type_id' => $f['type']->id, 'quantity' => '1', 'norm_hours' => '2',
                'hourly_rate' => '100', 'line_amount' => '200',
            ]);
        }
        $f['repair']->increment('estimate_version');
        $service = app(RepairRequestService::class);
        $review = $service->stationDecision($f['stationUser'], new \App\DTO\StationDecisionDto(
            $f['repair']->uuid, $f['repair']->refresh()->revision, \App\Enums\ApprovalDecision::Confirmed, 'Additional works',
        ));
        $this->assertSame(1, $review->stage->value);
        $this->assertSame('post-1', $outbox->statusSnapshot($review)['route']['segments'][0]['workplaceId']);
        $input['revision'] = $review->revision;
        $preview = $this->postJson($this->path($f), $input)->assertOk()
            ->assertJsonPath('routes.0.segments.0.workplaceId', 'post-2')
            ->assertJsonCount(4, 'routes.0.segments');
        $this->postJson($this->reservationPath($f), $input + ['selectionKey' => $preview->json('routes.0.selectionKey')])
            ->assertStatus(202);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
        $this->assertSame(1, $outbox->deliverDue());
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
        $this->assertSame($slot, $f['repair']->data['stationSlot']);
        $this->assertSame('HELD', $outbox->statusSnapshot($f['repair'])['remoteState']);
        $this->assertCount(4, $outbox->statusSnapshot($f['repair'])['route']['segments']);

        $service->customerSlotDecision($f['customer'], new \App\DTO\CustomerSlotDecisionDto(
            $f['repair']->uuid, $f['repair']->revision, \App\Enums\ApprovalDecision::Accepted, 'Approved',
        ));
        $this->assertSame(3, $f['repair']->refresh()->stage->value);
        $this->assertSame(1, $outbox->deliverDue());
        $this->assertSame(4, $f['repair']->refresh()->stage->value);
        $this->assertSame('CONFIRMED', $outbox->statusSnapshot($f['repair'])['remoteState']);
    }

    public function test_unconnected_station_is_distinct_from_failed_connection(): void
    {
        $f = $this->fixture(false);
        Sanctum::actingAs($f['manager']);
        Http::fake();
        $this->postJson($this->path($f), $f['payload'])->assertOk()->assertJsonPath('state', 'unconnected');
        Http::assertNothingSent();

        $g = $this->fixture();
        Sanctum::actingAs($g['manager']);
        $g['connection']->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->postJson($this->path($g), $g['payload'])
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_CONNECTION_UNAVAILABLE');
        Http::assertNothingSent();
    }

    public function test_forbidden_role_foreign_request_stale_revision_and_forged_catalog_are_rejected(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        Http::fake();
        Sanctum::actingAs($f['customer']);
        $this->postJson($this->path($f), $f['payload'])->assertForbidden();
        Sanctum::actingAs($other['manager']);
        $this->postJson($this->path($f), $f['payload'])->assertNotFound();
        Sanctum::actingAs($f['manager']);
        $this->postJson($this->path($f), array_replace($f['payload'], ['revision' => 2]))
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_STALE_PREVIEW');
        $forged = $f['payload'];
        $forged['operations'][0]['groupCode'] = 'EN';
        $this->postJson($this->path($f), $forged)->assertUnprocessable();
        $forged = $f['payload'];
        $forged['operations'][0]['operationId'] = $other['line']->uuid;
        $this->postJson($this->path($f), $forged)->assertUnprocessable();
        $f['manager']->forceFill(['access_rights' => ['requests.view']])->save();
        Sanctum::actingAs($f['manager']);
        $this->postJson($this->path($f), $f['payload'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_archived_catalog_and_missing_saved_norm_fail_before_http(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        Http::fake();
        $missing = $f['payload'];
        unset($missing['operations']);
        $f['line']->update(['norm_hours' => null]);
        $this->postJson($this->path($f), $missing)->assertUnprocessable()->assertJsonPath('error.code', 'STO_WORK_NORM_REQUIRED');
        $f['line']->update(['norm_hours' => '0.258']);
        $f['type']->update(['active' => false, 'archived_at' => now()]);
        $this->postJson($this->path($f), $f['payload'])->assertUnprocessable()->assertJsonPath('error.code', 'STO_WORK_CATALOG_REQUIRED');
        Http::assertNothingSent();
    }

    public function test_station_errors_and_invalid_peer_routes_do_not_fall_back(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        $wrong = $this->response($f);
        $wrong['connectionId'] = (string) Str::uuid();
        $malformed = $this->response($f);
        $malformed['routes'][0]['segments'][0]['end'] = $f['payload']['to'];
        Http::fake([self::PEER => Http::sequence()
            ->push(['error' => 'station_unavailable'], 409)
            ->push(['error' => 'missing_mapping', 'operationId' => $f['line']->uuid], 409)
            ->push(['error' => 'unauthorized'], 401)
            ->push($wrong)->push($malformed)
            ->push([], 429)]);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(409)->assertJsonPath('error.code', 'STO_STATION_UNAVAILABLE');
        $this->postJson($this->path($f), $f['payload'])->assertStatus(409)->assertJsonPath('error.fields.operationId', $f['line']->uuid);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(503);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(502);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(502);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(429);
    }

    public function test_changed_request_after_remote_call_invalidates_preview(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => function () use ($f) {
            $f['repair']->forceFill(['revision' => 4])->save();
            return Http::response($this->response($f));
        }]);
        $this->postJson($this->path($f), $f['payload'])->assertStatus(409)->assertJsonPath('error.code', 'STO_STALE_PREVIEW');
        Http::assertSentCount(1);
    }

    private const RESERVATIONS = 'https://sto.test/api/integrations/v1/reservations';

    private function reservationPath(array $f): string
    {
        return '/api/requests/'.$f['repair']->uuid.'/sto-reservation';
    }

    private function enableReservationFlow(): void
    {
        config(['sto_integration.reservation_flow' => true, 'sto_integration.reservation_worker' => true]);
    }

    private function option(array $f): string
    {
        return $this->postJson($this->path($f), $f['payload'])->assertOk()->json('routes.0.selectionKey');
    }

    public function test_selection_persists_exact_route_and_revision_then_status_reports_verified_hold(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        // Connected STO offers a quarter-hour slot; legacy ARH remains on its
        // existing half-hour entry grid for ordinary manual slots.
        $f['payload']['from'] = CarbonImmutable::parse($f['payload']['from'])->addMinutes(15)->format('Y-m-d\TH:i:s.v\Z');
        $peer = $this->response($f);
        Sanctum::actingAs($f['manager']);
        Http::fake([
            self::PEER => Http::response($peer),
            self::RESERVATIONS => function (ClientRequest $request) use ($f) {
                $body = $request->data();
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1',
                    'revision' => $body['revision'], 'state' => 'HELD', 'route' => $body['route'],
                ]);
            },
        ]);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming', ['mode' => 'select', 'state' => 'none', 'needsSelection' => true]);
        $key = $this->option($f);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $key);
        $requestBody = $f['payload'] + ['selectionKey' => $key];
        $selection = $this->postJson($this->reservationPath($f), $requestBody)
            ->assertStatus(202)->assertJsonPath('state', 'pending')->assertJsonPath('revision', 4)
            ->assertJsonPath('selectedRoute.start', $peer['routes'][0]['start']);
        $id = $selection->json('commandId');
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming', ['mode' => 'blocked', 'state' => 'pending']);
        $this->assertNotEmpty($id);
        $this->assertStringNotContainsString('should-not-leak', $selection->getContent());

        $row = DB::table('sto_reservation_outbox')->where('command_id', $id)->first();
        $this->assertSame('hold', $row->action);
        $this->assertSame('pending', $row->status);
        $payload = json_decode($row->payload, true);
        $this->assertSame(4, $payload['revision']);
        $this->assertSame((string) $f['type']->id, $payload['availability']['operations'][0]['workTypeId']);
        $this->assertSame('post-1', $payload['route']['segments'][0]['workplaceId']);
        $this->assertArrayNotHasKey('selectionKey', $payload['route']);
        $this->assertStringNotContainsString('should-not-leak', $row->payload);
        Http::assertSentCount(2); // preview + refreshed preview, no reservation write

        $repair = $f['repair']->refresh();
        $this->assertSame(4, $repair->revision);
        $this->assertSame(1, $repair->stage->value);
        $this->assertSame(CarbonImmutable::parse($peer['routes'][0]['start'])->setTimezone((string) config('sto.service_timezone'))->format('Y-m-d\TH:i'), $repair->data['slot']);
        $this->assertSame('', $repair->data['stationSlot']);
        $status = $this->getJson($this->reservationPath($f))->assertOk()
            ->assertJsonPath('state', 'pending')->assertJsonPath('route', null)
            ->assertJsonPath('command.id', $id)->assertJsonPath('enabled', true);
        $this->assertStringContainsString('no-store', (string) $status->headers->get('Cache-Control'));
        $this->assertStringNotContainsString(str_repeat('z', 43), $status->getContent());
        $this->postJson($this->reservationPath($f), $requestBody)
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_STALE_PREVIEW');
        Http::assertSentCount(2);

        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'held')
            ->assertJsonPath('remoteState', 'HELD')->assertJsonPath('remoteRevision', 4)
            ->assertJsonPath('route.start', $peer['routes'][0]['start']);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming', ['mode' => 'select', 'state' => 'held', 'needsSelection' => false]);
        app(StoReservationOutbox::class)->assertTransitionReady($repair, RepairStage::StationApproval);
        // Actual route end, not the legacy norm-hour approximation.
        app(RepairRequestService::class)->recalculatePlannedCompletion($repair);
        $this->assertSame(CarbonImmutable::parse($peer['routes'][0]['end'])->getTimestamp(), $repair->planned_completion_at->getTimestamp());
        $this->assertSame(1, $repair->refresh()->stage->value);
        Http::assertSentCount(3);

        config(['sto_integration.reservation_flow' => false, 'sto_integration.reservation_worker' => false]);
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'held')->assertJsonPath('enabled', false);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming', ['mode' => 'blocked', 'state' => 'held']);
    }

    public function test_disabled_selection_and_connected_forward_gate_do_not_silently_fall_back(): void
    {
        $f = $this->fixture();
        $g = $this->fixture(false);
        Sanctum::actingAs($f['manager']);
        Http::fake();
        config(['sto_integration.reservation_flow' => false, 'sto_integration.reservation_worker' => false]);
        $input = $f['payload'] + ['selectionKey' => str_repeat('a', 64)];
        $this->postJson($this->reservationPath($f), $input)->assertStatus(503)
            ->assertJsonPath('error.code', 'STO_RESERVATION_FLOW_DISABLED');
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'none')->assertJsonPath('enabled', false);
        app(StoReservationOutbox::class)->assertTransitionReady($f['repair'], RepairStage::StationApproval);
        config(['sto_integration.reservation_flow' => true]);
        $this->postJson($this->reservationPath($f), $input)->assertStatus(503);
        try {
            app(StoReservationOutbox::class)->assertTransitionReady($f['repair'], RepairStage::StationApproval);
            $this->fail('Connected request advanced without a hold');
        } catch (ApiException $error) {
            $this->assertSame('STO_RESERVATION_TRANSITION_REQUIRED', $error->errorCode);
        }
        app(StoReservationOutbox::class)->assertTransitionReady($g['repair'], RepairStage::StationApproval);
        $this->assertSame(0, DB::table('sto_reservation_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_stage_one_ui_mode_keeps_legacy_and_limits_projection_to_authorized_manager(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture(false);
        $url = '/api/requests/'.$f['repair']->uuid;
        Sanctum::actingAs($f['manager']);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming', ['mode' => 'legacy', 'state' => 'none']);
        Sanctum::actingAs($f['customer']);
        $this->getJson($url)->assertOk()->assertJsonPath('request.stoStageOneTiming', null);
    }

    public function test_selection_and_status_are_manager_and_tenant_scoped(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $g = $this->fixture();
        $input = $f['payload'] + ['selectionKey' => str_repeat('a', 64)];
        Http::fake();
        Sanctum::actingAs($f['customer']);
        $this->postJson($this->reservationPath($f), $input)->assertForbidden();
        $this->getJson($this->reservationPath($f))->assertForbidden();
        Sanctum::actingAs($g['manager']);
        $this->postJson($this->reservationPath($f), $input)->assertNotFound();
        $this->getJson($this->reservationPath($f))->assertNotFound();
        $f['manager']->forceFill(['access_rights' => ['requests.view']])->save();
        Sanctum::actingAs($f['manager']);
        $this->postJson($this->reservationPath($f), $input)->assertForbidden();
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'none');
        $this->assertSame(0, DB::table('sto_reservation_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_option_changed_on_refreshed_preview_or_unknown_fields_cannot_enqueue(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $peer = $this->response($f);
        $changed = $peer;
        $changed['routes'][0]['segments'][0]['workplaceId'] = 'another-post';
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => Http::sequence()->push($peer)->push($changed)]);
        $key = $this->option($f);
        $input = $f['payload'] + ['selectionKey' => $key];
        $this->postJson($this->reservationPath($f), $input + ['stationId' => $f['station']->uuid])->assertUnprocessable();
        $this->postJson($this->reservationPath($f), $input)->assertStatus(409)->assertJsonPath('error.code', 'STO_SELECTION_CHANGED');
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertSame(0, DB::table('sto_reservation_outbox')->count());
        Http::assertSentCount(2);
    }

    public function test_work_change_during_selection_preview_requires_refresh_without_creating_command(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $calls = 0;
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => function () use ($f, &$calls) {
            if (++$calls === 2) {
                $f['line']->forceFill(['quantity' => '3'])->save();
            }
            return Http::response($this->response($f));
        }]);
        $key = $this->option($f);
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_STALE_PREVIEW');
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertSame(0, DB::table('sto_reservation_outbox')->count());
        Http::assertSentCount(2);
    }

    public function test_manager_rebook_selection_keeps_prior_verified_route_while_new_command_is_pending(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $first = $this->response($f);
        $changed = $first;
        $newStart = CarbonImmutable::parse($first['routes'][0]['start'])->addHour()->format('Y-m-d\TH:i:s.v\Z');
        $newEnd = CarbonImmutable::parse($newStart)->addMinutes(45)->format('Y-m-d\TH:i:s.v\Z');
        $changed['routes'][0]['start'] = $changed['routes'][0]['segments'][0]['start'] = $newStart;
        $changed['routes'][0]['end'] = $changed['routes'][0]['segments'][0]['end'] = $newEnd;
        $calls = 0;
        Sanctum::actingAs($f['manager']);
        Http::fake([
            self::PEER => function () use ($first, $changed, &$calls) {
                return Http::response(++$calls <= 2 ? $first : $changed);
            },
            self::RESERVATIONS.'*' => function (ClientRequest $request) use ($f) {
                $body = $request->data();
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1',
                    'revision' => $body['revision'], 'state' => 'HELD', 'route' => $body['route'],
                ]);
            },
        ]);
        $key = $this->option($f);
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])->assertStatus(202);
        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        // A later configuration change must not rewrite a live hold.
        config(['sto_integration.technology_rules_json' => json_encode(
            (object) [$f['tenant']->id => (object) []], JSON_THROW_ON_ERROR)]);
        $f['payload']['revision'] = 4;
        $key = $this->option($f);
        $next = $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])
            ->assertStatus(202)->assertJsonPath('revision', 5)->assertJsonPath('selectedRoute.start', $newStart);
        $row = DB::table('sto_reservation_outbox')->where('command_id', $next->json('commandId'))->first();
        $this->assertSame('rebook', $row->action);
        $this->assertSame('hold-1', $row->reservation_id);
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'pending')
            ->assertJsonPath('remoteState', 'HELD')->assertJsonPath('route.start', $first['routes'][0]['start']);
        $this->assertSame(1, DB::table('sto_request_reservations')->where('repair_request_id', $f['repair']->id)->count());
        $previewCount = count(Http::recorded());
        $this->postJson($this->path($f), array_replace($f['payload'], ['revision' => 5]))
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_RESERVATION_PENDING_OR_REVIEW');
        Http::assertSentCount($previewCount); // never exclude a reservation while it is being moved
        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'held')->assertJsonPath('route.start', $newStart);
        Http::assertSent(fn (ClientRequest $r) => $r->url() === self::PEER
            && ($r->data()['replacement'] ?? null) === [
                'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1', 'revision' => 4,
            ]);
        Http::assertSent(fn (ClientRequest $r) => $r->url() === self::RESERVATIONS.'/hold-1/rebook'
            && !array_key_exists('replacement', $r->data()['availability']));
        $this->assertArrayNotHasKey('replacement', json_decode($row->payload, true)['availability']);
        $this->assertSame(1, $f['repair']->refresh()->stage->value);
    }

    public function test_changed_operation_plan_does_not_consume_revision_or_release_old_hold(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $first = $this->response($f);
        $changed = $first;
        $changed['routes'][0]['segments'][0]['durationMinutes'] = 46;
        $changed['routes'][0]['segments'][0]['reservedMinutes'] = 60;
        $changedEnd = CarbonImmutable::parse($changed['routes'][0]['start'])->addHour()->format('Y-m-d\TH:i:s.v\Z');
        $changed['routes'][0]['end'] = $changed['routes'][0]['segments'][0]['end'] = $changedEnd;
        $calls = 0;
        Sanctum::actingAs($f['manager']);
        Http::fake([
            self::PEER => function () use ($first, $changed, &$calls) {
                return Http::response(++$calls <= 2 ? $first : $changed);
            },
            self::RESERVATIONS => function (ClientRequest $request) use ($f) {
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1',
                    'revision' => $request->data()['revision'], 'state' => 'HELD', 'route' => $request->data()['route'],
                ]);
            },
        ]);
        $key = $this->option($f);
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])->assertStatus(202);
        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        $f['payload']['revision'] = 4;
        $f['payload']['operations'][0]['durationMinutes'] = 46;
        $this->postJson($this->path($f), $f['payload'])
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_RESERVATION_OPERATION_SET_CHANGED');
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_RESERVATION_OPERATION_SET_CHANGED');
        $this->assertSame(4, $f['repair']->refresh()->revision);
        $this->getJson($this->reservationPath($f))->assertOk()->assertJsonPath('state', 'held')
            ->assertJsonPath('remoteRevision', 4)->assertJsonPath('route.end', $first['routes'][0]['end']);
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->count());
        Http::assertSentCount(3); // rejected before either replacement preview or selection HTTP
    }

    /** Start with a real verified hold and provide a different, overlapping
     * advisory route only when ARH derives its replacement reference. */
    private function heldFixture(?string $replacementError = null): array
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $first = $this->response($f);
        $changed = $first;
        $newStart = CarbonImmutable::parse($first['routes'][0]['start'])->addMinutes(15)->format('Y-m-d\TH:i:s.v\Z');
        $newEnd = CarbonImmutable::parse($newStart)->addMinutes(45)->format('Y-m-d\TH:i:s.v\Z');
        $changed['routes'][0]['start'] = $changed['routes'][0]['segments'][0]['start'] = $newStart;
        $changed['routes'][0]['end'] = $changed['routes'][0]['segments'][0]['end'] = $newEnd;
        Http::fake([
            self::PEER => function (ClientRequest $r) use ($first, $changed, $replacementError) {
                if (isset($r->data()['replacement'])) {
                    return $replacementError === null ? Http::response($changed)
                        : Http::response(['error' => $replacementError, 'secret' => 'never-expose'], 409);
                }
                return Http::response($first);
            },
            self::RESERVATIONS => function (ClientRequest $r) use ($f) {
                return Http::response([
                    'version' => 1, 'connectionId' => $f['connection']->connection_id,
                    'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1',
                    'revision' => $r->data()['revision'], 'state' => 'HELD', 'route' => $r->data()['route'],
                ]);
            },
        ]);
        Sanctum::actingAs($f['manager']);
        $key = $this->option($f);
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])->assertStatus(202);
        $this->assertSame(1, app(StoReservationOutbox::class)->deliverDue());
        $f['repair']->refresh();
        return $f;
    }

    public function test_stage_owner_can_preview_own_held_route_using_saved_operations_and_remote_revision(): void
    {
        $f = $this->heldFixture();
        $oldSlot = $f['repair']->data['slot'];
        $input = $f['payload'];
        unset($input['operations']);
        // Normal ARH approvals advance local revisions but need not issue
        // new peer commands. All three owners must use remote revision 4.
        foreach ([[1, 'manager'], [2, 'stationUser'], [3, 'customer']] as [$stage, $owner]) {
            $input['revision'] = 6 + $stage;
            $f['repair']->forceFill([
                'stage' => $stage, 'revision' => $input['revision'],
                'data' => array_replace($f['repair']->data, ['stationSlot' => $oldSlot]),
            ])->save();
            Sanctum::actingAs($f[$owner]);
            $result = $this->postJson($this->path($f), $input)->assertOk()
                ->assertJsonPath('state', 'connected')->assertJsonPath('revision', $input['revision']);
            $this->assertSame(CarbonImmutable::parse($input['from'])->addMinutes(15)->format('Y-m-d\TH:i:s.v\Z'),
                $result->json('routes.0.start'));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $result->json('routes.0.selectionKey'));
            $this->assertStringNotContainsString('hold-1', $result->getContent());
            $this->assertStringNotContainsString(str_repeat('z', 43), $result->getContent());
            if ($stage !== 1) {
                // A preview alone cannot bypass the actual decision flow.
                $this->postJson($this->reservationPath($f), $input + ['selectionKey' => $result->json('routes.0.selectionKey')])
                    ->assertForbidden();
            }
        }
        $this->assertSame(9, $f['repair']->refresh()->revision);
        $this->assertSame(3, $f['repair']->stage->value);
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->count());
        $this->assertSame(4, (int) DB::table('sto_request_reservations')->where('repair_request_id', $f['repair']->id)->value('remote_revision'));
        Http::assertSentCount(6);
        $calls = Http::recorded(fn (ClientRequest $r) => $r->url() === self::PEER && isset($r->data()['replacement']));
        $this->assertCount(3, $calls);
        foreach ($calls as [$request]) {
            $this->assertSame([
                'requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1', 'revision' => 4,
            ], $request->data()['replacement']);
            $this->assertSame($f['line']->uuid, $request->data()['operations'][0]['operationId']);
            $this->assertSame(31, $request->data()['operations'][0]['durationMinutes']);
        }
    }

    public function test_replacement_is_never_browser_controlled_and_only_current_assigned_station_may_preview(): void
    {
        $f = $this->heldFixture();
        $f['repair']->forceFill(['stage' => 2, 'revision' => 6])->save();
        $input = array_replace($f['payload'], ['revision' => 6]);
        $otherOrg = Organization::query()->create(['tenant_id' => $f['tenant']->id, 'kind' => 'station', 'name' => 'Other STO']);
        $other = User::factory()->station()->create(['organization_id' => $otherOrg->id]);
        // Former station's author can still resolve the request but cannot
        // ask the currently assigned station to exclude its reservation.
        $f['repair']->forceFill(['created_by' => $other->id])->save();
        Sanctum::actingAs($other);
        $this->postJson($this->path($f), $input)->assertForbidden();
        Sanctum::actingAs($f['customer']);
        $this->postJson($this->path($f), $input)->assertForbidden();
        Sanctum::actingAs($f['manager']);
        $this->postJson($this->path($f), $input)->assertStatus(409);
        Sanctum::actingAs($f['stationUser']);
        $this->postJson($this->path($f), $input + [
            'replacement' => ['requestId' => $f['repair']->uuid, 'reservationId' => 'hold-1', 'revision' => 4],
        ])->assertUnprocessable();
        $this->postJson($this->path($f), $input)->assertOk();
        Http::assertSentCount(4); // original hold and one authorized replacement preview
    }

    public function test_stage_two_cannot_preview_replacement_without_verified_hold(): void
    {
        $f = $this->fixture();
        $f['repair']->forceFill(['stage' => 2])->save();
        Sanctum::actingAs($f['stationUser']);
        Http::fake();
        $this->postJson($this->path($f), $f['payload'])->assertStatus(409)
            ->assertJsonPath('error.code', 'STO_RESERVATION_REQUIRED');
        Http::assertNothingSent();
    }

    public function test_changed_peer_reservation_requires_reconciliation_without_mutation(): void
    {
        $f = $this->heldFixture('replacement_unavailable');
        $input = array_replace($f['payload'], ['revision' => 4]);
        $result = $this->postJson($this->path($f), $input)->assertStatus(409)
            ->assertJsonPath('error.code', 'STO_RESERVATION_RECONCILIATION_REQUIRED');
        $this->assertStringNotContainsString('never-expose', $result->getContent());
        $this->assertSame(4, $f['repair']->refresh()->revision);
        $this->assertSame(1, DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->count());
        Http::assertSentCount(4);
    }
    public function test_configured_technology_rules_derive_dependencies_and_bind_preview_key_to_plan(): void
    {
        $this->enableReservationFlow();
        $f = $this->fixture();
        $secondType = WorkType::query()->create([
            'tenant_id' => $f['tenant']->id, 'name' => 'Second work', 'code' => 'LG-00002',
            'active' => true, 'group_code' => 'LG', 'group_name' => 'Двигатель',
        ]);
        $second = RequestWork::query()->create([
            'repair_request_id' => $f['repair']->id, 'name' => 'Second work',
            'work_type_id' => $secondType->id, 'quantity' => '1', 'norm_hours' => '0.510',
        ]);
        $configured = fn (array $after) => config(['sto_integration.technology_rules_json' => json_encode(
            (object) [$f['tenant']->id => ['LG-00001' => [], 'LG-00002' => $after]], JSON_THROW_ON_ERROR)]);
        $configured(['LG-00001']);
        $f['payload']['operations'][] = ['operationId' => $second->uuid, 'durationMinutes' => 31, 'dependsOn' => []];
        $peer = $this->response($f);
        $segment = $peer['routes'][0]['segments'][0];
        $end = (new \DateTimeImmutable($segment['end']))->modify('+45 minutes')->format('Y-m-d\TH:i:s.v\Z');
        $peer['routes'][0]['end'] = $end;
        $peer['routes'][0]['segments'][] = array_replace($segment, [
            'operationId' => $second->uuid, 'workplaceId' => 'post-2', 'start' => $segment['end'], 'end' => $end,
        ]);
        Sanctum::actingAs($f['manager']);
        Http::fake([self::PEER => Http::response($peer)]);
        $this->getJson('/api/requests/'.$f['repair']->uuid)->assertOk()
            ->assertJsonPath('request.stoStageOneTiming.planningMode', 'configured');
        $key = $this->option($f);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['operations'][1]['dependsOn'] === [$f['line']->uuid]
            && $request->data()['operations'][1]['durationMinutes'] === 31);
        $forged = $f['payload'];
        $forged['operations'][0]['dependsOn'] = [$second->uuid];
        $this->postJson($this->path($f), $forged)->assertUnprocessable()
            ->assertJsonPath('error.code', 'STO_TECH_DEPENDENCIES_CHANGED');
        // Same route and times, but a different dependency graph: an old
        // preview must not authorize the newly configured plan.
        $configured([]);
        $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $key])
            ->assertStatus(409)->assertJsonPath('error.code', 'STO_SELECTION_CHANGED');
        $this->assertSame(3, $f['repair']->refresh()->revision);
        $this->assertFalse(DB::table('sto_reservation_outbox')->where('repair_request_id', $f['repair']->id)->exists());
        Http::assertSentCount(2);
        $configured(['LG-00001']);
        $fresh = $this->option($f);
        $queued = $this->postJson($this->reservationPath($f), $f['payload'] + ['selectionKey' => $fresh])->assertStatus(202);
        $row = DB::table('sto_reservation_outbox')->where('command_id', $queued->json('commandId'))->first();
        $this->assertSame([$f['line']->uuid], json_decode($row->payload, true)['availability']['operations'][1]['dependsOn']);
        Http::assertSentCount(4);
    }

    public function test_configured_missing_or_cyclic_rules_fail_before_peer_call(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        Http::fake();
        config(['sto_integration.technology_rules_json' => json_encode((object) [$f['tenant']->id => (object) []], JSON_THROW_ON_ERROR)]);
        $this->postJson($this->path($f), $f['payload'])->assertUnprocessable()
            ->assertJsonPath('error.code', 'STO_TECH_RULES_MISSING');
        config(['sto_integration.technology_rules_json' => json_encode((object) [
            $f['tenant']->id => ['LG-00001' => ['LG-00002'], 'LG-00002' => ['LG-00001']],
        ], JSON_THROW_ON_ERROR)]);
        $this->postJson($this->path($f), $f['payload'])->assertUnprocessable()
            ->assertJsonPath('error.code', 'STO_TECH_RULES_INVALID');
        Http::assertNothingSent();
    }

    public function test_technology_rules_are_tenant_scoped_and_transitive(): void
    {
        $f = $this->fixture();
        $g = $this->fixture();
        config(['sto_integration.technology_rules_json' => json_encode((object) [
            $f['tenant']->id => ['LG-00001' => [], 'LG-00002' => ['LG-00001'], 'LG-00003' => ['LG-00002']],
        ], JSON_THROW_ON_ERROR)]);
        $lines = ['first' => 'LG-00001', 'third' => 'LG-00003', 'another' => 'LG-00001'];
        $this->assertSame(['first' => [], 'third' => ['first', 'another'], 'another' => []],
            \App\Services\StoTechnologyRules::dependencies($f['tenant']->id, $lines));
        $this->assertNull(\App\Services\StoTechnologyRules::dependencies($g['tenant']->id, $lines));
    }


}
