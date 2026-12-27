<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Response;
use RuntimeException;

/** Strict wire contract with STO.ARH INT-03.4; never return raw peer data. */
final class StoAvailabilityContract
{
    private const MAX_BODY = 65536;
    private const MAX_RESPONSE = 1048576;

    public static function utcMillis(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?Z$/D', $value)) {
            return null;
        }
        $normalized = strlen($value) === 20 ? substr($value, 0, -1) . '.000Z' : $value;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $normalized, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d\TH:i:s.v\Z') === $normalized ? (int) $date->format('Uv') : null;
    }

    /** Validate working duration separately from continuous post occupancy. */
    public static function validSegmentTiming(array $segment, ?int $utcOffset = null): bool
    {
        $start = self::utcMillis($segment['start'] ?? null);
        $end = self::utcMillis($segment['end'] ?? null);
        $minutes = $segment['reservedMinutes'] ?? null;
        if ($start === null || $end === null || $end <= $start
            || $end - $start > 31 * 86400000 || !is_int($minutes)
            || $minutes < 15 || $minutes > 44640 || $minutes % 15 !== 0) {
            return false;
        }
        if (!array_key_exists('workIntervals', $segment)) {
            return $end - $start === $minutes * 60000;
        }
        $intervals = $segment['workIntervals'];
        if (!is_array($intervals) || !array_is_list($intervals) || count($intervals) < 2 || count($intervals) > 32) {
            return false;
        }
        $sum = 0;
        $previous = null;
        foreach ($intervals as $interval) {
            if (!is_array($interval) || count($interval) !== 2) {
                return false;
            }
            $from = self::utcMillis($interval['start'] ?? null);
            $to = self::utcMillis($interval['end'] ?? null);
            if ($from === null || $to === null || $to <= $from || $to > $end
                || ($previous === null ? $from !== $start : $from <= $previous)
                || ($to - $from) % 900000 !== 0
                || ($utcOffset !== null && ($from + $utcOffset * 60000) % 900000 !== 0)) {
                return false;
            }
            $sum += $to - $from;
            $previous = $to;
        }
        return $previous === $end && $sum === $minutes * 60000;
    }

    public static function validateHorizon(string $from, string $to): void
    {
        $start = self::utcMillis($from);
        $end = self::utcMillis($to);
        if ($start === null || $end === null || $end <= $start
            || $end - $start > 31 * 86400000 || $end <= now()->getTimestamp() * 1000) {
            throw new ApiException(422, 'STO_INVALID_HORIZON', 'Укажите период в UTC не более 31 дня.');
        }
    }

    public static function assertPayloadSize(array $payload): void
    {
        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > self::MAX_BODY) {
            throw new ApiException(422, 'STO_PLANNING_LIMIT', 'Запрос планирования слишком большой.');
        }
    }

    /** Return a sanitized error only. A peer 401 does not log the manager out. */
    private static function peerFailure(Response $response, array $operations): never
    {
        $body = json_decode($response->body(), true, 64);
        $code = is_array($body) ? ($body['error'] ?? null) : null;
        $operationId = is_array($body) ? ($body['operationId'] ?? null) : null;
        $fields = is_string($operationId) && in_array($operationId, array_column($operations, 'operationId'), true)
            ? ['operationId' => $operationId] : [];
        $known = [
            'station_unavailable' => [409, 'STO_STATION_UNAVAILABLE', 'СТО временно недоступна для записи.'],
            'replacement_unavailable' => [409, 'STO_RESERVATION_RECONCILIATION_REQUIRED', 'Состояние резерва СТО изменилось. Обновите заявку.'],
            'reservation_inconsistent' => [409, 'STO_RESERVATION_RECONCILIATION_REQUIRED', 'Требуется сверка резерва СТО.'],
            'operation_snapshot_unavailable' => [409, 'STO_RESERVATION_OPERATION_SET_CHANGED', 'Не найден сохранённый план работ резерва.'],
            'operation_set_changed' => [409, 'STO_RESERVATION_OPERATION_SET_CHANGED', 'Состав работ резерва изменился. Перенос времени невозможен.'],
            'missing_mapping' => [409, 'STO_MISSING_MAPPING', 'В СТО не настроено соответствие работы.'],
            'no_capable_post' => [409, 'STO_NO_CAPABLE_POST', 'В СТО нет подходящего активного поста.'],
            'missing_duration' => [409, 'STO_MISSING_DURATION', 'Не задана длительность работы.'],
            'invalid_dependencies' => [422, 'STO_INVALID_DEPENDENCIES', 'Некорректная последовательность работ.'],
            'planning_limit' => [422, 'STO_PLANNING_LIMIT', 'Превышен допустимый объём планирования.'],
            'invalid_input' => [422, 'STO_INVALID_PLAN', 'Проверьте параметры планирования СТО.'],
            'invalid_horizon' => [422, 'STO_INVALID_HORIZON', 'Период планирования уже истёк.'],
        ];
        if (is_string($code) && isset($known[$code]) && in_array($response->status(), [400, 409, 422], true)) {
            [$status, $error, $message] = $known[$code];
            throw new ApiException($status, $error, $message, $fields);
        }
        if ($response->status() === 429) {
            throw new ApiException(429, 'STO_RATE_LIMIT', 'Слишком много запросов времени записи. Повторите позднее.');
        }
        throw new ApiException(503, 'STO_AVAILABILITY_UNAVAILABLE', 'Не удалось получить доступность подключённой СТО.');
    }

    public static function decode(Response $response, array $payload): array
    {
        if (strlen($response->body()) > self::MAX_RESPONSE) {
            throw new ApiException(502, 'STO_INVALID_RESPONSE', 'Некорректный ответ СТО.');
        }
        if (!$response->successful()) {
            self::peerFailure($response, $payload['operations']);
        }
        try {
            $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            return self::validateResponse($data, $payload);
        } catch (\Throwable) {
            // Do not leak remote body, credentials, exceptions or unexpected fields.
            throw new ApiException(502, 'STO_INVALID_RESPONSE', 'Некорректный ответ СТО.');
        }
    }

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new RuntimeException('Invalid availability response.');
        }
    }

    private static function validateResponse(mixed $data, array $payload): array
    {
        self::check(is_array($data)
            && ($data['version'] ?? null) === 1
            && ($data['connectionId'] ?? null) === $payload['connectionId']
            && ($data['advisory'] ?? null) === true
            && is_int($data['utcOffset'] ?? null) && $data['utcOffset'] >= -720 && $data['utcOffset'] <= 840
            && self::utcMillis($data['generatedAt'] ?? null) !== null
            && is_array($data['routes'] ?? null) && array_is_list($data['routes'])
            && count($data['routes']) <= $payload['limit']);
        $from = max(self::utcMillis($payload['from']), self::utcMillis($data['generatedAt']));
        $to = self::utcMillis($payload['to']);
        $operations = array_column($payload['operations'], null, 'operationId');
        $routes = [];
        $previousStart = null;
        foreach ($data['routes'] as $route) {
            self::check(is_array($route) && is_array($route['segments'] ?? null)
                && array_is_list($route['segments']) && count($route['segments']) === count($operations));
            $routeStart = self::utcMillis($route['start'] ?? null);
            $routeEnd = self::utcMillis($route['end'] ?? null);
            self::check($routeStart !== null && $routeEnd !== null && $routeStart >= $from
                && $routeEnd <= $to && $routeEnd > $routeStart
                && ($previousStart === null || $routeStart > $previousStart));
            $previousStart = $routeStart;
            $seen = [];
            $segments = [];
            $end = null;
            foreach ($route['segments'] as $segment) {
                self::check(is_array($segment)
                    && is_string($segment['operationId'] ?? null) && isset($operations[$segment['operationId']])
                    && !isset($seen[$segment['operationId']])
                    && is_string($segment['workplaceId'] ?? null)
                    && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $segment['workplaceId']) === 1);
                $operation = $operations[$segment['operationId']];
                self::check(array_diff($operation['dependsOn'], array_keys($seen)) === []);
                $start = self::utcMillis($segment['start'] ?? null);
                $stop = self::utcMillis($segment['end'] ?? null);
                $reserved = intdiv($operation['durationMinutes'] + 14, 15) * 15;
                self::check($start !== null && $stop !== null
                    && $start >= $routeStart && $stop <= $routeEnd
                    && ($end === null ? $start === $routeStart : $start >= $end)
                    && ($start + $data['utcOffset'] * 60000) % 900000 === 0
                    && ($segment['durationMinutes'] ?? null) === $operation['durationMinutes']
                    && ($segment['reservedMinutes'] ?? null) === $reserved
                    && self::validSegmentTiming($segment, $data['utcOffset']));
                $seen[$segment['operationId']] = true;
                $end = $stop;
                $segments[] = array_intersect_key($segment, array_flip([
                    'operationId', 'workplaceId', 'start', 'end', 'durationMinutes', 'reservedMinutes', 'workIntervals',
                ]));
            }
            self::check($end === $routeEnd);
            $routes[] = ['start' => $route['start'], 'end' => $route['end'], 'segments' => $segments];
        }

        $capabilities = [];
        if (isset($data['capabilities'])) {
            $catalog = $data['capabilities'];
            self::check(is_array($catalog) && is_int($catalog['dayStart'] ?? null)
                && is_int($catalog['dayEnd'] ?? null) && $catalog['dayStart'] >= 0
                && $catalog['dayEnd'] <= 1440 && $catalog['dayEnd'] > $catalog['dayStart']
                && is_bool($catalog['truncated'] ?? null) && is_array($catalog['posts'] ?? null)
                && array_is_list($catalog['posts']) && count($catalog['posts']) <= 100);
            $posts = [];
            foreach ($catalog['posts'] as $post) {
                self::check(is_array($post) && is_string($post['id'] ?? null)
                    && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $post['id']) === 1
                    && is_string($post['name'] ?? null) && mb_strlen($post['name']) <= 255
                    && is_array($post['groups'] ?? null) && array_is_list($post['groups'])
                    && count($post['groups']) <= 100);
                foreach ($post['groups'] as $group) {
                    self::check(is_string($group) && mb_strlen($group) <= 255);
                }
                $posts[] = ['id' => $post['id'], 'name' => $post['name'], 'groups' => $post['groups']];
            }
            $capabilities = ['capabilities' => [
                'dayStart' => $catalog['dayStart'], 'dayEnd' => $catalog['dayEnd'],
                'truncated' => $catalog['truncated'], 'posts' => $posts,
            ]];
        }
        return [
            'version' => 1, 'connectionId' => $payload['connectionId'], 'advisory' => true,
            'generatedAt' => $data['generatedAt'], 'utcOffset' => $data['utcOffset'], 'routes' => $routes,
        ] + $capabilities;
    }
}

