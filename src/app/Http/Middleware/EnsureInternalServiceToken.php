<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInternalServiceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('borrowing.internal_service_token');
        $provided = $request->header('X-Internal-Service-Token');

        if (! $expected || ! $provided || ! hash_equals((string) $expected, (string) $provided)) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_SERVICE_TOKEN',
                    'message' => 'Service-to-service authentication failed.',
                    'details' => null,
                ],
            ], 403);
        }

        return $next($request);
    }
}
