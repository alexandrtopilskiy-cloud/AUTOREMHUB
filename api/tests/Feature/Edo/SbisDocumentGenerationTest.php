<?php

declare(strict_types=1);

namespace Tests\Feature\Edo;

use App\DTO\EdoInvoicePayload;
use App\DTO\EdoInvoiceRow;
use App\DTO\EdoPartyInfo;
use App\DTO\EdoSignerDto;
use App\Enums\Edo\EdoDocumentType;
use App\Enums\Edo\EdoProvider;
use App\Enums\Edo\UpdFunction;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Models\RepairRequest;
use App\Models\RequestDocument;
use App\Models\RequestStatusPeriod;
use App\Models\User;
use App\Services\Edo\EdoService;
use App\Services\Edo\EdoClosingDocumentsService;
use App\Enums\RequestDocumentType;
use App\Services\Edo\Xml\Upd503Builder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

final class SbisDocumentGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function testUpdWithoutEdiCodesPassesRealXsdValidationForSbis(): void
    {
        config(['edo.default' => 'sbis']);
        $builder = app(Upd503Builder::class);
        $xml = $builder->build(
            $this->payload(),
            UpdFunction::SfDop,
            'UPD-000001',
            new DateTimeImmutable(),
            new EdoSignerDto('Иванов', 'Иван'),
        );

        $this->assertNotSame('', $xml);
        $this->assertStringStartsWith('ON_NSCHFDOPPR___', $builder->getLastGeneratedIdFile());
    }

    public function testOtherProvidersStillRequireEdiCodes(): void
    {
        config(['edo.default' => 'diadoc']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Не заполнен edo_edi_code');

        app(Upd503Builder::class)->build(
            $this->payload(),
            UpdFunction::SfDop,
            'UPD-000001',
            new DateTimeImmutable(),
            new EdoSignerDto('Иванов', 'Иван'),
        );
    }

    public function testSbisPreparationWritesXmlWithoutEdiCodeAndSavesDocument(): void
    {
        config(['edo.default' => 'sbis', 'edo.mock' => false]);
        Storage::fake('media');
        $sender = Organization::factory()->create([
            'edo_provider' => EdoProvider::Sbis,
            'edo_client_id' => 'sbis-login',
            'edo_refresh_token' => 'sbis-password',
            'edo_edi_code' => null,
        ]);
        $receiver = Organization::factory()->create(['tenant_id' => $sender->tenant_id, 'edo_edi_code' => null]);
        $user = User::factory()->create(['organization_id' => $sender->id]);
        $request = RepairRequest::factory()->create([
            'tenant_id' => $sender->tenant_id,
            'customer_organization_id' => $receiver->id,
            'created_by' => $user->id,
        ]);
        RequestStatusPeriod::factory()->create(['repair_request_id' => $request->id, 'actor_id' => $user->id, 'exited_at' => null]);
        Http::fake(fn (HttpRequest $request) => Http::response([
            'jsonrpc' => '2.0',
            'result' => $request['method'] === 'СБИС.Аутентифицировать'
                ? 'sbis-session'
                : ['Идентификатор' => 'sbis-document'],
        ]));

        $prepared = app(EdoService::class)->prepareStructuredDocument(
            request: $request,
            type: EdoDocumentType::UpdSf,
            counterparty: $receiver,
            initiatorUserId: $user->id,
            payload: $this->payload(),
            signer: new EdoSignerDto('Иванов', 'Иван'),
            sellerOrganization: $sender,
        );

        $document = EdoDocument::query()->where('uuid', $prepared->uuid)->firstOrFail();
        $this->assertSame(EdoProvider::Sbis, $document->provider);
        $this->assertSame($sender->id, $document->organization_id);
        $this->assertNotNull($document->payloadAttachment);
        $this->assertSame('sbis_prepare', $prepared->signatureHint);
        Http::assertSent(fn (HttpRequest $request) => $request['method'] === 'СБИС.ЗаписатьДокумент'
            && isset($request['params']['Документ']['Вложение'][0]['Файл']['ДвоичныеДанные'])
            && $request['params']['Документ']['НашаОрганизация']['СвЮЛ']['ИНН'] === $sender->inn);
    }

    public function testClosingDocumentsKeepPreviousProviderAndAccountRecords(): void
    {
        config(['edo.default' => 'sbis', 'edo.mock' => false]);
        $sender = Organization::factory()->create([
            'edo_provider' => EdoProvider::Sbis,
            'edo_client_id' => 'sbis-login',
            'edo_refresh_token' => 'password',
            'edo_edi_code' => null,
        ]);
        $receiver = Organization::factory()->create(['tenant_id' => $sender->tenant_id]);
        $user = User::factory()->create(['organization_id' => $sender->id]);
        $request = RepairRequest::factory()->create([
            'tenant_id' => $sender->tenant_id,
            'customer_organization_id' => $receiver->id,
            'created_by' => $user->id,
        ]);
        $source = RequestDocument::query()->create([
            'tenant_id' => $sender->tenant_id,
            'repair_request_id' => $request->id,
            'type' => RequestDocumentType::StationUpd,
            'number' => 'UPD-000001/1',
            'document_date' => now()->toDateString(),
            'seller_organization_id' => $sender->id,
            'buyer_organization_id' => $receiver->id,
            'amount' => 120,
            'vat_amount' => 20,
            'payload' => ['rows' => [[
                'name' => 'Ремонт', 'unit' => 'шт', 'quantity' => 1,
                'price' => 120, 'amount' => 120, 'vat' => 20, 'vatRate' => 20,
            ]]],
        ]);
        $previous = EdoDocument::factory()->create([
            'tenant_id' => $sender->tenant_id,
            'organization_id' => $sender->id,
            'source_type' => RequestDocument::class,
            'source_id' => $source->id,
            'provider' => EdoProvider::Diadoc,
            'external_id' => 'previous-provider-id',
        ]);
        Http::fake(fn (HttpRequest $request) => Http::response([
            'jsonrpc' => '2.0',
            'result' => $request['method'] === 'СБИС.Аутентифицировать'
                ? 'sbis-session'
                : ['Идентификатор' => $request['params']['Документ']['Идентификатор']],
        ]));

        $service = app(EdoClosingDocumentsService::class);
        $this->assertSame('written', $service->send($request)[$source->number]);
        $this->assertSame('written', $service->send($request)[$source->number]);
        $this->assertSame(2, EdoDocument::query()->count());
        EdoDocument::rememberAccountFor($sender->refresh());
        $sender->forceFill(['edo_client_id' => 'another-login', 'edo_token' => null])->save();
        $this->assertSame('written', $service->send($request)[$source->number]);
        $this->assertSame(3, EdoDocument::query()->count());
        $this->assertSame('previous-provider-id', $previous->fresh()->external_id);
        $this->assertSame(EdoProvider::Diadoc, $previous->fresh()->provider);
    }

    private function payload(): EdoInvoicePayload
    {
        return new EdoInvoicePayload(
            seller: new EdoPartyInfo(name: 'ООО Тест', inn: '7701234567', kpp: '770101001'),
            buyer: new EdoPartyInfo(name: 'ООО Заказчик', inn: '7713026678', kpp: '771301001'),
            rows: [new EdoInvoiceRow(
                name: 'Ремонт',
                unit: '796',
                amount: '1',
                price: '100',
                netSum: '100',
                vatSum: '20',
                totalSum: '120',
                vatType: '20%',
            )],
        );
    }
}
