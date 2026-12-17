<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StoReservationSelectionService;
use App\Support\StoPlanningInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StoReservationSelectionController
{
    public function select(Request $request, string $id, StoReservationSelectionService $service): JsonResponse
    {
        [$revision, $input] = StoPlanningInput::validated($request, true);
        return response()->json($service->select($request->user(), $id, $revision, $input), 202)
            ->header('Cache-Control', 'no-store');
    }

    public function status(Request $request, string $id, StoReservationSelectionService $service): JsonResponse
    {
        return response()->json($service->status($request->user(), $id))
            ->header('Cache-Control', 'no-store');
    }
}
