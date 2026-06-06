# Borrowing Service

Service **Access/Borrowing** untuk Digital Library Management System (AFL3).
Menangani logic peminjaman buku digital dan otorisasi download.

**Owner:** Charlene (0706012310058)
**Stack:** Laravel 13 · PHP 8.4 · MySQL 8 · Nginx · Docker

---

## Daftar Isi

1. [Arsitektur](#arsitektur)
2. [Ports](#ports)
3. [Quickstart](#quickstart)
4. [Routes List](#routes-list)
5. [Authentication](#authentication)
6. [Contoh Pemanggilan Endpoint](#contoh-pemanggilan-endpoint)
7. [Environment Variables](#environment-variables)
8. [Dokumen Terkait](#dokumen-terkait)

---

## Arsitektur

Backend dan database dipisah ke 2 docker-compose terpisah yang share network
`borrowing-net`. Bisa di-start/stop independent.

```
borrowing-service/
├── docker-database/      → MySQL 8 + phpMyAdmin (container terpisah)
├── docker-backend/       → Laravel app + Nginx (container terpisah)
├── src/                  → Source code Laravel
├── docker/               → Konfigurasi nginx & php-fpm
├── run-stack.ps1         → Orchestrator: start full docker stack
├── run-local.ps1         → Local dev: PHP host + dockerized MySQL
├── API_CONTRACT.md       → Kontrak API lengkap (untuk Jevon/integrator)
└── REVISION_SUMMARY.md   → Ringkasan revisi (untuk progress report)
```

---

## Ports

| Service          | Host port | Container | Akses                              |
|------------------|-----------|-----------|-------------------------------------|
| Backend (Nginx)  | **8003**  | 80        | http://localhost:8003               |
| MySQL            | **3308**  | 3306      | 127.0.0.1:3308 (dari host)          |
| phpMyAdmin       | **8081**  | 80        | http://localhost:8081               |
| Local dev (host) | **8000**  | —         | http://127.0.0.1:8000 (run-local)   |

> Port 3308 dipilih untuk MySQL container supaya tidak bentrok dengan MySQL
> lokal di 3306 (mis. dari Herd).

---

## Quickstart

### Opsi A — Full Docker (recommended untuk demo)

```powershell
cd C:\Users\charl\Downloads\borrowing-service
.\run-stack.ps1
```

Script ini akan:
1. Buat shared network `borrowing-net` (kalau belum ada)
2. Start MySQL container (tunggu sampai healthy)
3. Start backend container (build pertama kali)

Stop:
```powershell
.\run-stack.ps1 -Down              # stop, data DB tetap
.\run-stack.ps1 -Down -Wipe        # stop + hapus volume DB (RESET)
```

### Opsi B — Local dev (iterasi cepat)

Database tetap di Docker, backend pakai PHP host.

```powershell
# Terminal 1: start DB sekali
docker network create borrowing-net          # sekali saja
cd C:\Users\charl\Downloads\borrowing-service\docker-database
docker compose up -d

# Terminal 2: start backend (PHP serve)
cd C:\Users\charl\Downloads\borrowing-service
.\run-local.ps1
```

Backend: http://127.0.0.1:8000

---

## Routes List

Semua route di bawah `/api/`. Method `whereNumber` di-enforce untuk param `{id}`.

| Method   | Path                       | Auth | Controller                         | Deskripsi                                  |
|----------|----------------------------|------|------------------------------------|---------------------------------------------|
| `GET`    | `/api/health`              | ❌   | `HealthController`                 | Health check (juga cek DB)                  |
| `GET`    | `/api/loans`               | ✅   | `LoanController@index`             | List pinjaman (filter: status, user_id, page) |
| `POST`   | `/api/loans`               | ✅   | `LoanController@store`             | Pinjam buku                                 |
| `GET`    | `/api/loans/{id}`          | ✅   | `LoanController@show`              | Detail satu pinjaman                        |
| `PUT`    | `/api/loans/{id}/return`   | ✅   | `LoanController@returnLoan`        | Kembalikan buku                             |
| `GET`    | `/api/downloads`           | ✅   | `DownloadController@index`         | Riwayat download user                       |
| `POST`   | `/api/downloads`           | ✅   | `DownloadController@store`         | Request hak download (return access token)  |
| `GET`    | `/api/access/check`        | ✅   | `AccessController@check`           | Cek apakah user punya akses ke buku tertentu |

**Auth column:**
- ❌ = public, tidak perlu header apa-apa
- ✅ = wajib lewat middleware `auth.user` (lihat section [Authentication](#authentication))

---

## Authentication

Service ini support **3 mode auth** (dipilih lewat env `AUTH_MODE`):

| Mode      | Header yang dibutuhkan                                                          | Use case                                      |
|-----------|----------------------------------------------------------------------------------|------------------------------------------------|
| `bearer`  | `Authorization: Bearer <jwt>`                                                    | Frontend / Postman langsung, user sudah login |
| `gateway` | `X-Internal-Service-Token` + `X-User-Id` + `X-User-Role`                         | API Gateway sudah validate JWT, forward identity |
| `both`    | Auto-detect: kalau ada Bearer pakai bearer; kalau tidak fallback ke gateway      | Default — flexible saat dev                    |

### Bearer Token (JWT dari Darren)

Ada 2 sub-mode validate JWT, dipilih via env `JWT_SECRET`:

**Sub-mode 1a: Decode lokal** ⚡ (fast, no HTTP call)
- `JWT_SECRET` di-set → middleware verify signature lokal pakai `firebase/php-jwt`
- Extract claim: `sub` → user_id, `role` → role, `email` → email
- Cocok kalau sudah share secret dengan Darren

**Sub-mode 1b: HTTP validate** (fallback, generic)
- `JWT_SECRET` kosong → middleware call `${USER_SERVICE_URL}${USER_SERVICE_VALIDATE_PATH}` (default `/api/me`) dengan Bearer JWT
- Darren return user info → Borrowing extract user_id & role
- Hasil di-cache `USER_TOKEN_CACHE_TTL` detik (default 300)

### Gateway Headers (legacy / proxy)

Kalau API Gateway sudah validate JWT, dia forward 3 header:

```
X-Internal-Service-Token: dev-secret-borrowing-2026
X-User-Id: 100
X-User-Role: standard
```

---

## Contoh Pemanggilan Endpoint

> **Base URL** (sesuai mode jalan):
> - Docker stack: `http://localhost:8003`
> - Local dev:    `http://127.0.0.1:8000`
>
> Contoh di bawah pakai `http://localhost:8003` — sesuaikan.

### 0. Setup variable token (sekali saja di terminal)

**PowerShell:**
```powershell
$JWT = "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9..."    # JWT dari login di Darren
$BASE = "http://localhost:8003"
```

**Bash:**
```bash
JWT="eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9..."
BASE="http://localhost:8003"
```

---

### 1. Health Check (public, no auth)

```bash
curl -X GET "$BASE/api/health"
```

**Response 200:**
```json
{
  "status": "ok",
  "service": "borrowing-service",
  "timestamp": "2026-05-29T14:30:00+00:00",
  "checks": { "database": "ok" }
}
```

---

### 2. Pinjam Buku — `POST /api/loans`

**Mode Bearer (JWT dari Darren):**
```bash
curl -X POST "$BASE/api/loans" \
  -H "Authorization: Bearer $JWT" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"book_id": 50}'
```

**Mode Gateway (3 header):**
```bash
curl -X POST "$BASE/api/loans" \
  -H "X-Internal-Service-Token: dev-secret-borrowing-2026" \
  -H "X-User-Id: 100" \
  -H "X-User-Role: standard" \
  -H "Content-Type: application/json" \
  -d '{"book_id": 50}'
```

**Response 201 Created:**
```json
{
  "data": {
    "loan": {
      "id": 1,
      "user_id": 100,
      "book_id": 50,
      "borrowed_at": "2026-05-29T10:00:00.000000Z",
      "due_date": "2026-06-12T10:00:00.000000Z",
      "returned_at": null,
      "status": "active"
    },
    "book": { "id": 50, "title": "Book #50", "author": "Author", "is_available": true }
  },
  "message": "Loan created successfully."
}
```

---

### 3. List Pinjaman — `GET /api/loans`

User `standard` hanya lihat miliknya. User `admin` lihat semua (bisa filter
`user_id`).

```bash
# Default: pinjaman milik user yang sedang login
curl -X GET "$BASE/api/loans" \
  -H "Authorization: Bearer $JWT" \
  -H "Accept: application/json"

# Filter status + pagination
curl -X GET "$BASE/api/loans?status=active&page=1&per_page=10" \
  -H "Authorization: Bearer $JWT"

# Admin filter berdasarkan user lain
curl -X GET "$BASE/api/loans?user_id=200" \
  -H "Authorization: Bearer $ADMIN_JWT"
```

**Query params:** `status` (active|returned|overdue|cancelled), `user_id` (admin only), `page` (default 1), `per_page` (default 10, max 100)

**Response 200:**
```json
{
  "data": [
    {
      "id": 1,
      "user_id": 100,
      "book_id": 50,
      "borrowed_at": "2026-05-29T10:00:00.000000Z",
      "due_date": "2026-06-12T10:00:00.000000Z",
      "returned_at": null,
      "status": "active"
    }
  ],
  "meta": { "page": 1, "per_page": 10, "total": 1 }
}
```

---

### 4. Detail Pinjaman — `GET /api/loans/{id}`

```bash
curl -X GET "$BASE/api/loans/1" \
  -H "Authorization: Bearer $JWT"
```

**Errors:**
- `404 LOAN_NOT_FOUND` — loan tidak ada
- `403 FORBIDDEN` — loan bukan milik user (dan user bukan admin)

---

### 5. Kembalikan Buku — `PUT /api/loans/{id}/return`

```bash
curl -X PUT "$BASE/api/loans/1/return" \
  -H "Authorization: Bearer $JWT" \
  -H "Accept: application/json"
```

**Response 200:**
```json
{
  "data": {
    "id": 1,
    "user_id": 100,
    "book_id": 50,
    "borrowed_at": "2026-05-29T10:00:00.000000Z",
    "due_date": "2026-06-12T10:00:00.000000Z",
    "returned_at": "2026-05-30T15:00:00.000000Z",
    "status": "returned"
  },
  "message": "Loan returned successfully."
}
```

**Errors:** `404 LOAN_NOT_FOUND`, `403 FORBIDDEN`, `409 LOAN_NOT_ACTIVE`

---

### 6. Request Hak Download — `POST /api/downloads`

```bash
curl -X POST "$BASE/api/downloads" \
  -H "Authorization: Bearer $JWT" \
  -H "Content-Type: application/json" \
  -d '{"loan_id": 1}'
```

**Response 201:**
```json
{
  "data": {
    "download_log": { "id": 1, "loan_id": 1, "user_id": 100, "book_id": 50, "downloaded_at": "2026-05-29T11:00:00.000000Z" },
    "access_token": "eyJsb2FuX2lkIjoxLCJ1c2VyX2lkIjoxMDB9...",
    "expires_at": "2026-05-29T12:00:00+00:00",
    "downloads_remaining": 4
  },
  "message": "Download authorized."
}
```

**Errors:** `404 LOAN_NOT_FOUND`, `403 FORBIDDEN`, `403 LOAN_NOT_ACTIVE`, `403 LOAN_OVERDUE`, `403 DOWNLOAD_LIMIT_REACHED`

---

### 7. Riwayat Download — `GET /api/downloads`

```bash
curl -X GET "$BASE/api/downloads" \
  -H "Authorization: Bearer $JWT"
```

---

### 8. Cek Akses Buku — `GET /api/access/check`

Frontend pakai sebelum render UI baca buku.

```bash
curl -X GET "$BASE/api/access/check?book_id=50" \
  -H "Authorization: Bearer $JWT"
```

**Response 200 — punya akses:**
```json
{
  "data": {
    "has_access": true,
    "loan_id": 1,
    "expires_at": "2026-06-12T10:00:00+00:00"
  }
}
```

**Response 200 — tidak punya akses:**
```json
{
  "data": { "has_access": false, "reason": "no_active_loan" }
}
```

---

### 9. Contoh Error Auth

**Tanpa header sama sekali:**
```bash
curl -X GET "$BASE/api/loans"
```
→ `403 INVALID_SERVICE_TOKEN`

**JWT signature invalid:**
```bash
curl -X GET "$BASE/api/loans" -H "Authorization: Bearer tampered.jwt.signature"
```
→ `401 INVALID_USER_TOKEN`

**JWT expired:**
```bash
curl -X GET "$BASE/api/loans" -H "Authorization: Bearer <expired-jwt>"
```
→ `401 TOKEN_EXPIRED`

**Format error response (konsisten untuk semua endpoint):**
```json
{
  "error": {
    "code": "STRING_ERROR_CODE",
    "message": "Human readable message",
    "details": null
  }
}
```

Daftar error code lengkap lihat di [`API_CONTRACT.md` section 5](API_CONTRACT.md).

---

## Environment Variables

File: `src/.env` (copy dari `src/.env.example`).

### Wajib

| Var                       | Default                       | Keterangan                          |
|---------------------------|-------------------------------|--------------------------------------|
| `APP_KEY`                 | (generate via `key:generate`) | Laravel encryption key               |
| `DB_HOST`                 | `127.0.0.1` (host) / `db` (docker) | Hostname MySQL                  |
| `DB_PORT`                 | `3308` (host) / `3306` (docker) | Port MySQL                        |
| `DB_DATABASE`             | `borrowing_db`                | Nama database                        |
| `DB_USERNAME`             | `borrow_user`                 | DB user                              |
| `DB_PASSWORD`             | `borrow_pass`                 | DB password                          |
| `INTERNAL_SERVICE_TOKEN`  | `dev-secret-borrowing-2026`   | Shared secret dengan Gateway         |

### Auth

| Var                          | Default     | Keterangan                                       |
|------------------------------|-------------|---------------------------------------------------|
| `AUTH_MODE`                  | `both`      | `bearer` / `gateway` / `both`                     |
| `JWT_SECRET`                 | (kosong)    | Set → decode JWT lokal; kosong → HTTP validate    |
| `JWT_ALGORITHM`              | `HS256`     | `HS256` (symmetric) atau `RS256` (asymmetric)     |
| `JWT_USER_ID_CLAIM`          | `sub`       | Nama claim JWT yang berisi user_id                |
| `JWT_ROLE_CLAIM`             | `role`      | Nama claim JWT yang berisi role                   |
| `JWT_EMAIL_CLAIM`            | `email`     | Nama claim JWT yang berisi email                  |
| `JWT_LEEWAY`                 | `60`        | Detik toleransi clock skew                        |
| `USER_SERVICE_URL`           | `http://user-service` | Base URL service Darren                |
| `USER_SERVICE_VALIDATE_PATH` | `/api/me`   | Path untuk validate token (mode HTTP)             |
| `USER_TOKEN_CACHE_TTL`       | `300`       | Detik cache hasil validate (mode HTTP)            |

### Business Rules

| Var                          | Default | Keterangan                                  |
|------------------------------|---------|----------------------------------------------|
| `LOAN_DURATION_DAYS`         | `14`    | Durasi pinjam default (hari)                 |
| `MAX_LOANS_STANDARD`         | `3`     | Max active loans untuk role standard         |
| `MAX_LOANS_ADMIN`            | `999`   | Max active loans untuk role admin            |
| `DOWNLOAD_TOKEN_TTL`         | `60`    | Menit TTL access token download              |
| `MAX_DOWNLOADS_PER_LOAN`     | `5`     | Max download per loan                        |

### Book Service

| Var                       | Default | Keterangan                                      |
|---------------------------|---------|--------------------------------------------------|
| `BOOK_SERVICE_USE_STUB`   | `true`  | `true` → pakai stub data; `false` → call beneran |
| `BOOK_SERVICE_URL`        | `http://book-service` | Base URL service Theressa          |
| `BOOK_SERVICE_TIMEOUT`    | `3`     | Detik timeout HTTP call                          |

---

## Dokumen Terkait

| File                           | Untuk siapa             | Isi                                          |
|--------------------------------|-------------------------|-----------------------------------------------|
| [`API_CONTRACT.md`](API_CONTRACT.md)         | Jevon (Gateway), Frontend | Kontrak API lengkap dengan error catalog       |
| [`REVISION_SUMMARY.md`](REVISION_SUMMARY.md) | Dosen                   | Ringkasan revisi terakhir untuk progress report |
| [`docker-database/README.md`](docker-database/README.md) | Tim ops      | Cara jalan service DB                          |
| [`docker-backend/README.md`](docker-backend/README.md)   | Tim ops      | Cara jalan service backend                     |
| [`FIX_README.md`](FIX_README.md)             | Jevon, Surya           | Catatan fix multi-arch Docker image            |

---

## Troubleshooting Cepat

| Gejala                                         | Fix                                                          |
|------------------------------------------------|---------------------------------------------------------------|
| `Connection refused 127.0.0.1:3308`            | Start DB: `cd docker-database && docker compose up -d`        |
| `Composer detected ... PHP ">= 8.4.0"`         | Pakai Herd php84: `& "$env:USERPROFILE\.config\herd\bin\php84\php.exe" artisan ...` |
| `INVALID_SERVICE_TOKEN` padahal header lengkap | Cek `INTERNAL_SERVICE_TOKEN` di `.env` match dengan yang Anda kirim |
| `INVALID_USER_TOKEN` JWT padahal valid         | Cek `JWT_SECRET` match dengan secret Darren, dan `JWT_ALGORITHM` sama |
| Port 8003/8081/3308 bentrok                    | Ubah port mapping di `docker-backend/docker-compose.yml` atau `docker-database/docker-compose.yml` |
| `exec format error` di container               | Image salah arsitektur. Lihat [`FIX_README.md`](FIX_README.md) |
