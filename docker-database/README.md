# Borrowing — Database Service

MySQL 8 + phpMyAdmin terpisah dari backend supaya bisa di-deploy/restart
independent.

## Quick start

```bash
# Sekali saja: buat shared network (kalau belum ada)
docker network create borrowing-net

# Start MySQL + phpMyAdmin
cd docker-database
docker compose up -d

# Cek status
docker compose ps
docker compose logs -f db
```

## Endpoints

| Service     | Host port | Container hostname |
|-------------|-----------|---------------------|
| MySQL       | 3308      | `db`                |
| phpMyAdmin  | 8081      | `phpmyadmin`        |

## Credentials (default dev)

| Field        | Value             |
|--------------|-------------------|
| Database     | `borrowing_db`    |
| User         | `borrow_user`     |
| Password     | `borrow_pass`     |
| Root pwd     | `rootpass`        |

Ubah di `.env` file di folder ini. **Wajib sync** dengan `../docker-backend/.env`.

## Connect from host (saat `php artisan serve` lokal)

```env
DB_HOST=127.0.0.1
DB_PORT=3308
```

## Connect from backend container (di same network)

```env
DB_HOST=db
DB_PORT=3306
```

## Stop & wipe

```bash
docker compose down              # stop saja, data tetap
docker compose down -v           # stop + hapus data volume (RESET!)
```
