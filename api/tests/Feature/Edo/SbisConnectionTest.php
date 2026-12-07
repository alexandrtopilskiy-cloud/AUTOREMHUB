<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Enums\Edo\EdoDocumentStatus;
use App\Enums\Edo\EdoProvider;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Edo\Drivers\Sbis\SbisDocumentWorkflow;
use App\Services\Edo\EdoDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SbisConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['edo.default' => 'sbis', 'edo.mock' => false, 'edo.signing' => 'cryptopro']);
        Http::preventStrayRequests();
    }

    public function testConnectRequiresOnlyLoginAndPasswordAndEncryptsPassword(): void
    {
        [$organization, $user] = $this->participant(connected: false);
        Http::fake(fn () => Http::response(['jsonrpc' => '2.0', 'result' => 'sbis-session']));

        $this->actingAs($user)->postJson('/api/edo/connect', [
            'login' => ' sbis-user ',
            'password' => 'sbis-password',
        ])->assertOk();

        $organization->refresh();
        $this->assertNull($organization->edo_edi_code);
        $this->assertSame('sbis-password', $organization->edo_refresh_token);
        $this->assertNotSame('sbis-password', $organization->getRawOriginal('edo_refresh_token'));
        $this->assertTrue($organization->isRegisteredInEdo());
        $this->assertTrue(app(EdoDispatcher::class)->isConnected($organization));
        Http::assertSent(fn (HttpRequest $request) => $request['method'] === 'СБИС.Аутентифицировать'
            && $request['params']['Логин'] === 'sbis-user'
            && $request['params']['Пароль'] === 'sbis-password');

        $this->actingAs($user->fresh())->getJson('/api/edo/settings')
            ->assertOk()->assertJsonPath('settings.connected', true)
            ->assertJsonPath('settings.ediCode', null)
            ->assertJsonMissingPath('settings.password');
    }

    public function testDisconnectedOrganizationDoesNotSeeStoredDocuments(): void
    {
        [$organization, $user] = $this->participant(connected: false);
        $document = $this->document($organization);

        $this->actingAs($user)->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(0, 'documents')
            ->assertJsonPath('connection.provider', 'sbis')
            ->assertJsonPath('connection.connected', false);
        $this->getJson('/api/edo/documents/' . $document->uuid)->assertNotFound();
        Http::assertNothingSent();
    }

    public function testLoginWithoutPasswordIsNotAConnectedSbisAccount(): void
    {
        [$organization, $user] = $this->participant();
        $organization->forceFill(['edo_refresh_token' => null])->save();
        $this->document($organization);

        $this->actingAs($user)->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(0, 'documents')
            ->assertJsonPath('connection.connected', false);
        $this->assertFalse($organization->isRegisteredInEdo());
    }

    public function testRegistryIsScopedToProviderTenantAndOrganization(): void
    {
        [$organization, $user] = $this->participant();
        $visible = $this->document($organization);
        $this->document($organization, ['provider' => EdoProvider::Diadoc]);
        [$other] = $this->participant($organization->tenant);
        $this->document($other);
        [$foreign] = $this->participant();
        $this->document($foreign);
        $this->document($organization, ['external_id' => null]);
        $this->document($organization, ['external_id' => '']);
        $this->document($organization, ['meta' => ['mock' => true]]);

        $this->actingAs($user)->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.id', $visible->uuid)
            ->assertJsonPath('connection.connected', true);
    }

    public function testProviderSwitchHidesDocumentsAndCredentialsOfPreviousProvider(): void
    {
        [$organization, $user] = $this->participant();
        $document = $this->document($organization);
        config(['edo.default' => 'diadoc']);

        $this->actingAs($user)->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(0, 'documents')
            ->assertJsonPath('connection.provider', 'diadoc')
            ->assertJsonPath('connection.connected', false)
            ->assertJsonPath('connection.login', null);
        $this->getJson('/api/edo/documents/' . $document->uuid)->assertNotFound();
        $this->getJson('/api/edo/settings')->assertJsonPath('settings.login', null);
        $this->postJsonObject('/api/edo/sbis/refresh')->assertOk()->assertJsonPath('skipped', true);
        Http::assertNothingSent();
    }

    public function testAnotherProviderAndAnotherOrganizationCannotBeAccessedByUuid(): void
    {
        [$organization, $user] = $this->participant();
        [$other] = $this->participant($organization->tenant);
        $documents = [
            $this->document($organization, ['provider' => EdoProvider::Diadoc]),
            $this->document($other),
        ];

        foreach ($documents as $document) {
            $base = '/api/edo/documents/' . $document->uuid;
            foreach (['', '/content', '/pdf', '/paper'] as $suffix) {
                $this->actingAs($user)->getJson($base . $suffix)->assertNotFound();
            }
            foreach (['/sync', '/retry', '/sbis/prepare'] as $suffix) {
                $this->postJsonObject($base . $suffix)->assertNotFound();
            }
        }
        Http::assertNothingSent();
    }

    public function testReceiverSeesOnlySentIncomingDocuments(): void
    {
        [$sender] = $this->participant();
        [$receiver, $user] = $this->participant($sender->tenant);
        $draft = $this->document($sender, ['counterparty_id' => $receiver->id]);
        $sent = $this->document($sender, [
            'counterparty_id' => $receiver->id,
            'status' => EdoDocumentStatus::Sended,
        ]);

        $this->actingAs($user)->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.id', $sent->uuid);
        $this->getJson('/api/edo/documents/' . $draft->uuid)->assertNotFound();
        $this->getJson('/api/edo/documents/' . $sent->uuid)->assertOk();
    }

    public function testSbisChangeCannotUpdateAnUnrelatedOrganizationDocument(): void
    {
        [$sender] = $this->participant();
        [$other] = $this->participant($sender->tenant);
        $document = $this->document($sender);

        $result = app(SbisDocumentWorkflow::class)->applyChange($other, [
            'Идентификатор' => $document->external_id,
            'Состояние' => ['Название' => 'Подписан контрагентом'],
        ]);

        $this->assertNull($result);
        $this->assertSame(EdoDocumentStatus::Draft, $document->fresh()->status);
    }

    public function testNewLoginAndSwitchFromAnotherProviderRequireANewPassword(): void
    {
        [$organization, $user] = $this->participant();
        $this->actingAs($user)->postJson('/api/edo/connect', ['login' => 'another-login'])
            ->assertUnprocessable();
        $organization->forceFill(['edo_provider' => EdoProvider::Diadoc])->save();
        $this->actingAs($user->fresh())->postJson('/api/edo/connect', ['login' => $organization->edo_client_id])
            ->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function testEmptyLoginIsRejectedAndFailedAuthenticationKeepsPreviousConnection(): void
    {
        [$organization, $user] = $this->participant();
        $this->actingAs($user)->postJson('/api/edo/connect', ['login' => '   ', 'password' => 'password'])
            ->assertUnprocessable();
        Http::fake(fn () => Http::response(['error' => ['message' => 'Неверный пароль']]));
        $this->postJson('/api/edo/connect', ['login' => 'bad-login', 'password' => 'bad-password'])
            ->assertUnprocessable();

        $this->assertSame('sbis-login', $organization->fresh()->edo_client_id);
        $this->assertSame('sbis-password', $organization->fresh()->edo_refresh_token);
    }

    public function testSwitchingSbisLoginHidesDocumentsOfTheOldAccount(): void
    {
        [$organization, $user] = $this->participant();
        $document = $this->document($organization);
        // Запись из прежней версии без сохранённого кабинета тоже должна остаться старому кабинету.
        EdoDocument::query()->whereKey($document->id)->update(['meta' => []]);
        Http::fake(fn () => Http::response(['jsonrpc' => '2.0', 'result' => 'new-session']));

        $this->actingAs($user)->postJson('/api/edo/connect', ['login' => 'new-login', 'password' => 'new-password'])
            ->assertOk();
        $this->actingAs($user->fresh())->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(0, 'documents');
        $this->getJson('/api/edo/documents/' . $document->uuid)->assertNotFound();
        $this->assertDatabaseHas('edo_documents', ['id' => $document->id]);
    }

    public function testPasswordChangeKeepsDocumentsOfTheSameAccount(): void
    {
        [$organization, $user] = $this->participant();
        $document = $this->document($organization);
        Http::fake(fn () => Http::response(['jsonrpc' => '2.0', 'result' => 'new-session']));

        $this->actingAs($user)->postJson('/api/edo/connect', ['login' => 'sbis-login', 'password' => 'new-password'])
            ->assertOk();
        $this->actingAs($user->fresh())->getJson('/api/edo/documents')
            ->assertOk()->assertJsonCount(1, 'documents')
            ->assertJsonPath('documents.0.id', $document->uuid);
    }

    /** @return array{Organization, User} */
    private function participant(?Tenant $tenant = null, bool $connected = true): array
    {
        $organization = Organization::factory()->create([
            'tenant_id' => ($tenant ?? Tenant::factory()->create())->id,
            'edo_provider' => $connected ? EdoProvider::Sbis : null,
            'edo_client_id' => $connected ? 'sbis-login' : null,
            'edo_refresh_token' => $connected ? 'sbis-password' : null,
            'edo_edi_code' => null,
        ]);

        return [$organization, User::factory()->create(['organization_id' => $organization->id])];
    }

    private function document(Organization $sender, array $attributes = []): EdoDocument
    {
        return EdoDocument::factory()->create([
            'tenant_id' => $sender->tenant_id,
            'organization_id' => $sender->id,
            'provider' => EdoProvider::Sbis,
            'external_id' => fake()->uuid(),
            ...$attributes,
        ]);
    }
}
