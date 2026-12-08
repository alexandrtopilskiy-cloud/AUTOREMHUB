<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Enums\Edo\EdoDocumentStatus;
use App\Enums\Edo\EdoDocumentType;
use App\Enums\Edo\EdoProvider;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\User;
use App\Services\Edo\Drivers\Sbis\SbisDocumentWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SbisBilateralSigningTest extends TestCase
{
    use RefreshDatabase;

    private const SENDER_CERT = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const RECEIVER_CERT = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private array $calls = [];
    private array $signers = [];
    private bool $sent = false;
    private bool $accepted = false;
    private bool $qualified = true;
    private bool $changed = false;
    private bool $legacy = false;
    private bool $emptyPrepared = false;
    private bool $uploadAccepted = true;
    private bool $formal = false;
    private Organization $sender;
    private Organization $receiver;
    private User $senderUser;
    private User $receiverUser;
    private EdoDocument $document;

    protected function setUp(): void
    {
        parent::setUp();
        config(['edo.default' => 'sbis', 'edo.mock' => false, 'edo.signing' => 'cryptopro']);
        Http::preventStrayRequests();
        $this->sender = Organization::factory()->create([
            'inn' => '540550232075', 'edo_provider' => EdoProvider::Sbis,
            'edo_client_id' => 'sender', 'edo_refresh_token' => 'password',
            'edo_token' => 'sender-session', 'edo_token_expires_at' => now()->addHour(),
        ]);
        $this->receiver = Organization::factory()->create([
            'tenant_id' => $this->sender->tenant_id, 'inn' => '7840134651',
            'edo_provider' => EdoProvider::Sbis, 'edo_client_id' => 'receiver', 'edo_refresh_token' => 'password',
            'edo_token' => 'receiver-session', 'edo_token_expires_at' => now()->addHour(),
        ]);
        $this->senderUser = User::factory()->create(['organization_id' => $this->sender->id]);
        $this->receiverUser = User::factory()->create(['organization_id' => $this->receiver->id]);
        $this->document = EdoDocument::factory()->create([
            'tenant_id' => $this->sender->tenant_id, 'organization_id' => $this->sender->id,
            'counterparty_id' => $this->receiver->id, 'provider' => EdoProvider::Sbis,
            'document_type' => EdoDocumentType::WorkOrder, 'external_id' => 'sender-document',
        ]);
        Http::fake(function (Request $request) {
            $side = $request->hasHeader('X-SBISSessionID', 'receiver-session') ? 'receiver' : 'sender';
            $method = $request['method'];
            $this->calls[] = [$side, $method];
            if ($method === 'СБИС.ЗаписатьДокумент') {
                $this->assertSame('sender-document', $request['params']['Документ']['Идентификатор']);
                $this->assertNotSame('SimpleDoc', $request['params']['Документ']['Тип']);
                $this->assertSame(base64_encode('current-file'), $request['params']['Документ']['Вложение'][0]['Файл']['ДвоичныеДанные']);
                $this->legacy = false;
            }
            if ($method === 'СБИС.ЗаписатьВложение' && $this->uploadAccepted) {
                $this->signers[$side] = true;
            }
            if ($method === 'СБИС.ВыполнитьДействие') {
                $this->assertTrue($this->signers[$side] ?? false, 'No unsigned execution');
                $this->assertTrue($this->qualified, 'No unqualified execution');
                if ($side === 'sender') {
                    $this->sent = true;
                } else {
                    $this->accepted = true;
                }
            }
            $result = $this->read($side);
            if ($method === 'СБИС.ПодготовитьДействие' && $this->emptyPrepared) {
                $result = ['Этап' => []];
            }

            return Http::response(['jsonrpc' => '2.0', 'result' => $result]);
        });
    }

    public static function types(): array
    {
        return [
            'work order PDF' => [EdoDocumentType::WorkOrder],
            'payment invoice PDF' => [EdoDocumentType::NonFormalized],
            'formal UPD' => [EdoDocumentType::UpdSf],
        ];
    }

    #[DataProvider('types')]
    public function testBothPartiesSignSeparatelyAndSendingRequiresConfirmedUkep(EdoDocumentType $type): void
    {
        $this->formal = $type === EdoDocumentType::UpdSf;
        $this->document->update(['document_type' => $type]);
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk()->assertJsonCount(1, 'attachments');
        $this->assertFalse($this->sent);
        $this->execute($this->senderUser)->assertOk()->assertJsonPath('data.status', 'sended');
        $this->assertNull($this->document->fresh()->signed_at);

        app(SbisDocumentWorkflow::class)->applyChange($this->receiver, [
            ...$this->read('receiver'), 'Идентификатор' => 'receiver-document', 'Номер' => $this->document->number,
        ]);
        $this->prepare($this->receiverUser, self::RECEIVER_CERT)->assertOk()
            ->assertJsonPath('action', 'Утвердить')->assertJsonCount(1, 'attachments');
        $this->execute($this->receiverUser)->assertOk()->assertJsonPath('data.status', 'signed');
        $this->assertNotNull($this->document->fresh()->signed_at);
        $this->assertTrue($this->document->fresh()->meta['ukep']['sender']['confirmed']);
        $this->assertTrue($this->document->fresh()->meta['ukep']['receiver']['confirmed']);
        $this->assertSame([
            ['sender', 'СБИС.ПрочитатьДокумент'], ['sender', 'СБИС.ПодготовитьДействие'],
            ['sender', 'СБИС.ПрочитатьДокумент'], ['sender', 'СБИС.ЗаписатьВложение'], ['sender', 'СБИС.ВыполнитьДействие'],
            ['receiver', 'СБИС.ПрочитатьДокумент'], ['receiver', 'СБИС.ПодготовитьДействие'],
            ['receiver', 'СБИС.ПрочитатьДокумент'], ['receiver', 'СБИС.ЗаписатьВложение'], ['receiver', 'СБИС.ВыполнитьДействие'],
        ], $this->calls);
    }

    public function testOptionalSignatureAndEmptyPreparationStillSignFreshPdf(): void
    {
        $this->emptyPrepared = true;
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk()
            ->assertJsonPath('attachments.0.content', base64_encode('current-file'));
        $this->execute($this->senderUser)->assertOk();
        $this->assertTrue($this->sent);
    }

    public function testLegacyUnsignedDraftIsUpgradedBeforePreparation(): void
    {
        $this->legacy = true;
        $this->document->update(['sent_at' => now()]); // Старые версии ставили дату отправки при создании черновика.
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk();
        $this->assertNull($this->document->fresh()->sent_at);
        $this->assertSame('СБИС.ЗаписатьДокумент', $this->calls[1][1]);
        $this->assertSame('СБИС.ПрочитатьДокумент', $this->calls[2][1]);
        $this->assertFalse($this->sent);
    }

    public function testLegacySignedDraftIsNeverRewritten(): void
    {
        $this->legacy = true;
        $this->signers['sender'] = true;
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertUnprocessable()
            ->assertJsonPath('error.code', 'EDO_DRAFT_ALREADY_SIGNED');
        $this->assertCount(1, $this->calls);
    }

    public function testUnqualifiedSignatureNeverExecutesSending(): void
    {
        $this->qualified = false;
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk();
        $this->execute($this->senderUser)->assertUnprocessable()->assertJsonPath('error.code', 'EDO_SIGNATURE_NOT_CONFIRMED');
        $this->assertFalse($this->sent);
        $this->assertSame(EdoDocumentStatus::Draft, $this->document->fresh()->status);
    }

    public function testSuccessfulUploadWithoutAcceptedSignaturesNeverSends(): void
    {
        $this->uploadAccepted = false;
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk();
        $this->execute($this->senderUser)->assertUnprocessable()->assertJsonPath('error.code', 'EDO_SIGNATURE_NOT_CONFIRMED');
        $this->assertFalse($this->sent);
    }

    public function testChangedFileWithinSameRevisionRejectsSignature(): void
    {
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertOk();
        $this->changed = true;
        $this->execute($this->senderUser)->assertConflict()->assertJsonPath('error.code', 'EDO_ATTACHMENT_CHANGED');
        $this->assertFalse($this->sent);
        $this->assertEmpty($this->signers);
    }

    public function testRemoteCompletionWithoutTwoSignaturesIsNotBilateralSigning(): void
    {
        $this->sent = true;
        $this->accepted = true;
        $this->signers['sender'] = true;
        app(SbisDocumentWorkflow::class)->applyChange($this->sender, $this->read('sender'));
        $this->assertSame(EdoDocumentStatus::Received, $this->document->fresh()->status);
        $this->assertNull($this->document->fresh()->signed_at);
    }

    public function testUnsignedRemoteSentStateDoesNotMasqueradeAsSuccessfulSigning(): void
    {
        $this->sent = true;
        $this->prepare($this->senderUser, self::SENDER_CERT)->assertUnprocessable()
            ->assertJsonPath('error.code', 'EDO_UNSIGNED_DOCUMENT');
        $this->assertCount(1, $this->calls);
    }

    public function testRecipientCannotSignSenderDraft(): void
    {
        $this->prepare($this->receiverUser, self::RECEIVER_CERT)->assertNotFound();
        $this->assertEmpty($this->calls);
    }

    public function testProductionCannotSilentlyUseSigningStub(): void
    {
        config(['edo.signing' => 'stub']);
        $this->app->detectEnvironment(static fn () => 'production');
        $this->assertFalse(SbisDocumentWorkflow::signingStubbed());
    }

    public function testCertificateIsRequiredAndUnsignedExecutionIsRejected(): void
    {
        $this->actingAs($this->senderUser)->postJson($this->url('prepare'))->assertUnprocessable();
        $this->postJson($this->url('execute'), ['signatures' => []])->assertUnprocessable();
        $this->assertEmpty($this->calls);
    }

    private function prepare(User $user, string $certificate): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson($this->url('prepare'), ['certificate_thumbprint' => $certificate]);
    }

    private function execute(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson($this->url('execute'), [
            'signatures' => [['id' => $this->formal && $user->id === $this->receiverUser->id ? 'buyer-title' : 'file-1', 'signature' => 'U0lH']],
        ]);
    }

    private function url(string $action): string
    {
        return '/api/edo/documents/' . $this->document->uuid . '/sbis/' . $action;
    }

    private function read(string $side): array
    {
        $signatures = [];
        foreach ($this->signers as $signer => $yes) {
            $signatures[] = ['Сертификат' => [
                'Квалифицированный' => $this->qualified ? 'Да' : 'Нет',
                'Отпечаток' => $signer === 'sender' ? self::SENDER_CERT : self::RECEIVER_CERT,
                'ИНН' => $signer === 'sender' ? $this->sender->inn : $this->receiver->inn,
            ]];
        }
        $files = [['Идентификатор' => 'file-1', 'Служебный' => 'Нет', 'ТребуемоеДействие' => 'Нет',
            'Файл' => ['Имя' => $this->formal ? 'seller.xml' : 'order.pdf',
                'ДвоичныеДанные' => base64_encode($this->changed ? 'changed-file' : 'current-file')], 'Подпись' => $signatures]];
        if ($this->formal && $side === 'receiver') {
            $files[] = ['Идентификатор' => 'buyer-title', 'ТребуемоеДействие' => 'Подписать',
                'Файл' => ['Имя' => 'buyer.xml', 'ДвоичныеДанные' => base64_encode('buyer-title')],
                'Подпись' => isset($this->signers['receiver']) ? [$signatures[array_key_last($signatures)]] : []];
        }
        if ($this->formal && $side === 'sender') {
            $files[0]['ТребуемоеДействие'] = 'Подписать';
        }
        return [
            'Идентификатор' => $side . '-document',
            'Тип' => $this->legacy ? 'SimpleDoc' : 'ДокОтгрИсх',
            'Редакция' => ['Идентификатор' => 'revision-1'],
            'Направление' => $side === 'sender' ? 'Исходящий' : 'Входящий',
            'НашаОрганизация' => ['СвФЛ' => ['ИНН' => $this->sender->inn]],
            'Контрагент' => ['СвЮЛ' => ['ИНН' => $this->receiver->inn]],
            'Состояние' => ['Название' => $this->accepted ? 'Подписан контрагентом'
                : ($this->sent ? ($side === 'sender' ? 'Отправлен' : 'Требует утверждения') : 'Документ редактируется')],
            'Вложение' => $files,
            'Этап' => [['Идентификатор' => $side . '-stage', 'Название' => $side === 'sender' ? 'Отправка' : 'Утверждение',
                'Действие' => [['Название' => $side === 'sender' ? 'Отправить' : 'Утвердить', 'ТребуетПодписания' => 'Нет']],
                'Вложение' => [['Идентификатор' => $this->formal && $side === 'receiver' ? 'buyer-title' : 'file-1']]]],
        ];
    }
}
