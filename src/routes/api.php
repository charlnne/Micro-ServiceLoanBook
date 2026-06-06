<?php

use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\DownloadController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\LoanController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

/*
|--------------------------------------------------------------------------
| Protected routes
|--------------------------------------------------------------------------
| Middleware 'auth.user' menerima salah satu (sesuai AUTH_MODE env):
|   - Authorization: Bearer <token>  → divalidasi via User Service (Darren)
|   - X-Internal-Service-Token + X-User-Id + X-User-Role  → dari API Gateway
|
| User HARUS login (punya token valid) sebelum bisa pinjam / download buku.
*/
Route::middleware(['auth.user'])->group(function () {
    Route::prefix('loans')->group(function () {
        Route::get('/', [LoanController::class, 'index']);
        Route::post('/', [LoanController::class, 'store']);
        Route::get('/{id}', [LoanController::class, 'show'])->whereNumber('id');
        Route::put('/{id}/return', [LoanController::class, 'returnLoan'])->whereNumber('id');
    });

    Route::prefix('downloads')->group(function () {
        Route::get('/', [DownloadController::class, 'index']);
        Route::post('/', [DownloadController::class, 'store']);
    });

    Route::get('/access/check', [AccessController::class, 'check']);
});
