<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyUser
{
    private const VALID_ROLES = ['standard', 'admin'];

    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->header('X-User-Id');
        $role = $request->header('X-User-Role', 'standard');

        if (! $userId || ! ctype_digit((string) $userId) || (int) $userId <= 0) {
            return response()->json([
                'error' => [
                    'code' => 'MISSING_USER_IDENTITY',
                    'message' => 'X-User-Id header is required and must be a positive integer.',
                    'details' => null,
                ],
            ], 401);
        }

        if (! in_array($role, self::VALID_ROLES, true)) {
            return response()->json([
                'error' => [
                    'code' => 'INVALID_USER_ROLE',
                    'message' => 'X-User-Role must be one of: ' . implode(', ', self::VALID_ROLES),
                    'details' => ['received' => $role],
                ],
            ], 401);
        }

        $request->attributes->set('user_id', (int) $userId);
        $request->attributes->set('user_role', $role);
        $request->attributes->set('user_email', $request->header('X-User-Email'));

        return $next($request);
    }
}
