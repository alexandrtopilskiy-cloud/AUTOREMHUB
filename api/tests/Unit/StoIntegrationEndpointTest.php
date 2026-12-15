<?php
namespace Tests\Unit;

use App\Services\StoIntegrationApiClient;
use Tests\TestCase;

final class StoIntegrationEndpointTest extends TestCase
{
    public function test_accepts_https_staging_endpoint(): void
    {
        config(['sto_integration.base_url' => 'https://staging.example.test/api/integrations/v1/']);
        $this->assertSame('https://staging.example.test/api/integrations/v1', StoIntegrationApiClient::baseUrl());
    }

    public function test_rejects_unsafe_endpoints(): void
    {
        foreach (['http://example.test/api/integrations/v1', 'https://user:pass@example.test/api/integrations/v1', 'https://example.test/api/integrations/v1?x=1', 'https://example.test/other'] as $url) {
            config(['sto_integration.base_url' => $url]);
            try {
                StoIntegrationApiClient::baseUrl();
                $this->fail('Unsafe endpoint accepted');
            } catch (\RuntimeException $e) {
                $this->assertSame('Invalid STO integration base URL.', $e->getMessage());
            }
        }
    }
}
