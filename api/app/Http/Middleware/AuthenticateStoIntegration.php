<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\StoIntegrationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateStoIntegration
{
    public function __construct(private readonly StoIntegrationService $service) {}

    public function handle(Request $request, Closure $next): Response
    {
        $connection = $this->service->authenticate($request->bearerToken() ?? '');
        abort_unless($connection !== null, 401);
        $request->attributes->set('sto_integration', $connection);
        return $next($request);
    }
}
