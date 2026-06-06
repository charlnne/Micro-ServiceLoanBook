# run-local.ps1
# Jalankan Laravel borrowing-service di host (& $phpExe artisan serve)
# dengan koneksi ke dockerized MySQL di port 3308.
#
# Prasyarat:
#   - PHP 8.3+ & Composer di PATH (sudah lewat Herd)
#   - Database container running: cd docker-database && docker compose up -d
#
# Jalankan: .\run-local.ps1

$ErrorActionPreference = "Stop"
$srcPath = Join-Path $PSScriptRoot "src"

Write-Host ""
Write-Host "==================================================" -ForegroundColor Cyan
Write-Host " Borrowing-service LOCAL DEV (PHP + MySQL@3308)" -ForegroundColor Cyan
Write-Host "==================================================" -ForegroundColor Cyan
Write-Host ""

# ---- 1. Sanity check ----
if (-not (Test-Path $srcPath)) {
    Write-Host "ERROR: folder src/ tidak ditemukan." -ForegroundColor Red
    exit 1
}

Set-Location $srcPath
Write-Host "Working dir: $srcPath" -ForegroundColor DarkGray
Write-Host ""

# ---- 2. Cek PHP & Composer ----
Write-Host ">>> Cek PHP & Composer..." -ForegroundColor Yellow

# Project butuh PHP >= 8.4. Cek PHP di PATH dulu; kalau bukan 8.4, coba Herd php84.
$phpExe = "php"
try { $phpVersionLine = (& $phpExe --version 2>$null | Select-Object -First 1) } catch { $phpVersionLine = $null }
$is84 = $phpVersionLine -match "PHP 8\.[4-9]"

if (-not $is84) {
    $herdPhp84 = "$env:USERPROFILE\.config\herd\bin\php84\php.exe"
    if (Test-Path $herdPhp84) {
        $phpExe = $herdPhp84
        $phpVersionLine = (& $phpExe --version | Select-Object -First 1)
        Write-Host "  (PATH php bukan 8.4, pakai Herd php84)" -ForegroundColor DarkGray
    } else {
        Write-Host "ERROR: project butuh PHP 8.4+. PATH php = $phpVersionLine" -ForegroundColor Red
        Write-Host "       Install PHP 8.4 lewat Herd atau update PATH." -ForegroundColor Red
        exit 1
    }
}

try { $composerVersion = composer --version } catch { $composerVersion = $null }
if (-not $composerVersion) {
    Write-Host "ERROR: Composer tidak terinstall atau tidak di PATH." -ForegroundColor Red
    exit 1
}
Write-Host "  $phpVersionLine" -ForegroundColor Green
Write-Host "  $($composerVersion.Split([Environment]::NewLine)[0])" -ForegroundColor Green
Write-Host ""

# ---- 3. Cek koneksi ke MySQL @ 127.0.0.1:3308 ----
Write-Host ">>> Cek MySQL @ 127.0.0.1:3308 ..." -ForegroundColor Yellow
$dbReachable = Test-NetConnection -ComputerName 127.0.0.1 -Port 3308 -InformationLevel Quiet -WarningAction SilentlyContinue
if (-not $dbReachable) {
    Write-Host ""
    Write-Host "ERROR: tidak bisa konek ke MySQL di port 3308." -ForegroundColor Red
    Write-Host ""
    Write-Host "Start database container dulu:" -ForegroundColor Yellow
    Write-Host "  docker network create borrowing-net   # sekali saja kalau belum ada" -ForegroundColor White
    Write-Host "  cd ..\docker-database" -ForegroundColor White
    Write-Host "  docker compose up -d" -ForegroundColor White
    Write-Host ""
    exit 1
}
Write-Host "  MySQL reachable." -ForegroundColor Green
Write-Host ""

# ---- 4. .env check ----
if (-not (Test-Path ".env")) {
    if (Test-Path ".env.example") {
        Copy-Item ".env.example" ".env"
        Write-Host ">>> .env dibuat dari .env.example" -ForegroundColor Yellow
    } else {
        Write-Host "ERROR: .env dan .env.example sama-sama tidak ada." -ForegroundColor Red
        exit 1
    }
}

# Pastikan DB_CONNECTION=mysql dan DB_HOST/PORT benar untuk host mode.
$envContent = Get-Content ".env" -Raw
if ($envContent -notmatch "(?m)^DB_CONNECTION=mysql") {
    Write-Host ">>> Switching .env ke MySQL @ 127.0.0.1:3308 ..." -ForegroundColor Yellow
    (Get-Content ".env") `
        -replace '^DB_CONNECTION=.*', 'DB_CONNECTION=mysql' `
        -replace '^#?DB_HOST=.*', 'DB_HOST=127.0.0.1' `
        -replace '^#?DB_PORT=.*', 'DB_PORT=3308' `
        -replace '^#?DB_DATABASE=.*', 'DB_DATABASE=borrowing_db' `
        -replace '^#?DB_USERNAME=.*', 'DB_USERNAME=borrow_user' `
        -replace '^#?DB_PASSWORD=.*', 'DB_PASSWORD=borrow_pass' `
        | Set-Content ".env"
}

# ---- 5. Composer install ----
if (-not (Test-Path "vendor\autoload.php")) {
    Write-Host ""
    Write-Host ">>> Composer install..." -ForegroundColor Yellow
    composer install --no-interaction
    if ($LASTEXITCODE -ne 0) {
        Write-Host "ERROR: composer install gagal." -ForegroundColor Red
        exit 1
    }
} else {
    Write-Host ">>> vendor/ sudah ada, skip composer install" -ForegroundColor DarkGray
}

# ---- 6. APP_KEY ----
$envContent = Get-Content ".env" -Raw
if ($envContent -notmatch "APP_KEY=base64:.+") {
    Write-Host ""
    Write-Host ">>> Generate APP_KEY..." -ForegroundColor Yellow
    & $phpExe artisan key:generate --force
}

# ---- 7. Clear cache ----
Write-Host ""
Write-Host ">>> Clearing cache..." -ForegroundColor Yellow
& $phpExe artisan config:clear | Out-Null
& $phpExe artisan route:clear | Out-Null
& $phpExe artisan cache:clear | Out-Null

# ---- 8. Migrate ----
Write-Host ""
Write-Host ">>> Running migrations..." -ForegroundColor Yellow
& $phpExe artisan migrate --force
if ($LASTEXITCODE -ne 0) {
    Write-Host "WARNING: migrate gagal. Cek koneksi DB & credentials di .env" -ForegroundColor Yellow
}

# ---- 9. Tampilkan route ----
Write-Host ""
Write-Host ">>> Daftar route API:" -ForegroundColor Yellow
& $phpExe artisan route:list --path=api

# ---- 10. Start server ----
Write-Host ""
Write-Host "==================================================" -ForegroundColor Green
Write-Host " SIAP! Server jalan di:" -ForegroundColor Green
Write-Host "   http://127.0.0.1:8000" -ForegroundColor Green
Write-Host " phpMyAdmin: http://127.0.0.1:8081" -ForegroundColor Green
Write-Host "==================================================" -ForegroundColor Green
Write-Host ""
Write-Host " Untuk test API, buka terminal BARU lalu jalankan:" -ForegroundColor Cyan
Write-Host "   .\test-api.ps1"
Write-Host ""
Write-Host " Tekan Ctrl+C untuk stop server."
Write-Host ""

& $phpExe artisan serve
