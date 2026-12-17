<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\WorkType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StoWorkCatalogController
{
    public function __invoke(Request $request): JsonResponse
    {
        $connection = $request->attributes->get('sto_integration');
        abort_unless($connection !== null, 401);
        $input = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'groupCode' => ['required_with:groupName', 'string', 'regex:/^[A-Z]{2}$/'],
            'groupName' => ['required_with:groupCode', 'string', 'max:255'],
        ]);
        $query = WorkType::query()
            ->where('tenant_id', $connection->tenant_id)
            ->where('active', true)
            ->whereNull('archived_at')
            ->where('id', '>', $input['after'] ?? 0);
        if (isset($input['groupCode'], $input['groupName'])) {
            $query->where('group_code', $input['groupCode'])->where('group_name', $input['groupName']);
        }
        $rows = $query->orderBy('id')
            ->limit(201)
            ->get(['id', 'name', 'code', 'group_code', 'group_name']);
        $items = $rows->take(200)->values();
        return response()->json([
            'items' => $items->map(fn (WorkType $work) => [
                'id' => (string) $work->id,
                'name' => $work->name,
                'code' => $work->code,
                'groupCode' => $work->group_code,
                'groupName' => $work->group_name,
            ]),
            'nextCursor' => $rows->count() > 200 ? (string) $items->last()->id : null,
        ])->header('Cache-Control', 'no-store');
    }
}
