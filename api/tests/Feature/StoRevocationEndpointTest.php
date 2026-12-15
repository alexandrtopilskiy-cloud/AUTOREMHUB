<?php

namespace Tests\Feature;

use Tests\TestCase;

final class StoRevocationEndpointTest extends TestCase
{
    private const PATH = '/api/integrations/v1/connections/12345678-1234-4234-8234-123456789abc/revoke';

    public function test_missing_credentials_are_rejected(): void
    {
        $this->postJson(self::PATH)->assertUnauthorized();
    }

    public function test_malformed_credentials_are_rejected(): void
    {
        $this->withToken('invalid')->postJson(self::PATH)->assertUnauthorized();
    }

    public function test_invalid_connection_identifier_is_rejected(): void
    {
        $this->postJson('/api/integrations/v1/connections/not-a-uuid/revoke')->assertNotFound();
    }
}
