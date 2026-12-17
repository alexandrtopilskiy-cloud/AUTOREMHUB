<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Organization;
use App\Models\StoIntegration;
use App\Models\Tenant;
use App\Services\StoIntegrationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StoRevocationServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function connection(string $token): StoIntegration
    {
        $tenant = Tenant::query()->create(['name' => 'Test tenant']);
        $org = Organization::query()->create([
            'tenant_id' => $tenant->id, 'kind' => 'station', 'name' => 'Test STO',
        ]);
        $row = new StoIntegration();
        $row->forceFill([
            'tenant_id' => $tenant->id, 'organization_id' => $org->id,
            'connection_id' => (string) Str::uuid(),
            'incoming_token_hash' => hash('sha256', $token),
            'outgoing_token' => str_repeat('z', 43), 'active' => true,
        ])->save();
        return $row;
    }

    public function test_remote_revocation_is_terminal_and_idempotent(): void
    {
        $token = str_repeat('a', 43);
        $row = $this->connection($token);
        $service = app(StoIntegrationService::class);
        $this->assertNotNull($service->authenticate($token));
        $this->assertSame(['connectionId' => $row->connection_id, 'state' => 'revoked'],
            $service->receiveRevocation($row->connection_id, $token));
        $first = $row->refresh()->revoked_at;
        $this->assertNotNull($first);
        $this->assertFalse($row->active);
        $this->travel(1)->minutes();
        $service->receiveRevocation($row->connection_id, $token);
        $this->assertEquals($first, $row->refresh()->revoked_at);
        $this->assertNull($service->authenticate($token));
        $this->assertDatabaseMissing('sto_revocation_outbox', ['connection_id' => $row->connection_id]);
    }

    public function test_wrong_connection_token_does_not_revoke_other_tenant(): void
    {
        $a = $this->connection(str_repeat('a', 43));
        $b = $this->connection(str_repeat('b', 43));
        $service = app(StoIntegrationService::class);
        $this->assertNull($service->receiveRevocation($b->connection_id, str_repeat('a', 43)));
        $this->assertTrue($b->refresh()->active);
        $service->receiveRevocation($a->connection_id, str_repeat('a', 43));
        $this->assertTrue($b->refresh()->active);
    }

    public function test_local_revocation_creates_one_outbox_event(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $user = \App\Models\User::query()->create([
            'organization_id' => $row->organization_id,
            'login' => 'station-'.Str::random(10),
            'display_name' => 'Station',
            'role' => 'station',
            'password' => 'test-password-long',
            'active' => true,
        ]);
        $user->forceFill(['access_rights' => ['requests.view']])->save();
        $service = app(StoIntegrationService::class);
        $service->revoke($user);
        $first = $row->refresh()->revoked_at;
        $this->assertNotNull($first);
        $this->assertFalse($row->active);
        $this->travel(1)->minutes();
        $service->revoke($user);
        $this->assertEquals($first, $row->refresh()->revoked_at);
        $this->assertSame(1, DB::table('sto_revocation_outbox')
            ->where('connection_id', $row->connection_id)->count());
    }

    public function test_settings_status_and_revocation_are_scoped_to_organization(): void
    {
        $a = $this->connection(str_repeat('a', 43));
        $b = $this->connection(str_repeat('b', 43));
        $user = \App\Models\User::query()->create([
            'organization_id' => $a->organization_id,
            'login' => 'station-'.Str::random(10),
            'display_name' => 'Station',
            'role' => 'station',
            'password' => 'test-password-long',
            'active' => true,
            'access_rights' => ['requests.view'],
        ]);
        $service = app(StoIntegrationService::class);
        $this->assertSame($a->connection_id, $service->current($user)['connectionId']);
        $this->assertSame('pending', $service->revoke($user)['revocationSync']);
        $this->assertTrue($b->refresh()->active);
        $this->assertDatabaseMissing('sto_revocation_outbox', ['connection_id' => $b->connection_id]);
        DB::table('sto_revocation_outbox')->where('connection_id', $a->connection_id)->update(['failed_at' => now()]);
        $this->assertSame('failed', $service->current($user)['revocationSync']);
        DB::table('sto_revocation_outbox')->where('connection_id', $a->connection_id)->update(['failed_at' => null, 'delivered_at' => now()]);
        $this->assertSame('delivered', $service->current($user)['revocationSync']);
    }

    public function test_settings_actions_reject_inactive_station_user(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $user = \App\Models\User::query()->create([
            'organization_id' => $row->organization_id,
            'login' => 'station-'.Str::random(10),
            'display_name' => 'Station',
            'role' => 'station',
            'password' => 'test-password-long',
            'active' => true,
            'access_rights' => ['requests.view'],
        ]);
        $service = app(StoIntegrationService::class);
        $this->assertSame($row->connection_id, $service->current($user)['connectionId']);
        $user->forceFill(['active' => false])->save();
        Http::fake();
        foreach (['current', 'check', 'revoke', 'connect', 'cancel'] as $action) {
            try {
                $action === 'connect' ? $service->connect($user, str_repeat('b', 43)) : $service->$action($user);
                $this->fail('Unauthorized action: '.$action);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        Http::assertNothingSent();
        $this->assertTrue($row->refresh()->active);
    }

    public function test_live_check_requires_matching_peer_and_preserves_local_state(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $user = \App\Models\User::query()->create([
            'organization_id' => $row->organization_id,
            'login' => 'station-'.Str::random(10),
            'display_name' => 'Station',
            'role' => 'station',
            'password' => 'test-password-long',
            'active' => true,
        ]);
        $user->forceFill(['access_rights' => ['requests.view']])->save();
        Http::preventStrayRequests();
        Http::fake(['https://sto.autoremhub.ru/*' => Http::sequence()
            ->push(['connectionId' => $row->connection_id, 'active' => true])
            ->push(['connectionId' => (string) Str::uuid(), 'active' => true])
            ->push([], 503)]);
        $service = app(StoIntegrationService::class);
        $this->assertTrue($service->check($user)['reachable']);
        $this->assertFalse($service->check($user)['reachable']);
        $this->assertFalse($service->check($user)['reachable']);
        $this->assertTrue($row->refresh()->active);
        $row->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->assertFalse($service->check($user)['reachable']);
        Http::assertSentCount(3);
    }

    public function test_delivery_retries_and_requires_matching_acknowledgement(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $row->forceFill(['active' => false, 'revoked_at' => now()])->save();
        DB::table('sto_revocation_outbox')->insert([
            'connection_id' => $row->connection_id, 'next_attempt_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://sto.autoremhub.ru/*' => Http::sequence()
            ->push(['error' => 'unavailable'], 503)
            ->push(['connectionId' => (string) Str::uuid(), 'state' => 'revoked'], 200)
            ->push(['connectionId' => $row->connection_id, 'state' => 'revoked'], 200)]);
        $query = fn () => DB::table('sto_revocation_outbox')->where('connection_id', $row->connection_id);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $query()->update(['next_attempt_at' => now()]);
            $this->artisan('sto:deliver-revocations')->assertSuccessful();
            $event = $query()->first();
            $this->assertSame($attempt, (int) $event->attempts);
            if ($attempt < 3) $this->assertNull($event->delivered_at);
        }
        $this->assertNotNull($query()->first()->delivered_at);
    }
    public function test_cancellation_retries_and_requires_exact_acknowledgement(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $other = $this->connection(str_repeat('b', 43));
        $row->forceFill(['active' => false, 'outgoing_token' => null])->save();
        $user = \App\Models\User::query()->create([
            'organization_id' => $row->organization_id, 'login' => 'station-'.Str::random(10),
            'display_name' => 'Station', 'role' => 'station', 'password' => 'test-password-long', 'active' => true,
        ]);
        $user->forceFill(['access_rights' => ['requests.view']])->save();
        config(['sto_integration.bootstrap_token' => str_repeat('s', 64)]);
        $ack = ['connectionId' => $row->connection_id, 'remoteOrganizationId' => (string) $row->organization_id, 'state' => 'cancelled'];
        Http::preventStrayRequests();
        Http::fake(['https://sto.autoremhub.ru/*' => Http::sequence()->push([], 503)
            ->push(array_merge($ack, ['remoteOrganizationId' => '0']))
            ->push(array_merge($ack, ['state' => 'registered']))
            ->push($ack)]);
        $service = app(StoIntegrationService::class);
        for ($i = 0; $i < 2; $i++) {
            try {
                $service->cancel($user);
                $this->fail('Invalid acknowledgement accepted');
            } catch (\RuntimeException $e) {
                $this->assertSame('cancelling', $service->current($user)['state']);
            }
        }
        $this->assertSame('pending', $service->cancel($user)['state']);
        $this->assertSame('unconnected', $service->cancel($user)['state']);
        $this->assertDatabaseMissing('sto_integrations', ['id' => $row->id]);
        $this->assertTrue($other->refresh()->active);
        Http::assertSentCount(4);
    }
    public function test_cancellation_rejects_active_revoked_and_exchanged_connections(): void
    {
        $row = $this->connection(str_repeat('a', 43));
        $user = \App\Models\User::query()->create([
            'organization_id' => $row->organization_id, 'login' => 'station-'.Str::random(10),
            'display_name' => 'Station', 'role' => 'station', 'password' => 'test-password-long', 'active' => true,
        ]);
        $user->forceFill(['access_rights' => ['requests.view']])->save();
        Http::fake();
        $service = app(StoIntegrationService::class);
        foreach ([
            ['active' => true, 'revoked_at' => null, 'outgoing_token' => str_repeat('z', 43)],
            ['active' => false, 'revoked_at' => null, 'outgoing_token' => str_repeat('z', 43)],
            ['active' => false, 'revoked_at' => now(), 'outgoing_token' => null],
        ] as $state) {
            $row->forceFill($state)->save();
            $this->assertFalse($service->current($user)['canCancel']);
            try {
                $service->cancel($user);
                $this->fail('Protected connection was cancelled');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            $this->assertNull($row->refresh()->cancelling_at);
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('sto_integrations', ['id' => $row->id]);
    }
    public function test_ping_route_authenticates_through_real_middleware(): void
    {
        $token = str_repeat('a', 43);
        $row = $this->connection($token);
        $url = '/api/integrations/v1/ping';
        $this->getJson($url)->assertUnauthorized();
        $this->getJson($url, ['Authorization' => 'Bearer '.str_repeat('b', 43)])->assertUnauthorized();
        $this->getJson($url, ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('connectionId', $row->connection_id)
            ->assertJsonPath('active', true);
        $row->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->getJson($url, ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_work_catalog_is_authenticated_and_tenant_scoped(): void
    {
        $token = str_repeat('a', 43);
        $a = $this->connection($token);
        $b = $this->connection(str_repeat('b', 43));
        $create = fn ($row, $name, $active = true, $archived = null) =>
            \App\Models\WorkType::query()->create([
                'tenant_id' => $row->tenant_id, 'name' => $name,
                'active' => $active, 'archived_at' => $archived,
                'group_name' => 'Прочее',
            ]);
        $visible = $create($a, 'Visible');
        $create($a, 'Inactive', false);
        $create($a, 'Archived', true, now());
        $create($b, 'Foreign');
        $url = '/api/integrations/v1/catalog/work-types';
        $this->getJson($url)->assertUnauthorized();
        $this->getJson($url, ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', (string) $visible->id)
            ->assertJsonPath('items.0.name', 'Visible')
            ->assertJsonPath('nextCursor', null);
        $this->getJson($url.'?after='.$visible->id, ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonCount(0, 'items');
        $a->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->getJson($url, ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_work_groups_are_distinct_pairs_and_work_types_can_be_filtered(): void
    {
        $token = str_repeat('a', 43);
        $a = $this->connection($token);
        $b = $this->connection(str_repeat('b', 43));
        $create = fn ($row, $code, $group, $active = true, $archived = null) =>
            \App\Models\WorkType::query()->create([
                'tenant_id' => $row->tenant_id, 'name' => $code, 'code' => $code,
                'group_code' => substr($code, 0, 2), 'group_name' => $group,
                'active' => $active, 'archived_at' => $archived,
            ]);
        $first = $create($a, 'LG-00001', 'Кузов');
        $second = $create($a, 'LG-00002', 'Кузов');
        $create($a, 'LG-00003', 'Двигатель');
        $create($a, 'LG-00004', 'Шиномонтаж', false);
        $create($a, 'LG-00005', 'Салон', true, now());
        $create($b, 'LG-00001', 'Электрика');
        $headers = ['Authorization' => 'Bearer '.$token];
        $groups = '/api/integrations/v1/catalog/work-groups';
        $this->getJson($groups)->assertUnauthorized();
        $response = $this->getJson($groups, $headers)->assertOk()->assertJsonCount(2, 'items');
        $response->assertJsonFragment(['groupCode' => 'LG', 'groupName' => 'Кузов'])
            ->assertJsonFragment(['groupCode' => 'LG', 'groupName' => 'Двигатель']);
        $works = '/api/integrations/v1/catalog/work-types';
        $filter = http_build_query(['groupCode' => 'LG', 'groupName' => 'Кузов']);
        $this->getJson($works.'?'.$filter, $headers)
            ->assertOk()->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', (string) $first->id)
            ->assertJsonPath('items.1.id', (string) $second->id);
        $this->getJson($works.'?groupCode=LG', $headers)->assertUnprocessable();
        $this->getJson($works.'?'.$filter.'&after='.$first->id, $headers)
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', (string) $second->id);
        $a->forceFill(['active' => false, 'revoked_at' => now()])->save();
        $this->getJson($groups, $headers)->assertUnauthorized();
    }
}
