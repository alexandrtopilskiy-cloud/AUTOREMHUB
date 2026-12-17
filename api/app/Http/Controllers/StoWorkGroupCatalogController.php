<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\WorkType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StoWorkGroupCatalogController
{
    public function __invoke(Request $request): JsonResponse
    {
        $connection = $request->attributes->get('sto_integration');
        abort_unless($connection !== null, 401);
        // group_code alone is not unique (legacy LG and miscellaneous OT).
        // The exact pair is the group identity in the existing catalog.
        $rows = WorkType::query()
            ->where('tenant_id', $connection->tenant_id)
            ->where('active', true)
            ->whereNull('archived_at')
            ->select(['group_code', 'group_name'])
            ->distinct()
            ->orderBy('group_code')
            ->orderBy('group_name')
            ->limit(501)
            ->get();
        // Never present a truncated catalog as complete for auto matching.
        abort_if($rows->count() > 500, 422, 'Too many work groups');
        return response()->json([
            'items' => $rows->map(fn (WorkType $work) => [
                'groupCode' => $work->group_code,
                'groupName' => $work->group_name,
            ])->values(),
        ])->header('Cache-Control', 'no-store');
    }
}
