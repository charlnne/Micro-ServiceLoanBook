<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Models\Loan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessController extends Controller
{
    use ApiResponses;

    public function check(Request $request): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        // book_id is a string (Open Library ID like "OL82563W", ISBN, or numeric).
        $bookId = trim((string) $request->query('book_id', ''));

        if ($bookId === '' || strlen($bookId) > 64) {
            return $this->error(
                'INVALID_BOOK_ID',
                'Query parameter book_id is required (1-64 chars).',
                422
            );
        }

        $loan = Loan::forUser($userId)->forBook($bookId)->active()->first();

        if (! $loan) {
            return $this->success([
                'has_access' => false,
                'reason' => 'no_active_loan',
            ]);
        }

        if ($loan->isOverdue()) {
            return $this->success([
                'has_access' => false,
                'reason' => 'loan_overdue',
                'loan_id' => $loan->id,
                'due_date' => $loan->due_date->toIso8601String(),
            ]);
        }

        return $this->success([
            'has_access' => true,
            'loan_id' => $loan->id,
            'expires_at' => $loan->due_date->toIso8601String(),
        ]);
    }
}
