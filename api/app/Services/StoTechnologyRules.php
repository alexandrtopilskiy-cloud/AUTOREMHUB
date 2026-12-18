<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use JsonException;

/** Server-owned, tenant-scoped precedence configuration; elapsed duration
 * remains explicit for a whole saved work line. No implicit norm conversion. */
final class StoTechnologyRules
{
    /** A malformed deployment configuration must not silently enable manual planning. */
    public static function configuredFor(int $tenantId): bool
    {
        try {
            return self::rulesFor($tenantId) !== null;
        } catch (ApiException) {
            return true;
        }
    }

    private static function invalid(): never
    {
        throw new ApiException(422, 'STO_TECH_RULES_INVALID', 'Проверьте технологические правила планирования СТО.');
    }

    /** Null means the tenant has not configured rules; an explicit empty map
     * is configured but cannot cover any work. No shared cross-tenant default. */
    private static function rulesFor(int $tenantId): ?array
    {
        $raw = config('sto_integration.technology_rules_json');
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            $root = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException|\TypeError) {
            self::invalid();
        }
        if (!$root instanceof \stdClass) {
            self::invalid();
        }
        $key = (string) $tenantId;
        if (!property_exists($root, $key)) {
            return null;
        }
        $rules = $root->{$key};
        if (!$rules instanceof \stdClass) {
            self::invalid();
        }
        $rules = get_object_vars($rules);
        foreach ($rules as $code => $deps) {
            if (!is_string($code) || !preg_match('/^[A-Z]{2}-[0-9]{5}$/D', $code)
                || !is_array($deps) || !array_is_list($deps)) {
                self::invalid();
            }
            $seen = [];
            foreach ($deps as $dep) {
                if (!is_string($dep) || $dep === $code || !array_key_exists($dep, $rules) || isset($seen[$dep])) {
                    self::invalid();
                }
                $seen[$dep] = true;
            }
        }
        // Reject a cycle even if its members are absent from this request.
        // DFS with explicit visitation also handles transitive dependencies.
        $state = [];
        $ancestors = [];
        $visit = static function (string $code) use (&$visit, &$state, &$ancestors, $rules): array {
            if (($state[$code] ?? 0) === 1) {
                self::invalid();
            }
            if (($state[$code] ?? 0) === 2) {
                return $ancestors[$code];
            }
            $state[$code] = 1;
            $prior = [];
            foreach ($rules[$code] as $dep) {
                $prior[$dep] = true;
                foreach ($visit($dep) as $ancestor) {
                    $prior[$ancestor] = true;
                }
            }
            $state[$code] = 2;
            return $ancestors[$code] = array_keys($prior);
        };
        foreach (array_keys($rules) as $code) {
            $visit($code);
        }
        return $ancestors;
    }

    /** Each configured predecessor (including transitive ones) means all matching saved lines, when
     * present in this request. A missing work mapping is not independence. */
    public static function dependencies(int $tenantId, array $codesByLine): ?array
    {
        $rules = self::rulesFor($tenantId);
        if ($rules === null) {
            return null;
        }
        $result = [];
        foreach ($codesByLine as $id => $code) {
            if (!array_key_exists($code, $rules)) {
                throw new ApiException(422, 'STO_TECH_RULES_MISSING', 'Для работы не настроено технологическое правило.',
                    ['operationId' => $id]);
            }
            $result[$id] = [];
            foreach ($codesByLine as $otherId => $otherCode) {
                if (in_array($otherCode, $rules[$code], true)) {
                    $result[$id][] = $otherId;
                }
            }
        }
        return $result;
    }
}
