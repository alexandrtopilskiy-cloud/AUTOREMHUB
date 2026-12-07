<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

use App\Exceptions\ApiException;

/** Нормализует объект/массив и обёртку «Документ», не теряя остальные этапы. */
final class SbisSigningResponse
{
    public static function objects(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [$value];
    }

    public static function document(array $response): array
    {
        if (array_is_list($response) && $response !== []) {
            if (count($response) !== 1 || !is_array($response[0])) {
                throw new ApiException(422, 'EDO_AMBIGUOUS_RESPONSE', 'СБИС вернул несколько документов вместо одного.');
            }
            $response = $response[0];
        }

        if (isset($response['Документ']) && is_array($response['Документ'])) {
            $documents = self::objects($response['Документ']);
            if (count($documents) > 1) {
                throw new ApiException(422, 'EDO_AMBIGUOUS_RESPONSE', 'СБИС вернул несколько документов вместо одного.');
            }
            unset($response['Документ']);
            $document = $documents[0] ?? [];
            foreach (['Этап', 'Вложение'] as $key) {
                if (($document[$key] ?? null) === [] && !empty($response[$key])) {
                    unset($document[$key]);
                }
            }
            $response = array_replace($response, $document);
        }

        return $response;
    }

    public static function revision(array $document): string
    {
        $revision = self::objects($document['Редакция'] ?? null)[0] ?? [];

        return (string) ($revision['Идентификатор'] ?? '');
    }

    public static function address(string $documentId, string $revisionId): array
    {
        return $revisionId !== ''
            ? ['Редакция' => ['Идентификатор' => $revisionId]]
            : ['Идентификатор' => $documentId];
    }

    public static function stage(array $document, array $requested): array
    {
        $stages = self::objects($document['Этап'] ?? []);
        $id = (string) ($requested['Идентификатор'] ?? '');
        $matches = array_values(array_filter($stages, static function (array $stage) use ($requested, $id): bool {
            if ($id !== '') {
                return (string) ($stage['Идентификатор'] ?? '') === $id;
            }

            return ($stage['Название'] ?? '') === ($requested['Название'] ?? '');
        }));
        if ($matches === [] && count($stages) === 1 && $id === '') {
            $matches = $stages;
        }
        if (count($matches) > 1) {
            throw new ApiException(422, 'EDO_AMBIGUOUS_STAGE', 'В СБИС несколько подходящих этапов. Нужен идентификатор этапа.');
        }

        return $matches[0] ?? [];
    }

    /** Ссылки этапа и данные документа объединяются по ID, включая пустой массив этапа. */
    public static function attachments(array $document, array $stage): array
    {
        $result = [];
        $stageRows = self::objects($stage['Вложение'] ?? []);
        foreach (array_merge(self::objects($document['Вложение'] ?? []), $stageRows) as $row) {
            $id = (string) ($row['Идентификатор'] ?? '');
            if ($id === '') {
                throw new ApiException(422, 'EDO_ATTACHMENT_ID_MISSING', 'В ответе СБИС у вложения нет идентификатора.');
            }
            $result[$id] = array_replace_recursive($result[$id] ?? [], $row);
        }

        if ($stageRows !== []) {
            $result = array_intersect_key($result, array_flip(array_column($stageRows, 'Идентификатор')));
        }

        return $result;
    }
}
