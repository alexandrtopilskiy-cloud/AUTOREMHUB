<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StoIntegrationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

final class StoIntegrationController
{
    public function connect(Request $request, StoIntegrationService $service): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/D']]);
        return response()->json($service->connect($request->user(), $data['code']));
    }

    public function current(Request $request, StoIntegrationService $service): JsonResponse
    {
        return response()->json($service->current($request->user()));
    }

    public function check(Request $request, StoIntegrationService $service): JsonResponse
    {
        return response()->json($service->check($request->user()))->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request, StoIntegrationService $service): JsonResponse
    {
        return response()->json($service->cancel($request->user()))->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, StoIntegrationService $service): JsonResponse
    {
        return response()->json($service->revoke($request->user()));
    }

    public function receiveRevocation(Request $request, StoIntegrationService $service, string $connectionId): JsonResponse
    {
        $result = $service->receiveRevocation($connectionId, $request->bearerToken() ?? '');
        return $result === null
            ? response()->json(['message' => 'Unauthenticated.'], 401)
            : response()->json($result);
    }

    public function ping(Request $request): JsonResponse
    {
        $connection = $request->attributes->get('sto_integration');
        return response()->json(['connectionId' => $connection->connection_id, 'active' => true, 'version' => 1]);
    }
}
