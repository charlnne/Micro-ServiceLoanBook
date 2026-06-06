<?php

return [
    'loan_duration_days' => env('LOAN_DURATION_DAYS', 14),

    'max_concurrent_loans' => [
        'standard' => env('MAX_LOANS_STANDARD', 3),
        'admin' => env('MAX_LOANS_ADMIN', 999),
    ],

    'download' => [
        'token_ttl_minutes' => env('DOWNLOAD_TOKEN_TTL', 60),
        'max_per_loan' => env('MAX_DOWNLOADS_PER_LOAN', 5),
    ],

    'internal_service_token' => env('INTERNAL_SERVICE_TOKEN', 'change-me-in-production'),

    /*
    | Auth mode untuk inbound request:
    |   'bearer'  → wajib Authorization: Bearer <token>, validate via user-service
    |   'gateway' → wajib X-Internal-Service-Token + X-User-Id + X-User-Role
    |   'both'    → coba bearer dulu, fallback ke gateway headers
    */
    'auth_mode' => env('AUTH_MODE', 'both'),

    'services' => [
        'user' => env('USER_SERVICE_URL', 'http://user-service'),
        'user_validate_path' => env('USER_SERVICE_VALIDATE_PATH', '/api/me'),
        'user_timeout' => env('USER_SERVICE_TIMEOUT', 3),
        'user_token_cache_ttl' => env('USER_TOKEN_CACHE_TTL', 300),
        'book' => env('BOOK_SERVICE_URL', 'http://book-service'),
    ],

    /*
    | JWT (token Bearer dari Darren).
    |
    | Kalau JWT_SECRET di-set → middleware decode JWT lokal (fast, no HTTP call).
    | Kalau kosong → fall back ke HTTP call ke USER_SERVICE_URL untuk validate.
    |
    | Algorithm umumnya 'HS256' (symmetric, shared secret) atau 'RS256' (asymmetric).
    | Untuk 'RS256', set JWT_SECRET ke public key Darren (PEM format).
    */
    'jwt' => [
        'secret' => env('JWT_SECRET'),
        'algorithm' => env('JWT_ALGORITHM', 'HS256'),
        'user_id_claim' => env('JWT_USER_ID_CLAIM', 'sub'),    // claim name yang berisi user id
        'role_claim' => env('JWT_ROLE_CLAIM', 'role'),
        'email_claim' => env('JWT_EMAIL_CLAIM', 'email'),
        'leeway' => env('JWT_LEEWAY', 60),                       // seconds, untuk clock skew
    ],

    'book_service' => [
        'use_stub' => env('BOOK_SERVICE_USE_STUB', true),
        // Total time budget for the call. Book-service calls OpenLibrary
        // external API (https://openlibrary.org) which can take 5-15s on
        // cold cache hits. Was 3s — too short; caused cURL error 28.
        'timeout' => env('BOOK_SERVICE_TIMEOUT', 15),
        // Fail fast on connection refused / DNS error — separate from total
        // timeout so we don't retry against a genuinely dead instance for 15s.
        'connect_timeout' => env('BOOK_SERVICE_CONNECT_TIMEOUT', 3),
    ],
];
