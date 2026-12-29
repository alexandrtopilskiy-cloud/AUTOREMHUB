<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\StoReservationException;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use JsonException;

/** Internal wire contract for durable reservation commands; never trust raw peer data. */
final class StoReservationContract
{
    private const MAX_BODY = 65536;
    private const MAX_RESPONSE = 1048576;

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new InvalidArgumentException('Invalid STO reservation contract.');
        }
    }

    private static function keys(array $value, array $expected): bool
    {
        $actual = array_keys($value);
        sort($actual);
        sort($expected);
        return $actual === $expected;
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value) === 1;
    }

    private static function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private static function revision(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 2147483647;
    }

    private static function utc(mixed $value): string
    {
        self::check(StoAvailabilityContract::utcMillis($value) !== null);
        return strlen($value) === 20 ? substr($value, 0, -1).'.000Z' : $value;
    }

    public static function assertToken(string $token): void
    {
        self::check(preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1);
    }

    /** Normalize only the known route fields. Status can refer to historical slots. */
    private static function route(mixed $value, bool $strict): array
    {
        self::check(is_array($value)
            && (!$strict || self::keys($value, ['start', 'end', 'segments']))
            && is_array($value['segments'] ?? null) && array_is_list($value['segments'])
            && count($value['segments']) >= 1 && count($value['segments']) <= 50);
        $start = self::utc($value['start'] ?? null);
        $end = self::utc($value['end'] ?? null);
        $routeStart = StoAvailabilityContract::utcMillis($start);
        $routeEnd = StoAvailabilityContract::utcMillis($end);
        self::check($routeEnd > $routeStart && $routeEnd - $routeStart <= 31 * 86400000);
        $segments = [];
        $seen = [];
        $previousEnd = null;
        foreach ($value['segments'] as $segment) {
            self::check(is_array($segment)
                && (!$strict || self::keys($segment, array_merge(['operationId', 'workplaceId', 'start', 'end', 'durationMinutes', 'reservedMinutes'], array_key_exists('workIntervals', $segment) ? ['workIntervals'] : [])))
                && self::uuid($segment['operationId'] ?? null) && !isset($seen[$segment['operationId']])
                && self::id($segment['workplaceId'] ?? null)
                && is_int($segment['durationMinutes'] ?? null) && $segment['durationMinutes'] >= 1
                && $segment['durationMinutes'] <= 44640
                && ($segment['reservedMinutes'] ?? null) === intdiv($segment['durationMinutes'] + 14, 15) * 15);
            $segmentStart = self::utc($segment['start'] ?? null);
            $segmentEnd = self::utc($segment['end'] ?? null);
            $from = StoAvailabilityContract::utcMillis($segmentStart);
            $to = StoAvailabilityContract::utcMillis($segmentEnd);
            self::check(($previousEnd === null ? $from === $routeStart : $from >= $previousEnd)
                && $to <= $routeEnd && StoAvailabilityContract::validSegmentTiming($segment));
            $seen[$segment['operationId']] = true;
            $previousEnd = $to;
            $segments[] = [
                'operationId' => $segment['operationId'], 'workplaceId' => $segment['workplaceId'],
                'start' => $segmentStart, 'end' => $segmentEnd,
                'durationMinutes' => $segment['durationMinutes'], 'reservedMinutes' => $segment['reservedMinutes'],
            ];
            if (isset($segment['workIntervals'])) {
                $segments[count($segments) - 1]['workIntervals'] = array_map(static fn (array $w): array => [
                    'start' => self::utc($w['start']), 'end' => self::utc($w['end']),
                ], $segment['workIntervals']);
            }
        }
        self::check($previousEnd === $routeEnd);
        return ['start' => $start, 'end' => $end, 'segments' => $segments];
    }

    private static function placement(mixed $availability, array $route): string
    {
        self::check(is_array($availability) && self::keys($availability, array_merge(['connectionId', 'from', 'to', 'limit', 'operations'], array_key_exists('replacePlan', $availability) ? ['replacePlan'] : []))
            && (!array_key_exists('replacePlan', $availability) || $availability['replacePlan'] === true)
            && self::uuid($availability['connectionId'])
            && is_int($availability['limit']) && $availability['limit'] >= 1 && $availability['limit'] <= 20
            && is_array($availability['operations']) && array_is_list($availability['operations'])
            && count($availability['operations']) === count($route['segments']));
        $from = StoAvailabilityContract::utcMillis(self::utc($availability['from']));
        $to = StoAvailabilityContract::utcMillis(self::utc($availability['to']));
        // Do not reject a historical horizon on replay of an already saved
        // command. STO checks real-time eligibility when first committing it.
        self::check($to > $from && $to - $from <= 31 * 86400000
            && StoAvailabilityContract::utcMillis($route['start']) >= $from
            && StoAvailabilityContract::utcMillis($route['end']) <= $to);
        $byId = [];
        $types = [];
        foreach ($availability['operations'] as $operation) {
            self::check(is_array($operation) && self::keys($operation, ['operationId', 'workTypeId', 'groupCode', 'groupName', 'durationMinutes', 'dependsOn'])
                && self::uuid($operation['operationId']) && !isset($byId[$operation['operationId']])
                && is_string($operation['workTypeId']) && preg_match('/^[1-9][0-9]{0,18}$/D', $operation['workTypeId']) === 1
                && is_string($operation['groupCode']) && preg_match('/^[A-Z]{2}$/D', $operation['groupCode']) === 1
                && is_string($operation['groupName']) && trim($operation['groupName']) !== '' && mb_strlen($operation['groupName']) <= 255
                && is_int($operation['durationMinutes']) && $operation['durationMinutes'] >= 1 && $operation['durationMinutes'] <= 44640
                && is_array($operation['dependsOn']) && array_is_list($operation['dependsOn']) && count($operation['dependsOn']) <= 50);
            $dependencies = [];
            foreach ($operation['dependsOn'] as $dependency) {
                self::check(self::uuid($dependency) && !isset($dependencies[$dependency]));
                $dependencies[$dependency] = true;
            }
            $identity = [$operation['groupCode'], $operation['groupName']];
            self::check(!isset($types[$operation['workTypeId']]) || $types[$operation['workTypeId']] === $identity);
            $types[$operation['workTypeId']] = $identity;
            $byId[$operation['operationId']] = $operation;
        }
        $seen = [];
        foreach ($route['segments'] as $segment) {
            $operation = $byId[$segment['operationId']] ?? null;
            self::check($operation !== null && $operation['durationMinutes'] === $segment['durationMinutes']
                && array_diff($operation['dependsOn'], array_keys($seen)) === []);
            $seen[$segment['operationId']] = true;
        }
        return $availability['connectionId'];
    }

    /**
     * Validate the persisted command without mutating its body, command UUID
     * or revision. The caller must derive identities from ARH, not the browser.
     * For confirmation/release the last known route is mandatory.
     */
    public static function command(string $action, array $payload, ?string $reservationId, ?array $currentRoute): array
    {
        self::check(in_array($action, ['hold', 'rebook', 'confirm', 'release'], true)
            && ($action === 'hold' ? $reservationId === null : self::id($reservationId)));
        $placement = in_array($action, ['hold', 'rebook'], true);
        $keys = $placement
            ? ['requestId', 'commandId', 'revision', 'availability', 'route']
            : ['connectionId', 'requestId', 'commandId', 'revision'];
        if (array_key_exists('details', $payload)) {
            self::check($action !== 'release');
            $keys[] = 'details';
        }
        self::check(self::keys($payload, $keys)
            && self::uuid($payload['requestId']) && self::uuid($payload['commandId']) && self::revision($payload['revision']));
        if ($placement) {
            self::check($currentRoute === null);
            $route = self::route($payload['route'], true);
            $connectionId = self::placement($payload['availability'], $route);
            self::check(!isset($payload['availability']['replacePlan']) || $action === 'rebook');
        } else {
            self::check(self::uuid($payload['connectionId']) && $currentRoute !== null);
            $route = self::route($currentRoute, true);
            $connectionId = $payload['connectionId'];
        }
        if (array_key_exists('details', $payload)) {
            self::details($payload['details'], array_column($route['segments'], 'operationId'));
        }
        try {
            self::check(strlen(json_encode($payload, JSON_THROW_ON_ERROR)) <= self::MAX_BODY);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid STO reservation contract.');
        }
        return [
            'connectionId' => $connectionId, 'requestId' => $payload['requestId'],
            'reservationId' => $reservationId, 'revision' => $payload['revision'], 'route' => $route,
            'state' => match ($action) { 'confirm' => 'CONFIRMED', 'release' => 'RELEASED', default => 'HELD' },
        ];
    }

    private static function details(mixed $value, array $operationIds): void
    {
        $text = static fn (mixed $v, int $max, bool $empty = false): bool =>
            is_string($v) && ($empty || trim($v) !== '') && mb_strlen($v) <= $max;
        self::check(is_array($value) && self::keys($value, ['requestNumber', 'amount', 'vehicle', 'works'])
            && $text($value['requestNumber'], 128) && is_int($value['amount'])
            && $value['amount'] >= 0 && $value['amount'] <= 2147483647);
        $v = $value['vehicle'];
        self::check(is_array($v) && self::keys($v, ['id', 'make', 'model', 'vin', 'plate', 'year'])
            && self::uuid($v['id']) && $text($v['make'], 128) && $text($v['model'], 128)
            && $text($v['vin'], 64, true) && $text($v['plate'], 64, true)
            && ($v['year'] === null || (is_int($v['year']) && $v['year'] >= 1800 && $v['year'] <= 2200)));
        self::check(is_array($value['works']) && array_is_list($value['works'])
            && count($value['works']) === count($operationIds));
        $ids = [];
        foreach ($value['works'] as $work) {
            self::check(is_array($work) && self::keys($work, ['operationId', 'name', 'normHours', 'quantity'])
                && self::uuid($work['operationId']) && !isset($ids[$work['operationId']])
                && $text($work['name'], 512)
                && is_string($work['normHours']) && preg_match('/^\d{1,9}(\.\d{1,3})?$/D', $work['normHours'])
                && is_string($work['quantity']) && preg_match('/^\d{1,9}(\.\d{1,3})?$/D', $work['quantity']));
            $ids[$work['operationId']] = true;
        }
        self::check(array_diff($operationIds, array_keys($ids)) === []);
    }

    public static function lookup(string $connectionId, string $requestId, ?string $reservationId): array
    {
        self::check(self::uuid($connectionId) && self::uuid($requestId)
            && ($reservationId === null || self::id($reservationId)));
        return [
            'connectionId' => $connectionId, 'requestId' => $requestId, 'reservationId' => $reservationId,
            'revision' => null, 'route' => null, 'state' => null,
        ];
    }

    private static function failure(Response $response, array $expected): never
    {
        $status = $response->status();
        $body = json_decode($response->body(), true, 64);
        $reason = is_array($body) ? ($body['error'] ?? null) : null;
        $operationId = is_array($body) ? ($body['operationId'] ?? null) : null;
        $knownOps = array_column($expected['route']['segments'] ?? [], 'operationId');
        $operationId = is_string($operationId) && in_array($operationId, $knownOps, true) ? $operationId : null;
        if ($status === 429) {
            $retry = $response->header('Retry-After');
            $seconds = is_string($retry) && preg_match('/^[0-9]{1,4}$/D', $retry) && (int) $retry >= 1 && (int) $retry <= 3600 ? (int) $retry : null;
            throw new StoReservationException('retryable', 'rate_limited', $status, null, $seconds);
        }
        if ($status === 401) {
            throw new StoReservationException('unauthorized', 'unauthorized', $status);
        }
        if ($status === 404 && $reason === 'reservation_not_found') {
            throw new StoReservationException('not_found', 'reservation_not_found', $status);
        }
        if ($status === 503 && $reason === 'reservations_disabled') {
            throw new StoReservationException('retryable', 'reservations_disabled', $status);
        }
        if ($status === 409 && in_array($reason, [
            'station_unavailable', 'missing_mapping', 'no_capable_post', 'slot_conflict',
            'idempotency_conflict', 'reservation_state_conflict', 'reservation_exists',
            'stale_revision', 'operation_snapshot_unavailable', 'operation_set_changed', 'route_unchanged', 'details_conflict',
        ], true)) {
            throw new StoReservationException('conflict', $reason, $status, $operationId);
        }
        if (($status === 400 && $reason === 'invalid_request')
            || ($status === 413 && $reason === 'payload_too_large')
            || ($status === 422 && $reason === 'invalid_route')) {
            throw new StoReservationException('rejected', $reason, $status, $operationId);
        }
        // Unknown/5xx/redirect can follow a committed remote transaction.
        throw new StoReservationException('ambiguous', 'reservation_unavailable', $status);
    }

    public static function decode(Response $response, array $expected): array
    {
        if (strlen($response->body()) > self::MAX_RESPONSE) {
            throw new StoReservationException('ambiguous', 'invalid_response', $response->status());
        }
        if (!$response->successful()) {
            self::failure($response, $expected);
        }
        try {
            $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            self::check($response->status() === 200 && is_array($data)
                && ($data['version'] ?? null) === 1
                && ($data['connectionId'] ?? null) === $expected['connectionId']
                && ($data['requestId'] ?? null) === $expected['requestId']
                && self::id($data['reservationId'] ?? null)
                && ($expected['reservationId'] === null || $data['reservationId'] === $expected['reservationId'])
                && self::revision($data['revision'] ?? null)
                && ($expected['revision'] === null || $data['revision'] === $expected['revision'])
                && in_array($data['state'] ?? null, ['HELD', 'CONFIRMED', 'RELEASED'], true)
                && ($expected['state'] === null || $data['state'] === $expected['state']));
            $route = self::route($data['route'] ?? null, false);
            self::check($expected['route'] === null || $expected['route'] === $route);
            return [
                'version' => 1, 'connectionId' => $data['connectionId'], 'requestId' => $data['requestId'],
                'reservationId' => $data['reservationId'], 'revision' => $data['revision'],
                'state' => $data['state'], 'route' => $route,
            ];
        } catch (\Throwable) {
            throw new StoReservationException('ambiguous', 'invalid_response', $response->status());
        }
    }
}
