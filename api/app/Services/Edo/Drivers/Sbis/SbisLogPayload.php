<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

/** Полная структура RPC для диагностики, без файлов, подписей и секретов. */
final class SbisLogPayload
{
    public static function redact(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (preg_match('/ДвоичныеДанные|Пароль|password|token|session|сесси|Ссылка|^Хеш$/iu', (string) $key)) {
                $result[$key] = ['redacted' => true, 'length' => is_string($item) ? strlen($item) : null];
            } else {
                $result[$key] = self::redact($item);
            }
        }

        return $result;
    }
}
