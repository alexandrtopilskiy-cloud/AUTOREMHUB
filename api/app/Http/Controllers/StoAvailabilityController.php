<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StoAvailabilityService;
use App\Support\StoPlanningInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StoAvailabilityController
{
    public function __invoke(Request $request, string $id, StoAvailabilityService $service): JsonResponse
    {
        [$revision, $input] = StoPlanningInput::validated($request);

        return response()->json($service->preview($request->user(), $id, $revision, $input))
            ->header('Cache-Control', 'no-store');
    }
}
