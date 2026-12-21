<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\StoIntegrationApiClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class StoProductionContractTest extends TestCase
{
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
}
