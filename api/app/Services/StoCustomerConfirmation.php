<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RepairStage;
use App\Enums\UserRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Presentation of an accepted customer decision while the verified stage change
 * is still being delivered. The outbox remains the authority for mutations. */
final class StoCustomerConfirmation
{
    /** Correlated to repair_requests, including its current revision. */
    public static function query(): Builder
    {
        return DB::table('sto_reservation_outbox')
            ->whereColumn('sto_reservation_outbox.repair_request_id', 'repair_requests.id')
            ->where('repair_requests.stage', RepairStage::CustomerApproval->value)
            ->where('source_stage', RepairStage::CustomerApproval->value)
            ->where('action', 'confirm')
            ->whereNotNull('transition_intent')
            ->where(fn (Builder $q) => $q->whereColumn('sto_reservation_outbox.revision', 'repair_requests.revision')
                ->orWhere('sto_reservation_outbox.status', '<>', 'delivered'));
    }

    public static function fromTransition(?array $transition, RepairStage $stage): ?string
    {
        return $stage === RepairStage::CustomerApproval
            && ($transition['action'] ?? null) === 'confirm'
            && ($transition['targetStage'] ?? null) === RepairStage::WaitingVehicle->value
            ? ($transition['status'] ?? null) : null;
    }

    public static function permissions(array $permissions, UserRole $role, ?string $status): array
    {
        if ($status === null) {
            return $permissions;
        }
        // Only presentation: never use this to authorize replay of a verified
        // decision (the internal Workflow permissions must remain unchanged).
        if ($role === UserRole::Customer) {
            foreach ($permissions as $key => $value) {
                if ($key === 'editableFields') {
                    $permissions[$key] = [];
                } elseif (is_bool($value) && str_starts_with($key, 'can') && !str_starts_with($key, 'canView')) {
                    $permissions[$key] = false;
                }
            }
            $permissions['requiresAction'] = false;
        } elseif ($role === UserRole::Manager && $status === 'needs_review') {
            $permissions['requiresAction'] = true;
        }
        return $permissions;
    }

    public static function label(UserRole $role, string $status): string
    {
        return $role === UserRole::Customer ? 'Время визита согласовано'
            : ($status === 'needs_review' ? 'Требуется сверка записи СТО' : 'Подтверждение записи СТО');
    }
}
