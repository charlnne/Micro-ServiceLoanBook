<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDownloadRequest;
use App\Models\DownloadLog;
use App\Models\Loan;
use Illuminate\Http\JsonResponse;

class DownloadController extends Controller
{
    use ApiResponses;

    public function store(StoreDownloadRequest $request): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');
        $loanId = (int) $request->input('loan_id');

        $loan = Loan::find($loanId);
        if (! $loan) {
            return $this->error('LOAN_NOT_FOUND', 'Loan not found.', 404);
        }

        if ($role !== 'admin' && $loan->user_id !== $userId) {
            return $this->error('FORBIDDEN', 'You do not have access to this loan.', 403);
        }

        if (! $loan->isActive()) {
            return $this->error(
                'LOAN_NOT_ACTIVE',
                'Downloads are only allowed on active loans.',
                403,
                ['current_status' => $loan->status]
            );
        }

        if ($loan->isOverdue()) {
            return $this->error(
                'LOAN_OVERDUE',
                'This loan is overdue. Please return the book first.',
                403,
                ['due_date' => $loan->due_date->toIso8601String()]
            );
        }

        $maxPerLoan = (int) config('borrowing.download.max_per_loan', 5);
        $downloadCount = $loan->downloadLogs()->count();
        if ($downloadCount >= $maxPerLoan) {
            return $this->error(
                'DOWNLOAD_LIMIT_REACHED',
                "You have reached the maximum of {$maxPerLoan} downloads for this loan.",
                403,
                ['downloads_made' => $downloadCount, 'max_allowed' => $maxPerLoan]
            );
        }

        $log = DownloadLog::create([
            'loan_id' => $loan->id,
            'user_id' => $userId,
            'book_id' => $loan->book_id,
            'downloaded_at' => now(),
            'ip_address' => $request->ip(),
        ]);

        $ttlMinutes = (int) config('borrowing.download.token_ttl_minutes', 60);
        $downloadToken = base64_encode(json_encode([
            'loan_id' => $loan->id,
            'user_id' => $userId,
            'book_id' => $loan->book_id,
            'exp' => now()->addMinutes($ttlMinutes)->timestamp,
        ]));

        return $this->success([
            'download_log' => $log,
            'access_token' => $downloadToken,
            'expires_at' => now()->addMinutes($ttlMinutes)->toIso8601String(),
            'downloads_remaining' => $maxPerLoan - ($downloadCount + 1),
        ], 'Download authorized.', 201);
    }

    public function index(\Illuminate\Http\Request $request): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');

        $query = DownloadLog::query();
        if ($role !== 'admin') {
            $query->where('user_id', $userId);
        }

        $logs = $query->orderByDesc('downloaded_at')->limit(100)->get();

        return $this->success($logs);
    }
}
