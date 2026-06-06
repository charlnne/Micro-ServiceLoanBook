<?php

namespace App\Http\Middleware;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unified user authentication.
 *
 * Behavior dikontrol oleh config `borrowing.auth_mode`:
 *   - 'bearer'  : wajib Authorization: Bearer <token>
 *   - 'gateway' : wajib X-Internal-Service-Token + X-User-Id + X-User-Role
 *   - 'both'    : coba Bearer dulu; kalau tidak ada, fallback ke gateway headers
 *
 * Setelah sukses, request attributes berikut di-set:
 *   - user_id    (int)
 *   - user_role  (string: 'standard' | 'admin')
 *   - user_email (string|null)
 *   - auth_via   (string: 'bearer' | 'gateway')
 */
class AuthenticateUser
{
    private const VALID_ROLES = ['standard', 'admin'];

    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('borrowing.auth_mode', 'both');
        $hasBearer = (bool) $request->bearerToken();

        // Pilih jalur auth sesuai mode + presence of bearer.
        if ($mode === 'bearer' || ($mode === 'both' && $hasBearer)) {
            $result = $this->authenticateBearer($request);
        } elseif ($mode === 'gateway' || ($mode === 'both' && ! $hasBearer)) {
            $result = $this->authenticateGateway($request);
        } else {
            return $this->error('INVALID_AUTH_MODE', "Unknown AUTH_MODE: {$mode}", 500);
        }

        if ($result instanceof Response) {
            return $result;   // error response
        }

        // $result is array: ['user_id', 'user_role', 'user_email', 'auth_via']
        foreach ($result as $key => $value) {
            $request->attributes->set($key, $value);
        }

        return $next($request);
    }

    /**
     * Validate Authorization: Bearer <token>.
     *
     * Priority:
     *   1. Kalau borrowing.jwt.secret di-set → decode + verify JWT lokal (Darren's JWT),
     *      tidak perlu HTTP call. Fast path.
     *   2. Kalau secret kosong → call USER_SERVICE_URL untuk validate token + ambil user info.
     *      Generic path (token bisa Sanctum, JWT opaque, dsb).
     *
     * @return array|Response  attribute array on success, Response on failure
     */
    private function authenticateBearer(Request $request): array|Response
    {
        $token = $request->bearerToken();
        if (! $token) {
            return $this->error(
                'MISSING_BEARER_TOKEN',
                'Authorization: Bearer <token> header is required.',
                401
            );
        }

        // Path 1: Local JWT decode kalau secret di-set.
        if (config('borrowing.jwt.secret')) {
            return $this->decodeJwtLocal($token);
        }

        // Path 2: HTTP call ke user-service (existing flow).
        $cacheTtl = (int) config('borrowing.services.user_token_cache_ttl', 300);
        $cacheKey = 'auth.bearer.' . hash('sha256', $token);

        $resolver = function () use ($token) {
            $base = rtrim((string) config('borrowing.services.user'), '/');
            $path = '/' . ltrim((string) config('borrowing.services.user_validate_path', '/api/me'), '/');
            $timeout = (int) config('borrowing.services.user_timeout', 3);

            try {
                $response = Http::timeout($timeout)
                    ->withToken($token)
                    ->acceptJson()
                    ->get($base . $path);
            } catch (\Throwable $e) {
                Log::warning('user-service unreachable', [
                    'url' => $base . $path,
                    'error' => $e->getMessage(),
                ]);

                return ['__error' => [
                    'code' => 'USER_SERVICE_UNAVAILABLE',
                    'message' => 'Could not reach user service to validate token.',
                    'status' => 503,
                ]];
            }

            if ($response->status() === 401 || $response->status() === 403) {
                return ['__error' => [
                    'code' => 'INVALID_USER_TOKEN',
                    'message' => 'Token rejected by user service.',
                    'status' => 401,
                ]];
            }

            if (! $response->successful()) {
                return ['__error' => [
                    'code' => 'USER_SERVICE_ERROR',
                    'message' => "User service returned HTTP {$response->status()}.",
                    'status' => 502,
                ]];
            }

            $data = $response->json();

            // Defensive extraction — coba beberapa shape umum.
            $userId = data_get($data, 'id')
                ?? data_get($data, 'user.id')
                ?? data_get($data, 'data.id')
                ?? data_get($data, 'user_id');

            $role = data_get($data, 'role')
                ?? data_get($data, 'user.role')
                ?? data_get($data, 'data.role')
                ?? data_get($data, 'user_role')
                ?? 'standard';

            $email = data_get($data, 'email')
                ?? data_get($data, 'user.email')
                ?? data_get($data, 'data.email');

            if (! $userId || ! is_numeric($userId) || (int) $userId <= 0) {
                return ['__error' => [
                    'code' => 'INVALID_USER_PAYLOAD',
                    'message' => 'User service response did not contain a valid numeric user id.',
                    'status' => 502,
                ]];
            }

            // Normalize role.
            $role = strtolower((string) $role);
            if (! in_array($role, self::VALID_ROLES, true)) {
                // Map common variants → standard.
                $role = in_array($role, ['user', 'member', 'reader'], true) ? 'standard' : $role;
            }
            if (! in_array($role, self::VALID_ROLES, true)) {
                $role = 'standard'; // safe default
            }

            return [
                'user_id' => (int) $userId,
                'user_role' => $role,
                'user_email' => $email,
                'auth_via' => 'bearer',
            ];
        };

        $resolved = $cacheTtl > 0
            ? Cache::remember($cacheKey, $cacheTtl, $resolver)
            : $resolver();

        if (isset($resolved['__error'])) {
            $e = $resolved['__error'];
            // Don't cache errors.
            if ($cacheTtl > 0) {
                Cache::forget($cacheKey);
            }
            return $this->error($e['code'], $e['message'], $e['status']);
        }

        return $resolved;
    }

    /**
     * Decode + verify JWT locally menggunakan firebase/php-jwt.
     *
     * Tidak perlu HTTP call — pakai shared secret/public key dengan Darren.
     * Claims yang di-extract di-konfigurasi via:
     *   borrowing.jwt.user_id_claim (default 'sub')
     *   borrowing.jwt.role_claim    (default 'role')
     *   borrowing.jwt.email_claim   (default 'email')
     */
    private function decodeJwtLocal(string $token): array|Response
    {
        $secret = (string) config('borrowing.jwt.secret');
        $algorithm = (string) config('borrowing.jwt.algorithm', 'HS256');
        $leeway = (int) config('borrowing.jwt.leeway', 60);

        JWT::$leeway = $leeway;

        try {
            $payload = JWT::decode($token, new Key($secret, $algorithm));
            $claims = (array) $payload;
        } catch (\Firebase\JWT\ExpiredException $e) {
            return $this->error('TOKEN_EXPIRED', 'JWT has expired.', 401);
        } catch (\Firebase\JWT\SignatureInvalidException $e) {
            return $this->error('INVALID_USER_TOKEN', 'JWT signature is invalid.', 401);
        } catch (\Firebase\JWT\BeforeValidException $e) {
            return $this->error('TOKEN_NOT_YET_VALID', 'JWT not valid yet (nbf claim).', 401);
        } catch (\Throwable $e) {
            Log::warning('JWT decode failed', ['error' => $e->getMessage()]);
            return $this->error('INVALID_USER_TOKEN', 'JWT could not be decoded.', 401);
        }

        $userIdClaim = (string) config('borrowing.jwt.user_id_claim', 'sub');
        $roleClaim = (string) config('borrowing.jwt.role_claim', 'role');
        $emailClaim = (string) config('borrowing.jwt.email_claim', 'email');

        $userId = $claims[$userIdClaim] ?? null;
        // Fallback: kalau claim utama tidak ada, coba claim umum lain.
        $userId ??= $claims['id'] ?? $claims['user_id'] ?? $claims['uid'] ?? null;

        if (! $userId || ! is_numeric($userId) || (int) $userId <= 0) {
            return $this->error(
                'INVALID_USER_PAYLOAD',
                "JWT did not contain a valid numeric user id in claim '{$userIdClaim}'.",
                401,
                ['expected_claim' => $userIdClaim, 'available_claims' => array_keys($claims)]
            );
        }

        $role = $claims[$roleClaim] ?? 'standard';
        $role = strtolower((string) $role);
        if (in_array($role, ['user', 'member', 'reader'], true)) {
            $role = 'standard';
        }
        if (! in_array($role, self::VALID_ROLES, true)) {
            $role = 'standard';
        }

        return [
            'user_id' => (int) $userId,
            'user_role' => $role,
            'user_email' => $claims[$emailClaim] ?? null,
            'auth_via' => 'jwt',
        ];
    }

    /**
     * Gateway-style: X-Internal-Service-Token + X-User-Id + X-User-Role headers.
     *
     * @return array|Response  attribute array on success, Response on failure
     */
    private function authenticateGateway(Request $request): array|Response
    {
        // 1. Shared secret
        $expected = config('borrowing.internal_service_token');
        $provided = $request->header('X-Internal-Service-Token');
        if (! $expected || ! $provided || ! hash_equals((string) $expected, (string) $provided)) {
            return $this->error(
                'INVALID_SERVICE_TOKEN',
                'Service-to-service authentication failed.',
                403
            );
        }

        // 2. User identity headers
        $userId = $request->header('X-User-Id');
        $role = $request->header('X-User-Role', 'standard');

        if (! $userId || ! ctype_digit((string) $userId) || (int) $userId <= 0) {
            return $this->error(
                'MISSING_USER_IDENTITY',
                'X-User-Id header is required and must be a positive integer.',
                401
            );
        }

        if (! in_array($role, self::VALID_ROLES, true)) {
            return $this->error(
                'INVALID_USER_ROLE',
                'X-User-Role must be one of: ' . implode(', ', self::VALID_ROLES),
                401,
                ['received' => $role]
            );
        }

        return [
            'user_id' => (int) $userId,
            'user_role' => $role,
            'user_email' => $request->header('X-User-Email'),
            'auth_via' => 'gateway',
        ];
    }

    private function error(string $code, string $message, int $status, mixed $details = null): Response
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
            ],
        ], $status);
    }
}
