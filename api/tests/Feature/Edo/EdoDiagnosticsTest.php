<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Enums\Edo\EdoProvider;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

final class EdoDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private array $records = [];
    private User $user;
    private EdoDocument $document;

    protected function setUp(): void
    {
        parent::setUp();
        config(['edo.default' => 'sbis', 'edo.mock' => false, 'edo.signing' => 'cryptopro']);
        Http::preventStrayRequests();
        $organization = Organization::factory()->create([
            'edo_provider' => EdoProvider::Sbis, 'edo_client_id' => 'login', 'edo_refresh_token' => 'password',
            'edo_token' => 'session', 'edo_token_expires_at' => now()->addHour(),
        ]);
        $this->user = User::factory()->create(['organization_id' => $organization->id]);
        $this->document = EdoDocument::factory()->create([
            'tenant_id' => $organization->tenant_id, 'organization_id' => $organization->id,
            'provider' => EdoProvider::Sbis, 'external_id' => 'sbis-document',
        ]);
        $logger = Mockery::mock(LoggerInterface::class);
        Log::shouldReceive('channel')->with('edo')->andReturn($logger);
        Log::shouldReceive('error')->andReturnNull();
        foreach (['info', 'warning', 'error'] as $level) {
            $logger->shouldReceive($level)->andReturnUsing(function ($message, array $context = []) use ($level): void {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            });
        }
    }

    public function testBusinessFailureHasTraceIdPhaseRpcTimingAndSafeProviderResponse(): void
    {
        $operation = (string) Str::uuid();
        Http::fake(fn () => Http::response(['result' => [
            'Идентификатор' => 'sbis-document', 'Тип' => 'ДокОтгрИсх',
            'Состояние' => ['Название' => 'Черновик'],
            'Этап' => [['Идентификатор' => 'stage', 'Название' => 'Отправка',
                'Действие' => [['Название' => 'Отправить', 'ТребуетПодписания' => 'Нет']]]],
            'Вложение' => [], 'Пароль' => 'PRIVATE-PASSWORD', 'token' => 'PRIVATE-TOKEN',
        ]]));
        $response = $this->actingAs($this->user)->withHeader('X-EDO-Operation-ID', $operation)
            ->postJson($this->url('prepare'), ['certificate_thumbprint' => str_repeat('A', 40)])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_NOTHING_TO_SIGN')
            ->assertJsonPath('error.stage', 'prepare.download_files')
            ->assertJsonPath('error.operationId', $operation);
        $id = $response->json('error.diagnosticId');
        $this->assertTrue(Str::isUuid($id));
        $response->assertHeader('X-Request-ID', $id);
        $failures = $this->matching('EDO: operation failed');
        $this->assertCount(1, $failures);
        $context = $failures[0]['context'];
        $this->assertSame($id, $context['request_id']);
        $this->assertSame($this->user->id, $context['user_id']);
        $this->assertSame($this->user->organization_id, $context['organization_id']);
        $this->assertSame($this->document->uuid, $context['document_uuid']);
        $this->assertSame('business_rule', $context['failure_type']);
        $rpc = $this->matching('SBIS: RPC result')[0]['context'];
        $this->assertArrayHasKey('rpc_id', $rpc);
        $this->assertSame(Http::recorded()[0][0]['id'], $rpc['rpc_id']);
        $this->assertTrue($rpc['rpc_envelope_valid']);
        $this->assertArrayHasKey('duration_ms', $rpc);
        $this->assertSame(1, $rpc['attempts']);
        $this->assertSame($id, $rpc['request_id']);
        $this->assertSame('ДокОтгрИсх', $rpc['summary']['type']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($this->records, JSON_THROW_ON_ERROR));
    }

    public function testTimeoutIsLoggedOnceWithNoSignedUrlCredentialsOrTraceArguments(): void
    {
        Http::fake(static fn () => throw new ConnectionException(
            'curl timeout https://files.example/private?token=PRIVATE Bearer PRIVATE password=PRIVATE',
        ));
        $response = $this->actingAs($this->user)->postJson($this->url('prepare'), [
            'certificate_thumbprint' => str_repeat('A', 40),
        ])->assertServerError();
        $this->assertTrue(Str::isUuid($response->json('error.diagnosticId')));
        $failures = $this->matching('EDO: operation failed');
        $this->assertCount(1, $failures);
        $this->assertSame('transport', $failures[0]['context']['failure_type']);
        $this->assertCount(1, $this->matching('SBIS: RPC failed'));
        $json = json_encode($this->records, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('PRIVATE', $json);
        $this->assertStringNotContainsString('https://files.example', $json);
        $this->assertStringNotContainsString('"args"', $json);
    }

    public function testSuccessAndNextRequestDoNotShareDiagnosticIdOrContext(): void
    {
        $first = $this->actingAs($this->user)->withHeader('X-EDO-Operation-ID', 'invalid-input')
            ->getJson('/api/edo/documents')->assertOk();
        $secondOperation = (string) Str::uuid();
        $second = $this->withHeader('X-EDO-Operation-ID', $secondOperation)->getJson('/api/edo/documents')->assertOk();
        $this->assertNotSame($first->headers->get('X-Request-ID'), $second->headers->get('X-Request-ID'));
        $first->assertHeader('X-EDO-Operation-ID', $first->headers->get('X-Request-ID'));
        $second->assertHeader('X-EDO-Operation-ID', $secondOperation);
        $this->assertStringNotContainsString('invalid-input', json_encode($this->records, JSON_THROW_ON_ERROR));
    }

    public function testBrowserFailureRecordsOnlyWhitelistedCodeAndPhaseWithoutSbisCalls(): void
    {
        $operation = (string) Str::uuid();
        $response = $this->actingAs($this->user)->withHeader('X-EDO-Operation-ID', $operation)
            ->postJson($this->url('client-error'), [
                'phase' => 'browser_sign', 'code' => '0X80090016',
                'message' => 'PRIVATE-KEY', 'password' => 'PRIVATE-PIN', 'signature' => 'PRIVATE-CMS',
            ])->assertOk()->assertJsonPath('stage', 'browser.browser_sign');
        $browser = $this->matching('EDO: browser failure');
        $this->assertCount(1, $browser);
        $this->assertSame('0X80090016', $browser[0]['context']['client_error_code']);
        $this->assertSame($operation, $browser[0]['context']['operation_id']);
        $this->assertSame($response->json('diagnosticId'), $browser[0]['context']['request_id']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($this->records, JSON_THROW_ON_ERROR));
        $this->assertSame('draft', $this->document->fresh()->status->value);
        Http::assertNothingSent();
    }

    public function testBrowserReportCannotAccessAnotherOrganizationDocument(): void
    {
        $this->actingAs($this->user)->postJson($this->url('client-error'), [
            'phase' => 'browser_sign', 'code' => 'CRYPTO_PRO_ERROR',
        ])->assertOk();
        $user = User::factory()->create();
        $this->actingAs($user)->postJson($this->url('client-error'), [
            'phase' => 'browser_sign', 'code' => 'CRYPTO_PRO_ERROR',
        ])->assertNotFound();
        $this->assertCount(1, $this->matching('EDO: browser failure'));
        $failed = $this->matching('EDO: operation failed')[0]['context'];
        $this->assertSame($user->organization_id, $failed['organization_id']);
        $this->assertArrayNotHasKey('document_uuid', $failed);
        $this->assertArrayNotHasKey('document_number', $failed);
    }

    public function testBrowserReportRejectsArbitraryTextAndInvalidPhase(): void
    {
        $this->actingAs($this->user)->postJson($this->url('client-error'), [
            'phase' => 'send-anything', 'code' => 'arbitrary text PRIVATE',
        ])->assertUnprocessable();
        $this->assertEmpty($this->matching('EDO: browser failure'));
        $this->assertStringNotContainsString('PRIVATE', json_encode($this->records, JSON_THROW_ON_ERROR));
    }

    private function matching(string $message): array
    {
        return array_values(array_filter($this->records, static fn (array $row): bool => $row['message'] === $message));
    }

    private function url(string $action): string
    {
        return '/api/edo/documents/' . $this->document->uuid . '/sbis/' . $action;
    }
}
