<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\StoIntegrationApiClient;
use App\Services\StoProductionOutbox;
use App\Enums\RepairStage;
use App\Enums\RequestDocumentType;
use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Models\RepairRequest;
use App\Models\RequestDocument;
use App\Models\Station;
use App\Models\StoIntegration;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class StoProductionContractTest extends TestCase
{
    use DatabaseTransactions;

    public function test_exact_posting_receipt_required(): void
    {
        config(['sto_integration.base_url' => 'https://sto.example.test/api/integrations/v1']);
        $payload = ['connectionId' => 'connection', 'requestId' => 'request', 'commandId' => 'command', 'revision' => 12, 'stage' => 7];
        $receipt = ['version' => 1, 'reservationId' => 'reservation', ...$payload, 'orderId' => 'order_1'];
        Http::fake(['*' => Http::sequence()->push($receipt)->push([...$receipt, 'revision' => 11])->push([...$receipt, 'orderId' => null])->push(['error' => 'part_mapping_required'], 409)]);
        $client = app(StoIntegrationApiClient::class);
        $token = str_repeat('a', 43);
        $this->assertSame(['ok' => true, 'orderId' => 'order_1'], $client->productionCommand($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionCommand($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionCommand($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'part_mapping_required'], $client->productionCommand($token, 'reservation', $payload));
        Http::assertSentCount(4);
    }

    public function test_readiness_receipt_is_bound_to_exact_snapshot_revision(): void
    {
        config(['sto_integration.base_url' => 'https://sto.example.test/api/integrations/v1']);
        $payload = ['connectionId' => 'connection', 'requestId' => 'request', 'commandId' => 'command', 'revision' => 12, 'stage' => 5];
        $receipt = ['version' => 1, 'reservationId' => 'reservation', ...$payload, 'ready' => true];
        Http::fake(['*' => Http::sequence()->push($receipt)->push([...$receipt, 'revision' => 11])->push([...$receipt, 'ready' => false])->push(['error' => 'manager_required'], 409)]);
        $client = app(StoIntegrationApiClient::class);
        $token = str_repeat('a', 43);
        $this->assertSame(['ok' => true], $client->productionReadiness($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionReadiness($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionReadiness($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'manager_required'], $client->productionReadiness($token, 'reservation', $payload));
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/production/readiness'));
    }

    public function test_payment_receipt_requires_same_order(): void
    {
        config(['sto_integration.base_url' => 'https://sto.example.test/api/integrations/v1']);
        $payload = ['connectionId' => 'connection', 'requestId' => 'request', 'commandId' => 'command', 'revision' => 20, 'stage' => 10,
            'payment' => ['orderId' => 'order_1']];
        $receipt = ['version' => 1, 'reservationId' => 'reservation', ...$payload, 'orderId' => 'order_1'];
        Http::fake(['*' => Http::sequence()->push($receipt)->push([...$receipt, 'orderId' => 'other'])->push([...$receipt, 'orderId' => null])]);
        $client = app(StoIntegrationApiClient::class);
        $token = str_repeat('a', 43);
        $this->assertSame(['ok' => true, 'orderId' => 'order_1'], $client->productionCommand($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionCommand($token, 'reservation', $payload));
        $this->assertSame(['ok' => false, 'error' => 'invalid_receipt'], $client->productionCommand($token, 'reservation', $payload));
    }

    public function test_closed_request_recovery_uses_station_invoice_and_is_idempotent(): void
    {
        config(['sto_integration.production_flow' => true]);
        Http::fake();
        $tenant = Tenant::query()->create(['name' => 'Production payment']);
        $customerOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'customer', 'name' => 'Customer']);
        $stationOrg = Organization::query()->create(['tenant_id' => $tenant->id, 'kind' => 'station', 'name' => 'STO']);
        $customer = User::factory()->customer()->create(['organization_id' => $customerOrg->id]);
        $station = Station::factory()->create(['tenant_id' => $tenant->id, 'organization_id' => $stationOrg->id]);
        $request = RepairRequest::factory()->create([
            'tenant_id' => $tenant->id, 'customer_organization_id' => $customerOrg->id,
            'created_by' => $customer->id, 'stage' => 10, 'revision' => 20, 'assigned_station_id' => $station->id,
        ]);
        $connection = StoIntegration::query()->forceCreate([
            'tenant_id' => $tenant->id, 'organization_id' => $stationOrg->id,
            'connection_id' => (string) Str::uuid(), 'incoming_token_hash' => hash('sha256', Str::random(43)),
            'outgoing_token' => str_repeat('z', 43), 'remote_company_id' => 'sto-company-'.$tenant->id, 'active' => true,
        ]);
        $bindingId = DB::table('sto_request_reservations')->insertGetId([
            'tenant_id' => $tenant->id, 'repair_request_id' => $request->id, 'request_uuid' => $request->uuid,
            'station_id' => $station->id, 'connection_id' => $connection->connection_id,
            'remote_reservation_id' => 'reservation', 'remote_revision' => 4, 'remote_state' => 'CONFIRMED', 'remote_route' => '{}',
        ]);
        $snapshot = ['amount' => 45, 'requestNumber' => $request->number];
        DB::table('sto_production_outbox')->insert([
            'tenant_id' => $tenant->id, 'repair_request_id' => $request->id, 'binding_id' => $bindingId,
            'command_id' => (string) Str::uuid(), 'revision' => 15, 'stage' => 7, 'status' => 'delivered',
            'payload' => json_encode(['snapshot' => $snapshot], JSON_THROW_ON_ERROR), 'order_id' => 'order_1',
        ]);
        $invoice = new RequestDocument(['type' => RequestDocumentType::StationInvoice, 'number' => 'SCH-1/1',
            'amount' => '0.45', 'paid_amount' => '0.45', 'paid_at' => '2026-12-01']);
        $request->setRelation('documents', collect([
            new RequestDocument(['type' => RequestDocumentType::CustomerInvoice, 'number' => 'SCH-1/2', 'amount' => '0.50', 'paid_amount' => '0.50', 'paid_at' => '2026-12-02']),
            $invoice,
        ]));
        $outbox = app(StoProductionOutbox::class);
        $invoice->paid_amount = '0.44';
        try {
            $outbox->enqueuePayment($request);
            $this->fail('Underpaid invoice accepted');
        } catch (ApiException $error) {
            $this->assertSame('STO_PAYMENT_AMOUNT_MISMATCH', $error->errorCode);
        }
        $this->assertSame(1, DB::table('sto_production_outbox')->where('binding_id', $bindingId)->count());
        $invoice->paid_amount = '0.45';
        $outbox->enqueue($request, RepairStage::StationPayment);
        $outbox->enqueuePayment($request);
        $row = DB::table('sto_production_outbox')->where('binding_id', $bindingId)->where('stage', 10)->sole();
        $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
        $this->assertSame($snapshot, $payload['snapshot']);
        $this->assertSame(['orderId' => 'order_1', 'invoiceNumber' => 'SCH-1/1', 'amount' => 45, 'paidAt' => '2026-12-01'], $payload['payment']);
        $this->assertSame('pending', $row->status);
        Http::assertNothingSent();
        $request->stage = RepairStage::StationPayment;
        $this->expectException(ApiException::class);
        $outbox->assertTransition($request, RepairStage::Closed);
    }
}
