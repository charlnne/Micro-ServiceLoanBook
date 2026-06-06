# test-api.ps1
# Test endpoint API loan book.
# Pastikan server sudah jalan via .\run-local.ps1 di terminal lain.

$baseUrl = "http://127.0.0.1:8000"

$headers = @{
    "X-Internal-Service-Token" = "dev-secret-borrowing-2026"
    "X-User-Id"                = "1"
    "X-User-Role"              = "standard"
    "Content-Type"             = "application/json"
}

function Print-Result($title, $body) {
    Write-Host ""
    Write-Host "=== $title ===" -ForegroundColor Cyan
    $body | ConvertTo-Json -Depth 10
}

# ---------- TEST 1: Health check ----------
try {
    $r = Invoke-RestMethod -Uri "$baseUrl/api/health" -Method GET
    Print-Result "Test 1: Health Check" $r
} catch {
    Write-Host "Test 1 FAILED: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host "Pastikan server jalan di $baseUrl (lewat .\run-local.ps1)" -ForegroundColor Red
    exit 1
}

# ---------- TEST 2: Loan a book ----------
# Pakai book_id random (100-996) supaya tiap run dapat buku baru.
# Skip 997/998/999 karena itu reserved untuk stub error scenarios.
$bookId = Get-Random -Minimum 100 -Maximum 997
try {
    $body = @{ book_id = $bookId } | ConvertTo-Json
    $loan = Invoke-RestMethod -Uri "$baseUrl/api/loans" -Method POST -Headers $headers -Body $body
    Print-Result "Test 2: Loan Book (book_id=$bookId, user_id=1)" $loan
    $loanId = $loan.data.id
} catch {
    Write-Host ""
    Write-Host "Test 2 FAILED:" -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    if ($_.ErrorDetails.Message) { Write-Host $_.ErrorDetails.Message -ForegroundColor Red }
}

# ---------- TEST 3: List my loans ----------
try {
    $r = Invoke-RestMethod -Uri "$baseUrl/api/loans" -Method GET -Headers $headers
    Print-Result "Test 3: List My Loans" $r
} catch {
    Write-Host "Test 3 FAILED: $($_.Exception.Message)" -ForegroundColor Red
}

# ---------- TEST 4: Get loan detail ----------
if ($loanId) {
    try {
        $r = Invoke-RestMethod -Uri "$baseUrl/api/loans/$loanId" -Method GET -Headers $headers
        Print-Result "Test 4: Loan Detail (id=$loanId)" $r
    } catch {
        Write-Host "Test 4 FAILED: $($_.Exception.Message)" -ForegroundColor Red
    }
}

# ---------- TEST 5: Try to loan book that doesn't exist (id=999 -> NOT_FOUND) ----------
try {
    $body = @{ book_id = 999 } | ConvertTo-Json
    $r = Invoke-RestMethod -Uri "$baseUrl/api/loans" -Method POST -Headers $headers -Body $body
    Print-Result "Test 5: Loan non-existent book (should error)" $r
} catch {
    Write-Host ""
    Write-Host "=== Test 5: Loan non-existent book (book_id=999) ===" -ForegroundColor Cyan
    Write-Host "Expected error received:" -ForegroundColor Green
    if ($_.ErrorDetails.Message) {
        Write-Host $_.ErrorDetails.Message
    } else {
        Write-Host $_.Exception.Message
    }
}

# ---------- TEST 6: Return the book ----------
if ($loanId) {
    try {
        $r = Invoke-RestMethod -Uri "$baseUrl/api/loans/$loanId/return" -Method PUT -Headers $headers
        Print-Result "Test 6: Return Book (id=$loanId)" $r
    } catch {
        Write-Host "Test 6 FAILED: $($_.Exception.Message)" -ForegroundColor Red
        if ($_.ErrorDetails.Message) { Write-Host $_.ErrorDetails.Message -ForegroundColor Red }
    }
}

Write-Host ""
Write-Host "==================================================" -ForegroundColor Green
Write-Host " Test selesai." -ForegroundColor Green
Write-Host "==================================================" -ForegroundColor Green
