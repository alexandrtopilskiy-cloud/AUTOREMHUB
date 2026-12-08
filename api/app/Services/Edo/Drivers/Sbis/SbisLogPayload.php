<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

/** Полная структура RPC для диагностики, без файлов, подписей и секретов. */
final class SbisLogPayload
{
    /** Свободный текст ошибок не должен раскрывать подписанные URL/секреты. */
    public static function text(string $value): string
    {
        $value = preg_replace('~https?://[^\s<>"\x27]+~iu', '[redacted-url]', $value);
        $value = preg_replace('/Bearer\s+[^\s,;]+/iu', 'Bearer [redacted]', $value);
        $value = preg_replace(
            '/("(?:password|пароль|token|secret|pin)"\s*:\s*")[^"]*(")/iu',
            '$1[redacted]$2',
            $value,
        );
        $value = preg_replace(
            '/((?:password|пароль|token|secret|pin)\s*[:=]\s*)[^\s,;]+/iu',
            '$1[redacted]',
            $value,
        );

        return preg_replace('/[A-Za-z0-9+\/_=-]{160,}/', '[redacted-long-value]', $value);
    }

    public static function redact(mixed $value): mixed
    {
        if (!is_array($value)) {
            return is_string($value) ? self::text($value) : $value;
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (preg_match('/ДвоичныеДанные|Пароль|password|token|session|сесси|Ссылка|^Хеш$|^(?:authorization|cookie|secret|pin|login|Логин|signature|signature_base64|file_content|xml_content|private_key|api_key)$/iu', (string) $key)) {
                $result[$key] = ['redacted' => true, 'length' => is_string($item) ? strlen($item) : null];
            } else {
                $result[$key] = self::redact($item);
            }
        }

        return $result;
    }
}
