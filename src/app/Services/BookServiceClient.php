<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class BookServiceClient
{
    public const STATUS_OK = 'ok';
    public const STATUS_NOT_FOUND = 'not_found';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_SERVICE_DOWN = 'service_down';

    /**
     * Look up a book by ID (Open Library ID, ISBN, or numeric).
     *
     * Returns: ['status' => <STATUS_*>, 'book' => array|null]
     */
    public function getBook(string $bookId): array
    {
        $bookId = trim($bookId);

        if (config('borrowing.book_service.use_stub', true)) {
            return $this->getStubBook($bookId);
        }

        return $this->getRealBook($bookId);
    }

    /**
     * Stub mode — for local dev / testing without book-service running.
     * Special sentinel IDs simulate error paths:
     *   "STUB_NOT_FOUND"       → 404
     *   "STUB_UNAVAILABLE"     → 409
     *   "STUB_SERVICE_DOWN"    → 503
     *   "999"/"998"/"997"      → legacy numeric sentinels (backward compat)
     *   anything else          → OK
     */
    private function getStubBook(string $bookId): array
    {
        if ($bookId === 'STUB_NOT_FOUND' || $bookId === '999') {
            return ['status' => self::STATUS_NOT_FOUND, 'book' => null];
        }

        if ($bookId === 'STUB_UNAVAILABLE' || $bookId === '998') {
            return [
                'status' => self::STATUS_UNAVAILABLE,
                'book' => [
                    'id' => $bookId,
                    'title' => 'Out-of-Stock Book',
                    'author' => 'Test Author',
                    'is_available' => false,
                ],
            ];
        }

        if ($bookId === 'STUB_SERVICE_DOWN' || $bookId === '997') {
            return ['status' => self::STATUS_SERVICE_DOWN, 'book' => null];
        }

        return [
            'status' => self::STATUS_OK,
            'book' => [
                'id' => $bookId,
                'title' => "Book #{$bookId} (stub)",
                'author' => 'Stub Author',
                'is_available' => true,
                'source' => 'stub',
            ],
        ];
    }

    /**
     * Real mode — call book-service.
     */
    private function getRealBook(string $bookId): array
    {
        $baseUrl = rtrim((string) config('borrowing.services.book'), '/');
        $timeout = (int) config('borrowing.book_service.timeout', 15);
        $connectTimeout = (int) config('borrowing.book_service.connect_timeout', 3);

        // URL-encode the bookId in case it has special chars (slashes, etc.).
        $safeId = rawurlencode($bookId);

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->acceptJson()
                ->get("{$baseUrl}/books/{$safeId}");
        } catch (Throwable $e) {
            Log::warning('BookService request failed', [
                'book_id' => $bookId,
                'error' => $e->getMessage(),
            ]);
            return ['status' => self::STATUS_SERVICE_DOWN, 'book' => null];
        }

        if ($response->status() === 404) {
            return ['status' => self::STATUS_NOT_FOUND, 'book' => null];
        }

        if (! $response->successful()) {
            Log::warning('BookService returned error', [
                'book_id' => $bookId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return ['status' => self::STATUS_SERVICE_DOWN, 'book' => null];
        }

        $book = $response->json('data') ?? $response->json();

        if (! is_array($book)) {
            return ['status' => self::STATUS_SERVICE_DOWN, 'book' => null];
        }

        if (array_key_exists('is_available', $book) && $book['is_available'] === false) {
            return ['status' => self::STATUS_UNAVAILABLE, 'book' => $book];
        }

        return ['status' => self::STATUS_OK, 'book' => $book];
    }
}
