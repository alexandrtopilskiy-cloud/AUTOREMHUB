<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StoAvailabilityService;
use App\Support\ApiInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class StoAvailabilityController
{
    public function __invoke(Request $request, string $id, StoAvailabilityService $service): JsonResponse
    {
        ApiInput::only($request, ['revision', 'from', 'to', 'limit', 'operations']);
        $revision = ApiInput::revision($request);
        $input = Validator::make($request->json()->all(), [
            'from' => ['required', 'string', 'max:32'],
            'to' => ['required', 'string', 'max:32'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'operations' => ['sometimes', 'array', 'max:50'],
            'operations.*' => ['required', 'array:operationId,durationMinutes,dependsOn'],
            'operations.*.operationId' => ['required', 'uuid'],
            'operations.*.durationMinutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'operations.*.dependsOn' => ['sometimes', 'array', 'max:50'],
            'operations.*.dependsOn.*' => ['required', 'uuid'],
        ])->validate();

        return response()->json($service->preview($request->user(), $id, $revision, $input))
            ->header('Cache-Control', 'no-store');
    }
}
