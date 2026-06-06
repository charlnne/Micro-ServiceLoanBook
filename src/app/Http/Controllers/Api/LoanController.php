<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ApiResponses;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLoanRequest;
use App\Models\Loan;
use App\Services\BookServiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoanController extends Controller
{
    use ApiResponses;

    public function __construct(private readonly BookServiceClient $bookService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');
        $status = $request->query('status');
        $perPage = min((int) $request->query('per_page', 10), 100);
        $page = max((int) $request->query('page', 1), 1);

        $query = Loan::query();

        if ($role !== 'admin') {
            $query->forUser($userId);
        } elseif ($request->query('user_id')) {
            $query->forUser((int) $request->query('user_id'));
        }

        if ($status) {
            $query->where('status', $status);
        }

        $total = $query->count();
        $loans = $query->orderByDesc('borrowed_at')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return $this->paginated($loans, $page, $perPage, $total);
    }

    public function store(StoreLoanRequest $request): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');
        // book_id is a string (Open Library ID like "OL82563W", ISBN, or numeric).
        $bookId = trim((string) $request->input('book_id'));

        $bookCheck = $this->bookService->getBook($bookId);
        switch ($bookCheck['status']) {
            case BookServiceClient::STATUS_NOT_FOUND:
                return $this->error('BOOK_NOT_FOUND', "Book with id {$bookId} does not exist.", 404);

            case BookServiceClient::STATUS_UNAVAILABLE:
                return $this->error(
                    'BOOK_NOT_AVAILABLE',
                    'This book is currently not available for borrowing.',
                    409,
                    ['book' => $bookCheck['book']]
                );

            case BookServiceClient::STATUS_SERVICE_DOWN:
                return $this->error(
                    'BOOK_SERVICE_UNAVAILABLE',
                    'Cannot verify book availability right now. Please try again shortly.',
                    503
                );
        }

        $existing = Loan::forUser($userId)->forBook($bookId)->active()->first();
        if ($existing) {
            return $this->error(
                'BOOK_ALREADY_BORROWED',
                'You already have an active loan for this book.',
                409,
                ['existing_loan_id' => $existing->id, 'due_date' => $existing->due_date->toIso8601String()]
            );
        }

        $maxLoans = config("borrowing.max_concurrent_loans.{$role}", 3);
        $activeCount = Loan::forUser($userId)->active()->count();
        if ($activeCount >= $maxLoans) {
            return $this->error(
                'LOAN_LIMIT_REACHED',
                "You have reached the maximum of {$maxLoans} active loans.",
                403,
                ['active_loans' => $activeCount, 'max_allowed' => $maxLoans]
            );
        }

        $durationDays = (int) config('borrowing.loan_duration_days', 14);
        $loan = Loan::create([
            'user_id' => $userId,
            'book_id' => $bookId,
            'borrowed_at' => now(),
            'due_date' => now()->addDays($durationDays),
            'status' => Loan::STATUS_ACTIVE,
        ]);

        return $this->success([
            'loan' => $loan,
            'book' => $bookCheck['book'],
        ], 'Loan created successfully.', 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');

        $loan = Loan::find($id);
        if (! $loan) {
            return $this->error('LOAN_NOT_FOUND', 'Loan not found.', 404);
        }

        if ($role !== 'admin' && $loan->user_id !== $userId) {
            return $this->error('FORBIDDEN', 'You do not have access to this loan.', 403);
        }

        return $this->success($loan);
    }

    public function returnLoan(Request $request, int $id): JsonResponse
    {
        $userId = $request->attributes->get('user_id');
        $role = $request->attributes->get('user_role');

        $loan = Loan::find($id);
        if (! $loan) {
            return $this->error('LOAN_NOT_FOUND', 'Loan not found.', 404);
        }

        if ($role !== 'admin' && $loan->user_id !== $userId) {
            return $this->error('FORBIDDEN', 'You do not have access to this loan.', 403);
        }

        if (! $loan->isActive()) {
            return $this->error(
                'LOAN_NOT_ACTIVE',
                'Only active loans can be returned.',
                409,
                ['current_status' => $loan->status]
            );
        }

        $loan->update([
            'status' => Loan::STATUS_RETURNED,
            'returned_at' => now(),
        ]);

        return $this->success($loan->fresh(), 'Loan returned successfully.');
    }
}
