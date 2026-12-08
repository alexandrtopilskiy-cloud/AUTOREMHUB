<?php

declare(strict_types=1);

namespace App\Services\Edo\Drivers\Sbis;

use App\Enums\Edo\EdoDocumentStatus;
use App\Enums\Edo\EdoProvider;
use App\Exceptions\ApiException;
use App\Models\EdoDocument;
use App\Models\Organization;
use App\Services\Edo\EdoDispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Документооборот СБИС по документу: подписание УКЕП на стороне браузера
 * (КриптоПро ЭЦП Browser plug-in) и обработка изменений.
 *
 *   1. prepare(): СБИС.ПодготовитьДействие — сервер СБИС формирует вложения
 *      этапа (у отправителя — «Отправка/Отправить», у получателя — этап
 *      утверждения), их содержимое уходит в браузер на подпись.
 *   2. execute(): СБИС.ВыполнитьДействие с подписями вложений — документ
 *      уходит получателю (или утверждается получателем).
 *   3. applyChange(): документ из СБИС.СписокИзменений — обновление статуса,
 *      а у получателя — привязка его идентификатора документа.
 */
final class SbisDocumentWorkflow
{
    public const SENDER = 'sender';
    public const RECEIVER = 'receiver';

    /** Порядок статусов: более поздний этап не откатывается более ранним. */
    private const RANK = [
        'draft' => 0, 'to_sign' => 1, 'prepared' => 1, 'waiting_for_send' => 2,
        'sended' => 3, 'delivered' => 4, 'received' => 5, 'on_agreement' => 5,
        'clarification_requested' => 6, 'unknown' => 0,
        'signed' => 8, 'accepted' => 8, 'rejected' => 8,
        'requested_avoidance' => 9, 'on_revocation' => 9, 'rejected_avoidance' => 9,
        'accepted_avoidance' => 10, 'revoked' => 10,
    ];

    public function __construct(
        private readonly SbisClientFactory $clients,
    ) {
    }

    /** Подписание отключено заглушкой (EDO_SIGNING=stub). */
    public static function signingStubbed(): bool
    {
        return !app()->environment('production') && config('edo.signing', 'cryptopro') !== 'cryptopro';
    }

    /**
     * Заглушка подписания: ПодготовитьДействие в СБИС выполнен (prepare()),
     * подпись и ВыполнитьДействие пропускаются, результат проверки — в meta.
     *
     * @param array{side: string, action: string, stage: string, attachments: array<int, array{id: string, name: string, content: string}>} $prepared
     *
     * @return array<string, mixed>
     */
    public function stub(EdoDocument $document, array $prepared): array
    {
        $check = [
            'at'          => now()->toISOString(),
            'side'        => $prepared['side'],
            'action'      => $prepared['action'],
            'stage'       => $prepared['stage'],
            'attachments' => array_map(
                fn (array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'bytes' => (int) floor(strlen($a['content']) * 3 / 4)],
                $prepared['attachments'],
            ),
        ];

        $meta = $this->meta($document);
        unset($meta['sign']);
        $meta['sign_check'] = $check;
        $document->forceFill(['meta' => $meta])->save();

        Log::channel('edo')->info("SBIS: заглушка подписи {$document->number} — СБИС подготовил «{$check['action']}», подпись и отправка пропущены", ['side' => $check['side'], 'attachments' => count($check['attachments'])]);

        return $check;
    }

    /** Сторона документооборота организации: отправитель или получатель. */
    public static function side(EdoDocument $document, int $organizationId): ?string
    {
        return match (true) {
            $document->organization_id === $organizationId => self::SENDER,
            $document->counterparty_id === $organizationId => self::RECEIVER,
            default => null,
        };
    }

    /**
     * Подготовка подписания. Возвращает вложения, которые нужно подписать.
     *
     * @return array{alreadyCompleted: true}|array{side: string, action: string, stage: string, attachments: array}
     */
    public function prepare(EdoDocument $document, Organization $actor, ?string $thumbprint = null): array
    {
        $side = $this->assertSbis($document, $actor);
        $documentId = $this->documentId($document, $side);
        $client = $this->clients->make($actor);
        // Старую подготовку нельзя использовать после ошибки или повторного запроса.
        $meta = $this->meta($document);
        unset($meta['sign']);
        $document->forceFill(['meta' => $meta])->save();
        $read = SbisSigningResponse::document($client->readDocument($documentId));
        if ($this->completed($document, $read, $side)) {
            return ['alreadyCompleted' => true];
        }
        $read = $this->upgradeUnsignedDraft($document, $read, $client, $side);
        $revisionId = SbisSigningResponse::revision($read);
        $stage = $this->signingStage($read, $side);
        if ($thumbprint !== null && $thumbprint !== '') {
            $stage['Действие'][0]['Сертификат'] = ['Отпечаток' => $thumbprint];
        }
        $prepared = SbisSigningResponse::document($client->request('СБИС.ПодготовитьДействие', [
            'Документ' => [...SbisSigningResponse::address($documentId, $revisionId), 'Этап' => $stage],
        ]));
        if ($this->completed($document, $prepared, $side)) {
            return ['alreadyCompleted' => true];
        }
        $preparedRevision = SbisSigningResponse::revision($prepared);
        if ($revisionId !== '' && $preparedRevision !== '' && $revisionId !== $preparedRevision) {
            throw new ApiException(409, 'EDO_REVISION_CHANGED', 'Редакция документа в СБИС изменилась. Подготовьте подпись заново.');
        }
        $revisionId = $preparedRevision !== '' ? $preparedRevision : $revisionId;
        $preparedStage = SbisSigningResponse::stage($prepared, $stage);
        if ($preparedStage === [] && $this->list($prepared['Этап'] ?? []) !== []) {
            throw new ApiException(409, 'EDO_STAGE_CHANGED', 'СБИС подготовил другой этап. Обновите документ.');
        }
        $preparedActions = $this->list($preparedStage['Действие'] ?? []);
        if ($preparedActions !== []) {
            $matching = array_values(array_filter($preparedActions, static fn (array $action): bool =>
                ($action['Название'] ?? '') === $stage['Действие'][0]['Название']));
            if ($matching === []) {
                throw new ApiException(409, 'EDO_STAGE_CHANGED', 'СБИС подготовил другое действие. Обновите документ.');
            }
        }
        $stageId = (string) ($preparedStage['Идентификатор'] ?? ($stage['Идентификатор'] ?? ''));
        $stageName = (string) ($preparedStage['Название'] ?? $stage['Название'] ?? '');
        $action = (string) $stage['Действие'][0]['Название'];
        $rows = $this->signingRows($prepared, $preparedStage, $side);
        if (!$this->hasSigningFiles($rows)) {
            // Повторно читаем только после подготовки: локальный PDF/старый XML подписывать нельзя.
            $fresh = SbisSigningResponse::document($client->readDocument($documentId));
            if ($this->completed($document, $fresh, $side)) {
                return ['alreadyCompleted' => true];
            }
            $freshRevision = SbisSigningResponse::revision($fresh);
            if ($revisionId !== '' && $freshRevision !== '' && $revisionId !== $freshRevision) {
                throw new ApiException(409, 'EDO_REVISION_CHANGED', 'Редакция документа в СБИС изменилась. Подготовьте подпись заново.');
            }
            $revisionId = $freshRevision !== '' ? $freshRevision : $revisionId;
            $freshStage = SbisSigningResponse::stage($fresh, ['Идентификатор' => $stageId, 'Название' => $stageName]);
            if ($freshStage === [] && $this->list($fresh['Этап'] ?? []) !== []) {
                throw new ApiException(409, 'EDO_STAGE_CHANGED', 'Этап документа в СБИС изменился. Подготовьте подпись заново.');
            }
            $rows = array_replace_recursive($this->signingRows($fresh, $freshStage, $side), $rows);
        }
        $attachments = $this->signingFiles($rows, $client);
        if ($attachments === []) {
            Log::channel('edo')->warning('SBIS: нет вложений для подписи после повторного чтения', [
                'organization_id' => $actor->id, 'document_id' => $documentId,
                'revision_id' => $revisionId, 'stage_id' => $stageId,
                'stage_count' => count($this->list($prepared['Этап'] ?? [])),
                'response' => SbisLogPayload::redact($prepared),
            ]);
            throw new ApiException(422, 'EDO_NOTHING_TO_SIGN', 'СБИС не вернул вложений для подписи. Проверьте документ в СБИС.');
        }

        $businessHashes = [];
        foreach ($attachments as $attachment) {
            if (preg_match('/\.pdf$/iu', $attachment['name'])) {
                $businessHashes[] = hash('sha256', base64_decode($attachment['content'], true));
            }
        }
        sort($businessHashes);
        $meta = $this->meta($document);
        $senderHashes = $meta['ukep'][self::SENDER]['businessHashes'] ?? [];
        if ($side === self::RECEIVER && $senderHashes !== [] && $businessHashes !== $senderHashes) {
            throw new ApiException(409, 'EDO_ATTACHMENT_CHANGED', 'PDF отличается от подписанного отправителем. Требуется новая подпись отправителя.');
        }
        if ($side === self::SENDER && !empty($meta['ukep']) && $businessHashes !== $senderHashes) {
            unset($meta['ukep']);
        }

        $document->forceFill(['meta' => [
            ...$meta,
            'sign' => [
                'side'        => $side,
                'documentId'  => $documentId,
                'revisionId'  => $revisionId,
                'stageId'     => $stageId,
                'stageName'   => $stageName,
                'action'      => $action,
                'attachments' => array_column($attachments, 'id'),
                'preparedAt'  => now()->toISOString(),
                'certificate' => $thumbprint,
                'businessHashes' => $businessHashes,
                'hashes' => array_column(array_map(static fn (array $file): array => [
                    'id' => $file['id'], 'hash' => hash('sha256', base64_decode($file['content'], true)),
                ], $attachments), 'hash', 'id'),
                'actorId' => $actor->id,
                'accountKey' => $actor->edoAccountKey(),
            ],
        ]])->save();

        Log::channel('edo')->info("SBIS: подготовлено «{$action}» для {$document->number}", ['side' => $side, 'attachments' => count($attachments)]);

        return ['side' => $side, 'action' => $action, 'stage' => $stageName, 'attachments' => $attachments];
    }

    /**
     * Выполнение действия с подписями вложений (base64 открепленной CMS).
     *
     * @param array<string, string> $signatures идентификатор вложения → подпись
     */
    public function execute(EdoDocument $document, Organization $actor, array $signatures): EdoDocument
    {
        $side = $this->assertSbis($document, $actor);
        $sign = $this->meta($document)['sign'] ?? null;

        if (
            !is_array($sign) || ($sign['side'] ?? null) !== $side
            || empty($sign['attachments']) || empty($sign['documentId'])
        ) {
            throw new ApiException(422, 'EDO_NOT_PREPARED', 'Документ не подготовлен к подписанию. Нажмите кнопку ещё раз.');
        }

        if (isset($sign['accountKey']) && $sign['accountKey'] !== $actor->edoAccountKey()) {
            throw new ApiException(409, 'EDO_ACCOUNT_CHANGED', 'Кабинет СБИС изменён. Подготовьте документ заново.');
        }

        $missing = array_diff((array) $sign['attachments'], array_keys(array_filter($signatures)));
        if ($missing !== []) {
            throw new ApiException(422, 'EDO_SIGNATURE_MISSING', 'Подписаны не все вложения документа.');
        }

        if (array_diff(array_keys($signatures), (array) $sign['attachments']) !== []) {
            throw new ApiException(422, 'EDO_UNEXPECTED_SIGNATURE', 'Передана подпись неизвестного вложения.');
        }

        $client = $this->clients->make($actor);
        $read = SbisSigningResponse::document($client->readDocument((string) $sign['documentId']));
        if ($this->completed($document, $read, $side)) {
            $meta = $this->meta($document);
            unset($meta['sign']);
            $document->forceFill(['meta' => $meta])->save();

            return $document;
        }
        $revisionId = (string) ($sign['revisionId'] ?? '');
        $currentRevision = SbisSigningResponse::revision($read);
        if ($revisionId !== $currentRevision && ($revisionId !== '' || $currentRevision !== '')) {
            throw new ApiException(409, 'EDO_REVISION_CHANGED', 'Редакция документа в СБИС изменилась. Подготовьте подпись заново.');
        }

        $this->assertPreparedContent($sign, $read, $client);

        $stage = array_filter([
            'Идентификатор' => (string) ($sign['stageId'] ?? '') ?: null,
            'Название'      => (string) ($sign['stageName'] ?? '') ?: null,
            'Действие'      => [array_filter([
                'Название' => (string) $sign['action'],
                'Сертификат' => !empty($sign['certificate']) ? ['Отпечаток' => $sign['certificate']] : null,
            ], static fn ($value) => $value !== null)],
            'Вложение'      => array_map(
                fn (string $id): array => ['Идентификатор' => $id, 'Подпись' => [['Файл' => ['ДвоичныеДанные' => $signatures[$id]]]]],
                array_values((array) $sign['attachments']),
            ),
        ], fn ($value) => $value !== null);

        $address = SbisSigningResponse::address((string) $sign['documentId'], $revisionId);
        // Явная загрузка откреплённых подписей по документированной схеме.
        $uploaded = SbisSigningResponse::document($client->request('СБИС.ЗаписатьВложение', [
            'Документ' => [...$address, 'Вложение' => $stage['Вложение'],
                'Этап' => array_diff_key($stage, ['Вложение' => true, 'Действие' => true])],
        ]));
        $evidence = $this->confirmSignatures($uploaded, $sign, $client);
        $meta = $this->meta($document);
        $meta['ukep'][$side] = $evidence;
        $document->forceFill(['meta' => $meta])->save();
        $stage['Вложение'] = array_map(
            static fn (string $id): array => ['Идентификатор' => $id],
            array_values((array) $sign['attachments']),
        );
        $result = SbisSigningResponse::document($client->request('СБИС.ВыполнитьДействие', [
            'Документ' => [...$address, 'Этап' => $stage],
        ]));

        $state = is_array($result['Состояние'] ?? null) ? $result['Состояние'] : [];
        $status = self::statusFromState((string) ($state['Название'] ?? ''), $side);
        if ($status === null || in_array($status, [EdoDocumentStatus::Draft, EdoDocumentStatus::ToSign], true)) {
            $result = SbisSigningResponse::document($client->readDocument((string) $sign['documentId']));
            $state = is_array($result['Состояние'] ?? null) ? $result['Состояние'] : [];
            $status = self::statusFromState((string) ($state['Название'] ?? ''), $side);
        }
        $confirmed = $side === self::SENDER
            ? [EdoDocumentStatus::Sended, EdoDocumentStatus::Delivered, EdoDocumentStatus::Received,
                EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted]
            : [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted];
        if (!in_array($status, $confirmed, true)) {
            throw new ApiException(422, 'EDO_ACTION_NOT_CONFIRMED', 'СБИС пока не подтвердил выполнение действия. Обновите статус документа.');
        }

        $meta = $this->meta($document);
        unset($meta['sign']);
        $meta['sbis_state'] = self::stateMeta($state);
        $meta[$side . '_signed_at'] = now()->toISOString();
        if ($side === self::RECEIVER && is_string($result['СсылкаДляНашаОрганизация'] ?? null)) {
            $meta['receiver_url'] = $result['СсылкаДляНашаОрганизация'];
        }

        $status = $this->bilateralStatus($document, $status, $result);
        $this->applyStatus($document, $status);
        $document->forceFill([
            'meta'           => $meta,
            'sent_at'        => $side === self::SENDER ? ($document->sent_at ?? now()) : $document->sent_at,
            'signed_at'      => in_array($status, [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted], true)
                ? ($document->signed_at ?? now()) : null,
            'last_synced_at' => now(),
        ])->save();

        Log::channel('edo')->info("SBIS: выполнено «{$sign['action']}» для {$document->number}", ['side' => $side, 'status' => $document->status->value]);

        return $document;
    }

    /**
     * Документ из СБИС.СписокИзменений для организации $organization.
     *
     * @param array<string, mixed> $sbisDocument
     */
    public function applyChange(Organization $organization, array $sbisDocument): ?EdoDocument
    {
        $externalId = (string) ($sbisDocument['Идентификатор'] ?? '');
        if ($externalId === '') {
            return null;
        }

        $document = EdoDocument::query()
            ->where('tenant_id', $organization->tenant_id)
            ->where('provider', EdoProvider::Sbis->value)
            ->where(fn ($query) => $query
                ->where('organization_id', $organization->id)
                ->orWhere('counterparty_id', $organization->id))
            ->where(fn ($q) => $q
                ->where('external_id', $externalId)
                ->orWhereRaw("meta->>'receiver_external_id' = ?", [$externalId]))
            ->first();

        $incoming = mb_strtolower((string) ($sbisDocument['Направление'] ?? '')) === 'входящий';
        if ($document === null && $incoming && ($sbisDocument['Номер'] ?? '') !== '') {
            // Получатель видит документ под своим идентификатором — находим по номеру.
            $document = EdoDocument::query()
                ->where('tenant_id', $organization->tenant_id)
                ->where('provider', EdoProvider::Sbis->value)
                ->where('counterparty_id', $organization->id)
                ->where('number', (string) $sbisDocument['Номер'])
                ->whereNotNull('external_id')
                ->orderByDesc('id')
                ->first();
        }

        if ($document === null) {
            return null;
        }

        $side = self::side($document, $organization->id);
        $state = is_array($sbisDocument['Состояние'] ?? null) ? $sbisDocument['Состояние'] : [];
        $meta = $this->meta($document);

        if ($side === self::RECEIVER && $externalId !== $document->external_id) {
            $meta['receiver_external_id'] = $externalId;
        }
        $meta[$side === self::RECEIVER ? 'receiver_account_key' : 'sender_account_key'] = $organization->edoAccountKey();
        $link = $sbisDocument['СсылкаДляНашаОрганизация'] ?? null;
        if (is_string($link) && $link !== '') {
            $meta[$side === self::RECEIVER ? 'receiver_url' : 'url'] = $link;
        }
        $meta['sbis_state'] = self::stateMeta($state);
        $meta['events'] = $this->mergeEvents((array) ($meta['events'] ?? []), $this->list($sbisDocument['Событие'] ?? []), $side);

        $status = self::statusFromState((string) ($state['Название'] ?? ''), $side);
        if (
            in_array($status, [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted], true)
            && !(($meta['ukep'][self::SENDER]['confirmed'] ?? false) && ($meta['ukep'][self::RECEIVER]['confirmed'] ?? false))
        ) {
            $sbisDocument = SbisSigningResponse::document($this->clients->make($organization)->readDocument($externalId));
            $state = is_array($sbisDocument['Состояние'] ?? null) ? $sbisDocument['Состояние'] : [];
            $meta['sbis_state'] = self::stateMeta($state);
            $status = self::statusFromState((string) ($state['Название'] ?? ''), $side);
        }
        if ($status !== null) {
            $status = $this->bilateralStatus($document, $status, $sbisDocument);
            $this->applyStatus($document, $status);
        }

        $document->forceFill(['meta' => $meta, 'last_synced_at' => now()])->save();

        return $document;
    }

    /**
     * Статус по названию состояния документа СБИС (коды состояний СБИС
     * в документации не перечислены, поэтому — по тексту; сырое состояние
     * сохраняется в meta.sbis_state).
     */
    public static function statusFromState(string $name, string $side): ?EdoDocumentStatus
    {
        $text = mb_strtolower(trim($name));

        return match (true) {
            $text === '' => null,
            str_contains($text, 'аннулир') => str_contains($text, 'предлож') || str_contains($text, 'запрос')
                ? EdoDocumentStatus::RequestedAvoidance
                : EdoDocumentStatus::AcceptedAvoidance,
            str_contains($text, 'отозван') => EdoDocumentStatus::Revoked,
            str_contains($text, 'отклон') || str_contains($text, 'отказ') => EdoDocumentStatus::Rejected,
            str_contains($text, 'уточнен') => EdoDocumentStatus::ClarificationRequested,
            str_contains($text, 'ошибк') => null,
            str_contains($text, 'черновик') || str_contains($text, 'редактируется') || str_contains($text, 'подготов')
                || (bool) preg_match('/(готов.*к отправ|ожида.*отправк|на отправке)/u', $text) => EdoDocumentStatus::Draft,
            $side === self::SENDER && (bool) preg_match('/(на подпис|требует подпис|подпис.*отправител)/u', $text)
                && !preg_match('/контрагент|получател/u', $text) => EdoDocumentStatus::ToSign,
            str_contains($text, 'ожида') || str_contains($text, 'требует') || str_contains($text, 'на подпис') || str_contains($text, 'на утвержд') => $side === self::RECEIVER
                ? EdoDocumentStatus::Received
                : EdoDocumentStatus::Delivered,
            str_contains($text, 'завершен') || str_contains($text, 'утвержд') || str_contains($text, 'принят')
                || str_contains($text, 'подписан контрагент') || str_contains($text, 'подписан получател') => EdoDocumentStatus::Signed,
            str_contains($text, 'получен') || str_contains($text, 'прочитан') => EdoDocumentStatus::Received,
            str_contains($text, 'доставлен') => EdoDocumentStatus::Delivered,
            str_contains($text, 'отправ') => EdoDocumentStatus::Sended,
            default => null,
        };
    }

    private function applyStatus(EdoDocument $document, EdoDocumentStatus $status): void
    {
        $current = $document->status instanceof EdoDocumentStatus ? $document->status->value : 'draft';
        if ((self::RANK[$status->value] ?? 0) < (self::RANK[$current] ?? 0)) {
            return;
        }

        $document->status = $status;
        $now = now();
        if (in_array($status, [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted], true)) {
            $document->signed_at ??= $now;
        }
        match ($status) {
            EdoDocumentStatus::Sended => $document->sent_at ??= $now,
            EdoDocumentStatus::Delivered, EdoDocumentStatus::Received => $document->delivered_at ??= $now,
            EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted => $document->accepted_at ??= $now,
            EdoDocumentStatus::Rejected => $document->rejected_at ??= $now,
            default => null,
        };
    }

    /**
     * Доступный этап своей стороны из СБИС.ПрочитатьДокумент.
     * Несколько подходящих этапов — конфликт, а не произвольный первый.
     *
     * @param array<string, mixed> $read
     *
     * @return array<string, mixed>
     */
    private function signingStage(array $read, string $side): array
    {
        $matches = [];
        foreach ($this->list($read['Этап'] ?? []) as $stage) {
            foreach ($this->list($stage['Действие'] ?? []) as $action) {
                $name = trim((string) ($action['Название'] ?? ''));
                $allowed = $side === self::SENDER
                    ? in_array(mb_strtolower($name), ['отправить', 'подписать и отправить'], true)
                    : (bool) preg_match('/^(утвердить|подписать|принять)$/iu', $name);
                if (!$allowed) {
                    continue;
                }
                $matches[] = array_filter([
                    'Идентификатор' => (string) ($stage['Идентификатор'] ?? '') ?: null,
                    'Название' => (string) ($stage['Название'] ?? '') ?: null,
                    'Действие' => [['Название' => $name]],
                ], static fn ($value) => $value !== null);
            }
        }

        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            throw new ApiException(422, 'EDO_AMBIGUOUS_STAGE', 'В СБИС несколько этапов для подписи. Уточните этап в СБИС.');
        }
        $state = (string) ($read['Состояние']['Название'] ?? '');
        if ($side === self::SENDER && empty($read['Этап']) && self::statusFromState($state, $side) === EdoDocumentStatus::Draft) {
            return ['Название' => 'Отправка', 'Действие' => [['Название' => 'Отправить']]];
        }

        throw new ApiException(422, 'EDO_NO_ACTION', 'В СБИС нет доступного этапа отправки/подписания для вашей стороны.');
    }

    private function completed(EdoDocument $document, array $read, string $side): bool
    {
        $state = is_array($read['Состояние'] ?? null) ? $read['Состояние'] : [];
        $status = self::statusFromState((string) ($state['Название'] ?? ''), $side);
        if ($status === null) {
            return false;
        }
        $status = $this->bilateralStatus($document, $status, $read);
        $this->applyStatus($document, $status);
        $meta = $this->meta($document);
        $meta['sbis_state'] = self::stateMeta($state);
        $document->forceFill(['meta' => $meta, 'last_synced_at' => now()])->save();
        if ($document->isFinalized()) {
            throw new ApiException(422, 'EDO_DOCUMENT_CLOSED', 'Документ в СБИС отклонён, отозван или аннулирован.');
        }

        $done = [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted];
        if ($side === self::SENDER) {
            $done = [...$done, EdoDocumentStatus::Sended, EdoDocumentStatus::Delivered, EdoDocumentStatus::Received];
        }

        $done = in_array($status, $done, true);
        if (
            $done && $side === self::SENDER
            && !($meta['ukep'][self::SENDER]['confirmed'] ?? false)
            && !SbisSignatureEvidence::signedBy($read, (string) $document->organization?->inn)
        ) {
            throw new ApiException(422, 'EDO_UNSIGNED_DOCUMENT', 'Документ уже отправлен в СБИС, но УКЭП отправителя не подтверждена. Повторная отправка запрещена.');
        }

        return $done;
    }

    /** Обновить состояние именно в кабинете действующей стороны. */
    public function refresh(EdoDocument $document, Organization $actor): EdoDocument
    {
        $side = $this->assertSbis($document, $actor);
        $read = SbisSigningResponse::document($this->clients->make($actor)->readDocument($this->documentId($document, $side)));
        $this->applyChange($actor, $read);

        return $document->refresh();
    }

    private function hasSigningFiles(array $rows): bool
    {
        if ($rows === []) {
            return false;
        }
        foreach ($rows as $row) {
            if (isset($row['ТребуемоеДействие']) && $row['ТребуемоеДействие'] !== 'Подписать') {
                continue;
            }
            if (empty($row['Файл']['ДвоичныеДанные']) && empty($row['Файл']['Ссылка'])) {
                return false;
            }
        }

        return true;
    }

    private function signingFiles(array $rows, SbisClient $client): array
    {
        $files = [];
        foreach ($rows as $id => $row) {
            if (isset($row['ТребуемоеДействие']) && $row['ТребуемоеДействие'] !== 'Подписать') {
                continue;
            }
            $file = is_array($row['Файл'] ?? null) ? $row['Файл'] : [];
            $content = (string) ($file['ДвоичныеДанные'] ?? '');
            if ($content === '' && !empty($file['Ссылка'])) {
                $content = $client->downloadBase64((string) $file['Ссылка']);
            }
            $decoded = base64_decode($content, true);
            if ($decoded === false || $decoded === '') {
                throw new ApiException(422, 'EDO_ATTACHMENT_CONTENT_MISSING', 'СБИС не вернул содержимое всех вложений для подписи.');
            }
            $files[] = ['id' => (string) $id, 'name' => (string) ($file['Имя'] ?? $row['Название'] ?? $id), 'content' => $content];
        }

        return $files;
    }

    /**
     * SimpleDoc не имеет стандартного внешнего этапа утверждения. Исправляем
     * только неподписанный, неотправленный черновик, сохраняя актуальные файлы.
     */
    private function upgradeUnsignedDraft(EdoDocument $document, array $read, SbisClient $client, string $side): array
    {
        if ($side !== self::SENDER || ($read['Тип'] ?? '') !== 'SimpleDoc') {
            return $read;
        }
        $status = self::statusFromState((string) ($read['Состояние']['Название'] ?? ''), $side);
        if ($status !== EdoDocumentStatus::Draft || !empty($this->meta($document)['ukep'])) {
            throw new ApiException(422, 'EDO_ROUTE_NOT_READY', 'Маршрут старого документа не поддерживает подпись получателя. Создайте новый документ с двусторонним обменом.');
        }
        $rows = SbisSigningResponse::attachments($read, []);
        if ($rows === []) {
            throw new ApiException(422, 'EDO_NOTHING_TO_SIGN', 'В черновике СБИС нет вложений. Сформируйте документ заново.');
        }
        $files = [];
        foreach ($rows as $id => $row) {
            if (!empty($row['Подпись'])) {
                throw new ApiException(422, 'EDO_DRAFT_ALREADY_SIGNED', 'Черновик уже содержит подписи. Автоматическая смена маршрута запрещена.');
            }
            $file = $row['Файл'] ?? [];
            $content = (string) ($file['ДвоичныеДанные'] ?? '');
            if ($content === '' && !empty($file['Ссылка'])) {
                $content = $client->downloadBase64($file['Ссылка']);
            }
            if ($content === '' || base64_decode($content, true) === false) {
                throw new ApiException(422, 'EDO_ATTACHMENT_CONTENT_MISSING', 'Не удалось сохранить все вложения черновика СБИС.');
            }
            $files[] = ['Идентификатор' => $id, 'Файл' => [
                'Имя' => $file['Имя'] ?? $row['Название'] ?? $id, 'ДвоичныеДанные' => $content,
            ]];
        }
        $type = SbisProvider::nonFormalizedType($document->document_type);
        $client->request('СБИС.ЗаписатьДокумент', ['Документ' => [
            'Идентификатор' => $document->external_id, 'Тип' => $type,
            'Дата' => $read['Дата'] ?? $document->document_date->format('d.m.Y'),
            'Номер' => $read['Номер'] ?? $document->number,
            'Примечание' => $read['Примечание'] ?? '',
            'НашаОрганизация' => array_intersect_key($read['НашаОрганизация'] ?? [], array_flip(['СвЮЛ', 'СвФЛ'])),
            'Контрагент' => array_intersect_key($read['Контрагент'] ?? [], array_flip(['СвЮЛ', 'СвФЛ', 'Идентификатор'])),
            'Вложение' => $files,
        ]]);
        $read = SbisSigningResponse::document($client->readDocument((string) $document->external_id));
        if (($read['Тип'] ?? '') !== $type) {
            throw new ApiException(422, 'EDO_ROUTE_NOT_READY', 'СБИС не подтвердил маршрут двустороннего обмена. Документ не отправлен.');
        }
        $document->forceFill(['sent_at' => null])->save();
        Log::channel('edo')->info('SBIS: исправлен маршрут неподписанного черновика', [
            'document_id' => $document->external_id, 'type' => $type,
        ]);

        return $read;
    }

    /** Требование AUTOREMHUB сильнее необязательной подписи по регламенту. */
    private function signingRows(array $document, array $stage, string $side): array
    {
        $rows = SbisSigningResponse::attachments($document, $stage);
        $stageIds = array_column(SbisSigningResponse::objects($stage['Вложение'] ?? []), 'Идентификатор');
        foreach (SbisSigningResponse::attachments($document, []) as $id => $row) {
            $name = (string) ($row['Файл']['Имя'] ?? $row['Название'] ?? '');
            $primary = ($row['Служебный'] ?? 'Нет') !== 'Да' && ($row['Удален'] ?? 'Нет') !== 'Да';
            if (!$primary && ($row['Удален'] ?? 'Нет') === 'Да') {
                unset($rows[$id]);
                continue;
            }
            if (
                $primary && ($side === self::SENDER || in_array($id, $stageIds, true)
                || preg_match('/\.pdf$/iu', $name) || ($document['Тип'] ?? '') === 'SimpleDoc')
            ) {
                if (($row['Зашифрован'] ?? 'Нет') === 'Да' || ($row['ТребуемоеДействие'] ?? '') === 'Расшифровать') {
                    throw new ApiException(422, 'EDO_DOCUMENT_ENCRYPTED', 'Перед подписанием требуется расшифровать вложение СБИС.');
                }
                $rows[$id] = array_replace_recursive($row, $rows[$id] ?? []);
                $rows[$id]['ТребуемоеДействие'] = 'Подписать';
            }
        }

        return $rows;
    }

    /** Не допускаем подпись устаревших байтов даже при том же ID редакции. */
    private function assertPreparedContent(array $sign, array $read, SbisClient $client): void
    {
        $rows = SbisSignatureEvidence::attachments($read);
        foreach ((array) ($sign['hashes'] ?? []) as $id => $hash) {
            $file = $rows[$id]['Файл'] ?? [];
            $content = (string) ($file['ДвоичныеДанные'] ?? '');
            if ($content === '' && !empty($file['Ссылка'])) {
                $content = $client->downloadBase64($file['Ссылка']);
            }
            $bytes = base64_decode($content, true);
            if ($bytes === false || $bytes === '' || !hash_equals($hash, hash('sha256', $bytes))) {
                throw new ApiException(409, 'EDO_ATTACHMENT_CHANGED', 'Содержимое вложения в СБИС изменилось. Подготовьте подпись заново.');
            }
        }
    }

    /** Подтверждение принятой УКЭП до отправки, а не только HTTP 200 загрузки. */
    private function confirmSignatures(array $uploaded, array $sign, SbisClient $client): array
    {
        if (!SbisSignatureEvidence::contains($uploaded, $sign)) {
            $uploaded = SbisSigningResponse::document($client->readDocument($sign['documentId']));
        }
        $revision = SbisSigningResponse::revision($uploaded);
        if ($revision !== '' && $revision !== ($sign['revisionId'] ?? '')) {
            throw new ApiException(409, 'EDO_REVISION_CHANGED', 'Редакция документа изменилась при загрузке подписи.');
        }
        if (!SbisSignatureEvidence::contains($uploaded, $sign)) {
            throw new ApiException(422, 'EDO_SIGNATURE_NOT_CONFIRMED', 'СБИС не подтвердил УКЭП выбранного сертификата для всех вложений. Документ не отправлен.');
        }

        return [
            'confirmed' => true, 'at' => now()->toISOString(), 'certificate' => $sign['certificate'],
            'revisionId' => $sign['revisionId'] ?? '', 'documentId' => $sign['documentId'],
            'attachments' => $sign['attachments'], 'hashes' => $sign['hashes'] ?? [],
            'businessHashes' => $sign['businessHashes'] ?? [],
        ];
    }

    /** Завершение маршрута СБИС само по себе не доказывает две УКЭП. */
    private function bilateralStatus(EdoDocument $document, EdoDocumentStatus $status, array $read): EdoDocumentStatus
    {
        if (!in_array($status, [EdoDocumentStatus::Signed, EdoDocumentStatus::Accepted], true)) {
            return $status;
        }
        $meta = $this->meta($document);
        $sender = ($meta['ukep'][self::SENDER]['confirmed'] ?? false)
            || SbisSignatureEvidence::signedBy($read, (string) $document->organization?->inn);
        $receiver = ($meta['ukep'][self::RECEIVER]['confirmed'] ?? false)
            || SbisSignatureEvidence::signedBy($read, (string) $document->counterparty?->inn);

        if (!$sender || !$receiver) {
            $document->status = EdoDocumentStatus::Received;
            $document->signed_at = null;
            $document->accepted_at = null;

            return EdoDocumentStatus::Received;
        }

        return $status;
    }

    private function assertSbis(EdoDocument $document, Organization $actor): string
    {
        if ($document->provider !== EdoProvider::Sbis || $document->external_id === null) {
            throw new ApiException(422, 'EDO_NOT_SBIS', 'Документ не записан в СБИС.');
        }

        $side = self::side($document, $actor->id);
        if ($side === null) {
            throw new ApiException(403, 'FORBIDDEN', 'Документ не относится к вашей организации.');
        }

        $dispatcher = app(EdoDispatcher::class);
        if ($dispatcher->providerFor($actor) !== EdoProvider::Sbis || !$dispatcher->isConnected($actor)) {
            throw new ApiException(422, 'EDO_NOT_CONNECTED', 'Подключите СБИС: «Документы ЭДО» → ⚙️ (логин и пароль).');
        }

        if ($side === self::RECEIVER && ($this->meta($document)['receiver_external_id'] ?? null) === null) {
            // Если получатель в том же аккаунте СБИС, идентификатор совпадает;
            // иначе он появится после синхронизации изменений.
            Log::channel('edo')->info("SBIS: у получателя нет своего идентификатора {$document->number}, используем идентификатор отправителя");
        }

        return $side;
    }

    private function documentId(EdoDocument $document, string $side): string
    {
        $receiverId = $this->meta($document)['receiver_external_id'] ?? null;

        return $side === self::RECEIVER && is_string($receiverId) && $receiverId !== ''
            ? $receiverId
            : (string) $document->external_id;
    }

    /**
     * @param array<int, array<string, mixed>> $known
     * @param array<int, array<string, mixed>> $events
     *
     * @return array<int, array<string, mixed>>
     */
    private function mergeEvents(array $known, array $events, string $side): array
    {
        foreach ($events as $event) {
            $id = (string) ($event['Идентификатор'] ?? '');
            $known[$id !== '' ? $id : md5(json_encode($event, JSON_UNESCAPED_UNICODE) ?: '')] = [
                'id'   => $id,
                'name' => (string) ($event['Название'] ?? ''),
                'at'   => (string) ($event['ДатаВремя'] ?? ''),
                'side' => $side,
            ];
        }

        return array_slice($known, -20, null, true);
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, string>
     */
    private static function stateMeta(array $state): array
    {
        return [
            'code' => (string) ($state['Код'] ?? ''),
            'name' => (string) ($state['Название'] ?? ''),
            'note' => (string) ($state['Примечание'] ?? ($state['Комментарий'] ?? '')),
        ];
    }

    /** @return array<string, mixed> */
    private function meta(EdoDocument $document): array
    {
        return is_array($document->meta) ? $document->meta : [];
    }

    /**
     * СБИС отдаёт «массив из одного объекта» то массивом, то объектом.
     *
     * @return array<int, array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [$value];
    }
}
