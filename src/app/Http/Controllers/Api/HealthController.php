<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $dbStatus = 'ok';
        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $dbStatus = 'error';
        }

        $overallStatus = $dbStatus === 'ok' ? 'ok' : 'degraded';

        return response()->json([
            'status' => $overallStatus,
            'service' => 'borrowing-service',
            'timestamp' => now()->toIso8601String(),
            'checks' => [
                'database' => $dbStatus,
            ],
        ], $overallStatus === 'ok' ? 200 : 503);
    }
}
