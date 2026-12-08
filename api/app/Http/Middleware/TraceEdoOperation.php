<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorRenderer;
use App\Services\Edo\EdoDiagnostics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TraceEdoOperation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->is('api/edo/*', 'api/requests/*/edo/*')) {
            return $next($request);
        }
        $trace = app(EdoDiagnostics::class);
        $trace->begin($request);
        try {
            $response = $next($request);
            $ids = $trace->identifiers();
            $response->headers->set('X-Request-ID', $ids['diagnosticId']);
            $response->headers->set('X-EDO-Operation-ID', $ids['operationId']);
            if ($response->getStatusCode() >= 400 && !$request->attributes->get('edo_failure_logged')) {
                $trace->event('EDO: HTTP failure', ['http_status' => $response->getStatusCode()], 'warning');
            }
            $trace->event('EDO: request completed', ['http_status' => $response->getStatusCode()]);

            return $response;
        } catch (Throwable $e) {
            [$status, $code] = ApiErrorRenderer::resolve($e, $request);
            $trace->failure($e, $status, $code);
            throw $e;
        } finally {
            $trace->end();
        }
    }
}
