# Borrowing Service — API Contract

**Pemilik**: Charlene (Access/Borrowing Service)
**Versi**: 1.0
**Status**: Ready for integration

---

## 1. Overview

Service ini menangani **logic peminjaman dan download buku digital**. Service ini di-call oleh API Gateway (bukan langsung oleh frontend) dan dependen pada Book Service untuk verifikasi data buku.

### Stack
- Laravel 12 + PHP 8.4
- MySQL 8
- Docker (4 container: app, nginx, db, phpmyadmin)

### Tanggung Jawab
- Pencatatan peminjaman buku (create, list, detail, return)
- Validasi hak akses buku (active loan check)
- Logging dan otorisasi download
- Enforcement business rules (limit pinjaman, durasi, dll)

---

## 2. Network & Deployment

| Item | Value |
|------|-------|
| Container hostname | `borrowing-nginx` (saat di Docker network bersama) |
| Internal port | `80` (nginx forward ke app:9000) |
| Public port (saat dev standalone) | `8003` |
| Base URL (dev local) | `http://localhost:8003` |
| Base URL (via Gateway) | Sesuai konfigurasi Gateway |

### Docker Network Setup yang Diharapkan

Saat digabung dengan service lain, **API Gateway harus bisa reach service ini** lewat hostname `borrowing-nginx` (atau alias lain yang disepakati). Gateway expected env var:

```env
BORROWING_SERVICE_URL=http://borrowing-nginx
```

Pastikan kedua container berada di **Docker network yang sama**.

---

## 3. Authentication

Service ini mendukung **2 mode auth** sekaligus — dikontrol via env `AUTH_MODE`:

| Mode | Trigger | Use case |
|------|---------|----------|
| `bearer` | Header `Authorization: Bearer <token>` | Frontend / Postman langsung; user wajib login dulu ke User Service Darren |
| `gateway` | Header `X-Internal-Service-Token` + `X-User-Id` + `X-User-Role` | API Gateway yang sudah validate JWT dan forward identity |
| `both` *(default)* | Auto-detect: kalau ada Bearer → mode bearer; kalau tidak → fallback gateway | Saat dev sekaligus support kedua flow |

User **wajib login dulu** di User Service Darren sebelum bisa pinjam/download buku — token hasil login dipakai di header `Authorization: Bearer <token>`.

### Mode 1: Bearer Token (utama)

Token dari **User Service Darren** berupa **JWT**, dikirim sebagai Bearer.

**Request:**
```http
GET /api/loans HTTP/1.1
Host: localhost:8003
Authorization: Bearer <jwt-dari-darren>
Accept: application/json
```

**Ada 2 sub-mode untuk validate JWT — controlled by env `JWT_SECRET`:**

#### Sub-mode 1a: Decode lokal (Recommended, fast)

**Trigger:** `JWT_SECRET` di `.env` di-set (sync dengan secret Darren).

**Flow:**
1. Borrowing extract JWT dari Bearer header
2. Borrowing decode + verify signature **secara lokal** pakai `JWT_SECRET` (HS256 default)
3. Extract claims:
   - `sub` (atau `JWT_USER_ID_CLAIM`) → user_id
   - `role` (atau `JWT_ROLE_CLAIM`) → role
   - `email` (atau `JWT_EMAIL_CLAIM`) → email
4. Tidak ada HTTP call — paling cepat

**Yang dibutuhkan dari Darren:**
- Algorithm: `HS256` (atau set `JWT_ALGORITHM` ke `RS256` dan paste public key di `JWT_SECRET`)
- Secret: shared secret yang Darren pakai untuk sign (atau public key untuk RS256)
- Claims minimum: `sub` (user_id), `role`, `exp`

**Contoh JWT payload yang ideal:**
```json
{
  "iss": "user-service",
  "sub": 100,
  "role": "standard",
  "email": "user@example.com",
  "iat": 1780060000,
  "exp": 1780063600
}
```

#### Sub-mode 1b: HTTP validate (Fallback, generic)

**Trigger:** `JWT_SECRET` kosong di `.env`.

**Flow:**
1. Borrowing extract token dari header (bisa JWT atau opaque)
2. Borrowing call `GET {USER_SERVICE_URL}{USER_SERVICE_VALIDATE_PATH}` dengan header `Authorization: Bearer <token>` (default path: `/api/me`)
3. User Service return user info → Borrowing extract `id` & `role`
4. Hasil di-cache `USER_TOKEN_CACHE_TTL` detik (default 300) untuk hindari hammer

Pakai sub-mode ini kalau secret tidak bisa di-share, atau token bukan JWT (Sanctum personal access token, opaque random string, dsb).

**Yang dibutuhkan dari User Service Darren:**

| Item | Value (default, configurable) |
|------|-------------------------------|
| Base URL | `USER_SERVICE_URL` env (mis. `http://user-service:8000`) |
| Validate endpoint | `USER_SERVICE_VALIDATE_PATH` env (default `/api/me`) |
| Request header | `Authorization: Bearer <token>` |
| Response 200 shape | `{ "id": <int>, "role": "standard"\|"admin", "email": "<opt>" }` — wrapper `data:` / `user:` juga di-handle |
| Response 401/403 | Token invalid → Borrowing return `401 INVALID_USER_TOKEN` |
| Response timeout/5xx | Borrowing return `503 USER_SERVICE_UNAVAILABLE` |

> **Catatan ke Darren**: response shape paling simpel yang work: `{ "id": 100, "role": "standard", "email": "user@example.com" }`. Kalau pakai Sanctum standar (`/api/user`), tinggal set `USER_SERVICE_VALIDATE_PATH=/api/user`.

### Mode 2: Gateway Headers (legacy / proxy)

Dipakai saat API Gateway sudah validate JWT dan forward header identity.

| Header | Type | Required | Description |
|--------|------|----------|-------------|
| `X-Internal-Service-Token` | string | ✅ | Shared secret (env `INTERNAL_SERVICE_TOKEN`) |
| `X-User-Id` | integer (positive) | ✅ | ID user dari User Service |
| `X-User-Role` | enum | ✅ | `standard` atau `admin` |
| `X-User-Email` | string | ❌ | Email user (audit) |
| `X-Request-Id` | string (UUID) | ❌ | Correlation ID |

**Flow:**
```
1. Frontend kirim: Authorization: Bearer <JWT>
2. Gateway validate JWT (call User Service)
3. Gateway STRIP header Authorization
4. Gateway ADD: X-Internal-Service-Token + X-User-Id + X-User-Role
5. Gateway forward ke Borrowing Service
```

### Switching mode

Set env `AUTH_MODE` di `src/.env`:

```env
AUTH_MODE=bearer    # only accept Bearer tokens
AUTH_MODE=gateway   # only accept gateway headers
AUTH_MODE=both      # accept either (default — recommended saat dev)
```

---

## 4. Endpoints Reference

### Quick Index

| Method | Path | Auth | Deskripsi |
|--------|------|------|-----------|
| GET | `/api/health` | ❌ | Health check |
| GET | `/api/loans` | ✅ | List pinjaman |
| POST | `/api/loans` | ✅ | Pinjam buku |
| GET | `/api/loans/{id}` | ✅ | Detail pinjaman |
| PUT | `/api/loans/{id}/return` | ✅ | Kembalikan buku |
| GET | `/api/downloads` | ✅ | Riwayat download |
| POST | `/api/downloads` | ✅ | Request download |
| GET | `/api/access/check` | ✅ | Cek hak akses buku |

---

### 4.1 `GET /api/health`

Health check endpoint untuk monitoring. Tidak memerlukan auth.

**Response 200:**
```json
{
  "status": "ok",
  "service": "borrowing-service",
  "timestamp": "2026-05-27T14:30:00+00:00",
  "checks": {
    "database": "ok"
  }
}
```

**Response 503** (kalau DB down):
```json
{
  "status": "degraded",
  "service": "borrowing-service",
  "timestamp": "2026-05-27T14:30:00+00:00",
  "checks": {
    "database": "error"
  }
}
```

---

### 4.2 `GET /api/loans`

List pinjaman. User `standard` hanya lihat miliknya. User `admin` lihat semua, dengan filter opsional.

**Query Parameters:**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `status` | string | — | Filter: `active`, `returned`, `overdue`, `cancelled` |
| `user_id` | integer | — | (admin only) Filter berdasarkan user |
| `page` | integer | 1 | Halaman |
| `per_page` | integer | 10 | Max 100 |

**Response 200:**
```json
{
  "data": [
    {
      "id": 1,
      "user_id": 100,
      "book_id": 50,
      "borrowed_at": "2026-05-27T10:00:00.000000Z",
      "due_date": "2026-06-10T10:00:00.000000Z",
      "returned_at": null,
      "status": "active",
      "created_at": "2026-05-27T10:00:00.000000Z",
      "updated_at": "2026-05-27T10:00:00.000000Z"
    }
  ],
  "meta": {
    "page": 1,
    "per_page": 10,
    "total": 1
  }
}
```

---

### 4.3 `POST /api/loans`

Pinjam buku. Akan call Book Service untuk verifikasi buku eksis & available.

**Request Body:**
```json
{
  "book_id": "OL82563W"
}
```
*(also accepts numeric strings like `"50"` for backward compatibility)*

**Validation:**
- `book_id`: required, string, 1-64 chars (Open Library ID like `"OL82563W"`, ISBN, or numeric)

**Response 201 Created:**
```json
{
  "data": {
    "loan": {
      "id": 2,
      "user_id": 100,
      "book_id": 50,
      "borrowed_at": "2026-05-27T10:00:00.000000Z",
      "due_date": "2026-06-10T10:00:00.000000Z",
      "returned_at": null,
      "status": "active",
      "created_at": "2026-05-27T10:00:00.000000Z",
      "updated_at": "2026-05-27T10:00:00.000000Z"
    },
    "book": {
      "id": 50,
      "title": "Book #50",
      "author": "Author Name",
      "is_available": true
    }
  },
  "message": "Loan created successfully."
}
```

**Possible Errors:**

| Status | Code | Penjelasan |
|--------|------|-----------|
| 404 | `BOOK_NOT_FOUND` | Book tidak eksis di Book Service |
| 409 | `BOOK_NOT_AVAILABLE` | Book ada tapi flag `is_available=false` |
| 409 | `BOOK_ALREADY_BORROWED` | User sudah punya active loan untuk buku ini |
| 403 | `LOAN_LIMIT_REACHED` | User mencapai max concurrent loans (standard: 3, admin: 999) |
| 422 | (Laravel default) | Validation error pada `book_id` |
| 503 | `BOOK_SERVICE_UNAVAILABLE` | Book Service tidak bisa di-reach |

---

### 4.4 `GET /api/loans/{id}`

Detail satu loan. User `standard` hanya boleh akses loan miliknya, `admin` boleh semua.

**Path:** `{id}` = integer loan ID

**Response 200:** sama structure dengan item di list (object `data` langsung tanpa array).

**Possible Errors:**

| Status | Code |
|--------|------|
| 404 | `LOAN_NOT_FOUND` |
| 403 | `FORBIDDEN` (loan bukan milik user, dan user bukan admin) |

---

### 4.5 `PUT /api/loans/{id}/return`

Tandai loan sebagai dikembalikan. Hanya owner atau admin yang boleh.

**Request Body:** kosong

**Response 200:**
```json
{
  "data": {
    "id": 2,
    "user_id": 100,
    "book_id": 50,
    "borrowed_at": "2026-05-27T10:00:00.000000Z",
    "due_date": "2026-06-10T10:00:00.000000Z",
    "returned_at": "2026-05-28T15:00:00.000000Z",
    "status": "returned",
    "created_at": "2026-05-27T10:00:00.000000Z",
    "updated_at": "2026-05-28T15:00:00.000000Z"
  },
  "message": "Loan returned successfully."
}
```

**Possible Errors:**

| Status | Code |
|--------|------|
| 404 | `LOAN_NOT_FOUND` |
| 403 | `FORBIDDEN` |
| 409 | `LOAN_NOT_ACTIVE` (sudah returned/cancelled) |

---

### 4.6 `GET /api/downloads`

Riwayat download user. User `standard` hanya milik sendiri, `admin` semua. Max 100 row terbaru.

**Response 200:**
```json
{
  "data": [
    {
      "id": 1,
      "loan_id": 2,
      "user_id": 100,
      "book_id": 50,
      "downloaded_at": "2026-05-27T11:00:00.000000Z",
      "ip_address": "192.168.1.10",
      "created_at": "2026-05-27T11:00:00.000000Z",
      "updated_at": "2026-05-27T11:00:00.000000Z"
    }
  ]
}
```

---

### 4.7 `POST /api/downloads`

Request hak download untuk loan tertentu. Akan log + generate access_token sementara.

**Request Body:**
```json
{
  "loan_id": 2
}
```

**Validation:**
- `loan_id`: required, integer, min 1

**Response 201 Created:**
```json
{
  "data": {
    "download_log": {
      "id": 1,
      "loan_id": 2,
      "user_id": 100,
      "book_id": 50,
      "downloaded_at": "2026-05-27T11:00:00.000000Z",
      "ip_address": "192.168.1.10",
      "created_at": "2026-05-27T11:00:00.000000Z",
      "updated_at": "2026-05-27T11:00:00.000000Z"
    },
    "access_token": "eyJsb2FuX2lkIjoyLCJ1c2VyX2lkIjoxMDB9...",
    "expires_at": "2026-05-27T12:00:00+00:00",
    "downloads_remaining": 4
  },
  "message": "Download authorized."
}
```

**Catatan tentang `access_token`:**
- Token base64-encoded JSON berisi `{loan_id, user_id, book_id, exp}`
- TTL default: 60 menit
- Frontend pakai untuk fetch file dari endpoint download (kalau Book Service host file-nya, token ini bisa diteruskan)

**Possible Errors:**

| Status | Code |
|--------|------|
| 404 | `LOAN_NOT_FOUND` |
| 403 | `FORBIDDEN` (loan bukan milik user) |
| 403 | `LOAN_NOT_ACTIVE` |
| 403 | `LOAN_OVERDUE` |
| 403 | `DOWNLOAD_LIMIT_REACHED` (max 5 per loan) |

---

### 4.8 `GET /api/access/check`

Cek apakah user saat ini memiliki hak akses untuk buku tertentu. Frontend pakai sebelum render UI baca buku.

**Query Parameters:**
- `book_id` (required, integer)

**Response 200 — punya akses:**
```json
{
  "data": {
    "has_access": true,
    "loan_id": 2,
    "expires_at": "2026-06-10T10:00:00+00:00"
  }
}
```

**Response 200 — tidak punya akses:**
```json
{
  "data": {
    "has_access": false,
    "reason": "no_active_loan"
  }
}
```

**Possible `reason` values:** `no_active_loan`, `loan_overdue`

---

## 5. Error Response Format

Semua error mengikuti shape yang **sama persis**:

```json
{
  "error": {
    "code": "STRING_ERROR_CODE",
    "message": "Human readable message",
    "details": null
  }
}
```

`details` bisa berupa `null`, object, atau array — tergantung konteks (mis: validation error berisi field-field yang salah).

### Lengkap: Error Code Catalog

| Code | HTTP | Trigger |
|------|------|---------|
| `INVALID_SERVICE_TOKEN` | 403 | Header `X-Internal-Service-Token` salah/missing |
| `MISSING_USER_IDENTITY` | 401 | Header `X-User-Id` missing/invalid |
| `INVALID_USER_ROLE` | 401 | Role bukan `standard`/`admin` |
| `BOOK_NOT_FOUND` | 404 | Book Service return 404 |
| `BOOK_NOT_AVAILABLE` | 409 | Book exists tapi `is_available=false` |
| `BOOK_ALREADY_BORROWED` | 409 | Active loan user untuk buku tersebut sudah ada |
| `LOAN_LIMIT_REACHED` | 403 | Concurrent loan ≥ limit |
| `BOOK_SERVICE_UNAVAILABLE` | 503 | Book Service timeout/error |
| `LOAN_NOT_FOUND` | 404 | Loan ID tidak eksis |
| `FORBIDDEN` | 403 | Loan bukan milik user (dan bukan admin) |
| `LOAN_NOT_ACTIVE` | 409/403 | Status loan bukan `active` |
| `LOAN_OVERDUE` | 403 | Loan terlambat (due_date past) |
| `DOWNLOAD_LIMIT_REACHED` | 403 | Sudah download ≥ max per loan |
| `INVALID_BOOK_ID` | 422 | Query `book_id` invalid di access check |
| (Laravel validation) | 422 | Body validation error |

---

## 6. Business Rules (Saat Ini)

Semua angka di bawah dapat di-configure via env. Default value:

| Rule | Value |
|------|-------|
| Durasi pinjam default | 14 hari |
| Max active loans (standard) | 3 |
| Max active loans (admin) | 999 |
| Max downloads per loan | 5 |
| Access token TTL | 60 menit |

---

## 7. Dependensi ke Service Lain

### Book Service (Theressa) — Required

Borrowing Service akan call **sebelum** membuat loan:

```
GET {BOOK_SERVICE_URL}/books/{id}
```

**Expected response (200):**
```json
{
  "data": {
    "id": 50,
    "title": "...",
    "author": "...",
    "is_available": true
  }
}
```
*atau langsung object book (tanpa wrapper `data`) — kedua format diterima.*

**Expected errors:**
- `404` jika book tidak ada → Borrowing return `BOOK_NOT_FOUND`
- `500` / timeout → Borrowing return `BOOK_SERVICE_UNAVAILABLE`

**Saat ini**: stub mode aktif (`BOOK_SERVICE_USE_STUB=true`). Akan diganti ke real ketika Book Service ready.

### User Service (Darren) — NOT direct

Borrowing **tidak** langsung call User Service. Gateway yang validate JWT → forward `X-User-Id`/`X-User-Role`.

---

## 8. Stub Book IDs untuk Testing

Selama Book Service belum siap, ada beberapa `book_id` spesial untuk test error path:

| `book_id` | Behavior |
|-----------|----------|
| `999` | Simulasi `BOOK_NOT_FOUND` |
| `998` | Simulasi `BOOK_NOT_AVAILABLE` |
| `997` | Simulasi `BOOK_SERVICE_UNAVAILABLE` |
| lainnya | Selalu valid + available |

Setelah real Book Service jalan, set `BOOK_SERVICE_USE_STUB=false` — stub IDs tidak lagi spesial.

---

## 9. Environment Variables

Yang perlu di-set untuk service ini (di file `.env`):

```env
# App
APP_NAME=BorrowingService
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8003
APP_KEY=base64:...

# Database
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=borrowing_db
DB_USERNAME=borrow_user
DB_PASSWORD=borrow_pass

# Business rules
LOAN_DURATION_DAYS=14
MAX_LOANS_STANDARD=3
MAX_LOANS_ADMIN=999
DOWNLOAD_TOKEN_TTL=60
MAX_DOWNLOADS_PER_LOAN=5

# Security (sync dengan Gateway!)
INTERNAL_SERVICE_TOKEN=dev-secret-borrowing-2026

# Book Service integration
BOOK_SERVICE_USE_STUB=true
BOOK_SERVICE_URL=http://book-service
BOOK_SERVICE_TIMEOUT=3

# User Service (kalau ada di future)
USER_SERVICE_URL=http://user-service
```

---

## 10. Contoh Request End-to-End (untuk Gateway dev)

### Skenario: User 100 pinjam buku 50

**Request dari Gateway ke Borrowing:**
```http
POST /api/loans HTTP/1.1
Host: borrowing-nginx
Content-Type: application/json
X-Internal-Service-Token: dev-secret-borrowing-2026
X-User-Id: 100
X-User-Role: standard

{"book_id": 50}
```

**Response sukses dari Borrowing:**
```http
HTTP/1.1 201 Created
Content-Type: application/json

{
  "data": {
    "loan": { "id": 1, "user_id": 100, "book_id": 50, ... },
    "book": { "id": 50, "title": "Book #50", ... }
  },
  "message": "Loan created successfully."
}
```

### Skenario: Frontend cek hak akses

Saat user mau buka halaman baca buku, frontend → Gateway → Borrowing:

```http
GET /api/access/check?book_id=50 HTTP/1.1
X-Internal-Service-Token: dev-secret-borrowing-2026
X-User-Id: 100
X-User-Role: standard
```

Response:
```json
{ "data": { "has_access": true, "loan_id": 1, "expires_at": "2026-06-10T10:00:00+00:00" } }
```

---

## 11. Hal yang Perlu Disepakati

**To-do bersama Jevon:**

- [ ] Confirm header name (`X-Internal-Service-Token`, `X-User-Id`, `X-User-Role`)
- [ ] Sepakati value `INTERNAL_SERVICE_TOKEN` final (untuk staging/prod)
- [ ] Confirm hostname Borrowing service di Docker network
- [ ] Confirm error format match dengan service lain
- [ ] Sepakati path pattern (`/api/loans` vs `/borrowing/loans` di Gateway)

**To-do bersama Theressa:**

- [ ] Confirm endpoint `GET /books/{id}` exist
- [ ] Confirm response shape (`is_available` field exists)
- [ ] Confirm 404 behavior

**To-do bersama Darren:**

- [ ] Confirm role values (`standard` + `admin` only? atau ada role lain?)

---

## 12. Catatan untuk Integrasi

1. **Borrowing tidak punya tabel users sendiri** — selalu rely pada `X-User-Id` dari header. Tidak ada login/register di service ini.
2. **`user_id` dan `book_id` di tabel `loans` tidak punya FK ke service lain** — by design (database-per-service principle). Integrity dijaga di application layer.
3. **Tidak ada caching antar service** — setiap `POST /api/loans` akan call Book Service. Bisa ditambah Redis cache nanti kalau perlu.
4. **Health endpoint** (`/api/health`) bisa di-poll Gateway untuk service registry / load balancer health checks.

---

**Last updated**: 2026-05-27
**Pertanyaan**: hubungi Charlene
