<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\Enums\Edo\EdoDocumentType;
use App\Enums\Edo\EdoProvider;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** СБИС сохраняет SimpleDoc при записи старого ID — как в production-логе. */
final class SbisDraftReplacementTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_ID = '8469203a-7719-4207-87b3-bbbf22994250';
    private const CERT = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private array $records = [];
    private array $writes = [];
    private array $prepares = [];
    private bool $loseWriteResponse = false;
    private bool $failBeforeWrite = false;
    private bool $failPendingRead = false;
    private bool $wrongType = false;
    private EdoDocument $document;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'edo.default' => 'sbis', 'edo.mock' => false, 'edo.signing' => 'cryptopro', 'cache.default' => 'array',
        ]);
        Http::preventStrayRequests();
        $sender = Organization::factory()->create([
            'inn' => '540550232075', 'edo_provider' => EdoProvider::Sbis, 'edo_client_id' => 'sender',
            'edo_refresh_token' => 'password', 'edo_token' => 'session', 'edo_token_expires_at' => now()->addHour(),
        ]);
        $receiver = Organization::factory()->create(['tenant_id' => $sender->tenant_id, 'inn' => '7840134651']);
        $this->user = User::factory()->create(['organization_id' => $sender->id]);
        $this->document = EdoDocument::factory()->create([
            'tenant_id' => $sender->tenant_id, 'organization_id' => $sender->id,
            'counterparty_id' => $receiver->id, 'provider' => EdoProvider::Sbis,
            'document_type' => EdoDocumentType::WorkOrder, 'external_id' => self::OLD_ID,
            'number' => 'ZN-000052/1', 'sent_at' => now(),
        ]);
        $this->records[self::OLD_ID] = [
            'Идентификатор' => self::OLD_ID, 'Тип' => 'SimpleDoc', 'Номер' => 'ZN-000052/1', 'Дата' => '07.12.2026',
            'НашаОрганизация' => ['СвФЛ' => ['ИНН' => '540550232075', 'Имя' => 'Александр', 'СНИЛС' => " \n"]],
            'Контрагент' => ['СвЮЛ' => ['ИНН' => '7840134651', 'КПП' => '784001001']],
            'Редакция' => [['Актуален' => 'Да', 'Идентификатор' => 'old-revision']],
            'Состояние' => ['Код' => '0', 'Название' => 'Документ редактируется'],
            'Регламент' => ['Название' => 'Документ'],
            'Вложение' => [['Идентификатор' => 'old-file', 'Служебный' => 'Нет',
                'Файл' => ['Имя' => 'Заказ-наряд.pdf', 'ДвоичныеДанные' => base64_encode('original PDF bytes')]]],
            'Этап' => [['Идентификатор' => 'old-stage', 'Название' => 'Отправка',
                'Действие' => [['Название' => 'Отправить', 'ТребуетПодписания' => 'Нет']]]],
        ];
        Http::fake(function (Request $request) {
            $method = $request['method'];
            $payload = $request['params']['Документ'];
            $id = $payload['Идентификатор'] ?? $this->idForRevision($payload['Редакция']['Идентификатор'] ?? '');
            if ($method === 'СБИС.ЗаписатьДокумент') {
                $this->writes[] = $payload;
                $this->assertNotSame(self::OLD_ID, $id, 'Never rewrite the existing SimpleDoc');
                $this->assertArrayNotHasKey('СНИЛС', $payload['НашаОрганизация']['СвФЛ']);
                if ($this->failBeforeWrite) {
                    throw new \RuntimeException('Network failed before creating draft');
                }
                $this->records[$id] = [
                    ...$payload, 'Тип' => $this->wrongType ? 'SimpleDoc' : $payload['Тип'],
                    'Редакция' => ['Идентификатор' => 'new-revision'],
                    'Состояние' => ['Название' => 'Документ редактируется'],
                    'Этап' => [['Идентификатор' => 'new-stage', 'Название' => 'Отправка',
                        'Действие' => [['Название' => 'Отправить', 'ТребуетПодписания' => 'Нет']]]],
                ];
                if ($this->loseWriteResponse) {
                    throw new \RuntimeException('Response lost after creating draft');
                }
            }
            if ($method === 'СБИС.ПрочитатьДокумент' && $id !== self::OLD_ID && $this->failPendingRead) {
                throw new \RuntimeException('Connection timeout');
            }
            if (!isset($this->records[$id])) {
                return Http::response(['error' => ['code' => -32000, 'message' => 'Запись не найдена']]);
            }
            if ($method === 'СБИС.ПодготовитьДействие') {
                $this->prepares[] = $payload;
                $this->assertSame('new-revision', $payload['Редакция']['Идентификатор']);
                $this->assertSame('new-stage', $payload['Этап']['Идентификатор']);
                $this->assertSame(self::CERT, $payload['Этап']['Действие'][0]['Сертификат']['Отпечаток']);
            }
            if ($method === 'СБИС.ЗаписатьВложение') {
                foreach ($this->records[$id]['Вложение'] as &$row) {
                    $row['Подпись'] = [['Сертификат' => ['Квалифицированный' => 'Да', 'Отпечаток' => self::CERT]]];
                }
                unset($row);
            }
            if ($method === 'СБИС.ВыполнитьДействие') {
                $this->assertNotEmpty($this->records[$id]['Вложение'][0]['Подпись']);
                $this->records[$id]['Состояние'] = ['Название' => 'Отправлен'];
            }

            return Http::response(['result' => $this->records[$id]]);
        });
    }

    public function testImmutableLegacyTypeDoesNotPreventSigningNewDraftAndSending(): void
    {
        $old = $this->records[self::OLD_ID];
        $response = $this->prepare()->assertOk()
            ->assertJsonPath('attachments.0.content', base64_encode('original PDF bytes'));
        $newId = $this->document->fresh()->external_id;
        $this->assertNotSame(self::OLD_ID, $newId);
        $this->assertSame('ДокОтгрИсх', $this->records[$newId]['Тип']);
        $this->assertSame($old, $this->records[self::OLD_ID]);
        $this->assertNotSame('old-file', $response->json('attachments.0.id'));
        $this->assertNull($this->document->fresh()->sent_at);
        $this->assertCount(1, $this->writes);
        $this->assertCount(1, $this->prepares);
        $this->postJson($this->url('execute'), ['signatures' => [[
            'id' => $response->json('attachments.0.id'), 'signature' => 'U0lH',
        ]]])->assertOk()->assertJsonPath('data.status', 'sended');
        $this->assertSame($old, $this->records[self::OLD_ID]);
        $this->assertSame(self::OLD_ID, $this->document->fresh()->meta['sbis_superseded_drafts'][0]['id']);
    }

    public function testNextPreparationReusesActiveReplacementWithoutCreatingDuplicate(): void
    {
        $this->prepare()->assertOk();
        $id = $this->document->fresh()->external_id;
        $this->prepare()->assertOk();
        $this->assertSame($id, $this->document->fresh()->external_id);
        $this->assertCount(1, $this->writes);
    }

    public function testLostWriteResponseReusesPersistedReservation(): void
    {
        $this->loseWriteResponse = true;
        $this->prepare()->assertServerError();
        $pending = $this->document->fresh()->meta['sbis_draft_replacement']['id'];
        $this->assertSame(self::OLD_ID, $this->document->fresh()->external_id);
        $this->loseWriteResponse = false;
        $this->prepare()->assertOk();
        $this->assertSame($pending, $this->document->fresh()->external_id);
        $this->assertCount(1, $this->writes);
    }

    public function testFailureBeforeCreationRetriesTheSameReservedId(): void
    {
        $this->failBeforeWrite = true;
        $this->prepare()->assertServerError();
        $pending = $this->document->fresh()->meta['sbis_draft_replacement']['id'];
        $this->failBeforeWrite = false;
        $this->prepare()->assertOk();
        $this->assertSame($pending, $this->document->fresh()->external_id);
        $this->assertSame($this->writes[0]['Идентификатор'], $this->writes[1]['Идентификатор']);
    }

    public function testNetworkFailureReadingPendingIsNotTreatedAsNotFound(): void
    {
        $this->loseWriteResponse = true;
        $this->prepare()->assertServerError();
        $this->failPendingRead = true;
        $this->prepare()->assertServerError();
        $this->assertCount(1, $this->writes);
        $this->assertSame(self::OLD_ID, $this->document->fresh()->external_id);
    }

    public function testWrongTypeDoesNotSwitchActiveDocumentOrAttemptSigning(): void
    {
        $this->wrongType = true;
        $this->prepare()->assertUnprocessable()->assertJsonPath('error.code', 'EDO_ROUTE_NOT_READY');
        $this->assertSame(self::OLD_ID, $this->document->fresh()->external_id);
        $this->assertEmpty($this->prepares);
    }

    public function testChangedOriginalCannotBeSilentlyReplacedByOldPendingCopy(): void
    {
        $this->loseWriteResponse = true;
        $this->prepare()->assertServerError();
        $this->records[self::OLD_ID]['Вложение'][0]['Файл']['ДвоичныеДанные'] = base64_encode('edited PDF');
        $this->loseWriteResponse = false;
        $this->prepare()->assertConflict()->assertJsonPath('error.code', 'EDO_ATTACHMENT_CHANGED');
        $this->assertCount(1, $this->writes);
    }

    public function testPendingWithChangedCounterpartyCannotBecomeActive(): void
    {
        $this->loseWriteResponse = true;
        $this->prepare()->assertServerError();
        $pending = $this->document->fresh()->meta['sbis_draft_replacement']['id'];
        $this->records[$pending]['Контрагент']['СвЮЛ']['ИНН'] = '7701234567';
        $this->loseWriteResponse = false;
        $this->prepare()->assertConflict()->assertJsonPath('error.code', 'EDO_PARTY_MISMATCH');
        $this->assertSame(self::OLD_ID, $this->document->fresh()->external_id);
        $this->assertCount(1, $this->writes);
    }

    public function testSignedPendingCannotBeOverwrittenOnRetry(): void
    {
        $this->loseWriteResponse = true;
        $this->prepare()->assertServerError();
        $pending = $this->document->fresh()->meta['sbis_draft_replacement']['id'];
        $this->records[$pending]['Вложение'][0]['Подпись'] = [['Файл' => ['ДвоичныеДанные' => 'U0lH']]];
        $this->loseWriteResponse = false;
        $this->prepare()->assertUnprocessable()->assertJsonPath('error.code', 'EDO_DRAFT_ALREADY_SIGNED');
        $this->assertCount(1, $this->writes);
        $this->assertEmpty($this->prepares);
    }

    public function testConcurrentReplacementIsBlockedWithoutWaitingForRpc(): void
    {
        $lock = Cache::lock('edo:sbis:draft-replacement:' . $this->document->id, 240);
        $lock->get();
        try {
            $this->prepare()->assertConflict()->assertJsonPath('error.code', 'EDO_DOCUMENT_BUSY');
            $this->assertEmpty($this->writes);
        } finally {
            $lock->release();
        }
    }

    private function prepare(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->postJson($this->url('prepare'), ['certificate_thumbprint' => self::CERT]);
    }

    private function url(string $action): string
    {
        return '/api/edo/documents/' . $this->document->uuid . '/sbis/' . $action;
    }

    private function idForRevision(string $revision): string
    {
        foreach ($this->records as $id => $record) {
            $r = $record['Редакция'];
            if (($r['Идентификатор'] ?? '') === $revision || ($r[0]['Идентификатор'] ?? '') === $revision) {
                return $id;
            }
        }

        return '';
    }
}
