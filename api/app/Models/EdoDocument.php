<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Edo\EdoDocumentStatus;
use App\Enums\Edo\EdoDocumentType;
use App\Enums\Edo\EdoProvider as EdoProviderEnum;
use Carbon\CarbonImmutable;
use App\Services\Edo\EdoDispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * @property EdoDocumentType   $document_type
 * @property EdoDocumentStatus $status
 * @property EdoProviderEnum   $provider
 * @property string            $number
 * @property CarbonImmutable   $document_date
 * @property string|null       $external_id
 * @property string|null       $external_uuid
 * @property array<string, mixed> $meta
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $signed_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $rejected_at
 * @property CarbonImmutable|null $last_synced_at
 *
 * @property-read Tenant $tenant
 * @property-read Organization $organization
 * @property-read Organization|null $counterparty
 * @property-read RepairRequest|WorkOrder|Invoice|null $source
 * @property-read Attachment|null $payloadAttachment
 * @property-read Attachment|null $signedAttachment
 * @property-read Attachment|null $acceptanceAttachment
 */
final class EdoDocument extends Entity
{
    use HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        static::saving(function (self $document): void {
            if ($document->exists && !$document->isDirty(['provider', 'external_id'])) {
                return;
            }

            $meta = is_array($document->meta) ? $document->meta : [];
            $sides = ['organization_id' => 'sender_account_key', 'counterparty_id' => 'receiver_account_key'];
            foreach ($sides as $column => $key) {
                $organization = Organization::query()->find($document->{$column});
                if ($organization?->edo_provider === $document->provider && $organization->edoAccountKey() !== null) {
                    $meta[$key] = $organization->edoAccountKey();
                }
            }
            $document->meta = $meta;
        });
    }

    /** Привязывает старые записи к прежнему кабинету до смены подключения. */
    public static function rememberAccountFor(Organization $organization): void
    {
        $account = $organization->edoAccountKey();
        if ($account === null) {
            return;
        }

        $sides = ['organization_id' => 'sender_account_key', 'counterparty_id' => 'receiver_account_key'];
        foreach ($sides as $column => $key) {
            self::query()->where('tenant_id', $organization->tenant_id)
                ->where('provider', $organization->edo_provider->value)
                ->where($column, $organization->id)
                ->whereNull('meta->' . $key)
                ->update(['meta' => DB::raw("(CASE WHEN jsonb_typeof(meta) = 'object' THEN meta ELSE '{}'::jsonb END)"
                    . " || jsonb_build_object('{$key}', '{$account}')")]);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type'  => EdoDocumentType::class,
            'status'         => EdoDocumentStatus::class,
            'provider'       => EdoProviderEnum::class,
            'document_date'  => 'immutable_date',
            'meta'           => 'array',
            'sent_at'        => 'immutable_datetime',
            'delivered_at'   => 'immutable_datetime',
            'signed_at'      => 'immutable_datetime',
            'accepted_at'    => 'immutable_datetime',
            'rejected_at'    => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
            'payload_attachment_id' => 'integer',
            'signed_attachment_id'  => 'integer',
            'acceptance_attachment_id' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'counterparty_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function payloadAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'payload_attachment_id');
    }

    public function signedAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'signed_attachment_id');
    }

    public function acceptanceAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'acceptance_attachment_id');
    }

    /* ─── Scopes ─── */

    public static function forTenant(Tenant|int $tenant): Builder
    {
        return self::query()->where('tenant_id', $tenant instanceof Tenant ? $tenant->id : $tenant);
    }

    /** Внешний идентификатор можно повторно использовать только в его кабинете. */
    public function scopeForSenderAccount(Builder $query, Organization $sender, EdoProviderEnum $provider): Builder
    {
        return $query->where('tenant_id', $sender->tenant_id)
            ->where('organization_id', $sender->id)
            ->where('provider', $provider->value)
            ->where(fn (Builder $account) => $account
                ->whereNull('meta->sender_account_key')
                ->orWhere('meta->sender_account_key', $sender->edoAccountKey()));
    }

    public static function pending(): Builder
    {
        return self::query()->whereIn('status', [
            EdoDocumentStatus::Draft->value,
            EdoDocumentStatus::ToSign->value,
            EdoDocumentStatus::Prepared->value,
            EdoDocumentStatus::Sended->value,
            EdoDocumentStatus::Delivered->value,
            EdoDocumentStatus::OnAgreement->value,
        ]);
    }

    public static function finished(): Builder
    {
        return self::query()->whereIn('status', [
            EdoDocumentStatus::Signed->value,
            EdoDocumentStatus::Accepted->value,
            EdoDocumentStatus::Rejected->value,
            EdoDocumentStatus::Revoked->value,
            EdoDocumentStatus::AcceptedAvoidance->value,
        ]);
    }

    /**
     * Документы, у которых не было синка за последние N минут —
     * используются в edo:sync-status.
     */
    public static function stale(int $minutes = 15): Builder
    {
        return self::pending()
        ->where(function (Builder $q) use ($minutes): void {
            $q->whereNull('last_synced_at')
                ->orWhere('last_synced_at', '<', now()->subMinutes($minutes));
        });
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [
            EdoDocumentStatus::Signed,
            EdoDocumentStatus::Accepted,
            EdoDocumentStatus::Rejected,
            EdoDocumentStatus::Revoked,
            EdoDocumentStatus::AcceptedAvoidance,
        ], true);
    }

    public function hasExternalId(): bool
    {
        return $this->external_id !== null && $this->external_id !== '';
    }

    public function isLinkedTo(RepairRequest $request): bool
    {
        return $this->source_type === RepairRequest::class
        && (int) $this->source_id === (int) $request->id;
    }

    public function isUpd(): bool
    {
        return $this->document_type === EdoDocumentType::UpdSf;
    }

    public function isDraft(): bool
    {
        return $this->status === EdoDocumentStatus::Draft;
    }

    /**
     * Документ нельзя корректировать: он отклонён, отозван или аннулирован.
     * Не путать с isFinished() — тот шире (включает успешное завершение).
     */
    public function isFinalized(): bool
    {
        return in_array($this->status, [
            EdoDocumentStatus::Rejected,
            EdoDocumentStatus::Revoked,
            EdoDocumentStatus::AcceptedAvoidance,
        ], true);
    }

    public function hasItemsSnapshot(): bool
    {
        $snapshot = $this->meta['items_snapshot'] ?? null;

        return is_array($snapshot) && $snapshot !== [];
    }

    public function itemsSnapshot(): array
    {
        return $this->hasItemsSnapshot() ? $this->meta['items_snapshot'] : [];
    }

    public static function resolveForUser(User $user, string $uuid): self
    {
        return self::visibleTo($user)
            ->where('uuid', $uuid)
            ->firstOrFail();
    }

    /** Доступ одинаков для реестра, PDF, синхронизации и действий по UUID. */
    public static function visibleTo(User $user): Builder
    {
        $organization = $user->organization;
        $dispatcher = app(EdoDispatcher::class);
        $query = self::query()->where('tenant_id', $user->tenantId());

        if ($organization === null || !$dispatcher->isConnected($organization)) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('provider', $dispatcher->providerFor($organization)->value)
            ->where(function (Builder $query) use ($organization): void {
                $query->where('organization_id', $organization->id)
                    ->where(fn (Builder $account) => $account
                        ->whereNull('meta->sender_account_key')
                        ->orWhere('meta->sender_account_key', $organization->edoAccountKey()))
                    ->orWhere(function (Builder $incoming) use ($organization): void {
                        $incoming->where('counterparty_id', $organization->id)
                            ->where(fn (Builder $account) => $account
                                ->whereNull('meta->receiver_account_key')
                                ->orWhere('meta->receiver_account_key', $organization->edoAccountKey()))
                            ->whereNotIn('status', [
                                EdoDocumentStatus::Draft->value,
                                EdoDocumentStatus::ToSign->value,
                                EdoDocumentStatus::Prepared->value,
                                EdoDocumentStatus::WaitingForSend->value,
                            ]);
                    });
            });
    }
}
