<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\RepairRequest;
use App\Models\RequestWork;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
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
            'work_type_id' => $type->id, 'quantity' => '2', 'norm_hours' => '8',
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
        return compact('tenant', 'manager', 'customer', 'station', 'repair', 'type', 'line', 'connection', 'payload');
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

    public function test_archived_catalog_and_missing_explicit_duration_fail_before_http(): void
    {
        $f = $this->fixture();
        Sanctum::actingAs($f['manager']);
        Http::fake();
        $missing = $f['payload'];
        unset($missing['operations']);
        $this->postJson($this->path($f), $missing)->assertUnprocessable()->assertJsonPath('error.code', 'STO_WORK_LINES_REQUIRED');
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
}
