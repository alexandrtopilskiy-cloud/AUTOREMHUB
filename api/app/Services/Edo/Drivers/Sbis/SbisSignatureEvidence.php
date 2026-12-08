<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

/** Подтверждение УКЭП оператором: флаг этапа «не требует» не запрещает УКЭП. */
final class SbisSignatureEvidence
{
    /** В полном чтении подписи могут находиться как в документе, так и в этапе. */
    public static function attachments(array $document): array
    {
        $rows = SbisSigningResponse::attachments($document, []);
        foreach (SbisSigningResponse::objects($document['Этап'] ?? []) as $stage) {
            foreach (SbisSigningResponse::attachments($document, $stage) as $id => $row) {
                $rows[$id] = array_replace_recursive($rows[$id] ?? [], $row);
            }
        }

        return $rows;
    }

    public static function contains(array $document, array $sign): bool
    {
        $thumbprint = strtoupper((string) ($sign['certificate'] ?? ''));
        if ($thumbprint === '') {
            return false;
        }
        $rows = self::attachments($document);
        foreach ((array) $sign['attachments'] as $id) {
            $found = false;
            foreach (SbisSigningResponse::objects($rows[$id]['Подпись'] ?? []) as $signature) {
                $certificate = $signature['Сертификат'] ?? [];
                if (
                    ($certificate['Квалифицированный'] ?? '') === 'Да'
                    && strtoupper((string) ($certificate['Отпечаток'] ?? '')) === $thumbprint
                ) {
                    $found = true;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return !empty($sign['attachments']);
    }

    public static function signedBy(array $document, string $inn): bool
    {
        if ($inn === '') {
            return false;
        }
        $primary = array_filter(self::attachments($document), static fn (array $row): bool =>
            ($row['Служебный'] ?? 'Нет') !== 'Да' && ($row['Удален'] ?? 'Нет') !== 'Да');
        $pdfs = array_filter($primary, static fn (array $row): bool =>
            (bool) preg_match('/\.pdf$/iu', (string) ($row['Файл']['Имя'] ?? $row['Название'] ?? '')));
        if ($pdfs !== []) {
            // Подпись только одного файла из комплекта не завершает документ.
            foreach ($pdfs as $row) {
                if (!self::rowSignedBy($row, $inn)) {
                    return false;
                }
            }

            return true;
        }
        foreach ($primary as $row) {
            if (self::rowSignedBy($row, $inn)) {
                return true;
            }
        }

        return false;
    }

    private static function rowSignedBy(array $row, string $inn): bool
    {
        foreach (SbisSigningResponse::objects($row['Подпись'] ?? []) as $signature) {
            $certificate = $signature['Сертификат'] ?? [];
            if (($certificate['Квалифицированный'] ?? '') !== 'Да') {
                continue;
            }
            if (($certificate['ИНН'] ?? '') === $inn) {
                return true;
            }
            foreach (SbisSigningResponse::objects($certificate['Доверенность'] ?? []) as $authority) {
                if (($authority['ИННДоверителя'] ?? '') === $inn) {
                    return true;
                }
            }
        }

        return false;
    }
}
