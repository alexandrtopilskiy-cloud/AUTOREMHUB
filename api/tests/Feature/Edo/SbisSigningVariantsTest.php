<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Enums\Edo\EdoDocumentStatus;
use App\Enums\Edo\EdoProvider;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as RpcRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SbisSigningVariantsTest extends TestCase
{
    use RefreshDatabase;

    private const CERTIFICATE = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        config(['edo.default' => 'sbis', 'edo.mock' => false, 'edo.signing' => 'cryptopro']);
        Http::preventStrayRequests();
    }

    public static function responseShapes(): array
    {
        $file = ['Идентификатор' => 'file-1', 'Файл' => ['Имя' => 'act.pdf', 'ДвоичныеДанные' => 'TkVX']];
        $stage = ['Идентификатор' => 'stage-1', 'Название' => 'Отправка',
            'Действие' => ['Название' => 'Отправить'], 'Вложение' => [$file]];

        return [
            'stage object' => [['Этап' => $stage]],
            'stage array' => [['Этап' => [$stage]]],
            'document wrapper' => [['Документ' => ['Этап' => [$stage]]]],
            'document list wrapper' => [['Документ' => [['Этап' => [$stage]]]]],
            'top level list' => [[['Этап' => [$stage]]]],
            'empty stage attachments do not hide root files' => [[
                'Этап' => [array_replace($stage, ['Вложение' => []])], 'Вложение' => [$file],
            ]],
            'stage references document files' => [[
                'Этап' => [array_replace($stage, ['Вложение' => [['Идентификатор' => 'file-1']]])], 'Вложение' => $file,
            ]],
            'first stage is unrelated' => [['Этап' => [
                ['Идентификатор' => 'other', 'Название' => 'Архив', 'Вложение' => []], $stage,
            ]]],
            'unsigned service attachments are excluded' => [['Этап' => [$stage], 'Вложение' => [[
                'Идентификатор' => 'other-file', 'Служебный' => 'Да', 'ТребуемоеДействие' => 'Нет',
                'Файл' => ['ДвоичныеДанные' => 'T0xE'],
            ]]]],
        ];
    }

    #[DataProvider('responseShapes')]
    public function testPreparesAllSupportedResponseShapes(array $prepared): void
    {
        [$document, $user] = $this->environment();
        $this->rpc($prepared);

        $this->actingAs($user)->postJson($this->url($document, 'prepare'), [
            'certificate_thumbprint' => self::CERTIFICATE,
        ])->assertOk()->assertJsonCount(1, 'attachments')
            ->assertJsonPath('attachments.0.content', 'TkVX');

        Http::assertSent(static fn (RpcRequest $request) => $request['method'] === 'СБИС.ПодготовитьДействие'
            && $request['params']['Документ']['Редакция']['Идентификатор'] === 'revision-1'
            && $request['params']['Документ']['Этап']['Идентификатор'] === 'stage-1'
            && $request['params']['Документ']['Этап']['Действие'][0]['Сертификат']['Отпечаток'] === self::CERTIFICATE);
    }

    public function testEmptyPreparationReadsFreshFilesWithoutRegeneratingThem(): void
    {
        [$document, $user] = $this->environment();
        $fresh = $this->read();
        $fresh['Вложение'] = [['Идентификатор' => 'file-1', 'Файл' => ['ДвоичныеДанные' => 'TkVX']]];
        $this->rpc(['Этап' => []], [$this->read(), $fresh]);

        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertOk()->assertJsonPath('attachments.0.content', 'TkVX');
        Http::assertSentCount(3);
    }

    public function testFileLinksAreDownloadedFromSbis(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc(['Вложение' => [['Идентификатор' => 'file-1', 'Файл' => [
            'Ссылка' => 'https://files.sbis.ru/act.pdf?private=secret',
        ]]]]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertOk()->assertJsonPath('attachments.0.content', base64_encode('PDF-from-SBIS'));
    }

    public function testMissingOneRequiredFilePreventsSigningSubset(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc(['Вложение' => [
            ['Идентификатор' => 'file-1', 'Файл' => ['ДвоичныеДанные' => 'TkVX']],
            ['Идентификатор' => 'file-2'],
        ]]);

        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_ATTACHMENT_CONTENT_MISSING');
        $this->assertArrayNotHasKey('sign', $document->fresh()->meta);
    }

    public function testAlreadySentDocumentDoesNotPrepareOrResend(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc([], [$this->sent($document)]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertOk()->assertJsonPath('alreadyCompleted', true)
            ->assertJsonPath('document.status', 'sended');
        Http::assertSentCount(1);
    }

    public function testExecutionRetryReadsConfirmedStateWithoutUploadingSignaturesAgain(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc($this->prepared(), [$this->read(), $this->sent($document)]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])->assertOk();
        $this->postJson($this->url($document, 'execute'), ['signatures' => [['id' => 'file-1', 'signature' => 'U0lH']]])
            ->assertOk()->assertJsonPath('data.status', 'sended');
        Http::assertNotSent(static fn (RpcRequest $request) => in_array($request['method'], [
            'СБИС.ЗаписатьВложение', 'СБИС.ВыполнитьДействие',
        ], true));
    }

    public function testEmptyPreparationLogsCompleteResponseAndDoesNotSaveSigningSession(): void
    {
        [$document, $user] = $this->environment();
        $prepared = ['Этап' => [], 'Вложение' => [], 'Состояние' => ['Название' => 'Черновик'],
            'Диагностика' => ['ПроизвольноеПоле' => 'Ответ провайдера']];
        $records = [];
        $logger = Mockery::mock(LoggerInterface::class);
        Log::shouldReceive('channel')->with('edo')->andReturn($logger);
        $logger->shouldReceive('info')->andReturnUsing(static function ($message, array $context = []) use (&$records): void {
            $records[] = $context;
        });
        $logger->shouldReceive('warning')->atLeast()->once();
        $emptyRead = $this->read();
        unset($emptyRead['Вложение']);
        $this->rpc($prepared, [$emptyRead, $emptyRead]);

        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_NOTHING_TO_SIGN');
        $responses = array_values(array_filter($records, static fn (array $row): bool =>
            ($row['method'] ?? '') === 'СБИС.ПодготовитьДействие' && array_key_exists('response', $row)));
        $this->assertSame($prepared, $responses[0]['response']);
        $this->assertArrayNotHasKey('sign', $document->fresh()->meta);
    }

    public function testAmbiguousStagesAreNotSelectedArbitrarily(): void
    {
        [$document, $user] = $this->environment();
        $read = $this->read();
        $read['Этап'][] = array_replace($read['Этап'][0], ['Идентификатор' => 'stage-2']);
        $this->rpc([], [$read]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_AMBIGUOUS_STAGE');
        Http::assertSentCount(1);
    }

    public function testNoAvailableActionDoesNotFallBackToRefusalOrOtherAction(): void
    {
        [$document, $user] = $this->environment();
        $read = $this->read();
        $read['Этап'][0]['Действие'] = [['Название' => 'Удалить']];
        $this->rpc([], [$read]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_NO_ACTION');
    }

    public function testRevisionChangeRejectsOldSignatures(): void
    {
        [$document, $user] = $this->environment();
        $changed = $this->read();
        $changed['Редакция']['Идентификатор'] = 'revision-2';
        $this->rpc($this->prepared(), [$this->read(), $changed]);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])->assertOk();
        $this->postJson($this->url($document, 'execute'), ['signatures' => [['id' => 'file-1', 'signature' => 'U0lH']]])
            ->assertConflict()->assertJsonPath('error.code', 'EDO_REVISION_CHANGED');
        Http::assertNotSent(static fn (RpcRequest $request) => $request['method'] === 'СБИС.ЗаписатьВложение');
    }

    public function testSignatureUploadPinsRevisionAndCompletesOnlyAfterSbisConfirmation(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc($this->prepared());
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), [
            'certificate_thumbprint' => self::CERTIFICATE,
        ])->assertOk();
        $this->postJson($this->url($document, 'execute'), ['signatures' => [['id' => 'file-1', 'signature' => 'U0lH']]])
            ->assertOk()->assertJsonPath('data.status', 'sended');

        Http::assertSent(static fn (RpcRequest $request) => $request['method'] === 'СБИС.ЗаписатьВложение'
            && $request['params']['Документ']['Редакция']['Идентификатор'] === 'revision-1'
            && $request['params']['Документ']['Вложение'][0]['Подпись'][0]['Файл']['ДвоичныеДанные'] === 'U0lH');
        Http::assertSent(static fn (RpcRequest $request) => $request['method'] === 'СБИС.ВыполнитьДействие'
            && !isset($request['params']['Документ']['Этап']['Вложение'][0]['Файл'])
            && !isset($request['params']['Документ']['Этап']['Вложение'][0]['Подпись']));
    }

    public function testEmptyExecutionResponseDoesNotMarkDocumentSent(): void
    {
        [$document, $user] = $this->environment();
        $this->rpc($this->prepared(), [], []);
        $this->actingAs($user)->postJson($this->url($document, 'prepare'), ['certificate_thumbprint' => self::CERTIFICATE])->assertOk();
        $this->postJson($this->url($document, 'execute'), ['signatures' => [['id' => 'file-1', 'signature' => 'U0lH']]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'EDO_ACTION_NOT_CONFIRMED');
        $this->assertSame(EdoDocumentStatus::Draft, $document->fresh()->status);
        $this->assertNull($document->fresh()->sent_at);
    }

    private function environment(): array
    {
        $sender = Organization::factory()->create([
            'edo_provider' => EdoProvider::Sbis, 'edo_client_id' => 'login', 'edo_refresh_token' => 'password',
            'edo_token' => 'session', 'edo_token_expires_at' => now()->addHour(),
        ]);
        $user = User::factory()->create(['organization_id' => $sender->id]);
        $document = EdoDocument::factory()->create([
            'tenant_id' => $sender->tenant_id, 'organization_id' => $sender->id,
            'provider' => EdoProvider::Sbis, 'external_id' => 'sbis-document',
        ]);

        return [$document, $user];
    }

    private function url(EdoDocument $document, string $action): string
    {
        return '/api/edo/documents/' . $document->uuid . '/sbis/' . $action;
    }

    private function sent(EdoDocument $document): array
    {
        return ['Состояние' => ['Название' => 'Отправлен'], 'Вложение' => [[
            'Идентификатор' => 'file-1', 'Подпись' => [['Сертификат' => [
                'ИНН' => $document->organization->inn, 'Квалифицированный' => 'Да',
            ]]],
        ]]];
    }

    private function read(): array
    {
        return ['Идентификатор' => 'sbis-document', 'Редакция' => ['Идентификатор' => 'revision-1'],
            'Состояние' => ['Название' => 'Черновик'],
            'Вложение' => [['Идентификатор' => 'file-1', 'Файл' => ['ДвоичныеДанные' => 'TkVX']]],
            'Этап' => [['Идентификатор' => 'stage-1', 'Название' => 'Отправка',
                'Действие' => [['Название' => 'Отправить', 'ТребуетПодписания' => 'Да']]]]];
    }

    private function prepared(): array
    {
        return ['Редакция' => ['Идентификатор' => 'revision-1'],
            'Вложение' => [['Идентификатор' => 'file-1', 'Файл' => ['ДвоичныеДанные' => 'TkVX']]]];
    }

    private function rpc(array $prepared, array $reads = [], ?array $execution = null): void
    {
        $index = 0;
        Http::fake(function (RpcRequest $request) use ($prepared, $reads, $execution, &$index) {
            if ($request->method() === 'GET') {
                return Http::response('PDF-from-SBIS');
            }
            $result = match ($request['method']) {
                'СБИС.ПрочитатьДокумент' => $reads[$index++] ?? $this->read(),
                'СБИС.ПодготовитьДействие' => $prepared,
                'СБИС.ЗаписатьВложение' => ['Идентификатор' => 'sbis-document',
                    'Редакция' => ['Идентификатор' => 'revision-1'],
                    'Вложение' => [['Идентификатор' => 'file-1', 'Подпись' => [['Сертификат' => [
                        'Отпечаток' => self::CERTIFICATE, 'Квалифицированный' => 'Да',
                    ]]]]]],
                'СБИС.ВыполнитьДействие' => $execution ?? ['Состояние' => ['Название' => 'Отправлен']],
                default => throw new \RuntimeException('Unexpected RPC ' . $request['method']),
            };

            return Http::response(['jsonrpc' => '2.0', 'result' => $result]);
        });
    }
}
