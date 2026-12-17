<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\StoReservationException;
use App\Services\StoIntegrationApiClient;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class StoReservationClientTest extends TestCase
{
    private const BASE = 'https://sto.test/api/integrations/v1/reservations';

    private function fixture(): array
    {
        config(['sto_integration.base_url' => 'https://sto.test/api/integrations/v1']);
        $token = str_repeat('z', 43);
        $connectionId = (string) Str::uuid();
        $requestId = (string) Str::uuid();
        $operationId = (string) Str::uuid();
        $reservationId = 'cuid-reservation-1';
        // Deliberately historical: the exact body of an old command is valid
        // for retry even when the booking horizon has elapsed.
        $route = [
            'start' => '2025-01-15T09:00:00.000Z', 'end' => '2025-01-15T09:45:00.000Z',
            'segments' => [[
                'operationId' => $operationId, 'workplaceId' => 'post-1',
                'start' => '2025-01-15T09:00:00.000Z', 'end' => '2025-01-15T09:45:00.000Z',
                'durationMinutes' => 31, 'reservedMinutes' => 45,
            ]],
        ];
        $hold = [
            'requestId' => $requestId, 'commandId' => (string) Str::uuid(), 'revision' => 3,
            'availability' => [
                'connectionId' => $connectionId, 'from' => '2025-01-15T09:00:00Z', 'to' => '2025-01-15T12:00:00Z', 'limit' => 3,
                'operations' => [[
                    'operationId' => $operationId, 'workTypeId' => '42', 'groupCode' => 'LG',
                    'groupName' => 'Двигатель', 'durationMinutes' => 31, 'dependsOn' => [],
                ]],
            ],
            'route' => $route,
        ];
        $result = ['version' => 1, 'connectionId' => $connectionId, 'requestId' => $requestId,
            'reservationId' => $reservationId, 'revision' => 3, 'state' => 'HELD', 'route' => $route];
        return compact('token', 'connectionId', 'requestId', 'operationId', 'reservationId', 'route', 'hold', 'result');
    }

    private function transition(array $f, int $revision = 4): array
    {
        return [
            'connectionId' => $f['connectionId'], 'requestId' => $f['requestId'],
            'commandId' => (string) Str::uuid(), 'revision' => $revision,
        ];
    }

    public function test_create_and_replay_send_exact_saved_command_to_fixed_peer_and_strip_unknown_response_fields(): void
    {
        $f = $this->fixture();
        $peer = $f['result'];
        $peer['customerPhone'] = 'PRIVATE-PEER-DATA';
        $peer['route']['segments'][0]['appointmentId'] = 'PRIVATE-ID';
        Http::fake([self::BASE => Http::response($peer)]);
        $client = new StoIntegrationApiClient();
        $this->assertSame($f['result'], $client->reservationCommand($f['token'], 'hold', $f['hold']));
        $this->assertSame($f['result'], $client->reservationCommand($f['token'], 'hold', $f['hold']));
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(self::BASE, $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$f['token']));
            $this->assertSame($f['hold'], $request->data());
        }
    }

    public function test_rebook_confirm_release_and_status_by_request_or_reservation_id(): void
    {
        $f = $this->fixture();
        $id = $f['reservationId'];
        $moved = $f['hold'];
        $moved['commandId'] = (string) Str::uuid();
        $moved['revision'] = 4;
        $moved['route']['start'] = $moved['route']['segments'][0]['start'] = '2025-01-15T09:15:00.000Z';
        $moved['route']['end'] = $moved['route']['segments'][0]['end'] = '2025-01-15T10:00:00.000Z';
        $movedResult = array_replace($f['result'], ['revision' => 4, 'route' => $moved['route']]);
        $confirmed = array_replace($movedResult, ['revision' => 5, 'state' => 'CONFIRMED']);
        $released = array_replace($f['result'], ['revision' => 4, 'state' => 'RELEASED']);
        $confirm = $this->transition($f, 5);
        $release = $this->transition($f);
        Http::fake([
            self::BASE.'/'.$id.'/rebook' => Http::response($movedResult),
            self::BASE.'/'.$id.'/confirm' => Http::response($confirmed),
            self::BASE.'/'.$id.'/release' => Http::response($released),
            self::BASE.'?requestId='.$f['requestId'] => Http::response($f['result']),
            self::BASE.'/'.$id => Http::response($confirmed),
        ]);
        $client = new StoIntegrationApiClient();
        $this->assertSame($movedResult, $client->reservationCommand($f['token'], 'rebook', $moved, $id));
        $this->assertSame($confirmed, $client->reservationCommand($f['token'], 'confirm', $confirm, $id, $moved['route']));
        $this->assertSame($released, $client->reservationCommand($f['token'], 'release', $release, $id, $f['route']));
        $this->assertSame($f['result'], $client->reservationStatus($f['token'], $f['connectionId'], $f['requestId']));
        $this->assertSame($confirmed, $client->reservationStatus($f['token'], $f['connectionId'], $f['requestId'], $id));
        Http::assertSentCount(5);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::BASE.'/'.$id.'/rebook'
            && $request->data() === $moved && $request->hasHeader('Authorization', 'Bearer '.$f['token']));
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::BASE.'/'.$id.'/confirm'
            && $request->data() === $confirm);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::BASE.'/'.$id.'/release'
            && $request->data() === $release);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET'
            && $request->url() === self::BASE.'?requestId='.$f['requestId']);
    }

    public function test_wrong_success_identity_state_revision_or_route_is_ambiguous_not_a_booking_receipt(): void
    {
        $f = $this->fixture();
        $wrongRoute = $f['result'];
        $wrongRoute['route']['segments'][0]['workplaceId'] = 'other-post';
        $wrongDuration = $f['result'];
        $wrongDuration['route']['segments'][0]['durationMinutes'] = 15;
        $sequence = Http::sequence()
            ->push(array_replace($f['result'], ['connectionId' => (string) Str::uuid()]))
            ->push(array_replace($f['result'], ['requestId' => (string) Str::uuid()]))
            ->push(array_replace($f['result'], ['state' => 'CONFIRMED']))
            ->push(array_replace($f['result'], ['revision' => 4]))
            ->push($wrongRoute)->push($wrongDuration)
            ->push(str_repeat('x', 1048577));
        Http::fake([self::BASE => $sequence]);
        $client = new StoIntegrationApiClient();
        for ($i = 0; $i < 7; $i++) {
            try {
                $client->reservationCommand($f['token'], 'hold', $f['hold']);
                $this->fail('Invalid receipt accepted');
            } catch (StoReservationException $error) {
                $this->assertSame('ambiguous', $error->kind);
                $this->assertSame('invalid_response', $error->reason);
            }
        }
        Http::assertSentCount(7);
    }

    public function test_status_by_id_rejects_another_reservation_or_request(): void
    {
        $f = $this->fixture();
        $id = $f['reservationId'];
        Http::fake([self::BASE.'/'.$id => Http::sequence()
            ->push(array_replace($f['result'], ['reservationId' => 'wrong-id']))
            ->push(array_replace($f['result'], ['requestId' => (string) Str::uuid()]))]);
        $client = new StoIntegrationApiClient();
        for ($i = 0; $i < 2; $i++) {
            try {
                $client->reservationStatus($f['token'], $f['connectionId'], $f['requestId'], $id);
                $this->fail('Foreign status accepted');
            } catch (StoReservationException $error) {
                $this->assertSame('ambiguous', $error->kind);
                $this->assertSame('invalid_response', $error->reason);
            }
        }
    }

    public function test_peer_outcomes_are_classified_and_never_expose_raw_details(): void
    {
        $f = $this->fixture();
        Http::fake([self::BASE => Http::sequence()
            ->push(['error' => 'slot_conflict', 'operationId' => $f['operationId'], 'internal' => 'SECRET'], 409)
            ->push(['error' => 'missing_mapping', 'operationId' => 'SECRET'], 409)
            ->push(['error' => 'unauthorized', 'message' => 'SECRET'], 401)
            ->push(['error' => 'rate_limited'], 429, ['Retry-After' => '15'])
            ->push(['error' => 'reservations_disabled'], 503)
            ->push(['error' => 'SECRET'], 503)
            ->push(['error' => 'invalid_route'], 422)
            ->push(['error' => 'reservation_not_found'], 404)]);
        $client = new StoIntegrationApiClient();
        $expected = [
            ['conflict', 'slot_conflict', $f['operationId'], null],
            ['conflict', 'missing_mapping', null, null],
            ['unauthorized', 'unauthorized', null, null],
            ['retryable', 'rate_limited', null, 15],
            ['retryable', 'reservations_disabled', null, null],
            ['ambiguous', 'reservation_unavailable', null, null],
            ['rejected', 'invalid_route', null, null],
            ['not_found', 'reservation_not_found', null, null],
        ];
        foreach ($expected as $fields) {
            try {
                $client->reservationCommand($f['token'], 'hold', $f['hold']);
                $this->fail('Error response accepted as success');
            } catch (StoReservationException $error) {
                $this->assertSame($fields, [$error->kind, $error->reason, $error->operationId, $error->retryAfterSeconds]);
                $this->assertStringNotContainsString('SECRET', $error->getMessage());
                $this->assertNull($error->getPrevious());
            }
        }
    }

    public function test_transport_failure_is_ambiguous_and_not_retried_automatically(): void
    {
        $f = $this->fixture();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new \RuntimeException('SECRET transport detail');
        });
        try {
            (new StoIntegrationApiClient())->reservationCommand($f['token'], 'hold', $f['hold']);
            $this->fail('Transport error accepted as success');
        } catch (StoReservationException $error) {
            $this->assertSame(1, $attempts);
            $this->assertSame('ambiguous', $error->kind);
            $this->assertSame('transport_failure', $error->reason);
            $this->assertStringNotContainsString('SECRET', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
    }

    public function test_invalid_commands_and_path_ids_are_rejected_before_http(): void
    {
        $f = $this->fixture();
        $client = new StoIntegrationApiClient();
        Http::fake();
        $changed = $f['hold'];
        $changed['availability']['operations'][0]['durationMinutes'] = 30;
        $invalid = [
            fn () => $client->reservationCommand($f['token'], 'hold', $f['hold'] + ['companyId' => 'foreign']),
            fn () => $client->reservationCommand($f['token'], 'hold', $changed),
            fn () => $client->reservationCommand('bad-token', 'hold', $f['hold']),
            fn () => $client->reservationCommand($f['token'], 'rebook', $f['hold'], '../../other'),
            fn () => $client->reservationCommand($f['token'], 'confirm', $this->transition($f), $f['reservationId']),
            fn () => $client->reservationCommand($f['token'], 'release', $this->transition($f) + ['reservationId' => $f['reservationId']], $f['reservationId'], $f['route']),
            fn () => $client->reservationStatus($f['token'], $f['connectionId'], $f['requestId'], 'bad/id'),
        ];
        foreach ($invalid as $call) {
            try {
                $call();
                $this->fail('Invalid local command accepted');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('Invalid STO reservation contract.', $error->getMessage());
            }
        }
        Http::assertNothingSent();
    }
}
