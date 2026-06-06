# Borrowing — Backend Service

Laravel 13 + PHP-FPM 8.4 + Nginx. **Tidak include database** — DB di-manage
oleh `../docker-database/`.

## Prasyarat

1. Shared Docker network sudah ada:
   ```bash
   docker network create borrowing-net
   ```
2. Database service running:
   ```bash
   cd ../docker-database
   docker compose up -d
   ```

## Quick start

```bash
cd docker-backend
docker compose up -d --build
```

Aplikasi: http://localhost:8003

## DB hostname switch

Saat backend jalan **lewat container**, koneksi ke DB pakai hostname
`db` (resolve di network `borrowing-net`):

```env
DB_HOST=db
DB_PORT=3306
```

Saat backend jalan **lewat host** (`php artisan serve`):

```env
DB_HOST=127.0.0.1
DB_PORT=3308
```

File `src/.env` saat ini diset untuk mode host. Sebelum docker build,
ubah dulu atau pakai `.env.docker` (lihat root README).

## Stop

```bash
docker compose down
```

DB tetap jalan di compose terpisah — tidak otomatis berhenti.

## Logs

```bash
docker compose logs -f app
docker compose logs -f nginx
```
