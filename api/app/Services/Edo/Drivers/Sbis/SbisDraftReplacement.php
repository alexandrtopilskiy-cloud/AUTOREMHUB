<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

use App\Enums\Edo\EdoDocumentStatus;
use App\Exceptions\ApiException;
use App\Models\EdoDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Замена старого SimpleDoc новым черновиком: изменение «Тип» старого ID СБИС игнорирует. */
final class SbisDraftReplacement
{
    public function replace(EdoDocument $document, array $original, SbisClient $client): array
    {
        $result = Cache::lock('edo:sbis:draft-replacement:' . $document->id, 240)->get(
            fn (): array => $this->replaceLocked($document, $original, $client),
        );
        if ($result === false) {
            throw new ApiException(
                409,
                'EDO_DOCUMENT_BUSY',
                'Черновик уже подготавливается. Повторите попытку через несколько секунд.',
            );
        }

        return $result;
    }

    private function replaceLocked(EdoDocument $document, array $original, SbisClient $client): array
    {
        $trace = app(\App\Services\Edo\EdoDiagnostics::class);
        $trace->checkpoint('replacement.inspect_source');
        $oldId = (string) $document->external_id;
        $document->refresh();
        if ($document->external_id !== $oldId) {
            return SbisSigningResponse::document($client->readDocument((string) $document->external_id));
        }
        $status = SbisDocumentWorkflow::statusFromState(
            (string) ($original['Состояние']['Название'] ?? ''),
            SbisDocumentWorkflow::SENDER,
        );
        $meta = is_array($document->meta) ? $document->meta : [];
        if ($status !== EdoDocumentStatus::Draft || !empty($meta['ukep'])) {
            throw new ApiException(
                422,
                'EDO_ROUTE_NOT_READY',
                'Заменять можно только неподписанный, неотправленный черновик.',
            );
        }
        $files = $this->files($original, $client);
        $fingerprint = $this->fingerprint($files, $original);
        $type = SbisProvider::nonFormalizedType($document->document_type);
        $pending = $meta['sbis_draft_replacement'] ?? null;
        $newReservation = !is_array($pending);
        if ($newReservation) {
            $pending = [
                'id' => (string) Str::uuid(), 'sourceId' => $oldId, 'type' => $type,
                'fingerprint' => $fingerprint,
                'attachmentIds' => array_map(static fn (): string => (string) Str::uuid(), $files),
            ];
            // Сохраняем ID до RPC: при потерянном ответе не создаём следующий документ.
            $meta['sbis_draft_replacement'] = $pending;
            $document->forceFill(['meta' => $meta])->save();
        }
        if ($pending['sourceId'] !== $oldId || $pending['type'] !== $type || $pending['fingerprint'] !== $fingerprint) {
            throw new ApiException(
                409,
                'EDO_ATTACHMENT_CHANGED',
                'Исходный черновик изменился во время подготовки замены. Подписание остановлено.',
            );
        }

        $trace->checkpoint('replacement.reserved', [
            'old_document_id' => $oldId, 'replacement_id' => $pending['id'],
            'expected_type' => $type, 'new_reservation' => $newReservation,
        ]);
        $candidate = null;
        if (!$newReservation) {
            $trace->checkpoint('replacement.recover_pending');
            try {
                $candidate = SbisSigningResponse::document($client->readDocument($pending['id']));
            } catch (SbisRpcException $e) {
                if (!$e->isDocumentMissing()) {
                    throw $e;
                }
                $trace->checkpoint('replacement.retry_reserved_id');
            }
        }
        if ($candidate === null) {
            $attachments = [];
            foreach ($files as $oldAttachmentId => $file) {
                $attachments[] = ['Идентификатор' => $pending['attachmentIds'][$oldAttachmentId], 'Файл' => $file];
            }
            $trace->checkpoint('replacement.create_document');
            $client->request('СБИС.ЗаписатьДокумент', ['Документ' => [
                'Идентификатор' => $pending['id'], 'Тип' => $type,
                'Дата' => $original['Дата'] ?? $document->document_date->format('d.m.Y'),
                'Номер' => $original['Номер'] ?? $document->number,
                'Примечание' => $original['Примечание'] ?? '',
                'НашаОрганизация' => $this->party($original['НашаОрганизация'] ?? []),
                'Контрагент' => $this->party($original['Контрагент'] ?? []),
                'Вложение' => $attachments,
            ]]);
            $candidate = SbisSigningResponse::document($client->readDocument($pending['id']));
        }
        $trace->checkpoint('replacement.validate_document', [
            'actual_type' => $candidate['Тип'] ?? null, 'actual_id' => $candidate['Идентификатор'] ?? null,
        ]);
        if (($candidate['Идентификатор'] ?? '') !== $pending['id'] || ($candidate['Тип'] ?? '') !== $type) {
            throw new ApiException(
                422,
                'EDO_ROUTE_NOT_READY',
                'СБИС не подтвердил тип нового черновика. Старый документ не изменён и не отправлен.',
            );
        }
        if (
            SbisDocumentWorkflow::statusFromState(
                (string) ($candidate['Состояние']['Название'] ?? ''),
                SbisDocumentWorkflow::SENDER,
            ) !== EdoDocumentStatus::Draft
        ) {
            throw new ApiException(
                409,
                'EDO_REPLACEMENT_CHANGED',
                'Новый черновик уже обработан в СБИС. Автоматическая перезапись запрещена.',
            );
        }
        foreach (['НашаОрганизация', 'Контрагент'] as $party) {
            $source = $original[$party]['СвЮЛ']['ИНН'] ?? $original[$party]['СвФЛ']['ИНН'] ?? '';
            $target = $candidate[$party]['СвЮЛ']['ИНН'] ?? $candidate[$party]['СвФЛ']['ИНН'] ?? '';
            if ($source === '' || $target !== $source) {
                throw new ApiException(
                    409,
                    'EDO_PARTY_MISMATCH',
                    'Стороны нового черновика не совпадают с исходным документом.',
                );
            }
        }
        if (($candidate['Номер'] ?? '') !== ($original['Номер'] ?? $document->number)) {
            throw new ApiException(
                409,
                'EDO_REPLACEMENT_CHANGED',
                'Номер нового черновика не совпадает с исходным документом.',
            );
        }
        $candidateFiles = $this->files($candidate, $client);
        foreach ($files as $oldAttachmentId => $file) {
            $copy = $candidateFiles[$pending['attachmentIds'][$oldAttachmentId]] ?? null;
            if ($copy === null || $copy['ДвоичныеДанные'] !== $file['ДвоичныеДанные']) {
                throw new ApiException(
                    409,
                    'EDO_ATTACHMENT_CHANGED',
                    'СБИС не подтвердил сохранность всех файлов в новом черновике.',
                );
            }
        }
        if (count($candidateFiles) !== count($files)) {
            throw new ApiException(
                409,
                'EDO_ATTACHMENT_CHANGED',
                'Комплект файлов нового черновика отличается от исходного.',
            );
        }
        $meta['sbis_superseded_drafts'][] = [
            'id' => $oldId, 'revisionId' => SbisSigningResponse::revision($original),
            'replacementId' => $pending['id'], 'at' => now()->toISOString(),
        ];
        unset(
            $meta['sbis_draft_replacement'],
            $meta['sign'],
            $meta['receiver_external_id'],
            $meta['receiver_url'],
            $meta['sign_check'],
            $meta['sbis_read'],
            $meta['sbis_state'],
        );
        $meta['url'] = $candidate['СсылкаДляНашаОрганизация'] ?? null;
        $document->forceFill([
            'external_id' => $pending['id'], 'external_uuid' => $pending['id'], 'meta' => $meta,
            'status' => EdoDocumentStatus::Draft, 'sent_at' => null,
        ])->save();
        $trace->bindDocument($document, SbisDocumentWorkflow::SENDER);
        $trace->checkpoint('replacement.activated');
        Log::channel('edo')->info('SBIS: неподписанный SimpleDoc заменён новым черновиком', [
            'old_document_id' => $oldId, 'new_document_id' => $pending['id'], 'type' => $type,
        ]);

        return $candidate;
    }

    /** Читаем оригинальные байты, не печатную форму и не локальную копию. */
    private function files(array $document, SbisClient $client): array
    {
        $files = [];
        foreach (SbisSigningResponse::attachments($document, []) as $id => $row) {
            if (($row['Удален'] ?? 'Нет') === 'Да') {
                continue;
            }
            if (!empty($row['Подпись'])) {
                throw new ApiException(
                    422,
                    'EDO_DRAFT_ALREADY_SIGNED',
                    'Черновик уже содержит подписи. Автоматическая замена запрещена.',
                );
            }
            if (($row['Зашифрован'] ?? 'Нет') === 'Да') {
                throw new ApiException(
                    422,
                    'EDO_DOCUMENT_ENCRYPTED',
                    'Зашифрованный черновик нельзя автоматически заменить.',
                );
            }
            $file = $row['Файл'] ?? [];
            $content = (string) ($file['ДвоичныеДанные'] ?? '');
            if ($content === '' && !empty($file['Ссылка'])) {
                $content = $client->downloadBase64($file['Ссылка']);
            }
            $bytes = base64_decode($content, true);
            if ($bytes === false || $bytes === '') {
                throw new ApiException(
                    422,
                    'EDO_ATTACHMENT_CONTENT_MISSING',
                    'Не удалось прочитать все файлы черновика СБИС.',
                );
            }
            $files[$id] = ['Имя' => $file['Имя'] ?? $row['Название'] ?? $id, 'ДвоичныеДанные' => base64_encode($bytes)];
        }
        if ($files === []) {
            throw new ApiException(
                422,
                'EDO_NOTHING_TO_SIGN',
                'В черновике СБИС нет файлов для подписи.',
            );
        }

        return $files;
    }

    private function fingerprint(array $files, array $original): string
    {
        ksort($files);

        $parties = [];
        foreach (['НашаОрганизация', 'Контрагент'] as $key) {
            $parties[$key] = $this->party($original[$key] ?? []);
            foreach ($parties[$key] as &$party) {
                if (is_array($party)) {
                    ksort($party);
                }
            }
            unset($party);
        }

        return hash('sha256', json_encode([
            'files' => $files, 'parties' => $parties,
            'number' => $original['Номер'] ?? '', 'date' => $original['Дата'] ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    private function party(array $party): array
    {
        $result = [];
        foreach (['СвЮЛ', 'СвФЛ'] as $kind) {
            if (isset($party[$kind]) && is_array($party[$kind])) {
                $fields = array_intersect_key($party[$kind], array_flip([
                    'ИНН', 'КПП', 'Название', 'Имя', 'Фамилия', 'Отчество', 'КодСтраны', 'ЧастноеЛицо',
                ]));
                $result[$kind] = array_map(static fn ($value): string => trim((string) $value), $fields);
            }
        }
        if (!empty($party['Идентификатор'])) {
            $result['Идентификатор'] = $party['Идентификатор'];
        }

        return $result;
    }
}
