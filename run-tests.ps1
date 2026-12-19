# =============================================================
#  MICROSERVICE LARAVEL — COMPREHENSIVE TEST SUITE
#  Usage : powershell -ExecutionPolicy Bypass -File run-tests.ps1
#  Edit bagian CONFIG di bawah untuk menyesuaikan environment.
# =============================================================

# ==================== CONFIG ====================
# Kredensial TIDAK ditulis di file ini agar aman di-commit ke git.
# Set environment variable sebelum menjalankan:
#   $env:TEST_ADMIN_EMAIL    = "superadmin@example.com"
#   $env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"
#   powershell -ExecutionPolicy Bypass -File run-tests.ps1
#
# Uji dari PC lain di LAN: arahkan ke IP backend + Host header gateway.test
#   $env:TEST_BASE_URL = "https://192.168.x.x/api"   # ganti dengan IP server
#   (SSL bypass sudah aktif; jika cert bukan untuk IP, request tetap jalan)
$CFG = @{
    BaseUrl       = $(if ($env:TEST_BASE_URL) { $env:TEST_BASE_URL } else { "https://gateway.test/api" })

    # Kredensial SuperAdmin (wajib) — dari environment variable
    AdminEmail    = $(if ($env:TEST_ADMIN_EMAIL)    { $env:TEST_ADMIN_EMAIL }    else { "superadmin@example.com" })
    AdminPassword = $env:TEST_ADMIN_PASSWORD

    # Semester yang akan digunakan untuk test Akademik
    # Kosongkan agar otomatis ambil dari /semester/aktif
    TahunAjaran   = ""          # contoh: "2024/2025"
    Semester      = ""          # contoh: "2"

    # Hapus data test setelah selesai? ($true / $false)
    SkipCleanup   = $false

    # Timeout per request (detik)
    Timeout       = 30
}
# ================================================

# Guard: hentikan jika password belum di-set
if (-not $CFG.AdminPassword) {
    Write-Host "ERROR: Password SuperAdmin belum di-set." -ForegroundColor Red
    Write-Host 'Jalankan dulu:  $env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"' -ForegroundColor Yellow
    exit 1
}

# ──────────────────────────────────────────────
#  SSL BYPASS — untuk domain *.test lokal
# ──────────────────────────────────────────────
try {
    Add-Type @"
using System.Net;
using System.Security.Cryptography.X509Certificates;
public class TrustAllCerts : ICertificatePolicy {
    public bool CheckValidationResult(ServicePoint sp, X509Certificate cert, WebRequest req, int prob) { return true; }
}
"@
} catch {}
[System.Net.ServicePointManager]::CertificatePolicy = New-Object TrustAllCerts
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

# ──────────────────────────────────────────────
#  STATE
# ──────────────────────────────────────────────
$script:TOKEN    = $null   # token SuperAdmin
$script:PASS     = 0
$script:FAIL     = 0
$script:SKIP     = 0
$script:CREATED  = @{}     # track ID yang dibuat untuk cleanup
$script:LAST_CHK = $false  # hasil Chk terakhir (digunakan oleh if ($script:LAST_CHK))
$script:LOGINS   = @()     # timestamp login untuk pacing (throttle 5/menit)

# Timestamp unik agar nama test data tidak bentrok
$TS = (Get-Date -Format "HHmmss")

# ──────────────────────────────────────────────
#  HELPER FUNCTIONS
# ──────────────────────────────────────────────
# Jaga agar login < 5/menit (endpoint /login & /oauth/token di-throttle).
# Suite melakukan banyak login; lewat LAN yang cepat bisa menumpuk dalam satu
# jendela 60s dan kena 429. Guard ini menahan login ke-5 sampai yang tertua lewat.
function Wait-LoginSlot {
    $cutoff = (Get-Date).AddSeconds(-60)
    # Saring bertipe DateTime saja — pernah ada objek non-DateTime masuk ke daftar
    # dan membuat perbandingan '-gt' melempar error (pacing jadi tidak andal).
    $script:LOGINS = @($script:LOGINS | Where-Object { $_ -is [DateTime] -and $_ -gt $cutoff })
    if ($script:LOGINS.Count -ge 4) {
        $oldest = [DateTime]($script:LOGINS | Sort-Object | Select-Object -First 1)
        $wait = [int][math]::Ceiling(($oldest.AddSeconds(61) - (Get-Date)).TotalSeconds)
        if ($wait -gt 0) {
            Write-Host "    (pacing: tunggu ${wait}s agar login tetap < 5/menit)" -ForegroundColor DarkGray
            Start-Sleep -Seconds $wait
        }
        $cutoff = (Get-Date).AddSeconds(-60)
        # Saring bertipe DateTime saja — pernah ada objek non-DateTime masuk ke daftar
    # dan membuat perbandingan '-gt' melempar error (pacing jadi tidak andal).
    $script:LOGINS = @($script:LOGINS | Where-Object { $_ -is [DateTime] -and $_ -gt $cutoff })
    }
    $script:LOGINS += (Get-Date)
}

function Api {
    param(
        [string]$Method,
        [string]$Path,
        [hashtable]$Body   = $null,
        [string]$Token     = $null,
        [string]$BodyType  = "json",  # json | form
        [hashtable]$ExtraHeaders = $null  # header tambahan (mis. X-Terminal-Id/Token)
    )
    # Pacing untuk endpoint login (throttle 5/menit) — lapis pertama cegah 429
    $isLogin = ($Path -eq "login" -or $Path -like "login`?*")
    if ($isLogin) { Wait-LoginSlot }

    $tok = if ($Token) { $Token } else { $script:TOKEN }
    $headers = @{ 'Accept' = 'application/json' }
    if ($tok) { $headers['Authorization'] = "Bearer $tok" }
    if ($ExtraHeaders) { foreach ($k in $ExtraHeaders.Keys) { $headers[$k] = $ExtraHeaders[$k] } }
    $uri = "$($CFG.BaseUrl)/$Path"
    $bodyJson = if ($Body -ne $null) { $Body | ConvertTo-Json -Depth 6 } else { $null }
    if ($bodyJson) { $headers['Content-Type'] = 'application/json' }

    $attempt = 0
    while ($true) {
        $attempt++
        $params = @{ Uri = $uri; Method = $Method; Headers = $headers; UseBasicParsing = $true; TimeoutSec = $CFG.Timeout }
        if ($bodyJson) { $params['Body'] = $bodyJson }
        $resp = $null
        try {
            $r = Invoke-WebRequest @params
            $resp = $r.Content | ConvertFrom-Json
        } catch {
            $er = $_.Exception.Response
            if ($er) {
                try {
                    $st = $er.GetResponseStream()
                    $rd = [System.IO.StreamReader]::new($st)
                    $tx = $rd.ReadToEnd(); $rd.Close(); $st.Close(); $er.Close()
                    if ($tx) { $resp = $tx | ConvertFrom-Json }
                } catch {}
            }
            if (-not $resp) { $resp = [PSCustomObject]@{ resCode = 0; resMsg = $_.Exception.Message; data = $null } }
        }
        # Login kena 429 (rate limit) -> tunggu jendela reset, coba lagi.
        # Mencegah token null yang men-cascade jadi kegagalan lintas-phase.
        if ($isLogin -and $resp.resCode -eq 429 -and $attempt -le 2) {
            Write-Host "    (login 429 — tunggu 62s lalu coba lagi #$attempt)" -ForegroundColor DarkGray
            Start-Sleep -Seconds 62
            continue
        }
        return $resp
    }
}

function Chk {
    param([string]$Label, $Resp, [int]$Expect, [switch]$Silent)
    $code = $Resp.resCode
    if ($code -eq $Expect) {
        if (-not $Silent) { Write-Host "  [PASS $code] $Label" -ForegroundColor Green }
        $script:PASS++
        $script:LAST_CHK = $true
    } else {
        $msg = "(no msg)"
        if ($Resp.resMsg)    { $msg = $Resp.resMsg }
        elseif ($Resp.message) { $msg = $Resp.message }
        Write-Host "  [FAIL $code/$Expect] $Label -- $msg" -ForegroundColor Red
        $script:FAIL++
        $script:LAST_CHK = $false
    }
}

function Skip {
    param([string]$Label, [string]$Reason = "")
    $m = "  [SKIP] $Label"
    if ($Reason) { $m += " -- $Reason" }
    Write-Host $m -ForegroundColor Yellow
    $script:SKIP++
}

# PowerShell 5.1 tidak punya Invoke-WebRequest -Form, jadi multipart dirakit
# manual. Sebelum ini suite tidak pernah mengunggah berkas sama sekali — seluruh
# jalur upload foto (validasi tipe, ukuran, dimensi) tanpa cakupan tes.
function Api-Upload {
    param([string]$Path, [hashtable]$Fields, [string]$FilePath,
          [string]$FileField = 'foto', [string]$FileMime = 'image/png', [string]$Token)
    $b   = [System.Guid]::NewGuid().ToString()
    $enc = [System.Text.Encoding]::GetEncoding('iso-8859-1')
    $LF  = "`r`n"
    $sb  = New-Object System.Text.StringBuilder
    foreach ($k in $Fields.Keys) {
        [void]$sb.Append("--$b$LF")
        [void]$sb.Append("Content-Disposition: form-data; name=`"$k`"$LF$LF")
        [void]$sb.Append("$($Fields[$k])$LF")
    }
    [void]$sb.Append("--$b$LF")
    [void]$sb.Append("Content-Disposition: form-data; name=`"$FileField`"; filename=`"$(Split-Path $FilePath -Leaf)`"$LF")
    [void]$sb.Append("Content-Type: $FileMime$LF$LF")
    [void]$sb.Append($enc.GetString([System.IO.File]::ReadAllBytes($FilePath)))
    [void]$sb.Append("$LF--$b--$LF")

    $h = @{ Accept = 'application/json' }
    $tok = if ($Token) { $Token } else { $script:TOKEN }
    if ($tok) { $h['Authorization'] = "Bearer $tok" }
    try {
        $r = Invoke-WebRequest -Uri "$($CFG.BaseUrl)/$Path" -Method POST -Headers $h -UseBasicParsing `
             -TimeoutSec $CFG.Timeout -ContentType "multipart/form-data; boundary=$b" -Body $enc.GetBytes($sb.ToString())
        return $r.Content | ConvertFrom-Json
    } catch {
        $er = $_.Exception.Response
        if ($er) { try { $rd=[System.IO.StreamReader]::new($er.GetResponseStream()); $t=$rd.ReadToEnd(); $rd.Close(); return $t | ConvertFrom-Json } catch {} }
        return [PSCustomObject]@{ resCode = 0; resMsg = $_.Exception.Message; data = $null }
    }
}

# PNG yang HEADER-nya menyatakan WxH, tanpa data piksel (45 byte) — persis yang
# dibaca getimagesize(), sehingga aturan `dimensions` bisa diuji tanpa pernah
# membuat gambar raksasa sungguhan. Dibangkitkan lewat PHP: pemaketan bit + CRC32
# di PowerShell mudah salah karena presedensi operator, dan hasil yang salah
# ditolak sebagai "bukan gambar" — tes akan lulus tanpa menguji apa pun.
function New-PngHeaderOnly([string]$Path, [int]$W, [int]$H) {
    $php = @'
<?php
$out = $argv[1]; $w = (int)$argv[2]; $h = (int)$argv[3];
$chunk = function ($t, $d) { return pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d)); };
$ihdr = pack('N', $w) . pack('N', $h) . chr(8) . chr(2) . chr(0) . chr(0) . chr(0);
file_put_contents($out, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IEND', ''));
'@
    $tmp = [System.IO.Path]::GetTempFileName() + '.php'
    Set-Content -LiteralPath $tmp -Value $php -Encoding UTF8
    & php $tmp $Path $W $H | Out-Null
    Remove-Item $tmp -ErrorAction SilentlyContinue
}

# JPEG NYATA NxN ber-EXIF Orientation=6: separuh KIRI putih, KANAN hitam. Orientasi 6
# = kolom kiri tersimpan adalah sisi ATAS tampilan, jadi foto yang diproses benar
# beratas putih & berbawah hitam; kalau orientasi diabaikan, bawahnya ikut putih.
function New-JpegExif6([string]$Path, [int]$N) {
    $php = @'
<?php
$out = $argv[1]; $n = (int)$argv[2];
$im = imagecreatetruecolor($n, $n);
imagefilledrectangle($im, 0, 0, intdiv($n, 2) - 1, $n - 1, 0xFFFFFF);
ob_start(); imagejpeg($im, null, 90); $jpg = ob_get_clean();
$app1 = "Exif\x00\x00" . "MM\x00\x2A\x00\x00\x00\x08\x00\x01"
      . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00" . "\x00\x00\x00\x00";
file_put_contents($out, substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2));
'@
    $tmp = [System.IO.Path]::GetTempFileName() + '.php'
    Set-Content -LiteralPath $tmp -Value $php -Encoding UTF8
    & php -d memory_limit=-1 $tmp $Path $N | Out-Null
    Remove-Item $tmp -ErrorAction SilentlyContinue
}

# Ukuran WebP + kecerahan rata-rata di tengah-atas dan tengah-bawah (0-255).
function Get-WebpInfo([string]$Path) {
    $php = @'
<?php
$im = @imagecreatefromwebp($argv[1]);
if (!$im) { exit; }
$l = function ($x, $y) use ($im) { $c = imagecolorat($im, $x, $y); return intdiv((($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255), 3); };
$w = imagesx($im); $h = imagesy($im);
echo $w, ' ', $h, ' ', $l(intdiv($w, 2), intdiv($h, 8)), ' ', $l(intdiv($w, 2), $h - 1 - intdiv($h, 8));
'@
    $tmp = [System.IO.Path]::GetTempFileName() + '.php'
    # ASCII, bukan UTF8: BOM dari Set-Content PS 5.1 ikut tercetak PHP dan merusak parsing
    Set-Content -LiteralPath $tmp -Value $php -Encoding ASCII
    $o = "$(& php $tmp $Path)"
    Remove-Item $tmp -ErrorAction SilentlyContinue
    $p = $o -split ' '
    if ($p.Count -ne 4) { return $null }
    return [PSCustomObject]@{ W = [int]$p[0]; H = [int]$p[1]; Atas = [int]$p[2]; Bawah = [int]$p[3] }
}

function Section([string]$Title) {
    Write-Host ""
    Write-Host "═══ $Title" -ForegroundColor Cyan
}

function Info([string]$Msg) {
    Write-Host "    $Msg" -ForegroundColor DarkGray
}

function NullOr($val, $default) {
    if ($null -ne $val -and $val -ne '') { return $val } else { return $default }
}

# ──────────────────────────────────────────────
#  PHASE 0 — AUTHENTICATION
# ──────────────────────────────────────────────
Section "Phase 0: Authentication"

# 0-A. Login gagal — wrong password
$r = Api POST "login" @{ email = $CFG.AdminEmail; password = "SalahPassword999" }
Chk "Login password salah (harus 400)" $r 400
# App menampilkan resMsg apa adanya di layar login (dulu "Invalid user credentials.")
if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch 'kata sandi salah') {
    $script:FAIL++; Write-Host "  [FAIL] pesan login gagal bukan Bahasa Indonesia: $($r.resMsg)" -ForegroundColor Red
}

# 0-B. Login gagal — email tidak ada
$r = Api POST "login" @{ email = "tidakada@example.com"; password = "Password123" }
Chk "Login email tidak ada (harus 400)" $r 400

# 0-C. Akses protected route tanpa token → 401
$r = Api GET "user"
Chk "Akses /user tanpa token (harus 401)" $r 401

# 0-D. Login SuperAdmin berhasil
$r = Api POST "login" @{ email = $CFG.AdminEmail; password = $CFG.AdminPassword }
Chk "Login SuperAdmin (harus 200)" $r 200; if ($script:LAST_CHK) {
    $script:TOKEN = $r.data.token
    Info "Token acquired | role=$($r.data.role)"

    # Response login harus punya field mustChangePassword (false untuk SuperAdmin)
    if ($r.data.PSObject.Properties.Name -contains 'mustChangePassword' -and $r.data.mustChangePassword -eq $false) {
        $script:PASS++; Write-Host "  [PASS] Field mustChangePassword=false di response login" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] Field mustChangePassword hilang/salah di response login (nilai: $($r.data.mustChangePassword))" -ForegroundColor Red
    }
} else {
    Write-Host "FATAL: Login SuperAdmin gagal — test tidak bisa dilanjutkan." -ForegroundColor Red
    exit 1
}

# 0-E. GET /user — profil sendiri
$r = Api GET "user"
Chk "GET /user (profil sendiri)" $r 200
if ($r.data) { Info "User: $($r.data.email) | role=$($r.data.role)" }

# 0-F. Akses dengan token tidak valid → 401
$r = Api GET "user" -Token "invalid_token_xyz"
Chk "Akses /user dengan token invalid (harus 401)" $r 401

# 0-G. Sapu residu run yang terhenti sebelum Phase 17 (Ctrl+C, crash, mati listrik).
# Sisa seperti itu menumpuk di dropdown app (temuan 2026-10-31: 41 mapel "Uji AS",
# 2 kelas "X MIPA 99") dan — lebih parah — akun Admin/Adm. Sekolah uji tetap AKTIF
# dengan password yang tertulis di skrip ini. Pola SENGAJA sempit: hanya kode/nama/
# email buatan suite ini; data seed & akun akuntest.* tak tersentuh. Lewat API (soft
# delete), jadi bisa dipulihkan bila ternyata salah sapu.
$sapu = @()
function Sapu([string]$Hapus, [string]$Label) {
    $rs = Api DELETE $Hapus
    if ($rs.resCode -in 200, 202) { $script:sapu += $Label }
    else { Write-Host "  [WARN] gagal menyapu $Label ($($rs.resCode)): $($rs.resMsg)" -ForegroundColor Yellow }
}
foreach ($q in 'MIPA', 'IPS') {
    foreach ($k in @((Api GET "class/all`?search=$q&per_page=200").data.data)) {
        if ($k.namaKelas -in @('X MIPA 99', 'XI IPS 98', 'XII IPS 97')) { Sapu "class/$($k.idKelas)" "kelas $($k.namaKelas) #$($k.idKelas)" }
    }
}
foreach ($q in 'Test Mapel', 'Uji AS') {
    foreach ($m in @((Api GET "mapel/all`?search=$([uri]::EscapeDataString($q))&per_page=200").data.data)) {
        if (($m.kode -match '^TST\d{6,}$' -and $m.namaPelajaran -match '^Test Mapel \d+$') -or
            ($m.kode -match '^AS\d{4,}$'  -and $m.namaPelajaran -match '^Uji AS \d+$')) {
            Sapu "mapel/$($m.idPelajaran)" "mapel $($m.namaPelajaran) #$($m.idPelajaran)"
        }
    }
}
# Karyawan AS/Esc (14.8) — menghapus record domain ikut menghapus akun login-nya
foreach ($kr in @((Api GET "karyawan/all`?search=sekolah.test&per_page=200").data.data)) {
    if ($kr.email -match '^(as\.tu|as\.biasa|esc2)\.\d+@sekolah\.test$') { Sapu "karyawan/$($kr.idKaryawan)" "karyawan $($kr.namaLengkap) #$($kr.idKaryawan)" }
}
# Guru/siswa uji kartu (16-A)
foreach ($m in @(@{ u = 'guru'; k = 'idGuru'; e = '^kt\.\d{12}@example\.com$' }, @{ u = 'siswa'; k = 'idSiswa'; e = '^ks\.\d{12}@example\.com$' })) {
    foreach ($x in @((Api GET "$($m.u)/all`?search=$([uri]::EscapeDataString('Uji Kartu'))&per_page=200").data.data)) {
        $em = (Api GET "$($m.u)`?$($m.k)=$($x.($m.k))").data.email
        if ($x.namaLengkap -match '^Uji Kartu \d{6}$' -and $em -match $m.e) { Sapu "$($m.u)/$($x.($m.k))" "$($m.u) $($x.namaLengkap) #$($x.($m.k))" }
    }
}
# Akun login Phase 1 & 14 (Admin/Siswa/Karyawan uji)
foreach ($q in 'testuser_', 'testsiswarole_', 'testkaryawan_') {
    foreach ($u in @((Api GET "users`?search=$q&per_page=200").data.data)) {
        if ($u.email -match "^$q\d{6}@example\.com$") { Sapu "users/$($u.id)" "akun $($u.role) $($u.email)" }
    }
}
if ($sapu.Count -gt 0) {
    Write-Host "  [SAPU] $($sapu.Count) residu run sebelumnya dihapus:" -ForegroundColor DarkYellow
    $sapu | ForEach-Object { Write-Host "         - $_" -ForegroundColor DarkGray }
} else { Info "Tidak ada residu run sebelumnya" }

# ──────────────────────────────────────────────
#  PHASE 1 — USER MANAGEMENT & REGISTER
# ──────────────────────────────────────────────
# Phase 1-16 di dalam try: Phase 17 (cleanup) ada di `finally`-nya.
try {

Section "Phase 1: User Management & Register"

$testUserEmail    = "testuser_${TS}@example.com"
$testUserPassword = "TestPass123"
$testUserId       = $null

# 1-A. Register user baru (role Admin)
$r = Api POST "register" @{
    name             = "Test User $TS"
    email            = $testUserEmail
    password         = $testUserPassword
    confirm_password = $testUserPassword
    role             = "Admin"
}
Chk "POST /register (buat Admin test)" $r 201; if ($script:LAST_CHK) {
    Info "Registered: $testUserEmail"
}

# 1-B. Register ulang email yang sama → 422
$r = Api POST "register" @{
    name             = "Duplikat"
    email            = $testUserEmail
    password         = $testUserPassword
    confirm_password = $testUserPassword
    role             = "Admin"
}
Chk "POST /register email duplikat (harus 422)" $r 422

# 1-C. Register password tidak valid
$r = Api POST "register" @{
    name             = "Bad Pass"
    email            = "badpass_${TS}@example.com"
    password         = "abc"
    confirm_password = "abc"
    role             = "Guru"
}
Chk "POST /register password lemah (harus 422)" $r 422

# 1-D. Register role tidak valid
$r = Api POST "register" @{
    name             = "Bad Role"
    email            = "badrole_${TS}@example.com"
    password         = $testUserPassword
    confirm_password = $testUserPassword
    role             = "Hacker"
}
Chk "POST /register role tidak valid (harus 422)" $r 422

# 1-E. GET /users (paginated: items di $r.data.data, ambil per_page besar agar user baru ke-capture)
$r = Api GET "users`?per_page=200"
Chk "GET /users (list)" $r 200; if ($script:LAST_CHK) {
    $userList = @($r.data.data)
    Info "Total users: $($r.data.total)"
    foreach ($u in $userList) {
        if ($u.email -eq $testUserEmail) { $testUserId = $u.id; break }
    }
    if ($testUserId) { Info "Test user id=$testUserId" }
}

# 1-E2. GET /users?search= — cari user test by email unik
$r = Api GET "users`?search=testuser_$TS"
Chk "GET /users?search=testuser_$TS" $r 200; if ($script:LAST_CHK) {
    $found = @($r.data.data) | Where-Object { $_.email -eq $testUserEmail }
    if (@($found).Count -eq 1) { $script:PASS++; Write-Host "  [PASS] Search users menemukan test user by email" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] Search users tidak menemukan $testUserEmail (total=$($r.data.total))" -ForegroundColor Red }
}

# Search tanpa hasil → total 0
$r = Api GET "users`?search=ZZZTIDAKADA999"
Chk "GET /users?search=ZZZTIDAKADA999 (harus 200, kosong)" $r 200; if ($script:LAST_CHK) {
    if ($r.data.total -eq 0) { $script:PASS++; Write-Host "  [PASS] Search users tanpa hasil: total=0" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] Search ZZZTIDAKADA999 total=$($r.data.total) (harus 0)" -ForegroundColor Red }
}

# 1-F. GET /users/{id}
if ($testUserId) {
    $r = Api GET "users/$testUserId"
    Chk "GET /users/{id}" $r 200
} else { Skip "GET /users/{id}" "user id tidak ditemukan" }

# 1-G. Reset password user test
$resetPwDone = $false
if ($testUserId) {
    $newPw = "NewPass456"
    $r = Api POST "users/$testUserId/password" @{ new_password = $newPw; confirm_password = $newPw }
    Chk "POST /users/{id}/password (reset)" $r 200
    if ($script:LAST_CHK) { $resetPwDone = $true }
}

# 1-H. Login sebagai user test → dapatkan token untuk role test
$testToken = $null
$loginPw   = if ($resetPwDone) { "NewPass456" } else { $testUserPassword }
$loginTest = Api POST "login" @{ email = $testUserEmail; password = $loginPw }
Chk "Login sebagai Admin test" $loginTest 200; if ($script:LAST_CHK) {
    $testToken = $loginTest.data.token
    Info "Admin test token acquired"
}

# 1-I. POST /password — ganti password sendiri (pakai testToken)
if ($testToken) {
    $currentPw = if ($resetPwDone) { "NewPass456" } else { $testUserPassword }

    # Salah current_password → 422
    $r = Api POST "password" @{ current_password = "PasswordSalah999"; new_password = "NewPass789"; confirm_password = "NewPass789" } -Token $testToken
    Chk "POST /password current_password salah (harus 422)" $r 422

    # new_password sama dengan current → 422
    $r = Api POST "password" @{ current_password = $currentPw; new_password = $currentPw; confirm_password = $currentPw } -Token $testToken
    Chk "POST /password new sama dengan current (harus 422)" $r 422

    # confirm_password tidak cocok → 422
    $r = Api POST "password" @{ current_password = $currentPw; new_password = "NewSelf789"; confirm_password = "Mismatch789" } -Token $testToken
    Chk "POST /password confirm tidak cocok (harus 422)" $r 422

    # Berhasil ganti → 200, lalu re-login verifikasi
    $newSelfPw = "SelfNew789"
    $r = Api POST "password" @{ current_password = $currentPw; new_password = $newSelfPw; confirm_password = $newSelfPw } -Token $testToken
    Chk "POST /password ganti password sendiri (harus 200)" $r 200; if ($script:LAST_CHK) {
        Info "Password berhasil diganti ke $newSelfPw (token tetap valid — changePassword tidak mencabut token)"
    }
}

# 1-J. POST /refresh — tukar token valid dengan token baru (token lama dicabut)
$r = Api POST "refresh" -Token "invalid-token-xyz"
Chk "POST /refresh dengan token invalid (harus 401)" $r 401

if ($testToken) {
    $oldToken = $testToken
    $r = Api POST "refresh" -Token $testToken
    Chk "POST /refresh dengan token valid (harus 200)" $r 200; if ($script:LAST_CHK) {
        $testToken = $r.data.token
        Info "Token baru diterima untuk $($r.data.email)"

        # Token lama harus sudah dicabut → 401
        $r = Api GET "user" -Token $oldToken
        Chk "GET /user dengan token lama setelah refresh (harus 401)" $r 401

        # Token baru harus valid → 200
        $r = Api GET "user" -Token $testToken
        Chk "GET /user dengan token baru setelah refresh (harus 200)" $r 200
    }
}

# 1-K. Logout SuperAdmin → re-login
$r = Api POST "logout"
Chk "POST /logout SuperAdmin" $r 200

$relogin = Api POST "login" @{ email = $CFG.AdminEmail; password = $CFG.AdminPassword }
Chk "Re-login SuperAdmin setelah logout" $relogin 200; if ($script:LAST_CHK) {
    $script:TOKEN = $relogin.data.token
}

# ──────────────────────────────────────────────
#  PHASE 2 — CLASS CRUD
# ──────────────────────────────────────────────
Section "Phase 2: Class (Kelas) CRUD"

# 2-A. GET /class/all
$r = Api GET "class/all"
Chk "GET /class/all" $r 200; if ($script:LAST_CHK) {
    Info "Total kelas: $($r.data.total)"
}

# Ambil kelas pertama untuk test show
$kelasId = $null
if ($r.data -and $r.data.data -and $r.data.data.Count -gt 0) {
    $kelasId = $r.data.data[0].idKelas
    Info "Gunakan idKelas=$kelasId untuk test"
}

# 2-B. GET /class?idKelas={id}
if ($kelasId) {
    $r = Api GET "class`?idKelas=$kelasId"
    Chk "GET /class?idKelas=$kelasId (show)" $r 200
} else { Skip "GET /class?idKelas=" "tidak ada kelas di database" }

# 2-C. POST /class — buat kelas test
$r = Api POST "class" @{ noKelas = 99; tingkat = 1; jurusan = "MIPA"; limitSiswa = 30 }
$testKelasId = $null
if ($r.resCode -eq 201) {
    Chk "POST /class (buat kelas test)" $r 201
    $testKelasId = $r.data.idKelas
    $script:CREATED['kelas'] = $testKelasId
    Info "Created idKelas=$testKelasId"
} elseif ($r.resCode -eq 409) {
    # Sisa run yang terhenti: pakai kelas uji itu sendiri (nama PERSIS), dan ikut dihapus
    # di cleanup. Dulu diambil "kelas MIPA tingkat 1 pertama" — bisa kelas seed X MIPA 1,
    # yang lalu diubah limitnya & dipakai uji pembagian kelas.
    $sisa = @((Api GET "class/all`?search=MIPA&per_page=200").data.data | Where-Object { $_.namaKelas -eq 'X MIPA 99' })[0]
    if ($sisa) {
        $testKelasId = $sisa.idKelas
        $script:CREATED['kelas'] = $testKelasId
        $script:PASS++; Write-Host "  [PASS] POST /class -- sisa kelas uji X MIPA 99 dipakai ulang (409)" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] POST /class 409 tapi kelas X MIPA 99 tidak ditemukan" -ForegroundColor Red
    }
} else {
    Chk "POST /class (buat kelas test)" $r 201
}

# 2-D. POST /class/update — update kelas test
if ($testKelasId) {
    $r = Api POST "class/update" @{ idKelas = $testKelasId; limitSiswa = 35 }
    Chk "POST /class/update (ubah limitSiswa)" $r 202
}

# 2-E. POST /class tanpa field wajib → 422
$r = Api POST "class" @{ tingkat = 1 }
Chk "POST /class tanpa field wajib (harus 422)" $r 422

# 2-E1. Kelas ganda & noKelas di luar batas (temuan app 2026-10-31: dua "X MIPA 99" aktif;
# noKelas tanpa batas atas padahal nama_kelas hanya 25 karakter)
if ($testKelasId) {
    $r = Api POST "class" @{ noKelas = 99; tingkat = 1; jurusan = "MIPA"; limitSiswa = 30 }
    Chk "POST /class X MIPA 99 lagi (ganda, harus 409)" $r 409
    if ($r.resCode -eq 201) { Api DELETE "class/$($r.data.idKelas)" | Out-Null }

    $seedX1 = @((Api GET "class/all`?search=MIPA&per_page=200").data.data | Where-Object { $_.namaKelas -eq 'X MIPA 1' })[0]
    if ($seedX1) {
        $r = Api POST "class/update" @{ idKelas = $testKelasId; noKelas = 1 }
        Chk "POST /class/update jadi nama kelas yang sudah ada (harus 409)" $r 409
        if ($r.resCode -eq 202) { Api POST "class/update" @{ idKelas = $testKelasId; noKelas = 99 } | Out-Null }
    } else { Skip "POST /class/update ke nama ganda" "kelas X MIPA 1 tidak ada" }
}
foreach ($v in @(100, '1.5', 0)) {
    $r = Api POST "class" @{ noKelas = $v; tingkat = 1; jurusan = "MIPA"; limitSiswa = 30 }
    Chk "POST /class noKelas=$v (harus 422)" $r 422
    if ($r.resCode -eq 201) { Api DELETE "class/$($r.data.idKelas)" | Out-Null }
}

# 2-E2. GET /class/all?search= — cari by jurusan (kelas test jurusan=MIPA)
$r = Api GET "class/all`?search=MIPA"
Chk "GET /class/all?search=MIPA" $r 200; if ($script:LAST_CHK) {
    if ($r.data.total -ge 1) { $script:PASS++; Write-Host "  [PASS] Search class jurusan=MIPA menemukan $($r.data.total) kelas" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] Search class jurusan=MIPA total=0 (harus >= 1)" -ForegroundColor Red }
}

# 2-F. Role test: Admin test bisa POST /class
if ($testToken) {
    $r = Api POST "class" @{ noKelas = 98; tingkat = 2; jurusan = "IPS"; limitSiswa = 25 } -Token $testToken
    if ($r.resCode -eq 201) {
        Chk "POST /class sebagai Admin (harus 201)" $r 201
        # Langsung hapus
        $tmpKelasId = $r.data.idKelas
        Api DELETE "class/$tmpKelasId" | Out-Null
    } elseif ($r.resCode -eq 409) {
        $script:PASS++
        Write-Host "  [PASS] POST /class sebagai Admin -- 409 kelas sudah ada" -ForegroundColor Green
    } else {
        Chk "POST /class sebagai Admin (harus 201/409)" $r 201
    }
}

# ──────────────────────────────────────────────
#  PHASE 3 — MAPEL CRUD
# ──────────────────────────────────────────────
Section "Phase 3: Mapel CRUD"

# 3-A. GET /mapel/all
$r = Api GET "mapel/all"
Chk "GET /mapel/all" $r 200; if ($script:LAST_CHK) {
    Info "Total mapel: $($r.data.total)"
}

$mapelId = $null
if ($r.data -and $r.data.data -and $r.data.data.Count -gt 0) {
    $mapelId = $r.data.data[0].idPelajaran
    Info "Gunakan idPelajaran=$mapelId"
}

# 3-B. GET /mapel?idPelajaran={id}
if ($mapelId) {
    $r = Api GET "mapel`?idPelajaran=$mapelId"
    Chk "GET /mapel?idPelajaran=$mapelId (show)" $r 200
} else { Skip "GET /mapel?idPelajaran=" "tidak ada mapel" }

# 3-C. POST /mapel — buat mapel test
# Kode bertanggal: mapel yang sudah dihapus tetap memegang indeks unik `kode`, jadi
# "TST" + jam saja (HHmmss) bisa bertabrakan dengan sisa run hari lain.
$testKode  = "TST$(Get-Date -Format 'yyMMddHHmmss')"
$r = Api POST "mapel" @{ kode = $testKode; namaPelajaran = "Test Mapel $TS"; keterangan = "Dibuat oleh run-tests.ps1" }
$testMapelId = $null
if ($r.resCode -eq 201) {
    Chk "POST /mapel (buat mapel test)" $r 201
    $testMapelId = $r.data.idPelajaran
    $script:CREATED['mapel'] = $testMapelId
    Info "Created idPelajaran=$testMapelId kode=$testKode"
} else {
    Chk "POST /mapel (buat mapel test)" $r 201
}

# 3-D. POST /mapel/update
if ($testMapelId) {
    $r = Api POST "mapel/update" @{ idPelajaran = $testMapelId; keterangan = "Updated by test" }
    Chk "POST /mapel/update (update keterangan)" $r 202
}

# 3-E. POST /mapel tanpa field wajib → 422
$r = Api POST "mapel" @{ keterangan = "hanya keterangan" }
Chk "POST /mapel tanpa kode/namaPelajaran (harus 422)" $r 422

# 3-E1. Kode ganda & melebihi kolom → 422, bukan 500 (temuan app 2026-10-31)
if ($testMapelId) {
    # huruf kecil: kode disimpan huruf besar, jadi "tst…" = "TST…"
    $r = Api POST "mapel" @{ kode = $testKode.ToLower(); namaPelajaran = "Ganda $TS" }
    Chk "POST /mapel kode ganda (huruf kecil, harus 422 bukan 500)" $r 422
    if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch '^Kode mapel sudah dipakai') {
        $script:FAIL++; Write-Host "  [FAIL] pesan kode ganda tak sesuai: $($r.resMsg)" -ForegroundColor Red
    }
    if ($r.resCode -eq 201) { Api DELETE "mapel/$($r.data.idPelajaran)" | Out-Null }

    $mapelLain = @((Api GET "mapel/all`?per_page=5").data.data | Where-Object { $_.idPelajaran -ne $testMapelId })[0]
    if ($mapelLain) {
        $r = Api POST "mapel/update" @{ idPelajaran = $testMapelId; kode = $mapelLain.kode }
        Chk "POST /mapel/update kode milik mapel lain (harus 422)" $r 422
        if ($r.resCode -eq 202) { Api POST "mapel/update" @{ idPelajaran = $testMapelId; kode = $testKode } | Out-Null }
    }
}
$uidMp = Get-Date -Format 'yyMMddHHmmss'
foreach ($c in @(
    @{ n = 'kode 51 karakter';           b = @{ kode = ('K' * 51); namaPelajaran = "Uji Panjang $TS" } }
    @{ n = 'namaPelajaran 129 karakter'; b = @{ kode = "PJ$uidMp"; namaPelajaran = ('N' * 129) } }
    @{ n = 'keterangan 256 karakter';    b = @{ kode = "PK$uidMp"; namaPelajaran = "Uji Panjang $TS"; keterangan = ('K' * 256) } }
)) {
    $r = Api POST "mapel" $c.b
    Chk "POST /mapel $($c.n) (harus 422, bukan 500)" $r 422
    if ($r.resCode -eq 201) { Api DELETE "mapel/$($r.data.idPelajaran)" | Out-Null }
}

# 3-F. GET /mapel/all?search= — kode test unik harus menemukan tepat 1
if ($testMapelId) {
    $r = Api GET "mapel/all`?search=$testKode"
    Chk "GET /mapel/all?search=$testKode" $r 200; if ($script:LAST_CHK) {
        $found = @($r.data.data) | Where-Object { $_.kode -eq $testKode }
        if (@($found).Count -eq 1 -and $r.data.total -eq 1) { $script:PASS++; Write-Host "  [PASS] Search mapel kode=$testKode menemukan tepat 1 hasil" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Search mapel kode=$testKode total=$($r.data.total) (harus 1)" -ForegroundColor Red }
    }
}

# ──────────────────────────────────────────────
#  PHASE 4 — GURU (READ + VALIDATION)
# ──────────────────────────────────────────────
Section "Phase 4: Guru (Read + Validation)"

# 4-A. GET /guru/all
$r = Api GET "guru/all"
Chk "GET /guru/all" $r 200; if ($script:LAST_CHK) {
    Info "Total guru: $($r.data.total)"
}

$guruId = $null
$guruNama = $null
if ($r.data -and $r.data.data -and $r.data.data.Count -gt 0) {
    $guruId = $r.data.data[0].idGuru
    $guruNama = $r.data.data[0].namaLengkap
    Info "Gunakan idGuru=$guruId"
}

# 4-B. GET /guru?idGuru={id}
if ($guruId) {
    $r = Api GET "guru`?idGuru=$guruId"
    Chk "GET /guru?idGuru=$guruId (show)" $r 200
} else { Skip "GET /guru?idGuru=" "tidak ada guru" }

# 4-C. POST /guru tanpa foto → 422 (validasi berjalan)
$r = Api POST "guru" @{
    email = "testguru_${TS}@example.com"; namaLengkap = "Guru Test"; nip = "1234567890"
    nik = "9876543210"; telephone = "08111111111"; jenisKelamin = "Laki-Laki"
    tempatLahir = "Jakarta"; tanggalLahir = "1990-01-01"; alamat = "Jl Test No 1"
    statusKepegawaian = "PNS"; tanggalMasuk = "2020-01-01"; jabatan = "Guru Mata Pelajaran"
    pendidikanTerakhir = "S1"; jurusan = "Informatika"; universitas = "UI"; tahunLulus = "2015"
}
Chk "POST /guru tanpa foto (harus 422)" $r 422

# 4-D. GET /guru/all dengan pagination
$r = Api GET "guru/all`?per_page=2&page=1"
Chk "GET /guru/all?per_page=2 (pagination)" $r 200

# 4-E. POST /guru/update — ID tidak ada → 404
$r = Api POST "guru/update" @{ idGuru = 99999; jabatan = "Test Update" }
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] POST /guru/update idGuru=99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /guru/update idGuru=99999 -- $($r.resMsg)" -ForegroundColor Red }

# 4-F. DELETE /guru/{id} — ID tidak ada → 404
$r = Api DELETE "guru/99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] DELETE /guru/99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] DELETE /guru/99999 -- $($r.resMsg)" -ForegroundColor Red }

# 4-G. GET /guru/all?search= — cari by potongan nama guru pertama
if ($guruNama) {
    $kata = ($guruNama -split ' ')[0]
    $r = Api GET "guru/all`?search=$kata"
    Chk "GET /guru/all?search=$kata" $r 200; if ($script:LAST_CHK) {
        if ($r.data.total -ge 1) { $script:PASS++; Write-Host "  [PASS] Search guru '$kata' menemukan $($r.data.total) hasil" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Search guru '$kata' total=0 (harus >= 1)" -ForegroundColor Red }
    }
} else { Skip "GET /guru/all?search=" "tidak ada guru" }

# 4-H. GET /guru/all?search= lebih dari 100 karakter → 422
$longSearch = "x" * 101
$r = Api GET "guru/all`?search=$longSearch"
Chk "GET /guru/all?search >100 karakter (harus 422)" $r 422

# ──────────────────────────────────────────────
#  PHASE 5 — SISWA (READ + VALIDATION)
# ──────────────────────────────────────────────
Section "Phase 5: Siswa (Read + Validation)"

# 5-A. GET /siswa/all
$r = Api GET "siswa/all"
Chk "GET /siswa/all" $r 200; if ($script:LAST_CHK) {
    Info "Total siswa: $($r.data.total)"
}

$siswaId = $null
$siswaNama = $null
if ($r.data -and $r.data.data -and $r.data.data.Count -gt 0) {
    $siswaId = $r.data.data[0].idSiswa
    $siswaNama = $r.data.data[0].namaLengkap
    Info "Gunakan idSiswa=$siswaId"
}

# 5-B. GET /siswa?idSiswa={id}
if ($siswaId) {
    $r = Api GET "siswa`?idSiswa=$siswaId"
    Chk "GET /siswa?idSiswa=$siswaId (show)" $r 200
} else { Skip "GET /siswa?idSiswa=" "tidak ada siswa" }

# 5-C. POST /siswa tanpa foto → 422
$r = Api POST "siswa" @{
    email = "testsiswa_${TS}@example.com"; nisn = "1234567890"; namaLengkap = "Siswa Test"
    telephone = "08222222222"; jenisKelamin = "Perempuan"; tempatLahir = "Bandung"
    tanggalLahir = "2005-06-15"; tanggalMasuk = "2023-07-01"; alamat = "Jl Siswa No 2"
    namaIbu = "Ibu Test"
}
Chk "POST /siswa tanpa foto (harus 422)" $r 422

# 5-D. GET siswa dengan idSiswa tidak ada → 404/422
$r = Api GET "siswa`?idSiswa=99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /siswa?idSiswa=99999 (tidak ada, harus 404/422)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /siswa?idSiswa=99999 -- $($r.resMsg)" -ForegroundColor Red }

# 5-E. POST /siswa/update — ID tidak ada → 404
$r = Api POST "siswa/update" @{ idSiswa = 99999; alamat = "Test Update" }
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] POST /siswa/update idSiswa=99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /siswa/update idSiswa=99999 -- $($r.resMsg)" -ForegroundColor Red }

# 5-F. DELETE /siswa/{id} — ID tidak ada → 404
$r = Api DELETE "siswa/99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] DELETE /siswa/99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] DELETE /siswa/99999 -- $($r.resMsg)" -ForegroundColor Red }

# 5-G. GET /siswa/all?search= — cari by potongan nama siswa pertama
if ($siswaNama) {
    $kata = ($siswaNama -split ' ')[0]
    $r = Api GET "siswa/all`?search=$kata"
    Chk "GET /siswa/all?search=$kata" $r 200; if ($script:LAST_CHK) {
        if ($r.data.total -ge 1) { $script:PASS++; Write-Host "  [PASS] Search siswa '$kata' menemukan $($r.data.total) hasil" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Search siswa '$kata' total=0 (harus >= 1)" -ForegroundColor Red }
    }
} else { Skip "GET /siswa/all?search=" "tidak ada siswa" }

# ──────────────────────────────────────────────
#  PHASE 5.5 — KARYAWAN (READ + VALIDATION)
# ──────────────────────────────────────────────
Section "Phase 5.5: Karyawan (Read + Validation)"

# 5.5-A. GET /karyawan/all
$r = Api GET "karyawan/all"
Chk "GET /karyawan/all" $r 200; if ($script:LAST_CHK) {
    Info "Total karyawan: $($r.data.total)"
}

$karyawanId = $null
$karyawanNama = $null
if ($r.data -and $r.data.data -and $r.data.data.Count -gt 0) {
    $karyawanId   = $r.data.data[0].idKaryawan
    $karyawanNama = $r.data.data[0].namaLengkap
    Info "Gunakan idKaryawan=$karyawanId"
}

# 5.5-B. GET /karyawan?idKaryawan={id}
if ($karyawanId) {
    $r = Api GET "karyawan`?idKaryawan=$karyawanId"
    Chk "GET /karyawan?idKaryawan=$karyawanId (show)" $r 200
} else { Skip "GET /karyawan?idKaryawan=" "tidak ada karyawan" }

# 5.5-C. POST /karyawan tanpa field wajib → 422 (validasi berjalan).
# CATATAN: 'foto' di KaryawanService bersifat 'sometimes' (beda dgn Guru yang wajib),
# jadi jangan pakai "tanpa foto" sebagai pemicu 422 — request itu akan SUKSES 201
# dan meninggalkan record sampah. Pakai 'jabatan' yang hilang + email invalid.
$r = Api POST "karyawan" @{ email = "bukan-email"; namaLengkap = "Karyawan Test" }
Chk "POST /karyawan tanpa jabatan/nip + email invalid (harus 422)" $r 422

# 5.5-D. GET /karyawan/all dengan pagination
$r = Api GET "karyawan/all`?per_page=2&page=1"
Chk "GET /karyawan/all?per_page=2 (pagination)" $r 200

# 5.5-E. POST /karyawan/update — ID tidak ada → 404/422
$r = Api POST "karyawan/update" @{ idKaryawan = 99999; jabatan = "Test Update" }
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] POST /karyawan/update idKaryawan=99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /karyawan/update idKaryawan=99999 -- $($r.resMsg)" -ForegroundColor Red }

# 5.5-F. DELETE /karyawan/{id} — ID tidak ada → 404/422
$r = Api DELETE "karyawan/99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] DELETE /karyawan/99999 (tidak ada)" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] DELETE /karyawan/99999 -- $($r.resMsg)" -ForegroundColor Red }

# 5.5-G. GET /karyawan/all?search=
if ($karyawanNama) {
    $kata = ($karyawanNama -split ' ')[0]
    $r = Api GET "karyawan/all`?search=$kata"
    Chk "GET /karyawan/all?search=$kata" $r 200; if ($script:LAST_CHK) {
        if ($r.data.total -ge 1) { $script:PASS++; Write-Host "  [PASS] Search karyawan '$kata' menemukan $($r.data.total) hasil" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Search karyawan '$kata' total=0 (harus >= 1)" -ForegroundColor Red }
    }
} else { Skip "GET /karyawan/all?search=" "tidak ada karyawan" }

# 5.5-H. GET /karyawan/all?search= lebih dari 100 karakter → 422
$longSearch = "x" * 101
$r = Api GET "karyawan/all`?search=$longSearch"
Chk "GET /karyawan/all?search >100 karakter (harus 422)" $r 422

# 5.5-I. INTEGRITAS ROUTE — path ngawur wajib 404.
# Kalau config cache di server basi, config('gateway.*_prefix') terbaca kosong dan
# route service turun ke akar /api (mis. DELETE /api/{id} jadi catch-all). Gejalanya:
# path ngawur membalas 401/405, bukan 404. Lihat README "Deploy / Update ke Server".
$r = Api GET "endpoint-ngawur-cek-integritas-route"
if ($r.resCode -eq 404) {
    $script:PASS++; Write-Host "  [PASS 404] Integritas route: path ngawur -> 404" -ForegroundColor Green
} else {
    $script:FAIL++
    Write-Host "  [FAIL $($r.resCode)/404] Integritas route: path ngawur harus 404, dapat $($r.resCode)" -ForegroundColor Red
    Write-Host "         -> Ada route bocor ke akar /api. Bersihkan cache di server:" -ForegroundColor Yellow
    Write-Host "            php artisan config:clear && php artisan route:clear" -ForegroundColor Yellow
}

# ──────────────────────────────────────────────
#  PHASE 6 — SEMESTER AKTIF
# ──────────────────────────────────────────────
Section "Phase 6: Semester Aktif"

# 6-A. GET semester aktif
$r = Api GET "akademik/semester/aktif"
Chk "GET /akademik/semester/aktif" $r 200; if ($script:LAST_CHK) {
    $tahun    = NullOr $CFG.TahunAjaran $r.data.tahunAjaran
    $semester = NullOr $CFG.Semester    $r.data.semester
    Info "Semester aktif: $tahun Sem $semester"
} else {
    $tahun    = NullOr $CFG.TahunAjaran "2024/2025"
    $semester = NullOr $CFG.Semester    "2"
    Info "Gunakan fallback: $tahun Sem $semester"
}

# 6-B. GET riwayat semester
$r = Api GET "akademik/semester/riwayat"
Chk "GET /akademik/semester/riwayat" $r 200
$riwayatSem = @($r.data)
$dobel = @($riwayatSem | Group-Object { "$($_.tahunAjaran)-$($_.semester)" } | Where-Object { $_.Count -gt 1 } | ForEach-Object { $_.Name })
if ($dobel.Count -eq 0) { $script:PASS++; Write-Host "  [PASS] riwayat semester: satu baris per tahun ajaran + semester" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] riwayat semester dobel: $($dobel -join ', ')" -ForegroundColor Red }

# Mengaktifkan ulang semester yang sudah ada menghidupkan baris lamanya (200), bukan INSERT
# (temuan app 2026-12-12). Diuji pada semester yang MEMANG aktif dengan tanggal yang sama,
# jadi semester sekolah tidak berubah.
$semA = @($riwayatSem | Where-Object { $_.isAktif })[0]
if ($semA) {
    # API mengirim tanggal sebagai UTC (2025-01-05T17:00Z = 2025-01-06 WIB)
    $mulaiWib = ([DateTimeOffset]::Parse("$($semA.tanggalMulai)", [Globalization.CultureInfo]::InvariantCulture)).ToOffset([TimeSpan]::FromHours(7)).ToString('yyyy-MM-dd')
    $r = Api POST "akademik/semester/aktif" @{ tahun_ajaran = $semA.tahunAjaran; semester = [int]$semA.semester; tanggal_mulai = $mulaiWib }
    Chk "POST /semester/aktif semester yang sudah ada (harus 200, bukan 201)" $r 200
    $sesudahSem = @((Api GET "akademik/semester/riwayat").data)
    $aktifKini  = @($sesudahSem | Where-Object { $_.isAktif })
    if ($sesudahSem.Count -eq $riwayatSem.Count -and $aktifKini.Count -eq 1 -and $aktifKini[0].idSemesterAktif -eq $semA.idSemesterAktif `
        -and $aktifKini[0].tanggalMulai -eq $semA.tanggalMulai -and $aktifKini[0].tanggalSelesai -eq $semA.tanggalSelesai) {
        $script:PASS++; Write-Host "  [PASS] aktifkan ulang memakai baris yang sama (id=$($semA.idSemesterAktif)), tanggal tak bergeser" -ForegroundColor Green
    } else { $script:FAIL++; Write-Host "  [FAIL] aktifkan ulang mengubah riwayat: $($riwayatSem.Count) -> $($sesudahSem.Count) baris, aktif id=$($aktifKini.idSemesterAktif -join ',')" -ForegroundColor Red }
} else { Skip "Aktifkan ulang semester" "tidak ada semester aktif" }

# 6-C. POST validasi: tanggal_mulai wajib → 422
$r = Api POST "akademik/semester/aktif" @{ tahun_ajaran = $tahun; semester = [int]$semester }
Chk "POST /semester/aktif tanpa tanggal_mulai (harus 422)" $r 422

# 6-D. POST validasi: format tahun salah → 422
$r = Api POST "akademik/semester/aktif" @{ tahun_ajaran = "2024-2025"; semester = 1; tanggal_mulai = "2024-07-01" }
Chk "POST /semester/aktif format tahun salah (harus 422)" $r 422

# 6-E. POST validasi: semester di luar 1/2 → 422
$r = Api POST "akademik/semester/aktif" @{ tahun_ajaran = $tahun; semester = 3; tanggal_mulai = "2024-07-01" }
Chk "POST /semester/aktif semester=3 (harus 422)" $r 422

# ──────────────────────────────────────────────
#  PHASE 7 — JAM PELAJARAN CRUD
# ──────────────────────────────────────────────
Section "Phase 7: Jam Pelajaran CRUD"

# 7-A. GET list jam
$r = Api GET "akademik/jam"
Chk "GET /akademik/jam" $r 200; if ($script:LAST_CHK) {
    Info "Jam pelajaran tersedia: $($r.data.Count)"
}

# Helper: cari atau buat jam berdasarkan urutan ke-
function GetOrMakeJam($ke, $mulai, $selesai) {
    $all = (Api GET "akademik/jam").data
    foreach ($j in $all) { if ($j.ke -eq $ke) { return $j.idJam } }
    $cr = Api POST "akademik/jam" @{ ke = $ke; jam_mulai = $mulai; jam_selesai = $selesai }
    if ($cr.resCode -eq 201) {
        $script:PASS++
        Write-Host "  [PASS 201] POST /akademik/jam ke-$ke" -ForegroundColor Green
        return $cr.data.idJam
    }
    return $null
}

$jam1Id = GetOrMakeJam 1 "07:00" "07:45"
$jam2Id = GetOrMakeJam 2 "07:45" "08:30"
$jam3Id = GetOrMakeJam 3 "08:30" "09:15"
Info "Jam id: ke1=$jam1Id ke2=$jam2Id ke3=$jam3Id"

# 7-B. POST jam duplikat ke-1 → 409 konflik.
# (Dulu 422 karena memakai rule unique:jam_pelajaran,ke. Sejak `ke` boleh
# berulang antar periode/hari, unique dilepas dan duplikat (periode_id, hari, ke)
# dicek di app layer -> 409, konsisten dengan konflik lain: pengampu/wali/kelas penuh.)
$r = Api POST "akademik/jam" @{ ke = 1; jam_mulai = "07:00"; jam_selesai = "07:45" }
Chk "POST /akademik/jam ke-1 duplikat (harus 409)" $r 409

# 7-C. PATCH jam ke-1
if ($jam1Id) {
    $r = Api PATCH "akademik/jam/$jam1Id" @{ jam_mulai = "07:00"; jam_selesai = "07:45" }
    Chk "PATCH /akademik/jam/$jam1Id (update idempotent)" $r 200
}

# 7-D. Buat jam test sementara (ke=4) untuk test DELETE
# Cari ke ≤ 10 yang belum ada
$testJamId = $null
$allJam    = (Api GET "akademik/jam").data
$existingKe = @($allJam | ForEach-Object { $_.ke })
$freeKe = 4
for ($kx = 4; $kx -le 10; $kx++) {
    if ($existingKe -notcontains $kx) { $freeKe = $kx; break }
}
$rJamTmp = Api POST "akademik/jam" @{ ke = $freeKe; jam_mulai = "22:00"; jam_selesai = "22:45" }
if ($rJamTmp.resCode -eq 201) {
    Chk "POST /akademik/jam ke-$freeKe (test DELETE)" $rJamTmp 201
    $testJamId = $rJamTmp.data.idJam
} elseif ($rJamTmp.resCode -eq 422) {
    $script:PASS++
    Write-Host "  [PASS] POST /akademik/jam ke-$freeKe -- sudah ada (422)" -ForegroundColor Green
    foreach ($j in $allJam) { if ($j.ke -eq $freeKe) { $testJamId = $j.idJam; break } }
} else { Chk "POST /akademik/jam ke-$freeKe" $rJamTmp 201 }

# 7-E. DELETE jam test
if ($testJamId) {
    $r = Api DELETE "akademik/jam/$testJamId"
    Chk "DELETE /akademik/jam/$testJamId" $r 202
} else { Skip "DELETE /akademik/jam" "testJamId tidak ada" }

# ──────────────────────────────────────────────
#  PHASE 8 — SISWA KELAS
# ──────────────────────────────────────────────
Section "Phase 8: Siswa Kelas (Pembagian Kelas)"

# 8-A. GET siswa belum terdaftar (endpoint baru cross-service)
$r = Api GET "akademik/siswa/belum-terdaftar`?tahun_ajaran=$tahun&semester=$semester"
Chk "GET /akademik/siswa/belum-terdaftar" $r 200; if ($script:LAST_CHK) {
    Info "Total siswa=$($r.data.total_siswa) | terdaftar=$($r.data.total_terdaftar) | belum=$($r.data.total_belum)"

    # Endpoint ini menyusun daftarnya dari SELURUH siswa (halaman demi halaman ke
    # SiswaService) dikurangi yang sudah terdaftar. Kalau paging-nya terpotong,
    # hasilnya tetap 200 dan hanya terlihat sebagai "siswa lebih sedikit" —
    # jenis kegagalan yang lolos dari pemeriksaan resCode saja. Jadi cocokkan
    # cacahnya dengan total sebenarnya di direktori siswa.
    $totalAsli = (Api GET "siswa/all`?per_page=1").data.total
    if ($r.data.total_siswa -eq $totalAsli) {
        $script:PASS++; Write-Host "  [PASS] total_siswa ($($r.data.total_siswa)) cocok dengan /siswa/all — paging lintas-service utuh" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] total_siswa=$($r.data.total_siswa) tapi /siswa/all total=$totalAsli — daftar terpotong" -ForegroundColor Red
    }
}

# Pilih siswa untuk test enrollment
# Cari siswa yang belum terdaftar di semester ini
$testSiswaId     = $null
$testEnrollKelas = $kelasId   # pakai kelas dari Phase 2

if ($r.data -and $r.data.siswa -and $r.data.siswa.Count -gt 0) {
    $testSiswaId = $r.data.siswa[0].idSiswa
    Info "Akan enroll siswa id=$testSiswaId ke kelas id=$testEnrollKelas"
} elseif ($siswaId) {
    # Semua sudah terdaftar — ambil siswaId yang ada, lihat kelasnnya
    $testSiswaId = $siswaId
    Info "Semua siswa sudah terdaftar, gunakan siswa id=$siswaId"
}

# Ambil kelas yang valid untuk enroll (dari class/all)
$validKelasId = $null
$allKelas = (Api GET "class/all`?per_page=20").data.data
if ($allKelas -and $allKelas.Count -gt 0) {
    $validKelasId = $allKelas[0].idKelas
    Info "Valid kelas untuk enroll: idKelas=$validKelasId"
}

# 8-B. GET /kelas/{id}/siswa
if ($validKelasId) {
    $r = Api GET "akademik/kelas/$validKelasId/siswa`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/kelas/{id}/siswa" $r 200
    if ($r.data) { Info "Siswa di kelas ${validKelasId}: $($r.data.Count) orang" }
}

# 8-C. POST /akademik/kelas/assign — cross-service ID tidak ada → 404
if ($validKelasId) {
    $r = Api POST "akademik/kelas/assign" @{
        siswa_id = 99999; kelas_id = $validKelasId; tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "POST assign siswa_id=99999 (harus 404)" $r 404
}

# 8-C2. Tanpa kelas_id → 422 dengan pesan untuk pengguna (dulu "Field kelas_id wajib diisi.")
$r = Api POST "akademik/kelas/assign" @{ siswa_id = 99999; tahun_ajaran = $tahun; semester = [int]$semester }
Chk "POST assign tanpa kelas_id (harus 422)" $r 422
if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch '^Kelas wajib dipilih') {
    $script:FAIL++; Write-Host "  [FAIL] pesan assign tanpa kelas menyebut nama kolom mentah: $($r.resMsg)" -ForegroundColor Red
}

# 8-D. POST /akademik/kelas/assign — enroll siswa test
$testSiswaKelasId    = $null
$testSiswaKelasKelas = $null

if ($testSiswaId -and $validKelasId) {
    $r = Api POST "akademik/kelas/assign" @{
        siswa_id = $testSiswaId; kelas_id = $validKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    if ($r.resCode -eq 201) {
        Chk "POST /akademik/kelas/assign (enroll siswa)" $r 201
        $testSiswaKelasId    = $r.data.idSiswaKelas
        $testSiswaKelasKelas = $r.data.kelasId
        $script:CREATED['siswaKelas'] = $testSiswaKelasId
        Info "siswa_kelas_id=$testSiswaKelasId"
    } elseif ($r.resCode -eq 409) {
        $script:PASS++
        Write-Host "  [PASS] POST /akademik/kelas/assign -- siswa sudah terdaftar (409)" -ForegroundColor Green
        # Ambil existing
        $sk = (Api GET "akademik/siswa/$testSiswaId/kelas`?tahun_ajaran=$tahun&semester=$semester").data
        if ($sk -and $sk.Count -gt 0) {
            $testSiswaKelasId    = $sk[0].idSiswaKelas
            $testSiswaKelasKelas = $sk[0].kelasId
            Info "Gunakan siswa_kelas_id=$testSiswaKelasId (existing)"
        }
    } else {
        Chk "POST /akademik/kelas/assign" $r 201
    }
}

# 8-E. GET /siswa/{id}/kelas
if ($testSiswaId) {
    $r = Api GET "akademik/siswa/$testSiswaId/kelas`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/siswa/{id}/kelas" $r 200
}

# 8-F. GET riwayat kelas
if ($validKelasId) {
    $r = Api GET "akademik/kelas/$validKelasId/siswa/riwayat`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/kelas/{id}/siswa/riwayat" $r 200
}

if ($testSiswaId) {
    $r = Api GET "akademik/siswa/$testSiswaId/kelas/riwayat"
    Chk "GET /akademik/siswa/{id}/kelas/riwayat" $r 200
}

# 8-G. Cari kelas lain yang valid untuk test pindah kelas
$targetKelasId = $null
if ($allKelas -and $allKelas.Count -gt 1) {
    foreach ($kl in $allKelas) {
        if ($kl.idKelas -ne $testSiswaKelasKelas) { $targetKelasId = $kl.idKelas; break }
    }
}

# 8-H. PATCH /kelas/assign/{id} — pindah kelas
if ($testSiswaKelasId -and $targetKelasId) {
    $r = Api PATCH "akademik/kelas/assign/$testSiswaKelasId" @{ kelas_id = $targetKelasId }
    if ($r.resCode -eq 200 -or $r.resCode -eq 409) {
        if ($r.resCode -eq 200) {
            $script:PASS++; Write-Host "  [PASS 200] PATCH /akademik/kelas/assign/{id} (pindah kelas)" -ForegroundColor Green
            $testSiswaKelasKelas = $targetKelasId
        } else {
            $script:PASS++; Write-Host "  [PASS] PATCH -- kelas sama (409), diasumsikan sudah di sana" -ForegroundColor Green
        }
    } else { Chk "PATCH /akademik/kelas/assign/{id} (pindah kelas)" $r 200 }
}

# ──────────────────────────────────────────────
#  PHASE 9 — PENGAMPU MAPEL
# ──────────────────────────────────────────────
Section "Phase 9: Pengampu Mapel"

# Gunakan guru dan mapel pertama dari data
$pengampuGuruId  = $guruId
$pengampuMapelId = $mapelId
$pengampuKelasId = if ($testSiswaKelasKelas) { $testSiswaKelasKelas } else { $validKelasId }
$testPengampuId  = $null

# 9-A. Cross-service: guru_id tidak ada → 404
if ($pengampuMapelId -and $pengampuKelasId) {
    $r = Api POST "akademik/pengampu" @{
        guru_id = 99999; mapel_id = $pengampuMapelId; kelas_id = $pengampuKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "POST /akademik/pengampu guru_id=99999 (harus 404)" $r 404

    $r = Api POST "akademik/pengampu" @{
        guru_id = $pengampuGuruId; mapel_id = 99999; kelas_id = $pengampuKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "POST /akademik/pengampu mapel_id=99999 (harus 404)" $r 404

    $r = Api POST "akademik/pengampu" @{
        guru_id = $pengampuGuruId; mapel_id = $pengampuMapelId; kelas_id = 99999
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "POST /akademik/pengampu kelas_id=99999 (harus 404)" $r 404
}

# 9-B. POST assign pengampu
if ($pengampuGuruId -and $pengampuMapelId -and $pengampuKelasId) {
    $r = Api POST "akademik/pengampu" @{
        guru_id = $pengampuGuruId; mapel_id = $pengampuMapelId; kelas_id = $pengampuKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    if ($r.resCode -eq 201) {
        Chk "POST /akademik/pengampu (assign)" $r 201
        $testPengampuId = $r.data.idPengampuMapel
        $script:CREATED['pengampu'] = $testPengampuId
        Info "pengampu_id=$testPengampuId"
    } elseif ($r.resCode -eq 409) {
        $script:PASS++
        Write-Host "  [PASS] POST /akademik/pengampu -- sudah ada (409), cari id..." -ForegroundColor Green
        $pm = (Api GET "akademik/guru/$pengampuGuruId/mapel`?tahun_ajaran=$tahun&semester=$semester").data
        foreach ($p in $pm) {
            if ($p.mapelId -eq $pengampuMapelId -and $p.kelasId -eq $pengampuKelasId) {
                $testPengampuId = $p.idPengampuMapel; break
            }
        }
        # 409 bisa dipicu pengampu milik GURU LAIN (satu mapel per kelas hanya boleh
        # satu pengampu). Kalau dicari lewat daftar guru yang diminta hasilnya kosong,
        # dan Phase 10 + 12 ikut ter-skip tanpa ada yang gagal — coverage turun diam-diam.
        # Jadi cari lagi lewat daftar pengampu kelas tersebut.
        if (-not $testPengampuId) {
            $byKelas = (Api GET "akademik/kelas/$pengampuKelasId/pengampu`?tahun_ajaran=$tahun&semester=$semester").data
            $match = @($byKelas | Where-Object { $_.mapelId -eq $pengampuMapelId }) | Select-Object -First 1
            if ($match) {
                $testPengampuId = $match.idPengampuMapel
                Info "409 dari pengampu guru lain (guruId=$($match.guruId)) — dipakai id=$testPengampuId"
            }
        }
        if ($testPengampuId) { Info "Gunakan pengampu_id=$testPengampuId (existing)" }
        else {
            $script:FAIL++
            Write-Host "  [FAIL] 409 tapi pengampu existing tidak ditemukan — Phase 10 & 12 akan ter-skip" -ForegroundColor Red
        }
    } else { Chk "POST /akademik/pengampu" $r 201 }
}

# 9-C. GET /kelas/{id}/pengampu
if ($pengampuKelasId) {
    $r = Api GET "akademik/kelas/$pengampuKelasId/pengampu`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/kelas/{id}/pengampu" $r 200
    if ($r.data) { Info "Pengampu di kelas ${pengampuKelasId}: $($r.data.Count)" }
}

# 9-D. GET /guru/{id}/mapel
if ($pengampuGuruId) {
    $r = Api GET "akademik/guru/$pengampuGuruId/mapel`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/guru/{id}/mapel" $r 200
}

# 9-E. GET /mapel/{id}/guru
if ($pengampuMapelId) {
    $r = Api GET "akademik/mapel/$pengampuMapelId/guru`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/mapel/{id}/guru" $r 200
}

# 9-F. GET riwayat guru
if ($pengampuGuruId) {
    $r = Api GET "akademik/guru/$pengampuGuruId/mapel/riwayat`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/guru/{id}/mapel/riwayat" $r 200
}

# 9-G. GET /akademik/mapel/{id}/guru/riwayat
if ($pengampuMapelId) {
    $r = Api GET "akademik/mapel/$pengampuMapelId/guru/riwayat"
    Chk "GET /akademik/mapel/{id}/guru/riwayat" $r 200
}

# 9-H. PATCH /akademik/pengampu/{id} — ganti guru
if ($testPengampuId) {
    # Validasi: guru_id tidak ada → 404
    $r = Api PATCH "akademik/pengampu/$testPengampuId" @{ guru_id = 99999 }
    Chk "PATCH /akademik/pengampu/{id} guru_id=99999 (harus 404)" $r 404

    # Coba ganti dengan guru lain jika ada
    $altGuruId = $null
    $allGurus = @((Api GET "guru/all`?per_page=10").data.data)
    foreach ($g in $allGurus) { if ($g.idGuru -ne $pengampuGuruId) { $altGuruId = $g.idGuru; break } }
    if ($altGuruId) {
        $r = Api PATCH "akademik/pengampu/$testPengampuId" @{ guru_id = $altGuruId }
        Chk "PATCH /akademik/pengampu/{id} ganti guru ke id=$altGuruId (harus 200)" $r 200; if ($script:LAST_CHK) {
            # Kembalikan agar jadwal/nilai test tetap konsisten
            Api PATCH "akademik/pengampu/$testPengampuId" @{ guru_id = $pengampuGuruId } | Out-Null
            Info "Guru dikembalikan ke id=$pengampuGuruId"
        }
    } else {
        Skip "PATCH /akademik/pengampu/{id} ganti guru" "hanya ada 1 guru di database"
    }
}

# ──────────────────────────────────────────────
#  PHASE 10 — JADWAL PELAJARAN CRUD
# ──────────────────────────────────────────────
Section "Phase 10: Jadwal Pelajaran CRUD"

$testJadwalId = $null

if ($testPengampuId -and $jam1Id -and $jam3Id) {
    # Hapus jadwal lama pengampu ini (clean state)
    $existingJadwal = (Api GET "akademik/jadwal/pengampu/$testPengampuId").data
    if ($existingJadwal -and $existingJadwal.Count -gt 0) {
        foreach ($jj in $existingJadwal) { Api DELETE "akademik/jadwal/$($jj.idJadwal)" | Out-Null }
        Info "Hapus $($existingJadwal.Count) jadwal lama (clean state)"
    }

    # 10-A. POST jadwal valid — coba hari satu per satu agar tidak konflik dengan jadwal guru lain
    $testJadwalId  = $null
    $usedHari      = $null
    $hariList      = @("Senin","Selasa","Rabu","Kamis","Jumat")
    foreach ($hari in $hariList) {
        $r = Api POST "akademik/jadwal" @{
            pengampu_mapel_id = $testPengampuId; hari = $hari
            jam_mulai_id = $jam1Id; jam_selesai_id = $jam3Id; ruangan = "Kelas Test"
        }
        if ($r.resCode -eq 201) {
            Chk "POST /akademik/jadwal ($hari, jam 1-3)" $r 201
            $testJadwalId = $r.data.idJadwal
            $usedHari     = $hari
            $script:CREATED['jadwal'] = $testJadwalId
            Info "jadwal_id=$testJadwalId hari=$usedHari"
            break
        } elseif ($r.resCode -eq 409) {
            Info "Hari $hari -- guru konflik (409), coba hari lain"
        }
    }
    if (-not $testJadwalId) {
        $script:FAIL++
        Write-Host "  [FAIL] POST /akademik/jadwal -- semua hari konflik, tidak bisa buat jadwal" -ForegroundColor Red
    }

    # 10-B. POST jadwal duplikat hari+jam yang sama → 409
    if ($usedHari) {
        $r = Api POST "akademik/jadwal" @{
            pengampu_mapel_id = $testPengampuId; hari = $usedHari
            jam_mulai_id = $jam1Id; jam_selesai_id = $jam3Id; ruangan = "Kelas Lain"
        }
        Chk "POST /akademik/jadwal duplikat $usedHari (harus 409)" $r 409
    } else { Skip "POST /akademik/jadwal duplikat" "jadwal test tidak berhasil dibuat" }

    # 10-C. POST hari Sabtu → 422
    $r = Api POST "akademik/jadwal" @{
        pengampu_mapel_id = $testPengampuId; hari = "Sabtu"
        jam_mulai_id = $jam1Id; jam_selesai_id = $jam3Id
    }
    Chk "POST /akademik/jadwal hari Sabtu (harus 422)" $r 422

    # 10-D. POST jam selesai < jam mulai → 422 (pilih hari yang tidak konflik)
    $hariLain = "Minggu"
    foreach ($hx in $hariList) { if ($hx -ne $usedHari) { $hariLain = $hx; break } }
    $r = Api POST "akademik/jadwal" @{
        pengampu_mapel_id = $testPengampuId; hari = $hariLain
        jam_mulai_id = $jam3Id; jam_selesai_id = $jam1Id
    }
    Chk "POST /akademik/jadwal jam_selesai < jam_mulai (harus 422)" $r 422

    # 10-D2. Jadwal 1 JP (jam mulai = jam selesai) SAH — jam selesai inklusif, jadi
    # ke-1 s.d. ke-1 = satu jam pelajaran (BK, Mulok). Dulu ditolak 422.
    $jadwal1Jp = $null
    foreach ($hx in $hariList) {
        if ($hx -eq $usedHari) { continue }
        $r = Api POST "akademik/jadwal" @{
            pengampu_mapel_id = $testPengampuId; hari = $hx
            jam_mulai_id = $jam1Id; jam_selesai_id = $jam1Id; ruangan = "Kelas 1 JP"
        }
        if ($r.resCode -eq 201) { $jadwal1Jp = $r.data.idJadwal; break }
        if ($r.resCode -ne 409) { break }   # 409 = guru/kelas sudah terisi di hari itu, coba hari lain
    }
    if ($jadwal1Jp) {
        $script:PASS++; Write-Host "  [PASS 201] POST /akademik/jadwal 1 JP (jam mulai = jam selesai)" -ForegroundColor Green
        Api DELETE "akademik/jadwal/$jadwal1Jp" | Out-Null
    } else {
        $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /akademik/jadwal 1 JP (harus 201) -- $($r.resMsg)" -ForegroundColor Red
    }

    # 10-E. GET jadwal by kelas
    $jadwalKelasId = if ($pengampuKelasId) { $pengampuKelasId } else { $validKelasId }
    if ($jadwalKelasId) {
        $r = Api GET "akademik/jadwal/kelas/$jadwalKelasId`?tahun_ajaran=$tahun&semester=$semester"
        Chk "GET /akademik/jadwal/kelas/{id}" $r 200
        if ($r.data) { Info "Jadwal di kelas ${jadwalKelasId}: $($r.data.Count)" }
    }

    # 10-F. GET jadwal by guru
    if ($pengampuGuruId) {
        $r = Api GET "akademik/jadwal/guru/$pengampuGuruId`?tahun_ajaran=$tahun&semester=$semester"
        Chk "GET /akademik/jadwal/guru/{id}" $r 200
    }

    # 10-G. GET jadwal by siswa
    if ($testSiswaId) {
        $r = Api GET "akademik/jadwal/siswa/$testSiswaId`?tahun_ajaran=$tahun&semester=$semester"
        Chk "GET /akademik/jadwal/siswa/{id}" $r 200
    }

    # 10-H. GET jadwal by pengampu
    $r = Api GET "akademik/jadwal/pengampu/$testPengampuId"
    Chk "GET /akademik/jadwal/pengampu/{id}" $r 200

    # 10-I. PATCH jadwal
    if ($testJadwalId) {
        $r = Api PATCH "akademik/jadwal/$testJadwalId" @{ ruangan = "Kelas Updated" }
        Chk "PATCH /akademik/jadwal/{id} (update ruangan)" $r 200
    }

    # 10-J. GET riwayat jadwal (by pengampu, kelas, guru)
    $r = Api GET "akademik/jadwal/pengampu/$testPengampuId/riwayat"
    Chk "GET /akademik/jadwal/pengampu/{id}/riwayat" $r 200

    if ($jadwalKelasId) {
        $r = Api GET "akademik/jadwal/kelas/$jadwalKelasId/riwayat"
        Chk "GET /akademik/jadwal/kelas/{id}/riwayat" $r 200
    }

    if ($pengampuGuruId) {
        $r = Api GET "akademik/jadwal/guru/$pengampuGuruId/riwayat"
        Chk "GET /akademik/jadwal/guru/{id}/riwayat" $r 200
    }

} else {
    Skip "Phase 10 Jadwal Pelajaran" "testPengampuId=$testPengampuId jam1Id=$jam1Id jam3Id=$jam3Id"
}

# ──────────────────────────────────────────────
#  PHASE 11 — PENGATURAN NILAI
# ──────────────────────────────────────────────
Section "Phase 11: Pengaturan Nilai"

$testPengNilaiId = $null

# 11-A. GET list pengaturan
$r = Api GET "akademik/pengaturan-nilai`?tahun_ajaran=$tahun&semester=$semester"
Chk "GET /akademik/pengaturan-nilai" $r 200

$existingPN = $null
if ($r.data) {
    foreach ($pn in $r.data) {
        if ($pn.tahunAjaran -eq $tahun -and [string]$pn.semester -eq [string]$semester) {
            $existingPN = $pn; break
        }
    }
}

# 11-B. POST pengaturan (atau gunakan yang ada)
if ($existingPN) {
    $testPengNilaiId = $existingPN.idPengaturan
    $script:PASS++
    Write-Host "  [PASS] Pengaturan nilai sudah ada (id=$testPengNilaiId): H=$($existingPN.bobotHarian)% UTS=$($existingPN.bobotUts)% UAS=$($existingPN.bobotUas)%" -ForegroundColor Green
} else {
    $r = Api POST "akademik/pengaturan-nilai" @{
        tahun_ajaran = $tahun; semester = [int]$semester; bobot_harian = 40; bobot_uts = 30; bobot_uas = 30
    }
    Chk "POST /akademik/pengaturan-nilai (40+30+30=100)" $r 201; if ($script:LAST_CHK) {
        $testPengNilaiId = $r.data.idPengaturan
        $script:CREATED['pengaturanNilai'] = $testPengNilaiId
        Info "pengaturan_id=$testPengNilaiId"
    }
}

# 11-C. POST duplikat → 409
$r = Api POST "akademik/pengaturan-nilai" @{
    tahun_ajaran = $tahun; semester = [int]$semester; bobot_harian = 50; bobot_uts = 25; bobot_uas = 25
}
Chk "POST pengaturan duplikat semester (harus 409)" $r 409
# resMsg tampil apa adanya di app: tanpa istilah teknis "PATCH" (temuan app 2026-10-31)
if ($script:LAST_CHK -and "$($r.resMsg)" -match 'PATCH|endpoint') {
    $script:FAIL++; Write-Host "  [FAIL] pesan 409 pengaturan nilai masih teknis: $($r.resMsg)" -ForegroundColor Red
}

# 11-D. POST total bobot ≠ 100 → 422
$r = Api POST "akademik/pengaturan-nilai" @{
    tahun_ajaran = "2099/2100"; semester = 1; bobot_harian = 50; bobot_uts = 30; bobot_uas = 30
}
Chk "POST pengaturan total=110 (harus 422)" $r 422

# 11-E. PATCH update bobot — dengan bobot yang SEDANG berlaku. Dulu dipaksa 40/30/30:
# pengaturan ini milik semester aktif sungguhan, jadi bobot sekolah tertimpa diam-diam,
# dan sejak bobot baru menghitung ulang semua nilai_akhir dampaknya merembet ke raport.
# Tes perhitungan di bawah membaca $activeBobot*, jadi tetap prediktabel.
$activeBobotH = 40; $activeBobotUts = 30; $activeBobotUas = 30
if ($existingPN) {
    $activeBobotH = [int]$existingPN.bobotHarian; $activeBobotUts = [int]$existingPN.bobotUts; $activeBobotUas = [int]$existingPN.bobotUas
}
if ($testPengNilaiId) {
    $r = Api PATCH "akademik/pengaturan-nilai/$testPengNilaiId" @{
        bobot_harian = $activeBobotH; bobot_uts = $activeBobotUts; bobot_uas = $activeBobotUas
    }
    Chk "PATCH /akademik/pengaturan-nilai/{id} (bobot berlaku)" $r 200; if ($script:LAST_CHK) {
        $activeBobotH   = if ($r.data.bobotHarian) { [int]$r.data.bobotHarian } else { 40 }
        $activeBobotUts = if ($r.data.bobotUts)    { [int]$r.data.bobotUts }    else { 30 }
        $activeBobotUas = if ($r.data.bobotUas)    { [int]$r.data.bobotUas }    else { 30 }
    }
} elseif ($existingPN) {
    $activeBobotH   = if ($existingPN.bobotHarian) { [int]$existingPN.bobotHarian } else { 40 }
    $activeBobotUts = if ($existingPN.bobotUts)    { [int]$existingPN.bobotUts }    else { 30 }
    $activeBobotUas = if ($existingPN.bobotUas)    { [int]$existingPN.bobotUas }    else { 30 }
}
Info "Bobot aktif: H=${activeBobotH}% UTS=${activeBobotUts}% UAS=${activeBobotUas}%"

# ──────────────────────────────────────────────
#  PHASE 12 — NILAI CRUD
# ──────────────────────────────────────────────
Section "Phase 12: Nilai CRUD"

$testNilaiId = $null

if ($testSiswaKelasId -and $testPengampuId) {
    Info "Nilai: siswa_kelas_id=$testSiswaKelasId pengampu_id=$testPengampuId"

    # Hapus nilai lama jika ada (clean state)
    $existingN = (Api GET "akademik/nilai/pengampu/$testPengampuId").data
    if ($existingN) {
        foreach ($n in $existingN) {
            if ($n.siswaKelasId -eq $testSiswaKelasId) {
                Api DELETE "akademik/nilai/$($n.idNilai)" | Out-Null
            }
        }
    }

    # 12-A. POST nilai — hanya harian
    $r = Api POST "akademik/nilai" @{
        siswa_kelas_id = $testSiswaKelasId; pengampu_mapel_id = $testPengampuId; nilai_harian = 80
    }
    Chk "POST /akademik/nilai (harian=80)" $r 201; if ($script:LAST_CHK) {
        $testNilaiId = $r.data.idNilai
        $script:CREATED['nilai'] = $testNilaiId
        Info "nilai_id=$testNilaiId"
        if ($r.data.nilaiAkhir -eq $null) {
            $script:PASS++; Write-Host "  [PASS] nilai_akhir = null (UTS/UAS belum)" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] nilai_akhir seharusnya null: $($r.data.nilaiAkhir)" -ForegroundColor Red
        }
    }

    # 12-A2. Hapus pengampu yang sudah punya nilai → 409 (dulu 202 dan nilainya yatim:
    # raport tanpa mapel; temuan app 2026-10-31). Nilainya harus tetap ada.
    if ($testNilaiId) {
        $r = Api DELETE "akademik/pengampu/$testPengampuId"
        Chk "DELETE pengampu yang masih punya nilai (harus 409)" $r 409
        $masih = @((Api GET "akademik/nilai/pengampu/$testPengampuId").data | Where-Object { $_.idNilai -eq $testNilaiId })
        if ($masih.Count -eq 1) { $script:PASS++; Write-Host "  [PASS] nilai tetap ada setelah hapus pengampu ditolak" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] nilai hilang dari pengampu setelah DELETE ($($r.resCode))" -ForegroundColor Red }
    }

    # 12-B. POST nilai out-of-range → 422
    $r = Api POST "akademik/nilai" @{
        siswa_kelas_id = $testSiswaKelasId; pengampu_mapel_id = $testPengampuId; nilai_harian = 150
    }
    Chk "POST /akademik/nilai harian=150 (harus 422)" $r 422

    if ($testNilaiId) {
        # 12-C. PATCH tambah UTS
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_uts = 75 }
        Chk "PATCH /akademik/nilai/{id} tambah UTS=75" $r 200; if ($script:LAST_CHK) {
            if ($r.data.nilaiAkhir -eq $null) {
                $script:PASS++; Write-Host "  [PASS] nilai_akhir null (UAS belum)" -ForegroundColor Green
            } else {
                $script:FAIL++; Write-Host "  [FAIL] nilai_akhir seharusnya null: $($r.data.nilaiAkhir)" -ForegroundColor Red
            }
        }

        # 12-D. PATCH tambah UAS — nilai_akhir harus dihitung
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_uas = 90 }
        Chk "PATCH /akademik/nilai/{id} tambah UAS=90" $r 200; if ($script:LAST_CHK) {
            $na  = [double]($r.data.nilaiAkhir)
            $exp = [math]::Round(([decimal]80*$activeBobotH + 75*$activeBobotUts + 90*$activeBobotUas) / 100, 2, [MidpointRounding]::AwayFromZero)
            if ([math]::Round($na, 2) -eq $exp) {
                $script:PASS++; Write-Host "  [PASS] nilai_akhir = $na (expected $exp)" -ForegroundColor Green
            } else {
                $script:FAIL++; Write-Host "  [FAIL] nilai_akhir = $na (expected $exp)" -ForegroundColor Red
            }
        }
    }

    # 12-D2. Ulangan harian: maksimal 5 slot, slot kosong TIDAK ikut dihitung
    if ($testNilaiId) {
        # 3 ulangan terisi -> rata dibagi 3 (bukan 5)
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_harian_1 = 90; nilai_harian_2 = 80; nilai_harian_3 = 70 }
        Chk "PATCH nilai: isi 3 ulangan harian (90/80/70)" $r 200; if ($script:LAST_CHK) {
            $rata = [math]::Round([double]$r.data.nilaiHarian, 2)
            if ($rata -eq 80) { $script:PASS++; Write-Host "  [PASS] rata harian = 80 (dibagi 3, slot kosong diabaikan)" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] rata harian = $rata (harap 80)" -ForegroundColor Red }
            if ($r.data.jumlahUlangan -eq 3) { $script:PASS++; Write-Host "  [PASS] jumlahUlangan = 3" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] jumlahUlangan = $($r.data.jumlahUlangan) (harap 3)" -ForegroundColor Red }
            if (@($r.data.ulanganHarian).Count -eq 5) { $script:PASS++; Write-Host "  [PASS] ulanganHarian berisi 5 slot" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] ulanganHarian bukan 5 slot" -ForegroundColor Red }
        }

        # Tambah ulangan ke-4 -> penyebut ikut bertambah
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_harian_4 = 100 }
        Chk "PATCH nilai: tambah ulangan ke-4 (100)" $r 200; if ($script:LAST_CHK) {
            $rata = [math]::Round([double]$r.data.nilaiHarian, 2)
            if ($rata -eq 85) { $script:PASS++; Write-Host "  [PASS] rata harian = 85 (dibagi 4)" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] rata harian = $rata (harap 85)" -ForegroundColor Red }
        }

        # Kosongkan satu slot -> penyebut berkurang lagi
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_harian_2 = $null }
        Chk "PATCH nilai: kosongkan ulangan ke-2" $r 200; if ($script:LAST_CHK) {
            if ($r.data.jumlahUlangan -eq 3) { $script:PASS++; Write-Host "  [PASS] jumlahUlangan kembali 3 setelah dikosongkan" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] jumlahUlangan = $($r.data.jumlahUlangan) (harap 3)" -ForegroundColor Red }
        }

        # Validasi rentang tetap berlaku per slot
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_harian_1 = 150 }
        Chk "PATCH nilai: ulangan_1=150 (harus 422)" $r 422

        # Kompatibilitas klien lama: nilai_harian tunggal -> slot 1
        $r = Api PATCH "akademik/nilai/$testNilaiId" @{ nilai_harian = 60 }
        Chk "PATCH nilai: alias lama nilai_harian=60" $r 200; if ($script:LAST_CHK) {
            if (@($r.data.ulanganHarian)[0] -eq 60) { $script:PASS++; Write-Host "  [PASS] alias lama masuk ke slot 1" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] slot 1 = $(@($r.data.ulanganHarian)[0]) (harap 60)" -ForegroundColor Red }
        }
    }

    # Ekspektasi dihitung dengan [decimal] + AwayFromZero = round() PHP. [math]::Round pada
    # double salah dua kali: bawaannya banker's rounding, dan 79.585 sebagai double adalah
    # 79.58499… sehingga tetap jadi 79.58 sedangkan server (PHP 8.4) benar 79.59.
    # 12-D3. Ubah bobot semester -> nilai_akhir yang SUDAH tersimpan ikut dihitung ulang.
    # Dulu tidak: bobot baru hanya berlaku untuk nilai yang diinput sesudahnya, jadi raport
    # & ranking satu semester campuran dua rumus. Bobot dipulihkan sesudahnya (dan di
    # Phase 17 bila suite terhenti di antaranya) — pengaturan ini milik semester aktif.
    if ($testNilaiId -and $testPengNilaiId) {
        $script:PULIHKAN_BOBOT = @{ id = $testPengNilaiId; h = $activeBobotH; u = $activeBobotUts; a = $activeBobotUas }
        $bBaru = if ($activeBobotH -eq 50) { @{ h = 40; u = 30; a = 30 } } else { @{ h = 50; u = 25; a = 25 } }
        $ambilNilai = { @((Api GET "akademik/nilai/pengampu/$testPengampuId").data | Where-Object { $_.idNilai -eq $testNilaiId })[0] }
        $r = Api PATCH "akademik/pengaturan-nilai/$testPengNilaiId" @{ bobot_harian = $bBaru.h; bobot_uts = $bBaru.u; bobot_uas = $bBaru.a }
        Chk "PATCH bobot semester $($bBaru.h)/$($bBaru.u)/$($bBaru.a) (harus 200)" $r 200
        if ($script:LAST_CHK) {
            $n   = & $ambilNilai
            $exp = [math]::Round(([decimal]$n.nilaiHarian * $bBaru.h + [decimal]$n.nilaiUts * $bBaru.u + [decimal]$n.nilaiUas * $bBaru.a) / 100, 2, [MidpointRounding]::AwayFromZero)
            if ([math]::Round([double]$n.nilaiAkhir, 2) -eq $exp) { $script:PASS++; Write-Host "  [PASS] nilai_akhir tersimpan ikut dihitung ulang: $($n.nilaiAkhir) (dihitungUlang=$($r.data.nilaiDihitungUlang))" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] nilai_akhir tetap $($n.nilaiAkhir) setelah bobot diubah (harap $exp)" -ForegroundColor Red }
        }
        $r = Api PATCH "akademik/pengaturan-nilai/$testPengNilaiId" @{ bobot_harian = $activeBobotH; bobot_uts = $activeBobotUts; bobot_uas = $activeBobotUas }
        Chk "PATCH bobot semester dipulihkan ($activeBobotH/$activeBobotUts/$activeBobotUas)" $r 200
        if ($script:LAST_CHK) {
            $script:PULIHKAN_BOBOT = $null
            $n   = & $ambilNilai
            $exp = [math]::Round(([decimal]$n.nilaiHarian * $activeBobotH + [decimal]$n.nilaiUts * $activeBobotUts + [decimal]$n.nilaiUas * $activeBobotUas) / 100, 2, [MidpointRounding]::AwayFromZero)
            if ([math]::Round([double]$n.nilaiAkhir, 2) -eq $exp) { $script:PASS++; Write-Host "  [PASS] nilai_akhir kembali sesuai bobot semula: $($n.nilaiAkhir)" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] nilai_akhir $($n.nilaiAkhir) tak kembali (harap $exp)" -ForegroundColor Red }
        }
    }

    # 12-E. GET nilai by pengampu
    $r = Api GET "akademik/nilai/pengampu/$testPengampuId"
    Chk "GET /akademik/nilai/pengampu/{id}" $r 200
    if ($r.data) { Info "Records by pengampu: $($r.data.Count)" }

    # 12-F. GET nilai by kelas
    if ($testSiswaKelasKelas) {
        $r = Api GET "akademik/nilai/kelas/$testSiswaKelasKelas`?tahun_ajaran=$tahun&semester=$semester"
        Chk "GET /akademik/nilai/kelas/{id}" $r 200
    }

    # 12-G. GET nilai by siswa
    if ($testSiswaId) {
        $r = Api GET "akademik/nilai/siswa/$testSiswaId`?tahun_ajaran=$tahun&semester=$semester"
        Chk "GET /akademik/nilai/siswa/{id}" $r 200
        if ($r.data) { Info "Nilai siswa id=${testSiswaId}: $($r.data.Count) record" }
    }

    # 12-H. Siswa PINDAH kelas: nilainya tak lagi ikut daftar & ranking kelas lama.
    # pindahKelas memindah baris siswa_kelas yang sama, sedang nilai tetap menunjuk
    # pengampu kelas lama — dulu siswa itu tetap tampil di Daftar Nilai guru kelas lama
    # dan ikut diperingkat ("2 dari 3" untuk kelas berisi 1 siswa). Nilainya TIDAK
    # dihapus: tetap milik siswa (nilai/siswa). Siswa dikembalikan di akhir blok.
    if ($testNilaiId -and $testSiswaKelasKelas) {
        $qpN  = "tahun_ajaran=$([uri]::EscapeDataString($tahun))&semester=$semester"
        $diDaftar = { @((Api GET "akademik/nilai/pengampu/$testPengampuId").data | Where-Object { $_.siswaKelasId -eq $testSiswaKelasId }).Count -gt 0 }
        $diRanking = { @((Api GET "akademik/nilai/ranking/kelas/$testSiswaKelasKelas`?$qpN").data.ranking | Where-Object { "$($_.siswaId)" -eq "$testSiswaId" }).Count -gt 0 }
        $rankingSebelum = & $diRanking
        if (& $diDaftar) {
            $kelasAsal = $testSiswaKelasKelas; $dipindah = $false
            foreach ($kl in $allKelas) {
                if ($kl.idKelas -eq $kelasAsal) { continue }
                $r = Api PATCH "akademik/kelas/assign/$testSiswaKelasId" @{ kelas_id = $kl.idKelas }
                if ($r.resCode -eq 200) { $dipindah = $true; break }   # 409 = kelas tujuan penuh
            }
            if ($dipindah) {
                if (-not (& $diDaftar)) { $script:PASS++; Write-Host "  [PASS] siswa yang pindah tak lagi di Daftar Nilai pengampu kelas lama" -ForegroundColor Green }
                else { $script:FAIL++; Write-Host "  [FAIL] siswa yang sudah pindah MASIH di nilai/pengampu kelas lama" -ForegroundColor Red }
                if ($rankingSebelum) {
                    if (-not (& $diRanking)) { $script:PASS++; Write-Host "  [PASS] siswa yang pindah tak lagi diperingkat di kelas lama" -ForegroundColor Green }
                    else { $script:FAIL++; Write-Host "  [FAIL] siswa yang sudah pindah MASIH diperingkat di kelas lama" -ForegroundColor Red }
                } else { Info "ranking: siswa uji belum punya nilai akhir — cek ranking dilewati" }
                $ns = Api GET "akademik/nilai/siswa/$testSiswaId`?$qpN"
                if (@($ns.data | Where-Object { $_.idNilai -eq $testNilaiId }).Count) { $script:PASS++; Write-Host "  [PASS] nilai siswa yang pindah tetap ada di nilai/siswa (tidak hilang)" -ForegroundColor Green }
                else { $script:FAIL++; Write-Host "  [FAIL] nilai siswa yang pindah ikut hilang dari nilai/siswa" -ForegroundColor Red }
                Chk "kembalikan siswa uji ke kelas asal (200)" (Api PATCH "akademik/kelas/assign/$testSiswaKelasId" @{ kelas_id = $kelasAsal }) 200
            } else { Skip "Nilai siswa pindah kelas" "tidak ada kelas tujuan yang muat" }
        } else {
            $script:FAIL++; Write-Host "  [FAIL] nilai siswa uji tidak tampil di daftar pengampunya sendiri (sebelum pindah)" -ForegroundColor Red
        }
    }

} else {
    Skip "Phase 12 Nilai CRUD" "testSiswaKelasId=$testSiswaKelasId testPengampuId=$testPengampuId"
}

# ──────────────────────────────────────────────
#  PHASE 13 — RAPORT & RANKING
# ──────────────────────────────────────────────
Section "Phase 13: Raport & Ranking"

$raportSiswaId = if ($testSiswaId) { $testSiswaId } else { $siswaId }
$raportKelasId = if ($testSiswaKelasKelas) { $testSiswaKelasKelas } else { $validKelasId }

if ($raportSiswaId) {
    $r = Api GET "akademik/raport/siswa/$raportSiswaId`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/raport/siswa/{id}" $r 200
    if ($r.data) {
        Info "Raport siswa ${raportSiswaId}: rata-rata=$($r.data.rataRata) | mapel=$($r.data.nilai.Count)"
        if ($r.data.bobot) {
            Info "Bobot: H=$($r.data.bobot.bobotHarian)% UTS=$($r.data.bobot.bobotUts)% UAS=$($r.data.bobot.bobotUas)%"
        }
    }
} else { Skip "GET /akademik/raport/siswa/{id}" "tidak ada siswa id" }

if ($raportKelasId) {
    $r = Api GET "akademik/raport/kelas/$raportKelasId`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/raport/kelas/{id}" $r 200
    if ($r.data -and $r.data.siswa) { Info "Raport kelas ${raportKelasId}: $($r.data.siswa.Count) siswa" }

    $r = Api GET "akademik/nilai/ranking/kelas/$raportKelasId`?tahun_ajaran=$tahun&semester=$semester"
    Chk "GET /akademik/nilai/ranking/kelas/{id}" $r 200
    if ($r.data) { Info "Ranking kelas ${raportKelasId}: $($r.data.totalSiswa) siswa" }
} else { Skip "GET /akademik/raport/kelas & ranking" "tidak ada kelas id" }

# ──────────────────────────────────────────────
#  PHASE 14 — AUTHORIZATION TESTS
# ──────────────────────────────────────────────
Section "Phase 14: Authorization (Role) Tests"

# 14-A. Unauthenticated: protected route → 401
$r = Api GET "akademik/semester/aktif" -Token " "
Chk "GET /akademik/semester/aktif tanpa token (harus 401)" $r 401
# resMsg untuk pengguna (Indonesia); resPhrase tetap frasa teknis "Unauthenticated" —
# security-tests.ps1 memakainya untuk membedakan Gateway dari service internal.
if ($script:LAST_CHK -and ("$($r.resMsg)" -notmatch 'Sesi' -or "$($r.resPhrase)" -ne 'Unauthenticated')) {
    $script:FAIL++; Write-Host "  [FAIL] 401: resMsg='$($r.resMsg)' resPhrase='$($r.resPhrase)' (harap pesan Indonesia + phrase Unauthenticated)" -ForegroundColor Red
}

# 14-B. Register role Siswa test untuk cek pembatasan
$siswaTestEmail = "testsiswarole_${TS}@example.com"
$siswaTestPw    = "SiswaPass123"
$siswaTestToken = $null
$siswaTestUserId = $null

$r = Api POST "register" @{
    name             = "Siswa Test Role $TS"
    email            = $siswaTestEmail
    password         = $siswaTestPw
    confirm_password = $siswaTestPw
    role             = "Siswa"
}
Chk "POST /register buat user Siswa (untuk role test)" $r 201; if ($script:LAST_CHK) {
    $loginS = Api POST "login" @{ email = $siswaTestEmail; password = $siswaTestPw }
    Chk "Login sebagai Siswa test" $loginS 200; if ($script:LAST_CHK) {
        $siswaTestToken = $loginS.data.token
        # Ambil id untuk cleanup lewat filter SERVER (?search=), bukan menarik
        # halaman besar lalu menyaring di klien: pola itu diam-diam gagal begitu
        # jumlah user melewati ukuran halaman, dan kegagalannya menular ke fase lain.
        $usrs = @((Api GET "users`?search=$([uri]::EscapeDataString($siswaTestEmail))&per_page=5").data.data)
        foreach ($u in $usrs) { if ($u.email -eq $siswaTestEmail) { $siswaTestUserId = $u.id; break } }
    }
}

# 14-C. Register role Karyawan untuk cek pembatasan
$kwTestEmail = "testkaryawan_${TS}@example.com"
$kwTestPw    = "KaryawanPass123"
$kwTestToken = $null
$kwTestUserId = $null

$r = Api POST "register" @{
    name             = "Karyawan Test $TS"
    email            = $kwTestEmail
    password         = $kwTestPw
    confirm_password = $kwTestPw
    role             = "Karyawan"
}
Chk "POST /register buat user Karyawan (untuk role test)" $r 201; if ($script:LAST_CHK) {
    $loginK = Api POST "login" @{ email = $kwTestEmail; password = $kwTestPw }
    Chk "Login sebagai Karyawan test" $loginK 200; if ($script:LAST_CHK) {
        $kwTestToken = $loginK.data.token
        $usrs = @((Api GET "users`?search=$([uri]::EscapeDataString($kwTestEmail))&per_page=5").data.data)
        foreach ($u in $usrs) { if ($u.email -eq $kwTestEmail) { $kwTestUserId = $u.id; break } }
    }
}

# Role Siswa: tidak bisa buat kelas (harus 403)
if ($siswaTestToken) {
    $r = Api POST "class" @{ noKelas = 1; tingkat = 1; jurusan = "MIPA"; limitSiswa = 30 } -Token $siswaTestToken
    Chk "POST /class sebagai Siswa (harus 403)" $r 403

    $r = Api POST "akademik/jam" @{ ke = 50; jam_mulai = "12:00"; jam_selesai = "12:45" } -Token $siswaTestToken
    Chk "POST /akademik/jam sebagai Siswa (harus 403)" $r 403

    $r = Api POST "akademik/pengaturan-nilai" @{
        tahun_ajaran = $tahun; semester = [int]$semester; bobot_harian = 40; bobot_uts = 30; bobot_uas = 30
    } -Token $siswaTestToken
    Chk "POST /akademik/pengaturan-nilai sebagai Siswa (harus 403)" $r 403

    $r = Api POST "register" @{
        name="x"; email="x@x.com"; password=$siswaTestPw; confirm_password=$siswaTestPw; role="Admin"
    } -Token $siswaTestToken
    Chk "POST /register sebagai Siswa (harus 403)" $r 403

    $r = Api GET "users" -Token $siswaTestToken
    Chk "GET /users sebagai Siswa (harus 403)" $r 403

    # Privasi: Siswa BOLEH lihat info publik siswa lain, tapi bukan data pribadi.
    # (Sebelumnya 403 total; keputusan produk membukanya sebagai direktori.)
    if ($siswaId) {
        $r = Api GET "siswa`?idSiswa=$siswaId" -Token $siswaTestToken
        Chk "GET /siswa?idSiswa=$siswaId sebagai Siswa (harus 200, versi publik)" $r 200; if ($script:LAST_CHK) {
            $d = $r.data
            $adaPublik = ($null -ne $d.namaLengkap)
            $tanpaPii  = ($null -eq $d.nisn -and $null -eq $d.tanggalLahir -and $null -eq $d.tempatLahir `
                          -and $null -eq $d.alamat -and $null -eq $d.telephone -and $null -eq $d.namaAyah)
            if ($adaPublik -and $tanpaPii) { $script:PASS++; Write-Host "  [PASS] Detail siswa untuk sesama Siswa tersaring (tanpa nisn/lahir/alamat/ortu)" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] PII siswa bocor ke sesama Siswa (nisn=$($d.nisn) tglLahir=$($d.tanggalLahir) alamat=$($d.alamat) ayah=$($d.namaAyah))" -ForegroundColor Red }
        }
    }

    # Privasi: detail guru untuk Siswa disaring — field publik ada, field pribadi tidak
    if ($guruId) {
        $r = Api GET "guru`?idGuru=$guruId" -Token $siswaTestToken
        Chk "GET /guru?idGuru=$guruId sebagai Siswa (harus 200, field disaring)" $r 200; if ($script:LAST_CHK) {
            $d = $r.data
            $hasPublic  = ($null -ne $d.namaLengkap)
            $noPrivate  = ($null -eq $d.nik -and $null -eq $d.alamat -and $null -eq $d.telephone -and $null -eq $d.tanggalLahir)
            if ($hasPublic -and $noPrivate) { $script:PASS++; Write-Host "  [PASS] Field pribadi guru (nik/alamat/telephone/tanggalLahir) tersaring untuk Siswa" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] Field pribadi guru bocor ke Siswa (nik=$($d.nik) alamat=$($d.alamat) telp=$($d.telephone))" -ForegroundColor Red }
        }
    }
}

# Role Karyawan: bisa baca Akademik, tidak bisa tulis
if ($kwTestToken) {
    $r = Api GET "akademik/semester/aktif" -Token $kwTestToken
    Chk "GET /akademik/semester/aktif sebagai Karyawan (harus 200)" $r 200

    # Karyawan BIASA (bukan Administrator Sekolah) tidak berkepentingan atas data
    # siswa — direktori siswa ditutup seluruhnya untuknya, daftar maupun detail.
    if ($siswaId) {
        $r = Api GET "siswa`?idSiswa=$siswaId" -Token $kwTestToken
        Chk "GET /siswa?idSiswa=$siswaId sebagai Karyawan biasa (harus 403)" $r 403
    }
    $r = Api GET "siswa/all" -Token $kwTestToken
    Chk "GET /siswa/all sebagai Karyawan biasa (harus 403)" $r 403

    $r = Api POST "akademik/kelas/assign" @{
        siswa_id = 1; kelas_id = 1; tahun_ajaran = $tahun; semester = [int]$semester
    } -Token $kwTestToken
    Chk "POST /akademik/kelas/assign sebagai Karyawan (harus 403)" $r 403

    $r = Api DELETE "class/1" -Token $kwTestToken
    Chk "DELETE /class/{id} sebagai Karyawan (harus 403)" $r 403
}

# Admin test (dari Phase 1): bisa baca semua, tidak bisa register SuperAdmin
if ($testToken) {
    $r = Api GET "siswa/all" -Token $testToken
    Chk "GET /siswa/all sebagai Admin (harus 200)" $r 200

    $r = Api POST "register" @{
        name="SuperTest"; email="sup_${TS}@x.com"; password=$testUserPassword; confirm_password=$testUserPassword; role="SuperAdmin"
    } -Token $testToken
    Chk "POST /register role SuperAdmin sebagai Admin (harus 422)" $r 422
}

# Role Siswa: bisa akses endpoint /saya (self-service)
# 200 = siswa & data ditemukan; 404 = siswa belum terdaftar di SiswaService / belum ada data
# FAIL hanya jika: 401 (tidak terautentikasi), 403 (role salah), 500 (error server)
if ($siswaTestToken) {
    $r = Api GET "akademik/nilai/saya`?tahun_ajaran=$tahun&semester=$semester" -Token $siswaTestToken
    $ok = ($r.resCode -eq 200 -or $r.resCode -eq 404)
    if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /akademik/nilai/saya sebagai Siswa (200/404 valid)" -ForegroundColor Green }
    else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /akademik/nilai/saya sebagai Siswa -- $($r.resMsg)" -ForegroundColor Red }

    $r = Api GET "akademik/raport/saya`?tahun_ajaran=$tahun&semester=$semester" -Token $siswaTestToken
    $ok = ($r.resCode -eq 200 -or $r.resCode -eq 404)
    if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /akademik/raport/saya sebagai Siswa (200/404 valid)" -ForegroundColor Green }
    else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /akademik/raport/saya sebagai Siswa -- $($r.resMsg)" -ForegroundColor Red }

    $r = Api GET "akademik/nilai/ranking/saya`?tahun_ajaran=$tahun&semester=$semester" -Token $siswaTestToken
    $ok = ($r.resCode -eq 200 -or $r.resCode -eq 404)
    if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /akademik/nilai/ranking/saya sebagai Siswa (200/404 valid)" -ForegroundColor Green }
    else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /akademik/nilai/ranking/saya sebagai Siswa -- $($r.resMsg)" -ForegroundColor Red }

    # Siswa tidak bisa input nilai orang lain
    $r = Api POST "akademik/nilai" @{ siswa_kelas_id = 1; pengampu_mapel_id = 1; nilai_harian = 80 } -Token $siswaTestToken
    Chk "POST /akademik/nilai sebagai Siswa (harus 403)" $r 403
}

# Non-Siswa tidak bisa akses endpoint /saya (harus 403)
if ($testToken) {
    $r = Api GET "akademik/nilai/saya" -Token $testToken
    Chk "GET /akademik/nilai/saya sebagai Admin (harus 403)" $r 403

    $r = Api GET "akademik/raport/saya" -Token $testToken
    Chk "GET /akademik/raport/saya sebagai Admin (harus 403)" $r 403

    $r = Api GET "akademik/nilai/ranking/saya" -Token $testToken
    Chk "GET /akademik/nilai/ranking/saya sebagai Admin (harus 403)" $r 403
}

# Karyawan BIASA tidak boleh baca nilai — termasuk lewat jalur pengampu.
# Dulu tes ini mengharapkan 200; nilai per pengampu tetap data akademik siswa,
# jadi membiarkannya terbuka akan menyisakan jalan memutar ke data yang sudah
# ditutup di nilai/kelas dan raport.
if ($kwTestToken -and $testPengampuId) {
    $r = Api GET "akademik/nilai/pengampu/$testPengampuId" -Token $kwTestToken
    Chk "GET /akademik/nilai/pengampu/{id} sebagai Karyawan biasa (harus 403)" $r 403
}

# ──────────────────────────────────────────────
#  PHASE 14.5 — MULTI-DEVICE SESSION
#  Satu sesi aktif per device: login web + android bisa bersamaan,
#  login ulang di device yang sama menendang sesi lama device itu saja.
#  CATATAN: ditaruh setelah Phase 14 karena login web di sini mencabut
#  $testToken (device sama), dan logout-all mencabut semua token test user.
# ──────────────────────────────────────────────
Section "Phase 14.5: Multi-Device Session (satu sesi per device)"

if ($testUserEmail -and $newSelfPw) {
    # Login device "web"
    $rW = Api POST "login" @{ email = $testUserEmail; password = $newSelfPw; device_name = "web" }
    Chk "Login device=web (harus 200)" $rW 200
    $tokenWeb = $rW.data.token

    # Login device "android" — sesi web tidak boleh tertendang
    $rA = Api POST "login" @{ email = $testUserEmail; password = $newSelfPw; device_name = "android" }
    Chk "Login device=android (harus 200)" $rA 200
    $tokenAndroid = $rA.data.token

    if ($tokenWeb -and $tokenAndroid) {
        $r = Api GET "user" -Token $tokenWeb
        Chk "Sesi web tetap hidup setelah login android (harus 200)" $r 200

        # Login ulang device android → hanya sesi android lama yang tertendang
        $rA2 = Api POST "login" @{ email = $testUserEmail; password = $newSelfPw; device_name = "android" }
        Chk "Login ulang device=android (harus 200)" $rA2 200
        $tokenAndroid2 = $rA2.data.token

        $r = Api GET "user" -Token $tokenAndroid
        Chk "Token android lama tertendang setelah login ulang (harus 401)" $r 401

        $r = Api GET "user" -Token $tokenWeb
        Chk "Sesi web tetap hidup setelah login ulang android (harus 200)" $r 200

        # Refresh token android → device diwarisi, sesi web tidak terganggu
        $rRef = Api POST "refresh" -Token $tokenAndroid2
        Chk "POST /refresh token android (harus 200)" $rRef 200
        if ($script:LAST_CHK) { $tokenAndroid2 = $rRef.data.token }

        $r = Api GET "user" -Token $tokenWeb
        Chk "Sesi web tetap hidup setelah refresh android (harus 200)" $r 200

        # Logout-all → semua sesi (web + android) mati sekaligus
        $r = Api POST "logout-all" -Token $tokenWeb
        Chk "POST /logout-all (harus 200)" $r 200

        $r = Api GET "user" -Token $tokenWeb
        Chk "Token web mati setelah logout-all (harus 401)" $r 401

        $r = Api GET "user" -Token $tokenAndroid2
        Chk "Token android mati setelah logout-all (harus 401)" $r 401
    }
} else {
    Skip "Multi-device session tests" "test user Phase 1 tidak tersedia"
}

# ──────────────────────────────────────────────
#  PHASE 14.6 — RBAC per-role: data sekelas = WALI saja, /saya pegawai & siswa
# ──────────────────────────────────────────────
Section "Phase 14.6: RBAC Guru per Kelas (wali) + Endpoint /saya"

# Butuh akun GURU & SISWA yang benar-benar terhubung ke record domain
# (dibuat oleh seed-test-accounts.ps1). Tanpa itu, resolusi email->id gagal
# dan tes ini tidak bermakna, jadi di-SKIP.
$guruEmail  = if ($env:TEST_GURU_EMAIL)     { $env:TEST_GURU_EMAIL }     else { "andi.susanto2@sekolah.com" }
$guruPass   = if ($env:TEST_GURU_PASSWORD)  { $env:TEST_GURU_PASSWORD }  else { "GuruTest123" }
$siswaEmail = if ($env:TEST_SISWA_EMAIL)    { $env:TEST_SISWA_EMAIL }    else { "andi.siswa1@sekolah.com" }
$siswaPass  = if ($env:TEST_SISWA_PASSWORD) { $env:TEST_SISWA_PASSWORD } else { "SiswaTest123" }

$rGuru  = Api POST "login" @{ email = $guruEmail;  password = $guruPass;  device_name = "rbac-test" }
$guruTok = if ($rGuru.resCode -eq 200) { $rGuru.data.token } else { $null }

if ($guruTok) {
    Info "Login guru nyata OK ($guruEmail)"

    # id domain guru diambil dari /rekap/pegawai/saya (subjekId) — endpoint itu
    # memang meresolve email token -> guru, jadi sekalian dipakai di sini.
    $rSelf = Api GET "akademik/absensi/rekap/pegawai/saya" -Token $guruTok
    $guruDomainId = if ($rSelf.resCode -eq 200) { $rSelf.data.subjekId } else { $null }
    Info "guru domain id = $guruDomainId"

    # Aturan: data SE-KELAS (semua mapel) hanya untuk WALI kelas. Pengampu saja
    # TIDAK cukup. Jadi pembandingnya: satu kelas yang guru ini wali-i (harus 200)
    # dan satu kelas yang ia BUKAN wali-nya (harus 403) — termasuk kelas yang
    # hanya ia ampu, yang justru kasus paling penting.
    $qp = "tahun_ajaran=$([uri]::EscapeDataString($tahun))&semester=$semester"
    $kelasWali = $null; $kelasBukanWali = $null
    $rAll = Api GET "class/all`?per_page=100"
    foreach ($k in @($rAll.data.data)) {
        $rw = Api GET "akademik/kelas/$($k.idKelas)/wali`?$qp"
        $adaWaliGuruIni = @($rw.data | Where-Object { $_.guruId -eq $guruDomainId }).Count -gt 0
        if ($adaWaliGuruIni -and -not $kelasWali)      { $kelasWali = $k.idKelas }
        if (-not $adaWaliGuruIni -and -not $kelasBukanWali) { $kelasBukanWali = $k.idKelas }
        if ($kelasWali -and $kelasBukanWali) { break }
    }

    if ($kelasBukanWali) {
        foreach ($ep in @(
            "akademik/raport/kelas/$kelasBukanWali",
            "akademik/nilai/kelas/$kelasBukanWali",
            "akademik/nilai/ranking/kelas/$kelasBukanWali",
            "akademik/absensi/rekap/harian/kelas/$kelasBukanWali"
        )) {
            $r = Api GET "$ep`?$qp" -Token $guruTok
            Chk "Guru -> $ep (bukan WALI, harus 403)" $r 403
        }
        # Admin tetap bebas ke kelas yang sama
        $r = Api GET "akademik/raport/kelas/$kelasBukanWali`?$qp"
        Chk "Admin -> raport kelas yang sama (harus tetap 200)" $r 200
    } else {
        Skip "Guru 403 pada kelas non-wali" "tidak ada kelas pembanding"
    }

    if ($kelasWali) {
        foreach ($ep in @(
            "akademik/raport/kelas/$kelasWali",
            "akademik/nilai/kelas/$kelasWali",
            "akademik/nilai/ranking/kelas/$kelasWali",
            "akademik/absensi/rekap/harian/kelas/$kelasWali"
        )) {
            $r = Api GET "$ep`?$qp" -Token $guruTok
            Chk "Guru -> $ep (WALI, harus 200)" $r 200
        }
    } else {
        Skip "Guru 200 pada kelas wali" "guru test belum menjadi wali kelas manapun pada semester ini"
    }

    # Rekap absensi diri sendiri untuk pegawai
    $r = Api GET "akademik/absensi/rekap/pegawai/saya" -Token $guruTok
    Chk "GET /akademik/absensi/rekap/pegawai/saya (guru)" $r 200; if ($script:LAST_CHK) {
        if ($r.data.subjekTipe -eq "guru" -and $r.data.subjekId) {
            $script:PASS++; Write-Host "  [PASS] /saya resolve ke guru id=$($r.data.subjekId)" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] /saya subjekTipe='$($r.data.subjekTipe)' subjekId='$($r.data.subjekId)'" -ForegroundColor Red
        }
    }

    # Pegawai TIDAK boleh melihat rekap pegawai lain
    $r = Api GET "akademik/absensi/rekap/pegawai/guru/99999" -Token $guruTok
    Chk "Guru -> rekap/pegawai/{tipe}/{id} pegawai lain (harus 403)" $r 403
} else {
    Skip "RBAC guru per kelas + rekap/pegawai/saya" "akun guru test tidak tersedia — jalankan seed-test-accounts.ps1 atau set TEST_GURU_EMAIL/PASSWORD"
}

# Siswa: profil diri sendiri (foto) — /siswa/saya
$rSiswa = Api POST "login" @{ email = $siswaEmail; password = $siswaPass; device_name = "rbac-test" }
if ($rSiswa.resCode -eq 200) {
    $siswaTok = $rSiswa.data.token
    $r = Api GET "siswa/saya" -Token $siswaTok
    Chk "GET /siswa/saya (siswa lihat profil sendiri)" $r 200; if ($script:LAST_CHK) {
        $punyaFoto = $r.data.PSObject.Properties.Name -contains 'foto'
        if ($punyaFoto) { $script:PASS++; Write-Host "  [PASS] /siswa/saya memuat field foto" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] /siswa/saya tidak memuat field foto" -ForegroundColor Red }
    }
    # Direktori siswa terbuka untuk sesama siswa, tapi hanya info publik.
    # PENTING: harus siswa LAIN. Record diri sendiri sengaja tidak disaring, jadi
    # menguji dengan id sendiri akan lolos tanpa membuktikan apa pun — dan akun
    # siswa test kebetulan memang record id 1.
    $idSaya  = (Api GET "siswa/saya" -Token $siswaTok).data.idSiswa
    $daftar  = @((Api GET "siswa/all`?per_page=50").data.data)
    $idLain  = @($daftar | Where-Object { $_.idSiswa -ne $idSaya })[0].idSiswa
    if ($idLain) {
        $r = Api GET "siswa`?idSiswa=$idLain" -Token $siswaTok
        Chk "Siswa -> /siswa?idSiswa=$idLain (siswa LAIN, direktori publik, harus 200)" $r 200; if ($script:LAST_CHK) {
            if ($null -eq $r.data.nisn -and $null -eq $r.data.alamat) { $script:PASS++; Write-Host "  [PASS] PII siswa lain tersaring untuk sesama siswa" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] PII siswa bocor (nisn=$($r.data.nisn) alamat=$($r.data.alamat))" -ForegroundColor Red }
        }

        # Pasangannya: record DIRI SENDIRI lewat endpoint yang sama tetap penuh.
        $r = Api GET "siswa`?idSiswa=$idSaya" -Token $siswaTok
        Chk "Siswa -> /siswa?idSiswa=$idSaya (DIRI SENDIRI, harus 200)" $r 200; if ($script:LAST_CHK) {
            $keys = $r.data.PSObject.Properties.Name
            if ($keys -contains 'nisn' -or $keys -contains 'alamat') { $script:PASS++; Write-Host "  [PASS] Record diri sendiri tidak ikut tersaring" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] Record diri sendiri ikut tersaring — key: $($keys -join ',')" -ForegroundColor Red }
        }
    } else {
        Skip "Penyaringan detail siswa untuk sesama siswa" "hanya ada satu siswa di database — tidak ada pembanding"
    }
} else {
    Skip "GET /siswa/saya" "akun siswa test tidak tersedia — jalankan seed-test-accounts.ps1"
}

# ──────────────────────────────────────────────
#  PHASE 14.7 — Laporan peringkat se-angkatan (Admin)
# ──────────────────────────────────────────────
Section "Phase 14.7: Ranking Se-Angkatan"

$qpAng = "tahun_ajaran=$([uri]::EscapeDataString($tahun))&semester=$semester"

# Validasi parameter
$r = Api GET "akademik/nilai/ranking/angkatan"
Chk "GET ranking/angkatan tanpa tingkat (harus 422)" $r 422
$r = Api GET "akademik/nilai/ranking/angkatan`?tingkat=9"
Chk "GET ranking/angkatan tingkat=9 invalid (harus 422)" $r 422

# Cari tingkat yang punya siswa dengan nilai
$tingkatAda = $null
foreach ($tk in @(1, 2, 3)) {
    $r = Api GET "akademik/nilai/ranking/angkatan`?tingkat=$tk&$qpAng"
    if ($r.resCode -eq 200 -and $r.data.totalSiswa -gt 0) { $tingkatAda = $tk; break }
}

if ($tingkatAda) {
    $r = Api GET "akademik/nilai/ranking/angkatan`?tingkat=$tingkatAda&$qpAng"
    Chk "GET ranking/angkatan tingkat=$tingkatAda" $r 200; if ($script:LAST_CHK) {
        $rk = @($r.data.ranking)
        Info "totalSiswa=$($r.data.totalSiswa) rataRataAngkatan=$($r.data.rataRataAngkatan)"

        # Peringkat kompetisi: menurun, seri sama, maksimum = jumlah siswa
        $urutTurun = $true
        for ($i = 1; $i -lt $rk.Count; $i++) {
            if ($rk[$i].rataRata -gt $rk[$i-1].rataRata) { $urutTurun = $false; break }
        }
        if ($urutTurun) { $script:PASS++; Write-Host "  [PASS] ranking urut rata-rata menurun" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] ranking TIDAK urut menurun" -ForegroundColor Red }

        $maxPrk = ($rk | Measure-Object -Property peringkat -Maximum).Maximum
        if ($maxPrk -le $rk.Count) { $script:PASS++; Write-Host "  [PASS] peringkat maksimum ($maxPrk) <= jumlah siswa ($($rk.Count))" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] peringkat maksimum $maxPrk > jumlah siswa $($rk.Count)" -ForegroundColor Red }

        # Rata-rata sama -> peringkat WAJIB sama
        $seriKonsisten = $true
        foreach ($grp in ($rk | Group-Object -Property rataRata)) {
            if (@($grp.Group | Select-Object -ExpandProperty peringkat -Unique).Count -gt 1) { $seriKonsisten = $false }
        }
        if ($seriKonsisten) { $script:PASS++; Write-Host "  [PASS] rata-rata sama -> peringkat sama" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] ada rata-rata sama dengan peringkat berbeda" -ForegroundColor Red }

        # Predikat & nama terisi
        $lengkap = @($rk | Where-Object { $_.predikat -and $_.namaLengkap }).Count -eq $rk.Count
        if ($lengkap) { $script:PASS++; Write-Host "  [PASS] semua entri punya namaLengkap + predikat" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] ada entri tanpa namaLengkap/predikat" -ForegroundColor Red }
    }

    # detail=1 menyertakan nilai per mapel + predikat
    $r = Api GET "akademik/nilai/ranking/angkatan`?tingkat=$tingkatAda&$qpAng&detail=1"
    Chk "GET ranking/angkatan detail=1" $r 200; if ($script:LAST_CHK) {
        $first = @($r.data.ranking)[0]
        if ($first.nilai -and @($first.nilai).Count -gt 0 -and @($first.nilai)[0].predikat) {
            $script:PASS++; Write-Host "  [PASS] detail=1 memuat nilai per mapel + predikat" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] detail=1 tidak memuat nilai per mapel" -ForegroundColor Red
        }
    }
} else {
    Skip "Isi ranking se-angkatan" "belum ada siswa bernilai pada tingkat manapun"
}

# Hanya Admin/SuperAdmin
if ($guruTok) {
    $r = Api GET "akademik/nilai/ranking/angkatan`?tingkat=1&$qpAng" -Token $guruTok
    Chk "Guru -> ranking/angkatan (harus 403)" $r 403
}

# Ekspor laporan (CSV & PDF) — file, bukan JSON, jadi diuji lewat Invoke-WebRequest
if ($tingkatAda) {
    foreach ($fmt in @(@('csv', 'text/csv'), @('pdf', 'application/pdf'))) {
        $url = "$($CFG.BaseUrl)/akademik/nilai/ranking/angkatan/export`?tingkat=$tingkatAda&$qpAng&format=$($fmt[0])"
        try {
            $resp = Invoke-WebRequest -Uri $url -Headers @{ Authorization = "Bearer $($script:TOKEN)" } -UseBasicParsing -TimeoutSec 90
            $ct   = "$($resp.Headers['Content-Type'])"
            $cd   = "$($resp.Headers['Content-Disposition'])"
            if ($resp.StatusCode -eq 200 -and $ct -match [regex]::Escape($fmt[1]) -and $cd -match 'attachment') {
                $script:PASS++; Write-Host "  [PASS] export format=$($fmt[0]) -> $($resp.RawContentLength) byte, $ct" -ForegroundColor Green
            } else {
                $script:FAIL++; Write-Host "  [FAIL] export format=$($fmt[0]) -> status=$($resp.StatusCode) ct=$ct cd=$cd" -ForegroundColor Red
            }
        } catch {
            $script:FAIL++; Write-Host "  [FAIL] export format=$($fmt[0]) -- $($_.Exception.Message)" -ForegroundColor Red
        }
    }
    $r = Api GET "akademik/nilai/ranking/angkatan/export`?tingkat=$tingkatAda&$qpAng&format=xml"
    Chk "export format tidak dikenal (harus 422)" $r 422
} else {
    Skip "Ekspor laporan angkatan" "belum ada data angkatan untuk diekspor"
}

# ──────────────────────────────────────────────
#  PHASE 14.8 — Administrator Sekolah (karyawan staf TU)
# ──────────────────────────────────────────────
Section "Phase 14.8: Administrator Sekolah"

# Butuh dua akun karyawan: satu bertanda Administrator Sekolah, satu biasa.
# Dibuat di sini agar tes berdiri sendiri, lalu dibersihkan di akhir.
$tsAS       = Get-Date -Format 'HHmmss'
$emailTU    = "as.tu.$tsAS@sekolah.test"
$emailBiasa = "as.biasa.$tsAS@sekolah.test"
$pwAwal     = "AdminSek123"
$pwBaru     = "AdminSek456"

function New-KaryawanAkun($email, $nama, $jabatan, $isAdminSekolah, $nipSuffix) {
    $r = Api POST "karyawan" @{
        email = $email; nip = "3$tsAS$nipSuffix"; namaLengkap = $nama
        jabatan = $jabatan; isAdminSekolah = $isAdminSekolah
    }
    if ($r.resCode -ne 201) { return $null }
    $kid = $r.data.idKaryawan
    $u   = Api GET "users`?search=$([uri]::EscapeDataString($email))&per_page=5"
    $uid = @($u.data.data | Where-Object { $_.email -eq $email })[0].id
    if (-not $uid) { return $null }
    Api POST "users/$uid/password" @{ new_password = $pwAwal; confirm_password = $pwAwal } | Out-Null
    $lg = Api POST "login" @{ email = $email; password = $pwAwal; device_name = "as-test" }
    if ($lg.resCode -ne 200) { return $null }
    # lepas flag wajib-ganti-password agar token bisa dipakai di endpoint lain
    Api POST "password" @{ current_password = $pwAwal; new_password = $pwBaru; confirm_password = $pwBaru } -Token $lg.data.token | Out-Null
    $lg2 = Api POST "login" @{ email = $email; password = $pwBaru; device_name = "as-test" }
    return @{ kid = $kid; uid = $uid; tok = $lg2.data.token; login = $lg2 }
}

$asTU    = New-KaryawanAkun $emailTU    "AS TU $tsAS"    "Tata Usaha" $true  "1"
$asBiasa = New-KaryawanAkun $emailBiasa "AS Satpam $tsAS" "Satpam"    $false "2"

if ($asTU -and $asBiasa) {
    $script:CREATED['karyawan_as'] = @($asTU.kid, $asBiasa.kid)

    # Penanda muncul di login & GET /user, dan hanya untuk yang ditandai
    if ($asTU.login.data.isAdminSekolah -eq $true) { $script:PASS++; Write-Host "  [PASS] login TU memuat isAdminSekolah=true" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] login TU isAdminSekolah=$($asTU.login.data.isAdminSekolah)" -ForegroundColor Red }
    if ($asBiasa.login.data.isAdminSekolah -eq $false) { $script:PASS++; Write-Host "  [PASS] login karyawan biasa isAdminSekolah=false" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] karyawan biasa isAdminSekolah=$($asBiasa.login.data.isAdminSekolah)" -ForegroundColor Red }

    $r = Api GET "user" -Token $asTU.tok
    Chk "GET /user (Administrator Sekolah)" $r 200; if ($script:LAST_CHK) {
        if ($r.data.isAdminSekolah -eq $true) { $script:PASS++; Write-Host "  [PASS] GET /user memuat penanda" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] GET /user tanpa penanda" -ForegroundColor Red }
    }

    # Hak tulis akademik & master data: TU boleh (bukan 403), karyawan biasa 403
    # Stempel lengkap: mapel terhapus tetap memegang kode unik, `mmss` saja bisa
    # bertabrakan dengan run lain -> 422 (masih "lolos gate", tapi bukan karena itu).
    $tsX = Get-Date -Format 'yyMMddHHmmss'
    foreach ($ep in @(
        @('akademik/kelas/assign', @{ siswa_id = 99999; kelas_id = 99999; tahun_ajaran = $tahun; semester = [int]$semester }),
        @('akademik/pengampu',     @{ guru_id = 99999; mapel_id = 99999; kelas_id = 99999; tahun_ajaran = $tahun; semester = [int]$semester }),
        @('mapel',                 @{ kode = "AS$tsX"; namaPelajaran = "Uji AS $tsX" })
    )) {
        $rTU = Api POST $ep[0] $ep[1] -Token $asTU.tok
        if ($rTU.resCode -ne 403) { $script:PASS++; Write-Host "  [PASS] TU -> POST $($ep[0]) lolos gate role (resCode=$($rTU.resCode))" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] TU -> POST $($ep[0]) masih 403" -ForegroundColor Red }
        # Mapel ini SUNGGUH terbuat (201). Dulu tak pernah dihapus -> satu "Uji AS …"
        # baru di daftar mapel setiap run (41 sisa per 2026-10-31).
        if ($ep[0] -eq 'mapel' -and $rTU.resCode -eq 201 -and $rTU.data.idPelajaran) {
            Api DELETE "mapel/$($rTU.data.idPelajaran)" | Out-Null
        }

        $rBi = Api POST $ep[0] $ep[1] -Token $asBiasa.tok
        Chk "Karyawan biasa -> POST $($ep[0]) (harus 403)" $rBi 403
    }

    # Pergantian semester aktif DIBUKA untuk TU atas permintaan sekolah (commit
    # 0238679). Dokumen app sempat menyebutnya terkunci, sehingga app dan route
    # berselisih tanpa ada yang gagal. Body sengaja KOSONG: 422 membuktikan gate
    # role terlewati tanpa benar-benar mengganti semester aktif server.
    Chk "TU -> POST semester/aktif (harus 422 = lolos gate, semester tidak berubah)" (Api POST "akademik/semester/aktif" @{} -Token $asTU.tok) 422
    Chk "Karyawan biasa -> POST semester/aktif (harus 403)" (Api POST "akademik/semester/aktif" @{} -Token $asBiasa.tok) 403

    # Yang TETAP milik peran mengajar, bukan TU. Dulu README menyatakan "satu-
    # satunya batas adalah akun istimewa" — dua baris ini membuktikan sebaliknya,
    # dan dokumen app tidak pernah menyebut keduanya.
    Chk "TU -> POST nilai (harus 403 — menilai tetap milik guru)" (Api POST "akademik/nilai" @{} -Token $asTU.tok) 403
    Chk "TU -> POST absensi/keluar (harus 403 — tetap milik guru wali)" (Api POST "akademik/absensi/keluar" @{} -Token $asTU.tok) 403
    Chk "TU -> DELETE absensi/keluar (harus 403 — membatalkan pun milik guru wali/Admin)" (Api DELETE "akademik/absensi/keluar/1" -Token $asTU.tok) 403

    # Guard anti-eskalasi
    $r = Api POST "register" @{ name = "X"; email = "esc.$tsAS@sekolah.test"; password = "Rahasia123"; confirm_password = "Rahasia123"; role = "Admin" } -Token $asTU.tok
    Chk "TU -> register role=Admin (harus 422)" $r 422

    $r = Api POST "karyawan" @{ email = "esc2.$tsAS@sekolah.test"; nip = "4$tsAS"; namaLengkap = "Esc $tsAS"; jabatan = "Staf"; isAdminSekolah = $true } -Token $asTU.tok
    if ($r.resCode -eq 201) {
        $script:CREATED['karyawan_as'] += $r.data.idKaryawan
        $cek = Api GET "karyawan`?idKaryawan=$($r.data.idKaryawan)"
        if (-not $cek.data.isAdminSekolah) { $script:PASS++; Write-Host "  [PASS] TU tidak dapat mengangkat Administrator Sekolah baru (flag diabaikan)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] TU BERHASIL mengangkat Administrator Sekolah — eskalasi hak!" -ForegroundColor Red }
    } else {
        Skip "TU angkat Administrator Sekolah" "pembuatan karyawan gagal ($($r.resCode))"
    }

    $u = Api GET "users`?role=Admin&per_page=5"
    $adminUid = @($u.data.data | Where-Object { $_.role -eq 'Admin' })[0].id
    if ($adminUid) {
        $r = Api DELETE "users/$adminUid" -Token $asTU.tok
        Chk "TU -> hapus akun Admin (harus 403)" $r 403
    }
    $r = Api DELETE "users/$($asTU.uid)" -Token $asTU.tok
    Chk "TU -> hapus akun sendiri (harus 403)" $r 403
} else {
    Skip "Administrator Sekolah" "gagal menyiapkan akun karyawan uji"
}

# ──────────────────────────────────────────────
#  PHASE 14.9 — Privasi: karyawan biasa vs Administrator Sekolah
#  Memakai kembali pasangan akun dari Phase 14.8: satu bertanda TU, satu biasa.
#  Pasangan itu justru inti tesnya — keduanya berrole "Karyawan", jadi apa pun
#  yang membedakan hasilnya membuktikan gate membaca penanda, bukan role.
# ──────────────────────────────────────────────
Section "Phase 14.9: Privasi karyawan biasa (nilai tertutup + PII tersaring)"

if ($asTU -and $asBiasa) {
    $qpP = "tahun_ajaran=$([uri]::EscapeDataString($tahun))&semester=$semester"
    $kelasUji = NullOr $kelasId 1
    $siswaUji = NullOr $siswaId 1

    # (a) Data akademik siswa tertutup untuk karyawan biasa, terbuka untuk TU.
    foreach ($ep in @(
        "akademik/nilai/kelas/$kelasUji",
        "akademik/nilai/ranking/kelas/$kelasUji",
        "akademik/raport/kelas/$kelasUji",
        "akademik/raport/siswa/$siswaUji",
        "akademik/nilai/siswa/$siswaUji",
        "akademik/absensi/rekap/harian/kelas/$kelasUji",
        "akademik/absensi/rekap/harian/siswa/$siswaUji",
        "akademik/absensi/rekap/pelajaran/siswa/$siswaUji",
        # Roster kelas = data siswa; dulu terbuka untuk semua role (temuan uji app 2026-10-24)
        "akademik/kelas/$kelasUji/siswa",
        "akademik/siswa/$siswaUji/kelas"
    )) {
        $r = Api GET "$ep`?$qpP" -Token $asBiasa.tok
        Chk "Karyawan biasa -> $ep (harus 403)" $r 403

        # Pembanding: Administrator Sekolah harus lolos gate role. Kodenya boleh
        # 404/422 kalau datanya kosong — yang tidak boleh adalah 403.
        $rT = Api GET "$ep`?$qpP" -Token $asTU.tok
        if ($rT.resCode -ne 403) { $script:PASS++; Write-Host "  [PASS] Adm. Sekolah -> $ep lolos gate (resCode=$($rT.resCode))" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Adm. Sekolah -> $ep ikut tertutup (403)" -ForegroundColor Red }
    }

    # 403 CheckRole tampil di layar app ("Tidak berhak", snackbar) → Bahasa Indonesia
    # (temuan uji app P10; dulu "You do not have permission to access this page.")
    $r = Api GET "siswa/all" -Token $asBiasa.tok
    Chk "Karyawan biasa -> siswa/all (harus 403)" $r 403
    if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch '^Anda tidak berhak') {
        $script:FAIL++; Write-Host "  [FAIL] pesan 403 CheckRole bukan Bahasa Indonesia: $($r.resMsg)" -ForegroundColor Red
    }

    # Yang TETAP boleh karyawan biasa: rekap absensi dirinya sendiri.
    $r = Api GET "akademik/absensi/rekap/pegawai/saya" -Token $asBiasa.tok
    Chk "Karyawan biasa -> rekap/pegawai/saya (tetap 200)" $r 200

    # (b) PII direktori pegawai tersaring untuk karyawan biasa, penuh untuk TU.
    if ($guruId) {
        $r = Api GET "guru`?idGuru=$guruId" -Token $asBiasa.tok
        Chk "Karyawan biasa -> /guru?idGuru=$guruId (harus 200)" $r 200; if ($script:LAST_CHK) {
            $d = $r.data
            $adaPublik = ($null -ne $d.namaLengkap)
            $tanpaPii  = ($null -eq $d.nik -and $null -eq $d.alamat -and $null -eq $d.telephone -and $null -eq $d.tanggalLahir -and $null -eq $d.email)
            if ($adaPublik -and $tanpaPii) { $script:PASS++; Write-Host "  [PASS] PII guru (termasuk email) tersaring untuk karyawan biasa" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] PII guru BOCOR ke karyawan biasa (email=$($d.email) nik=$($d.nik) alamat=$($d.alamat) telp=$($d.telephone) lahir=$($d.tanggalLahir))" -ForegroundColor Red }
        }

        $r = Api GET "guru`?idGuru=$guruId" -Token $asTU.tok
        Chk "Adm. Sekolah -> /guru?idGuru=$guruId (harus 200)" $r 200; if ($script:LAST_CHK) {
            # Field pribadi bisa saja kosong di data uji; yang dites adalah
            # KEBERADAAN key-nya, bukan isinya — proyeksi membuang key.
            $keys = $r.data.PSObject.Properties.Name
            if ($keys -contains 'alamat' -or $keys -contains 'nik') { $script:PASS++; Write-Host "  [PASS] Adm. Sekolah tetap menerima detail penuh" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] Adm. Sekolah ikut tersaring — key: $($keys -join ',')" -ForegroundColor Red }
        }
    } else {
        Skip "Penyaringan PII guru" "tidak ada guruId acuan"
    }

    $r = Api GET "karyawan`?idKaryawan=$($asTU.kid)" -Token $asBiasa.tok
    Chk "Karyawan biasa -> /karyawan?idKaryawan= (harus 200)" $r 200; if ($script:LAST_CHK) {
        $keys = $r.data.PSObject.Properties.Name
        if (($keys -notcontains 'alamat') -and ($keys -notcontains 'noTelp') -and ($keys -notcontains 'email')) { $script:PASS++; Write-Host "  [PASS] PII karyawan tersaring untuk karyawan biasa" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] PII karyawan BOCOR ke karyawan biasa — key: $($keys -join ',')" -ForegroundColor Red }
    }

    $r = Api GET "karyawan`?idKaryawan=$($asTU.kid)" -Token $asTU.tok
    Chk "Adm. Sekolah -> /karyawan?idKaryawan= (harus 200)" $r 200; if ($script:LAST_CHK) {
        $keys = $r.data.PSObject.Properties.Name
        if ($keys -contains 'alamat' -or $keys -contains 'noTelp') { $script:PASS++; Write-Host "  [PASS] Adm. Sekolah tetap menerima detail karyawan penuh" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Adm. Sekolah ikut tersaring — key: $($keys -join ',')" -ForegroundColor Red }
    }

    # Pengecualian: record DIRI SENDIRI tidak disaring, supaya layar Profil tetap
    # bisa menampilkan alamat & telepon pemiliknya. Pasangannya adalah tes di atas
    # (karyawan biasa -> record TU tersaring): sumber token sama, yang berbeda hanya
    # siapa pemilik record — itu yang membuktikan pencocokannya per-pemilik.
    $r = Api GET "karyawan`?idKaryawan=$($asBiasa.kid)" -Token $asBiasa.tok
    Chk "Karyawan biasa -> detail DIRINYA SENDIRI (harus 200)" $r 200; if ($script:LAST_CHK) {
        $keys = $r.data.PSObject.Properties.Name
        if ($keys -contains 'alamat' -or $keys -contains 'noTelp') { $script:PASS++; Write-Host "  [PASS] Detail diri sendiri TIDAK ikut tersaring" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Detail diri sendiri ikut tersaring — layar Profil akan kehilangan alamat/telepon; key: $($keys -join ',')" -ForegroundColor Red }
    }

    # Direktori guru/karyawan/kelas TETAP boleh dibuka karyawan biasa (info sekolah)
    foreach ($ep in @('guru/all', 'karyawan/all', 'class/all')) {
        $r = Api GET $ep -Token $asBiasa.tok
        Chk "Karyawan biasa -> GET /$ep (tetap 200, info sekolah)" $r 200
    }

    # Daftar pegawai untuk non-pengelola: identitas saja (keputusan 2026-12-12). `email` hanya
    # di baris MILIK SENDIRI — app mengenali "guru/karyawan saya" dari situ, jadi baris itu
    # wajib ada; email orang lain (dan kartuStatus) tidak boleh ikut.
    $emailGuruLogin = if ($rGuru.resCode -eq 200) { "$($rGuru.data.email)" } else { '' }
    foreach ($u in @(
        @{ siapa = 'karyawan biasa'; ep = 'karyawan/all'; tok = $asBiasa.tok; milik = $emailBiasa }
        @{ siapa = 'karyawan biasa'; ep = 'guru/all';     tok = $asBiasa.tok; milik = '' }
        @{ siapa = 'guru';           ep = 'guru/all';     tok = $guruTok;     milik = $emailGuruLogin }
        @{ siapa = 'guru';           ep = 'karyawan/all'; tok = $guruTok;     milik = '' }
        @{ siapa = 'siswa';          ep = 'guru/all';     tok = $siswaTok;    milik = '' }
    )) {
        if (-not $u.tok) { Skip "$($u.ep) tanpa email ($($u.siapa))" "token tidak tersedia"; continue }
        $r = Api GET "$($u.ep)`?per_page=200" -Token $u.tok
        $baris = @($r.data.data)
        if ($r.resCode -ne 200 -or $baris.Count -eq 0) { Skip "$($u.ep) tanpa email ($($u.siapa))" "resCode=$($r.resCode), $($baris.Count) baris"; continue }
        $emailTampak = @($baris | Where-Object { $_.PSObject.Properties.Name -contains 'email' } | ForEach-Object { "$($_.email)" })
        $harap = if ($u.milik) { @($u.milik) } else { @() }
        $kartu = @($baris | Where-Object { $_.PSObject.Properties.Name -contains 'kartuStatus' }).Count
        $adaIdentitas = ($baris[0].PSObject.Properties.Name -contains 'namaLengkap') -and ($baris[0].PSObject.Properties.Name -contains 'nip')
        if (($emailTampak -join '|') -eq ($harap -join '|') -and $kartu -eq 0 -and $adaIdentitas) {
            $script:PASS++; Write-Host "  [PASS] $($u.ep) untuk $($u.siapa): email $(if ($u.milik) { 'hanya di baris sendiri' } else { 'tidak ikut' }) ($($baris.Count) baris)" -ForegroundColor Green
        } else { $script:FAIL++; Write-Host "  [FAIL] $($u.ep) untuk $($u.siapa): email tampak [$($emailTampak -join ', ')], harap [$($harap -join ', ')], kartuStatus di $kartu baris, identitas=$adaIdentitas" -ForegroundColor Red }
    }

    # Email yang disembunyikan juga tak boleh jadi kunci cari (oracle: ada/tidaknya hasil
    # membocorkan email huruf demi huruf). Pengelola tetap bisa mencari lewat email.
    foreach ($o in @(
        @{ ep = 'guru/all';     email = "$(@((Api GET 'guru/all?per_page=1').data.data)[0].email)" }
        @{ ep = 'karyawan/all'; email = $emailTU }
    )) {
        if (-not $o.email) { Skip "$($o.ep) cari lewat email" "tidak ada email acuan"; continue }
        $q = [uri]::EscapeDataString($o.email)
        $nBiasa = (Api GET "$($o.ep)`?search=$q" -Token $asBiasa.tok).data.total
        $nTU    = (Api GET "$($o.ep)`?search=$q" -Token $asTU.tok).data.total
        if ($nBiasa -eq 0 -and $nTU -ge 1) { $script:PASS++; Write-Host "  [PASS] $($o.ep)?search=<email>: karyawan biasa 0 hasil, Adm. Sekolah $nTU" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] $($o.ep)?search=<email>: karyawan biasa $nBiasa (harap 0), Adm. Sekolah $nTU (harap >= 1)" -ForegroundColor Red }
    }

    # jadwal/siswa/{id}: pengelola + siswa pemiliknya (dulu semua role; keputusan 2026-12-12)
    Chk "Karyawan biasa -> jadwal/siswa/$siswaUji (harus 403)" (Api GET "akademik/jadwal/siswa/$siswaUji`?$qpP" -Token $asBiasa.tok) 403
    Chk "Adm. Sekolah -> jadwal/siswa/$siswaUji (harus 200)" (Api GET "akademik/jadwal/siswa/$siswaUji`?$qpP" -Token $asTU.tok) 200
    if ($guruTok) { Chk "Guru -> jadwal/siswa/$siswaUji (harus 403)" (Api GET "akademik/jadwal/siswa/$siswaUji`?$qpP" -Token $guruTok) 403 }
    if ($siswaTok) {
        $idSayaJ = (Api GET "siswa/saya" -Token $siswaTok).data.idSiswa
        Chk "Siswa -> jadwal/siswa miliknya #$idSayaJ (harus 200)" (Api GET "akademik/jadwal/siswa/$idSayaJ`?$qpP" -Token $siswaTok) 200
        $r = Api GET "akademik/jadwal/siswa/$([int]$idSayaJ + 1)`?$qpP" -Token $siswaTok
        Chk "Siswa -> jadwal/siswa orang lain (harus 403)" $r 403
        if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch '^Anda tidak berhak') { $script:FAIL++; Write-Host "  [FAIL] pesan 403 jadwal siswa: $($r.resMsg)" -ForegroundColor Red }
    } else { Skip "Siswa -> jadwal/siswa" "akun siswa test tidak tersedia" }
    $r = Api GET "karyawan/all`?per_page=5" -Token $asTU.tok
    if ($r.resCode -eq 200 -and @($r.data.data).Count -gt 0) {
        $kunci = @($r.data.data)[0].PSObject.Properties.Name
        if ($kunci -contains 'kartuStatus') { $script:PASS++; Write-Host "  [PASS] karyawan/all untuk Adm. Sekolah tetap penuh (kartuStatus ada)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] karyawan/all untuk Adm. Sekolah ikut tersaring — Kelola Kartu butuh kartuStatus" -ForegroundColor Red }
    } else { Skip "karyawan/all penuh (Adm. Sekolah)" "resCode=$($r.resCode)" }

    # (c) Direktori siswa ditutup total untuk karyawan biasa
    $r = Api GET "siswa/all" -Token $asBiasa.tok
    Chk "Karyawan biasa -> GET /siswa/all (harus 403)" $r 403
    $r = Api GET "siswa`?idSiswa=$siswaUji" -Token $asBiasa.tok
    Chk "Karyawan biasa -> GET /siswa?idSiswa= (harus 403)" $r 403
    $r = Api GET "siswa/all" -Token $asTU.tok
    Chk "Adm. Sekolah -> GET /siswa/all (harus 200)" $r 200

    # Kebalikannya: Siswa tak boleh membuka direktori pegawai. Dulu karyawan/all & /nama
    # tanpa check.role -> Siswa menerima email/NIP/status kartu seluruh pegawai.
    $tokS = if ($siswaTok) { $siswaTok } else { $siswaTestToken }
    if ($tokS) {
        foreach ($ep in @('karyawan/all', 'karyawan/nama')) {
            Chk "Siswa -> GET /$ep (harus 403)" (Api GET $ep -Token $tokS) 403
        }
    } else { Skip "Siswa -> karyawan/all & /nama" "token siswa tidak tersedia" }
} else {
    Skip "Privasi karyawan biasa" "pasangan akun karyawan Phase 14.8 tidak tersedia"
}

# Daftar siswa untuk viewer Siswa: terbuka tapi tanpa PII
if ($siswaTok) {
    $r = Api GET "siswa/all`?per_page=5" -Token $siswaTok
    Chk "Siswa -> GET /siswa/all (direktori publik, harus 200)" $r 200; if ($script:LAST_CHK) {
        $baris = @($r.data.data)[0]
        if ($null -eq $baris) {
            Skip "Penyaringan daftar siswa" "daftar kosong"
        } else {
            $keys = $baris.PSObject.Properties.Name
            $bocor = @('nisn', 'tanggalLahir', 'tempatLahir', 'tanggalMasuk') | Where-Object { $keys -contains $_ }
            if (-not $bocor -and ($keys -contains 'namaLengkap')) {
                $script:PASS++; Write-Host "  [PASS] /siswa/all untuk Siswa hanya info publik — key: $($keys -join ',')" -ForegroundColor Green
            } else {
                $script:FAIL++; Write-Host "  [FAIL] /siswa/all bocor ke Siswa — field terlarang: $($bocor -join ',')" -ForegroundColor Red
            }
        }
        # Meta paginasi wajib tetap ada agar klien tidak perlu parser berbeda per role
        if ($null -ne $r.data.current_page -and $null -ne $r.data.total) { $script:PASS++; Write-Host "  [PASS] meta paginasi dipertahankan setelah penyaringan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] meta paginasi hilang setelah penyaringan" -ForegroundColor Red }
    }

    # Oracle pencarian: membuang kolom nisn dari respons TIDAK cukup. Selama NISN
    # masih dipakai sebagai kunci cari, jumlah baris yang cocok membocorkan NISN
    # itu sendiri digit demi digit — dan pernah terbukti demikian.
    $idSayaS = (Api GET "siswa/saya" -Token $siswaTok).data.idSiswa
    $lainS   = @((Api GET "siswa/all`?per_page=50").data.data | Where-Object { $_.idSiswa -ne $idSayaS -and $_.nisn })[0]
    if ($lainS) {
        $r = Api GET "siswa/all`?search=$($lainS.nisn)" -Token $siswaTok
        Chk "Siswa -> cari NISN siswa lain (harus 200)" $r 200; if ($script:LAST_CHK) {
            if (@($r.data.data).Count -eq 0) { $script:PASS++; Write-Host "  [PASS] NISN tidak dipakai sebagai kunci cari untuk viewer Siswa" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] Oracle NISN terbuka — pencarian NISN membalas $(@($r.data.data).Count) baris meski field nisn disaring" -ForegroundColor Red }
        }

        # Klien tidak boleh bisa membalikkan aturan dengan menitipkan flag sendiri
        $r = Api GET "siswa/all`?search=$($lainS.nisn)&search_publik=0" -Token $siswaTok
        if (@($r.data.data).Count -eq 0) { $script:PASS++; Write-Host "  [PASS] search_publik dari klien diabaikan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Klien dapat mematikan penyaringan pencarian lewat search_publik=0" -ForegroundColor Red }

        # Jangan sampai penutupan oracle ikut mematikan pencarian nama
        $namaDepan = (("$($lainS.namaLengkap)" -split ' ')[0])
        $r = Api GET "siswa/all`?search=$namaDepan" -Token $siswaTok
        if (@($r.data.data).Count -ge 1) { $script:PASS++; Write-Host "  [PASS] Pencarian nama tetap berfungsi untuk Siswa" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Pencarian nama ikut mati untuk Siswa" -ForegroundColor Red }

        # Pengelola & guru tidak boleh ikut kehilangan pencarian NISN
        $r = Api GET "siswa/all`?search=$($lainS.nisn)"
        if (@($r.data.data).Count -ge 1) { $script:PASS++; Write-Host "  [PASS] Admin tetap dapat mencari lewat NISN" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Pencarian NISN ikut mati untuk Admin" -ForegroundColor Red }
    } else {
        Skip "Oracle pencarian NISN" "tidak ada siswa lain ber-NISN sebagai pembanding"
    }
} else {
    Skip "Direktori siswa untuk viewer Siswa" "akun siswa test tidak tersedia"
}

# Guru tetap menerima detail siswa PENUH (butuh kontak orang tua)
if ($guruTok -and $siswaId) {
    $r = Api GET "siswa`?idSiswa=$siswaId" -Token $guruTok
    Chk "Guru -> /siswa?idSiswa=$siswaId (harus 200 penuh)" $r 200; if ($script:LAST_CHK) {
        $keys = $r.data.PSObject.Properties.Name
        if ($keys -contains 'alamat' -or $keys -contains 'nisn') { $script:PASS++; Write-Host "  [PASS] Guru tetap menerima detail siswa penuh" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Detail siswa untuk Guru ikut tersaring — key: $($keys -join ',')" -ForegroundColor Red }
    }
}

# ──────────────────────────────────────────────
#  PHASE 14.10 — Paginasi opsional endpoint riwayat
#  Kontraknya dua arah: tanpa param harus tetap array datar (klien lama tidak
#  boleh rusak), dengan param harus envelope yang sama dengan /guru/all.
# ──────────────────────────────────────────────
Section "Phase 14.10: Paginasi Riwayat"

$riwayatEps = @(
    "akademik/siswa/$(NullOr $siswaId 1)/kelas/riwayat",
    "akademik/kelas/$(NullOr $kelasId 1)/siswa/riwayat",
    "akademik/guru/$(NullOr $guruId 1)/mapel/riwayat",
    "akademik/mapel/$(NullOr $mapelId 1)/guru/riwayat"
)

foreach ($ep in $riwayatEps) {
    # Tanpa param: perilaku lama (array datar)
    $r = Api GET $ep
    Chk "GET /$ep tanpa paginasi (harus 200)" $r 200; if ($script:LAST_CHK) {
        $datar = ($r.data -is [array]) -or ($null -eq $r.data)
        if ($datar) { $script:PASS++; Write-Host "  [PASS] tanpa param -> array datar (kompatibel klien lama)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] tanpa param sudah berubah jadi envelope — klien lama rusak" -ForegroundColor Red }
    }

    # Dengan param: envelope paginasi
    $r = Api GET "$ep`?per_page=2&page=1"
    Chk "GET /$ep`?per_page=2 (harus 200)" $r 200; if ($script:LAST_CHK) {
        $d = $r.data
        $metaLengkap = ($null -ne $d.current_page) -and ($null -ne $d.last_page) `
                       -and ($null -ne $d.per_page) -and ($null -ne $d.total) -and ($d.data -is [array])
        if ($metaLengkap -and $d.per_page -eq 2 -and @($d.data).Count -le 2) {
            $script:PASS++; Write-Host "  [PASS] envelope paginasi lengkap (per_page=$($d.per_page) total=$($d.total) baris=$(@($d.data).Count))" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] envelope paginasi tidak sesuai (per_page=$($d.per_page) total=$($d.total) tipe data=$($d.data.GetType().Name))" -ForegroundColor Red
        }
    }
}

# per_page di luar batas ditolak, bukan diam-diam dipaksa
$r = Api GET "$($riwayatEps[0])`?per_page=5000"
Chk "GET riwayat per_page=5000 (di atas batas, harus 422)" $r 422
$r = Api GET "$($riwayatEps[0])`?per_page=0"
Chk "GET riwayat per_page=0 (harus 422)" $r 422

# ── Batas per_page seragam 200 di SELURUH endpoint berpaginasi ──
# Tanpa batas, satu request `per_page=100000` memaksa query tak terbatas. Di
# /users bahkan lebih buruk: `per_page=abc` dan `per_page=-5` dulu melempar 500
# karena nilainya masuk langsung ke paginate() tanpa diperiksa.
foreach ($ep in @('siswa/all', 'guru/all', 'karyawan/all', 'class/all', 'mapel/all', 'users')) {
    $r = Api GET "$ep`?per_page=100000"
    Chk "GET /$ep per_page=100000 (di atas batas 200, harus 422)" $r 422

    $r = Api GET "$ep`?per_page=200"
    Chk "GET /$ep per_page=200 (tepat di batas, harus 200)" $r 200
}
# Input non-numerik & negatif harus 422, bukan 500
foreach ($v in @('abc', '-5')) {
    $r = Api GET "users`?per_page=$v"
    Chk "GET /users per_page=$v (harus 422, bukan 500)" $r 422
}

# Gate role riwayat tidak ikut longgar gara-gara paginasi
if ($asBiasa) {
    $r = Api GET "$($riwayatEps[0])`?per_page=2" -Token $asBiasa.tok
    Chk "Karyawan biasa -> riwayat berpaginasi (harus tetap 403)" $r 403
}

# ── Respons 500 tidak boleh membocorkan detail internal ──
# Pernah terjadi: pesan exception mentah diteruskan apa adanya, sehingga klien
# menerima SQL utuh, nama database, host+port, bahkan hash password bcrypt dari
# statement INSERT yang gagal. Dipicu di sini dengan email karyawan yang sudah
# terpakai — pelanggaran unique constraint, tidak membuat data apa pun.
# Email yang sudah dipakai akun lain harus ditolak 422 SEBELUM apa pun ditulis.
# Dulu Gateway membuat record domain lebih dulu, baru akun user — kalau emailnya
# bentrok, record domainnya terlanjur tersimpan tanpa akun login (tidak ada
# transaksi lintas-service) dan pemanggil hanya menerima 500.
$sebelum = (Api GET "karyawan/all`?per_page=1").data.total
$r = Api POST "karyawan" @{
    email = "akuntest.karyawan@example.com"; nip = "8000002"
    namaLengkap = "Pemicu Email Ganda"; jabatan = "Satpam"
}
Chk "POST /karyawan email sudah dipakai (harus 422, bukan 500)" $r 422
$sesudah = (Api GET "karyawan/all`?per_page=1").data.total
if ($sesudah -eq $sebelum) { $script:PASS++; Write-Host "  [PASS] Tidak ada record yatim tertinggal (total karyawan tetap $sebelum)" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] Record yatim tertinggal: total karyawan $sebelum -> $sesudah" -ForegroundColor Red }

# Duplikat NIP juga harus 422, bukan 500 dari driver DB.
# NIP-nya diambil dari karyawan yang BENAR-BENAR ada. Versi sebelumnya memakai
# NIP dari POST di atas — padahal POST itu ditolak 422 oleh guard email, jadi
# NIP-nya tidak pernah terpakai dan tes ini malah sukses 201 sambil meninggalkan
# record nyasar.
$nipAda = @((Api GET "karyawan/all`?per_page=1").data.data)[0].nip
if ($nipAda) {
    $r = Api POST "karyawan" @{
        email = "pemicu.nip.$TS@example.com"; nip = "$nipAda"
        namaLengkap = "Pemicu NIP Ganda"; jabatan = "Satpam"
    }
    Chk "POST /karyawan NIP duplikat (harus 422, bukan 500)" $r 422
    if ($r.resCode -eq 201) {
        # Jangan tinggalkan sampah kalau ternyata lolos
        $script:CREATED['karyawan_as'] = @($script:CREATED['karyawan_as']) + $r.data.idKaryawan
    }
} else {
    Skip "POST /karyawan NIP duplikat" "tidak ada karyawan sebagai acuan NIP"
}

# -- Panjang & duplikat: input yang melebihi kolom harus 422, bukan 500 --
# Temuan uji app 2026-10-24: NIP PNS 18 digit -> 500, karena kolom gurus.nip 16 dan
# validasinya `numeric` tanpa batas. Pola yang sama ada di hampir semua field teks
# Guru/Siswa/Karyawan, plus NIK/NIP/NISN milik record lain lewat UPDATE (duplicate key).
# Identitas memakai yyMMddHHmmss: record uji yang dihapus tetap memegang NIK/NIP-nya,
# jadi stempel jam saja bisa bertabrakan dengan sisa uji hari lain.
$uidPj = Get-Date -Format 'yyMMddHHmmss'
$imgPj = Join-Path ([System.IO.Path]::GetTempPath()) "uji-panjang-$uidPj.jpg"
New-JpegExif6 $imgPj 600
$guruPj = @{
    email = "pj.$uidPj@example.com"; nik = "31$uidPj"; nip = "198001$uidPj"; namaLengkap = "Uji NIP $TS"
    telephone = '081234567890'; jenisKelamin = 'Laki-Laki'; tempatLahir = 'Tanjung'; tanggalLahir = '1990-01-01'
    alamat = 'Jl. Uji'; statusKepegawaian = 'PNS'; tanggalMasuk = '2020-01-01'; jabatan = 'Guru'
    pendidikanTerakhir = 'S1'; jurusan = 'Matematika'; universitas = 'Univ Uji'; tahunLulus = '2012'
}
$r = Api-Upload "guru" $guruPj $imgPj -FileMime 'image/jpeg'
Chk "POST /guru NIP 18 digit (NIP PNS, harus 201)" $r 201
if ($script:LAST_CHK -and $r.data.idGuru) { Api DELETE "guru/$($r.data.idGuru)" | Out-Null }

# Tiap kasus hanya SATU field yang salah, dan identitasnya sendiri — supaya tidak
# "tertolak duluan" karena duplikat. Pesan 422 wajib menyebut field-nya: tanpa itu tes
# bisa lulus walau penolakannya karena alasan lain.
$siswaPj = @{
    email = "ps.$uidPj@example.com"; nisn = "35$uidPj"; namaLengkap = "Uji NISN $TS"; telephone = '081234567890'
    jenisKelamin = 'Laki-Laki'; tempatLahir = 'Tanjung'; tanggalLahir = '2010-01-01'; tanggalMasuk = '2024-07-01'
    alamat = 'Jl. Uji'; namaIbu = 'Ibu Uji'
}
$kasusPj = @(
    @{ n = 'POST /guru nik 17 digit';             u = 'guru';     f = $guruPj;  k = 'nik';         v = ('1' * 17); pola = 'nik' }
    @{ n = 'POST /guru namaLengkap 80 huruf';     u = 'guru';     f = $guruPj;  k = 'namaLengkap'; v = ('A' * 80); pola = 'nama lengkap' }
    @{ n = 'POST /siswa nisn 17 digit';           u = 'siswa';    f = $siswaPj; k = 'nisn';        v = ('2' * 17); pola = 'nisn' }
    @{ n = 'POST /siswa namaIbu 80 huruf';        u = 'siswa';    f = $siswaPj; k = 'namaIbu';     v = ('A' * 80); pola = 'nama ibu' }
)
$i = 0
foreach ($c in $kasusPj) {
    $i++; $f = $c.f.Clone()
    foreach ($id in 'nik', 'nip', 'nisn') { if ($f.ContainsKey($id)) { $f[$id] = "4$i$uidPj" } }
    $f['email'] = "pj$i.$uidPj@example.com"; $f[$c.k] = $c.v
    $r = Api-Upload $c.u $f $imgPj -FileMime 'image/jpeg'
    Chk "$($c.n) (harus 422, bukan 500)" $r 422
    if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch $c.pola) { $script:FAIL++; Write-Host "  [FAIL] 422 tapi bukan karena $($c.k): $($r.resMsg)" -ForegroundColor Red }
}
$r = Api POST "karyawan" @{ email = "pk.$uidPj@example.com"; nip = "36$uidPj"; namaLengkap = ('A' * 80); jabatan = 'Satpam' }
Chk "POST /karyawan namaLengkap 80 huruf (harus 422, bukan 500)" $r 422
Remove-Item $imgPj -ErrorAction SilentlyContinue

# Update dengan nomor identitas milik record LAIN: dulu tanpa cek unik -> 500 duplicate key.
foreach ($d in @(
    @{ modul = 'guru';     idKey = 'idGuru';     nomor = 'nip' }
    @{ modul = 'siswa';    idKey = 'idSiswa';    nomor = 'nisn' }
    @{ modul = 'karyawan'; idKey = 'idKaryawan'; nomor = 'nip' }
)) {
    $dua = @((Api GET "$($d.modul)/all`?per_page=2").data.data)
    if ($dua.Count -ge 2 -and $dua[1].($d.nomor)) {
        $r = Api POST "$($d.modul)/update" @{ $d.idKey = $dua[0].($d.idKey); $d.nomor = "$($dua[1].($d.nomor))" }
        Chk "POST /$($d.modul)/update $($d.nomor) milik record lain (harus 422, bukan 500)" $r 422
        # Pesan validasi Bahasa Indonesia + nama field manusiawi (permintaan app 2026-10-25)
        if ($script:LAST_CHK -and "$($r.resMsg)" -cnotmatch "^$($d.nomor.ToUpper()) sudah dipakai data lain") {
            $script:FAIL++; Write-Host "  [FAIL] pesan duplikat '$($r.resMsg)' (harap '$($d.nomor.ToUpper()) sudah dipakai data lain.')" -ForegroundColor Red
        }
    } else { Skip "POST /$($d.modul)/update $($d.nomor) duplikat" "butuh minimal 2 record" }
}

# Tanggal bukan TTTT-BB-HH: dulu `date` meloloskan "31-12-2010" lalu MySQL menolaknya
# -> 500. Kini date_format:Y-m-d -> 422 dengan pola yang bisa dibaca admin.
$sx = @((Api GET "siswa/all`?per_page=1").data.data)[0]
if ($sx) {
    $r = Api POST "siswa/update" @{ idSiswa = $sx.idSiswa; tanggalLahir = '31-12-2010' }
    Chk "POST /siswa/update tanggalLahir 31-12-2010 (harus 422, bukan 500)" $r 422
    if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch 'TTTT-BB-HH') {
        $script:FAIL++; Write-Host "  [FAIL] pesan format tanggal tidak menyebut pola: $($r.resMsg)" -ForegroundColor Red
    }
} else { Skip "POST /siswa/update tanggal format salah" "tidak ada siswa" }

# -- Tidak ada respons error yang boleh membocorkan detail internal --
# Diuji sebagai SIFAT, bukan lewat satu bug tertentu: bug pemicunya sudah
# diperbaiki, tapi jalur kebocorannya (pesan exception mentah di resMsg / data /
# render bawaan Laravel) harus tetap tertutup untuk error apa pun di masa depan.
$penanda = @('SQLSTATE', 'insert into', 'select * from', 'Database:', 'Connection:',
             '$2y$', 'vendor\laravel', 'C:\Users', '"trace"', '"exception"')
$pemicu = @(
    @{ m = 'GET';  p = "rute-tidak-ada-$TS" }
    @{ m = 'GET';  p = "login" }
    @{ m = 'POST'; p = "user" }
    @{ m = 'GET';  p = "users/abc" }
    @{ m = 'GET';  p = "siswa`?idSiswa=99999" }
    @{ m = 'POST'; p = "karyawan" }
    @{ m = 'GET';  p = "akademik/nilai/kelas/99999`?tahun_ajaran=$tahun&semester=$semester" }
)
$bocorTotal = @()
foreach ($t in $pemicu) {
    $resp = Api $t.m $t.p
    $teks = "$($resp.resMsg) $($resp.data | ConvertTo-Json -Depth 4 -Compress)"
    $hit  = @($penanda | Where-Object { $teks -like "*$_*" })
    if ($hit.Count -gt 0) { $bocorTotal += "$($t.m) /$($t.p) -> $($hit -join ',')" }
}
if ($bocorTotal.Count -eq 0) {
    $script:PASS++; Write-Host "  [PASS] $($pemicu.Count) respons error diperiksa - tidak ada SQL/path/stack trace bocor" -ForegroundColor Green
} else {
    $script:FAIL++; Write-Host "  [FAIL] Detail internal bocor di: $($bocorTotal -join ' | ')" -ForegroundColor Red
}

# -- Input rusak (array / terlalu panjang / id non-angka) harus 4xx, BUKAN 500 --
# Review kode 2026-11-01: 15 jalur seperti ini dibalas 500 — `exists` meloloskan array lalu
# find(array) meledak, pesan kustom meng-interpolasi "{$request->id}", after_or_equal ke
# field berupa array, (string)/(int) pada input mentah ((int) array = 1: `subjek_id:[5]`
# sempat membuka jendela PIN pegawai #1). Diuji sebagai SIFAT: tiap kasus cukup bukan 5xx.
# Body sengaja tidak valid -> tak ada data yang terbuat.
$panjang = 'A' * 300
$rusak = @(
    ,@('POST',  'register', @{ name = @('x'); email = "rusak.$TS@example.com"; password = 'Rahasia123'; confirm_password = 'Rahasia123'; role = 'Guru' })
    ,@('POST',  'register', @{ name = $panjang; email = "rusak2.$TS@example.com"; password = 'Rahasia123'; confirm_password = 'Rahasia123'; role = 'Guru' })
    ,@('POST',  'password', @{ current_password = @('x'); new_password = 'Rahasia124'; confirm_password = 'Rahasia124' })
    ,@('POST',  'mapel/update', @{ idPelajaran = @(1); keterangan = 'y' })
    ,@('POST',  'class/update', @{ idKelas = @(1); limitSiswa = 30 })
    ,@('POST',  'guru/update', @{ idGuru = @(1); nik = '123' })
    ,@('POST',  'siswa/update', @{ idSiswa = @(1); nisn = '123' })
    ,@('POST',  'karyawan/update', @{ idKaryawan = @(1); nip = '123' })
    ,@('POST',  'siswa/kartu/terbitkan', @{ idSiswa = @(1) })
    ,@('POST',  'guru/kartu/terbitkan', @{ idGuru = @(1) })
    ,@('POST',  'absensi/pin/buka', @{ subjek_tipe = 'guru'; subjek_id = @(5) })
    ,@('POST',  'akademik/acara', @{ judul = 'x'; kategori = 'lainnya'; tanggal_mulai = @('2026-11-01'); tanggal_selesai = '2026-11-02' })
    ,@('POST',  'akademik/periode', @{ nama = 'x'; tahun_ajaran = '2099/2100'; semester = 1; jenis = 'ujian'; berlaku_dari = @('2026-11-01'); berlaku_sampai = '2026-11-02' })
    ,@('POST',  'akademik/jam', @{ ke = 9; jam_mulai = @('07:00'); jam_selesai = '07:45' })
    ,@('GET',   'guru?idGuru[]=1', $null)
    ,@('GET',   'siswa?idSiswa[]=1', $null)
    ,@('GET',   'karyawan?idKaryawan[]=1', $null)
    ,@('GET',   'class?idKelas[]=1', $null)
    ,@('GET',   'mapel?idPelajaran[]=1', $null)
    ,@('GET',   'akademik/acara?dari[]=2026-10-01&sampai=2026-10-31', $null)
    ,@('GET',   'akademik/nilai/ranking/angkatan/export?tingkat=1&format[]=csv', $null)
    ,@('GET',   'akademik/nilai/ranking/angkatan?tingkat=1&detail[]=1', $null)
    ,@('GET',   'kartu/qr?data[]=x', $null)
    ,@('GET',   'akademik/kelas/abc/siswa', $null)
    ,@('GET',   'users/abc', $null)
)
$limaRatus = @()
foreach ($c in $rusak) {
    $r = if ($c[2]) { Api $c[0] $c[1] $c[2] } else { Api $c[0] $c[1] }
    if ($r.resCode -ge 500 -or $r.resCode -eq 0) { $limaRatus += "$($c[0]) /$($c[1]) -> $($r.resCode)" }
    # Bukan error: PIN tak boleh terbuka untuk pegawai lain lewat (int)[5] = 1
    if ($c[1] -eq 'absensi/pin/buka' -and $r.resCode -eq 201) { $limaRatus += "pin/buka subjek_id:[5] -> 201 (dibuka untuk pegawai #1!)" }
}
if ($limaRatus.Count -eq 0) { $script:PASS++; Write-Host "  [PASS] $($rusak.Count) input rusak dibalas 4xx, tak satu pun 500" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] input rusak masih 500/salah: $($limaRatus -join ' | ')" -ForegroundColor Red }

# -- Batas dimensi foto: decompression bomb --
# `max:2048` membatasi ukuran BERKAS, bukan ukuran GAMBAR. PNG warna solid
# 20000x20000 px terkompresi jadi ratusan KB, lolos batas 2 MB, lalu GD harus
# men-decode-nya (1,6 GB) sebelum coverDown() sempat mengecilkan -> PHP mati
# kehabisan memori dan worker Apache ikut tumbang.
$imgDir = [System.IO.Path]::GetTempPath()
$imgBig = Join-Path $imgDir "uji-dimensi-besar-$TS.png"
$imgKecil = Join-Path $imgDir "uji-dimensi-kecil-$TS.png"
New-PngHeaderOnly $imgBig 7000 7000
New-PngHeaderOnly $imgKecil 100 100

$fieldSiswa = @{
    email = "dim.$TS@example.com"; nisn = "77$TS"; namaLengkap = "Uji Dimensi $TS"
    telephone = "0811$TS"; jenisKelamin = "Laki-Laki"; tempatLahir = "Tanjung"
    tanggalLahir = "2010-01-01"; tanggalMasuk = "2024-07-01"; alamat = "Jl. Uji"; namaIbu = "Ibu Uji"
}
foreach ($kasus in @(
    @{ f = $imgBig;   label = "7000x7000 (di atas max 6000)" }
    @{ f = $imgKecil; label = "100x100 (di bawah min 360x480)" }
)) {
    $r = Api-Upload "siswa" $fieldSiswa $kasus.f
    Chk "POST /siswa foto $($kasus.label) (harus 422)" $r 422
    if ($script:LAST_CHK) {
        # Wajib dipastikan ALASANNYA dimensi. Berkas rusak juga membalas 422
        # ("must be an image"), jadi tanpa pemeriksaan ini tes bisa lulus
        # meski aturan max_*/min_* dihapus sama sekali.
        if ("$($r.resMsg)" -match 'dimension|dimensi') {
            $script:PASS++; Write-Host "  [PASS] ditolak KARENA dimensi: $($r.resMsg)" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] 422 tapi bukan soal dimensi: $($r.resMsg)" -ForegroundColor Red
        }
    }
}
Remove-Item $imgBig, $imgKecil -ErrorAction SilentlyContinue

# -- Foto ASLI benar-benar diproses sampai tersimpan --
# Tes dimensi di atas memakai PNG header-saja yang ditolak SEBELUM decode, jadi tidak
# ada foto yang pernah lewat pipeline-nya. Tiga kerusakan nyata lolos karenanya:
#  - upload_tmp_dir di folder yang tak bisa di-list (C:\Windows\Temp): realpath()
#    berkas upload = false, Passport membuka path "" -> SEMUA upload 500
#  - multipart Gateway mengirim isAdminSekolah=false sebagai "" -> POST /karyawan
#    berfoto selalu 422
#  - auto-orient memutar 6000x6000 dalam resolusi penuh (~568 MB) -> lewat memory_limit
# Maka ukurannya sengaja batas validasi (6000x6000) dan ber-EXIF orientasi 6.
$imgExif = Join-Path $imgDir "uji-exif6-$TS.jpg"
New-JpegExif6 $imgExif 6000
$r = Api-Upload "karyawan" @{ email = "foto.$TS@example.com"; nip = "78$TS"; namaLengkap = "Uji Foto $TS"; jabatan = "Satpam" } $imgExif -FileMime 'image/jpeg'
Chk "POST /karyawan + foto asli 6000x6000 EXIF-6 (harus 201)" $r 201
if ($script:LAST_CHK) {
    $kidFoto = $r.data.idKaryawan
    $script:CREATED['karyawan_as'] = @($script:CREATED['karyawan_as']) + $kidFoto
    $webp = Join-Path $imgDir "uji-exif6-$TS.webp"
    $info = $null
    try {
        Invoke-WebRequest -Uri "$($CFG.BaseUrl)/karyawan/foto/$kidFoto" -UseBasicParsing -OutFile $webp `
            -Headers @{ Accept = 'application/json'; Authorization = "Bearer $script:TOKEN" } -TimeoutSec $CFG.Timeout
        $info = Get-WebpInfo $webp
    } catch {}
    if ($info -and $info.W -eq 360 -and $info.H -eq 480 -and $info.Atas -gt 200 -and $info.Bawah -lt 50) {
        $script:PASS++; Write-Host "  [PASS] foto tersimpan 360x480 dan tegak (atas=$($info.Atas) bawah=$($info.Bawah))" -ForegroundColor Green
    } else {
        $hasil = if ($info) { "$($info.W)x$($info.H) atas=$($info.Atas) bawah=$($info.Bawah)" } else { 'tidak bisa diambil/didecode' }
        $script:FAIL++; Write-Host "  [FAIL] foto hasil $hasil -- harus 360x480, atas terang, bawah gelap" -ForegroundColor Red
    }
    Remove-Item $webp -ErrorAction SilentlyContinue
}
Remove-Item $imgExif -ErrorAction SilentlyContinue

# -- Berkas melewati batas PHP: harus 4xx ber-JSON, bukan 500 --
# 3 MB > upload_max_filesize: PHP menolak berkasnya, lalu Passport (auth:api) membuka
# path kosong saat membaca token -> 500. 9 MB > post_max_size: status 413 dibuang
# fallback handler, dan peringatan startup PHP tercetak sebagai HTML di depan JSON.
# Yang 3 MB = JPEG SUNGGUHAN + pengisi di belakangnya: php.ini tiap server berbeda (batasnya
# di sini pernah 2M, kini 50M), jadi berkas bisa lolos PHP dan sampai ke validasi service
# (max:2048). Byte acak akan ditolak lebih dulu sebagai "bukan gambar" -> tak menguji ukuran.
$rndUji = [Random]::new(7)
$besar3 = Join-Path $imgDir "uji-3mb-$TS.jpg"; New-JpegExif6 $besar3 600
$jpgAsli = [IO.File]::ReadAllBytes($besar3); $buf = New-Object byte[] (3MB); [Array]::Copy($jpgAsli, $buf, $jpgAsli.Length); [IO.File]::WriteAllBytes($besar3, $buf)
$besar9 = Join-Path $imgDir "uji-9mb-$TS.jpg"; $buf = New-Object byte[] (9MB); $rndUji.NextBytes($buf); [IO.File]::WriteAllBytes($besar9, $buf)
$r = Api-Upload "siswa" $fieldSiswa $besar3 -FileMime 'image/jpeg'
Chk "POST /siswa foto 3 MB (harus 422, bukan 500)" $r 422
if ($script:LAST_CHK -and "$($r.resMsg)" -notmatch 'batas|maks|max') {
    $script:FAIL++; Write-Host "  [FAIL] 422 tapi pesannya tidak menyebut batas ukuran: $($r.resMsg)" -ForegroundColor Red
}
$r = Api-Upload "siswa" $fieldSiswa $besar9 -FileMime 'image/jpeg'
# 413 (post_max_size) atau 422 (bila batas PHP dinaikkan) sama-sama benar; yang
# dilarang 500 dan body non-JSON (resCode 0 = respons tak bisa di-parse).
if ($r.resCode -in 413, 422) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] POST /siswa foto 9 MB ditolak ber-JSON: $($r.resMsg)" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /siswa foto 9 MB (harus 413/422 ber-JSON) -- $($r.resMsg)" -ForegroundColor Red }
Remove-Item $besar3, $besar9 -ErrorAction SilentlyContinue

# ──────────────────────────────────────────────
#  PHASE 15 — CROSS-SERVICE VALIDATION
# ──────────────────────────────────────────────
Section "Phase 15: Cross-Service Validation"

if ($validKelasId) {
    $r = Api POST "akademik/kelas/assign" @{
        siswa_id = 99999; kelas_id = $validKelasId; tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "Assign siswa_id=99999 → SiswaService 404" $r 404
}

if ($pengampuGuruId -and $pengampuMapelId) {
    $r = Api POST "akademik/pengampu" @{
        guru_id = 99999; mapel_id = $pengampuMapelId; kelas_id = $validKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "Assign pengampu guru_id=99999 → GuruService 404" $r 404

    $r = Api POST "akademik/pengampu" @{
        guru_id = $pengampuGuruId; mapel_id = 99999; kelas_id = $validKelasId
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "Assign pengampu mapel_id=99999 → MapelService 404" $r 404

    $r = Api POST "akademik/pengampu" @{
        guru_id = $pengampuGuruId; mapel_id = $pengampuMapelId; kelas_id = 99999
        tahun_ajaran = $tahun; semester = [int]$semester
    }
    Chk "Assign pengampu kelas_id=99999 → ClassService 404" $r 404
}

# GET pada ID yang tidak ada
$r = Api GET "class`?idKelas=99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /class?idKelas=99999 → tidak ditemukan" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /class?idKelas=99999 seharusnya 404/422" -ForegroundColor Red }

$r = Api GET "guru`?idGuru=99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /guru?idGuru=99999 → tidak ditemukan" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /guru?idGuru=99999 seharusnya 404/422" -ForegroundColor Red }

$r = Api GET "mapel`?idPelajaran=99999"
$ok = ($r.resCode -eq 404 -or $r.resCode -eq 422)
if ($ok) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] GET /mapel?idPelajaran=99999 → tidak ditemukan" -ForegroundColor Green }
else     { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] GET /mapel?idPelajaran=99999 seharusnya 404/422" -ForegroundColor Red }

# ──────────────────────────────────────────────
#  PHASE 16 — ABSENSI
# ──────────────────────────────────────────────
Section "Phase 16: Absensi"

# 16-A. Kartu absensi (SuperAdmin/Admin)
# Pakai guru & siswa buatan suite sendiri, BUKAN record seed: menerbitkan kartu
# mengganti UID-nya, jadi dulu kartu/QR Guru 1 & Siswa 1 (dipakai uji manual app)
# mati setiap kali suite jalan. Dihapus lagi di Phase 17.
$uidKt = Get-Date -Format 'yyMMddHHmmss'
$imgKt = Join-Path ([System.IO.Path]::GetTempPath()) "uji-kartu-$uidKt.jpg"
New-JpegExif6 $imgKt 600
$kartuGuruId = $null; $kartuSiswaId = $null
$r = Api-Upload "guru" @{
    email = "kt.$uidKt@example.com"; nik = "37$uidKt"; nip = "197001$uidKt"; namaLengkap = "Uji Kartu $TS"
    telephone = '081234567890'; jenisKelamin = 'Laki-Laki'; tempatLahir = 'Tanjung'; tanggalLahir = '1990-01-01'
    alamat = 'Jl. Uji'; statusKepegawaian = 'PNS'; tanggalMasuk = '2020-01-01'; jabatan = 'Guru'
    pendidikanTerakhir = 'S1'; jurusan = 'Matematika'; universitas = 'Univ Uji'; tahunLulus = '2012'
} $imgKt -FileMime 'image/jpeg'
Chk "POST /guru (record uji kartu)" $r 201
if ($script:LAST_CHK) { $kartuGuruId = $r.data.idGuru; $script:CREATED['guru'] = @($script:CREATED['guru']) + $kartuGuruId }
$pwAwalGuru = if ($script:LAST_CHK) { "$($r.data.passwordAwal)" } else { '' }
$r = Api-Upload "siswa" @{
    email = "ks.$uidKt@example.com"; nisn = "38$uidKt"; namaLengkap = "Uji Kartu $TS"; telephone = '081234567890'
    jenisKelamin = 'Laki-Laki'; tempatLahir = 'Tanjung'; tanggalLahir = '2010-01-01'; tanggalMasuk = '2024-07-01'
    alamat = 'Jl. Uji'; namaIbu = 'Ibu Uji'
} $imgKt -FileMime 'image/jpeg'
Chk "POST /siswa (record uji kartu)" $r 201
if ($script:LAST_CHK) { $kartuSiswaId = $r.data.idSiswa; $script:CREATED['siswa'] = @($script:CREATED['siswa']) + $kartuSiswaId }
$pwAwalSiswa = if ($script:LAST_CHK) { "$($r.data.passwordAwal)" } else { '' }
Remove-Item $imgKt -ErrorAction SilentlyContinue

# 16-A0. Password awal akun otomatis: ACAK & diserahkan sekali lewat respons, bukan email.
# Dulu password awal = email: siapa pun yang tahu email (terlihat semua role di daftar)
# bisa login lebih dulu, mengganti password, dan mengambil alih akun.
foreach ($a in @(
    @{ label = 'guru';  email = "kt.$uidKt@example.com"; pw = $pwAwalGuru;  ada = $kartuGuruId }
    @{ label = 'siswa'; email = "ks.$uidKt@example.com"; pw = $pwAwalSiswa; ada = $kartuSiswaId }
)) {
    if (-not $a.ada) { continue }
    if ($a.pw -cmatch '^(?=.*[A-Za-z])(?=.*[2-9])[A-HJ-KM-NP-Za-hj-km-np-z2-9]{10}$') { $script:PASS++; Write-Host "  [PASS] POST /$($a.label) menyertakan passwordAwal acak (10 karakter)" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] passwordAwal $($a.label) tidak ada / formatnya salah: '$($a.pw)'" -ForegroundColor Red; continue }
    Chk "Login $($a.label) baru dengan email sebagai password (harus 400)" (Api POST "login" @{ email = $a.email; password = $a.email }) 400
    $lg = Api POST "login" @{ email = $a.email; password = $a.pw; device_name = 'uji-pw-awal' }
    Chk "Login $($a.label) baru dengan passwordAwal (harus 200)" $lg 200
    if ($script:LAST_CHK) {
        if ($lg.data.mustChangePassword -eq $true) { $script:PASS++; Write-Host "  [PASS] akun $($a.label) baru tetap wajib ganti password" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] akun $($a.label) baru TIDAK wajib ganti password" -ForegroundColor Red }
        Api POST "logout" -Token $lg.data.token | Out-Null
    }
}

$siswaKartuUid = $null
if ($kartuSiswaId) {
    $r = Api POST "siswa/kartu/terbitkan" @{ idSiswa = $kartuSiswaId }
    Chk "POST /siswa/kartu/terbitkan (siswa uji $kartuSiswaId)" $r 200; if ($script:LAST_CHK) { $siswaKartuUid = $r.data.kartuUid; Info "kartuUid siswa = $siswaKartuUid" }

    # QR: respon SVG (bukan JSON envelope) — cek langsung via Invoke-WebRequest
    if ($siswaKartuUid) {
        try {
            $qr = Invoke-WebRequest -Uri "$($CFG.BaseUrl)/kartu/qr?data=$siswaKartuUid" -Headers @{ Authorization = "Bearer $($script:TOKEN)" } -UseBasicParsing -TimeoutSec $CFG.Timeout
            if ($qr.StatusCode -eq 200 -and ("$($qr.Headers['Content-Type'])" -match 'svg')) {
                $script:PASS++; Write-Host "  [PASS] GET /kartu/qr -> SVG" -ForegroundColor Green
            } else {
                $script:FAIL++; Write-Host "  [FAIL] GET /kartu/qr -> status $($qr.StatusCode) ct=$($qr.Headers['Content-Type'])" -ForegroundColor Red
            }
        } catch { $script:FAIL++; Write-Host "  [FAIL] GET /kartu/qr -- $($_.Exception.Message)" -ForegroundColor Red }
    }

    $r = Api POST "siswa/kartu/blokir" @{ idSiswa = $kartuSiswaId; status = "hilang" }
    Chk "POST /siswa/kartu/blokir (siswa uji $kartuSiswaId)" $r 200
    # Terbitkan ulang -> UID baru & aktif kembali (agar bisa dipakai uji scan)
    $r = Api POST "siswa/kartu/terbitkan" @{ idSiswa = $kartuSiswaId }
    Chk "POST /siswa/kartu/terbitkan ulang (aktif kembali)" $r 200; if ($script:LAST_CHK) { $siswaKartuUid = $r.data.kartuUid }
} else { Skip "Kartu siswa" "siswa uji kartu gagal dibuat" }

if ($kartuGuruId) {
    $r = Api POST "guru/kartu/terbitkan" @{ idGuru = $kartuGuruId }
    Chk "POST /guru/kartu/terbitkan (guru uji $kartuGuruId)" $r 200
} else { Skip "Kartu guru" "guru uji kartu gagal dibuat" }

# 16-A2. Detail memakai nama field kartu camelCase di KETIGA modul (temuan app 2026-10-31:
# guru & siswa dulu kartu_uid/kartu_status -> app membacanya "Belum ada").
foreach ($m in @(
    @{ u = "guru`?idGuru=$kartuGuruId";    ada = $kartuGuruId }
    @{ u = "siswa`?idSiswa=$kartuSiswaId"; ada = $kartuSiswaId }
    @{ u = "karyawan`?idKaryawan=$(NullOr $karyawanId 0)"; ada = $karyawanId }
)) {
    if (-not $m.ada) { continue }
    $r = Api GET $m.u
    if ($r.resCode -ne 200) { Skip "field kartu $($m.u)" "resCode=$($r.resCode)"; continue }
    $kunci = $r.data.PSObject.Properties.Name
    if (($kunci -contains 'kartuStatus') -and ($kunci -notcontains 'kartu_status') -and ($kunci -notcontains 'kartu_uid')) {
        $script:PASS++; Write-Host "  [PASS] $($m.u.Split('?')[0]) detail: kartuUid/kartuStatus camelCase" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] $($m.u.Split('?')[0]) detail nama field kartu: $(($kunci | Where-Object { $_ -like 'kartu*' }) -join ',')" -ForegroundColor Red
    }
}

# 16-B. Absensi keluar (pulang awal) — disetujui Admin/Guru (wali)
# Siswa uji (16-A), bukan seed: dulu setiap run menambah satu "pulang_awal test …" ke riwayat
# Andi Wijaya (akun Siswa uji app). Sejak 2026-12-19 izin uji dibatalkan lagi di sini.
if ($kartuSiswaId) {
    $r = Api POST "akademik/absensi/keluar" @{ siswa_id = $kartuSiswaId; jenis = "pulang_awal"; keterangan = "test $TS" }
    Chk "POST /akademik/absensi/keluar (pulang_awal)" $r 201
    $idKeluar = $r.data.idKeluar
    $r = Api POST "akademik/absensi/keluar" @{ siswa_id = $kartuSiswaId; jenis = "bolos" }
    Chk "POST /akademik/absensi/keluar jenis invalid (harus 422)" $r 422
    $r = Api GET "akademik/absensi/keluar"
    Chk "GET /akademik/absensi/keluar (daftar)" $r 200
    if ($idKeluar) {
        # Batal: Admin boleh izin siapa pun; guru hanya izin yang ia setujui sendiri (ini disetujui Admin).
        if ($guruTok) {
            Chk "Guru bukan penyetuju -> DELETE absensi/keluar/$idKeluar (harus 403)" (Api DELETE "akademik/absensi/keluar/$idKeluar" -Token $guruTok) 403
        }
        Chk "DELETE /akademik/absensi/keluar/$idKeluar (batal)" (Api DELETE "akademik/absensi/keluar/$idKeluar") 202
        Chk "DELETE /akademik/absensi/keluar/$idKeluar lagi (harus 404)" (Api DELETE "akademik/absensi/keluar/$idKeluar") 404
        $sisa = @((Api GET "akademik/absensi/keluar").data | Where-Object { $_.idKeluar -eq $idKeluar })
        if ($sisa.Count -eq 0) { $script:PASS++; Write-Host "  [PASS] izin batal hilang dari daftar" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] izin $idKeluar yang dibatalkan masih di daftar" -ForegroundColor Red }
    }
}

# 16-C. Rekap absensi (Admin)
if ($kelasId) {
    $r = Api GET "akademik/absensi/rekap/harian/kelas/$kelasId"
    Chk "GET /akademik/absensi/rekap/harian/kelas/$kelasId" $r 200
}
if ($siswaId) {
    $r = Api GET "akademik/absensi/rekap/harian/siswa/$siswaId"
    Chk "GET /akademik/absensi/rekap/harian/siswa/$siswaId" $r 200
    $r = Api GET "akademik/absensi/rekap/pelajaran/siswa/$siswaId"
    Chk "GET /akademik/absensi/rekap/pelajaran/siswa/$siswaId" $r 200
}
if ($guruId) {
    $r = Api GET "akademik/absensi/rekap/pegawai/guru/$guruId"
    Chk "GET /akademik/absensi/rekap/pegawai/guru/$guruId" $r 200
}

# 16-D. Jendela PIN — Admin buka + batasan role
if ($guruId) {
    $r = Api POST "absensi/pin/buka" @{ subjek_tipe = "guru"; subjek_id = $guruId; durasi_menit = 10 }
    Chk "POST /absensi/pin/buka (admin, guru $guruId)" $r 201

    # Di luar 1-60 dulu dipangkas diam-diam (999 -> 201 dengan 60); kini 422 seperti
    # pengaturan absensi untuk field yang sama (temuan app 2026-10-31).
    foreach ($d in @(999, 0)) {
        $r = Api POST "absensi/pin/buka" @{ subjek_tipe = "guru"; subjek_id = $guruId; durasi_menit = $d }
        Chk "POST /absensi/pin/buka durasi_menit=$d (harus 422)" $r 422
    }
}
if ($siswaTestToken) {
    $r = Api POST "absensi/pin/buka" @{ subjek_tipe = "guru"; subjek_id = 1 } -Token $siswaTestToken
    Chk "POST /absensi/pin/buka sebagai Siswa (harus 403)" $r 403
    $r = Api POST "absensi/pin/atur" @{ pin = "1234" } -Token $siswaTestToken
    Chk "POST /absensi/pin/atur sebagai Siswa (harus 403)" $r 403
}

# 16-F. Wali Kelas (Admin) — dipakai enforcement izin keluar
if ($kelasId -and $guruId) {
    $r = Api POST "akademik/wali" @{ guru_id = $guruId; kelas_id = $kelasId; tahun_ajaran = $tahun; semester = [int]$semester }
    Chk "POST /akademik/wali (tetapkan wali)" $r 201
    $waliId = $null; if ($script:LAST_CHK) { $waliId = $r.data.idWaliKelas }
    $r = Api POST "akademik/wali" @{ guru_id = $guruId; kelas_id = $kelasId; tahun_ajaran = $tahun; semester = [int]$semester }
    Chk "POST /akademik/wali duplikat (harus 409)" $r 409
    $r = Api POST "akademik/wali" @{ guru_id = 999999; kelas_id = $kelasId; tahun_ajaran = $tahun; semester = [int]$semester }
    Chk "POST /akademik/wali guru tidak ada (harus 404)" $r 404
    $r = Api GET "akademik/kelas/$kelasId/wali"
    Chk "GET /akademik/kelas/$kelasId/wali" $r 200
    if ($waliId) {
        $r = Api DELETE "akademik/wali/$waliId"
        Chk "DELETE /akademik/wali/$waliId (cleanup)" $r 202
    }
}

# 16-G. Autentikasi terminal (scan) — negatif tanpa header; positif jika terminal disediakan
$r = Api POST "absensi/scan" @{ kartu_uid = "SIS-XXXX" }
Chk "POST /absensi/scan tanpa header terminal (harus 401)" $r 401

if ($env:TEST_TERMINAL_ID -and $env:TEST_TERMINAL_TOKEN -and $siswaKartuUid) {
    $th   = @{ 'X-Terminal-Id' = $env:TEST_TERMINAL_ID; 'X-Terminal-Token' = $env:TEST_TERMINAL_TOKEN }
    $body = @{ kartu_uid = $siswaKartuUid }
    if ($env:TEST_TERMINAL_LAT) { $body['lat'] = [double]$env:TEST_TERMINAL_LAT }
    if ($env:TEST_TERMINAL_LNG) { $body['lng'] = [double]$env:TEST_TERMINAL_LNG }
    $r = Api POST "absensi/scan" $body -ExtraHeaders $th
    if ($r.resCode -eq 201 -or $r.resCode -eq 200) { $script:PASS++; Write-Host "  [PASS $($r.resCode)] POST /absensi/scan (terminal) status=$($r.data.status)" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL $($r.resCode)] POST /absensi/scan (terminal) -- $($r.resMsg)" -ForegroundColor Red }

    # NAMA wajib ikut. Kiosk terminal memakai X-Terminal-Token, BUKAN sesi user:
    # ia tak punya cache master data dan TIDAK BISA meresolusi id->nama sendiri.
    # Tanpa ini layar sukses menampilkan "Guru #4" pada setiap scan.
    if ($r.data.nama -or $r.data.namaLengkap) {
        $script:PASS++; Write-Host "  [PASS] scan terminal menyertakan nama: $($r.data.nama)" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] scan terminal TANPA nama - kiosk akan menampilkan '#id'" -ForegroundColor Red
    }

    # Jalur PIN (lupa kartu) mengambil nama dari sumber BERBEDA (pin/verify,
    # bukan lookup-kartu), jadi diuji terpisah - bukan diasumsikan sama.
    if ($guruId -and $guruTok) {
        $nipGuru = (Api GET "guru`?idGuru=$guruId").data.nip
        $pinOk = (Api POST "absensi/pin/atur" @{ pin = '4321' } -Token $guruTok).resCode -eq 200
        $winOk = (Api POST "absensi/pin/buka" @{ subjek_tipe = 'guru'; subjek_id = $guruId; durasi_menit = 10 }).resCode -eq 201
        if ($pinOk -and $winOk -and $nipGuru) {
            $pb = @{ subjek_tipe = 'guru'; nip = "$nipGuru"; pin = '4321' }
            if ($env:TEST_TERMINAL_LAT) { $pb['lat'] = [double]$env:TEST_TERMINAL_LAT }
            if ($env:TEST_TERMINAL_LNG) { $pb['lng'] = [double]$env:TEST_TERMINAL_LNG }
            $rp = Api POST "absensi/pin/absen" $pb -ExtraHeaders $th
            # 201 = catatan absen hari itu baru dibuat, 200 = catatan yang sudah
            # ada diperbarui. Keduanya sah; mana yang muncul tergantung apakah
            # suite sudah pernah jalan hari ini. Mengunci ke 200 saja membuat tes
            # gagal palsu pada run pertama di hari baru — sudah terjadi.
            $script:LAST_CHK = ($rp.resCode -eq 200 -or $rp.resCode -eq 201)
            if ($script:LAST_CHK) { $script:PASS++; Write-Host "  [PASS $($rp.resCode)] POST /absensi/pin/absen (terminal)" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL $($rp.resCode)/200|201] POST /absensi/pin/absen (terminal) -- $($rp.resMsg)" -ForegroundColor Red }
            if ($script:LAST_CHK) {
                if ($rp.data.nama -or $rp.data.namaLengkap) {
                    $script:PASS++; Write-Host "  [PASS] absen PIN menyertakan nama: $($rp.data.nama)" -ForegroundColor Green
                } else {
                    $script:FAIL++; Write-Host "  [FAIL] absen PIN TANPA nama" -ForegroundColor Red
                }
            }
        } else {
            Skip "absen PIN via terminal" "gagal menyiapkan PIN/jendela (pin=$pinOk window=$winOk)"
        }
    }
} else {
    Skip "POST /absensi/scan (terminal, positif)" "set TEST_TERMINAL_ID/TOKEN(/LAT/LNG) + daftarkan terminal via 'php artisan terminal:register'"
}

# 16-H. Periode khusus & pengaturan absensi (Admin)
# Pakai tanggal jauh di masa depan (2030) agar tidak mempengaruhi perilaku hari ini.
$perId = $null; $liburId = $null; $jamPerId = $null; $pengId = $null

$r = Api POST "akademik/periode" @{ nama = "Test Ramadan $TS"; tahun_ajaran = $tahun; semester = [int]$semester
                                    jenis = 'ramadan'; berlaku_dari = '2030-02-01'; berlaku_sampai = '2030-02-28' }
Chk "POST /akademik/periode (ramadan)" $r 201; if ($script:LAST_CHK) { $perId = $r.data.idPeriode }

$r = Api POST "akademik/periode" @{ nama = "Test Libur $TS"; tahun_ajaran = $tahun; semester = [int]$semester
                                    jenis = 'libur'; berlaku_dari = '2030-02-10'; berlaku_sampai = '2030-02-10' }
Chk "POST /akademik/periode (libur 1 hari)" $r 201
if ($script:LAST_CHK) {
    $liburId = $r.data.idPeriode
    if ($r.data.kbmNormal -eq $false) { $script:PASS++; Write-Host "  [PASS] periode libur -> kbmNormal=false otomatis" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] periode libur seharusnya kbmNormal=false" -ForegroundColor Red }
}

# Resolusi: rentang TERPENDEK menang (libur 1 hari mengalahkan Ramadan)
if ($perId -and $liburId) {
    $r = Api GET "akademik/periode/aktif`?tanggal=2030-02-10"
    Chk "GET /akademik/periode/aktif (10 Feb)" $r 200
    if ($script:LAST_CHK) {
        if ($r.data.jenis -eq 'libur') { $script:PASS++; Write-Host "  [PASS] rentang terpendek menang: libur > ramadan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] 10 Feb seharusnya 'libur', dapat '$($r.data.jenis)'" -ForegroundColor Red }
    }
    $r = Api GET "akademik/periode/aktif`?tanggal=2030-02-05"
    Chk "GET /akademik/periode/aktif (05 Feb)" $r 200
    if ($script:LAST_CHK) {
        if ($r.data.jenis -eq 'ramadan') { $script:PASS++; Write-Host "  [PASS] 05 Feb -> ramadan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] 05 Feb seharusnya 'ramadan', dapat '$($r.data.jenis)'" -ForegroundColor Red }
    }
}

# Set jam milik periode + resolusi jam efektif per tanggal
if ($perId) {
    $r = Api POST "akademik/jam" @{ periode_id = $perId; ke = 1; jam_mulai = '07:30'; jam_selesai = '08:00' }
    Chk "POST /akademik/jam (set periode)" $r 201; if ($script:LAST_CHK) { $jamPerId = $r.data.idJam }

    $r = Api GET "akademik/jam`?tanggal=2030-02-05&hari=Senin"
    Chk "GET /akademik/jam?tanggal (set efektif periode)" $r 200
    if ($script:LAST_CHK) {
        $ke1 = @($r.data.jam | Where-Object { $_.ke -eq 1 })[0]
        if ($ke1 -and $ke1.jamMulai -like '07:30*') { $script:PASS++; Write-Host "  [PASS] jam efektif Ramadan ke-1 = $($ke1.jamMulai)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] jam efektif Ramadan ke-1 seharusnya 07:30, dapat $($ke1.jamMulai)" -ForegroundColor Red }
    }
}

# Pengaturan absensi override periode (periode-scoped: tidak menyentuh default semester)
if ($perId) {
    $body = @{ tahun_ajaran = $tahun; semester = [int]$semester; periode_id = $perId; batas_terlambat_siswa = '08:00' }
    $r = Api POST "akademik/pengaturan-absensi" $body
    Chk "POST /akademik/pengaturan-absensi (override periode)" $r 201; if ($script:LAST_CHK) { $pengId = $r.data.idPengaturanAbsensi }

    $r = Api POST "akademik/pengaturan-absensi" $body
    Chk "POST /akademik/pengaturan-absensi duplikat (harus 409)" $r 409
    if ($script:LAST_CHK -and "$($r.resMsg)" -match 'PATCH|endpoint') {
        $script:FAIL++; Write-Host "  [FAIL] pesan 409 pengaturan absensi masih teknis: $($r.resMsg)" -ForegroundColor Red
    }

    $r = Api GET "akademik/pengaturan-absensi/efektif`?tanggal=2030-02-05"
    Chk "GET /akademik/pengaturan-absensi/efektif (dalam periode)" $r 200
    if ($script:LAST_CHK) {
        if ($r.data.sumber -eq 'periode' -and $r.data.pengaturan.batasTerlambatSiswa -like '08:00*') {
            $script:PASS++; Write-Host "  [PASS] ambang efektif ikut periode (08:00)" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] efektif: sumber=$($r.data.sumber) batas=$($r.data.pengaturan.batasTerlambatSiswa)" -ForegroundColor Red
        }
    }
}

# Batasan role: Siswa tidak boleh menulis periode/pengaturan
if ($siswaTestToken) {
    $r = Api POST "akademik/periode" @{ nama = 'x'; tahun_ajaran = $tahun; semester = [int]$semester
                                        jenis = 'libur'; berlaku_dari = '2030-05-01'; berlaku_sampai = '2030-05-01' } -Token $siswaTestToken
    Chk "POST /akademik/periode sebagai Siswa (harus 403)" $r 403
}

# Hapus periode = cascade ke jam & pengaturan turunannya (sekaligus cleanup)
if ($perId) {
    $r = Api DELETE "akademik/periode/$perId"
    Chk "DELETE periode (ramadan)" $r 202
    # jam & pengaturan milik periode harus ikut terhapus
    $sisaJam = @((Api GET "akademik/jam`?periode_id=$perId").data).Count
    if ($sisaJam -eq 0) { $script:PASS++; Write-Host "  [PASS] cascade: jam periode ikut terhapus" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] cascade: masih ada $sisaJam jam periode" -ForegroundColor Red }
    # Enc() hanya ada di capture-api-samples.ps1 — di sini pakai encoder .NET langsung.
    # (tahun_ajaran "2024/2025" HARUS di-encode; tanpa itu query rusak dan assertion
    #  di bawah lulus semu karena respons kosong.)
    $taEnc = [uri]::EscapeDataString($tahun)
    $sisaPeng = @((Api GET "akademik/pengaturan-absensi`?tahun_ajaran=$taEnc&semester=$semester").data | Where-Object { $_.periodeId -eq $perId }).Count
    if ($sisaPeng -eq 0) { $script:PASS++; Write-Host "  [PASS] cascade: pengaturan periode ikut terhapus" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] cascade: masih ada $sisaPeng pengaturan periode" -ForegroundColor Red }
}
if ($liburId) { $r = Api DELETE "akademik/periode/$liburId"; Chk "DELETE periode (libur, cleanup)" $r 202 }

# 16-I. durasi jendela PIN dibaca dari pengaturan absensi (bukan hardcode)
if ($guruId) {
    $pengDefId = $null
    $r = Api POST "akademik/pengaturan-absensi" @{ tahun_ajaran = $tahun; semester = [int]$semester; durasi_pin_window_menit = 20 }
    if ($r.resCode -eq 201) {
        $pengDefId = $r.data.idPengaturanAbsensi
        $r = Api POST "absensi/pin/buka" @{ subjek_tipe = 'guru'; subjek_id = $guruId }
        Chk "POST /absensi/pin/buka (durasi dari pengaturan)" $r 201
        if ($r.data.durasiMenit -eq 20) { $script:PASS++; Write-Host "  [PASS] durasi PIN ikut pengaturan (20)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] durasi PIN = $($r.data.durasiMenit), harusnya 20" -ForegroundColor Red }
        $r = Api POST "absensi/pin/buka" @{ subjek_tipe = 'guru'; subjek_id = $guruId; durasi_menit = 7 }
        if ($r.data.durasiMenit -eq 7) { $script:PASS++; Write-Host "  [PASS] override durasi_menit eksplisit menang (7)" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] override durasi = $($r.data.durasiMenit), harusnya 7" -ForegroundColor Red }
        $r = Api DELETE "akademik/pengaturan-absensi/$pengDefId"; Chk "DELETE pengaturan default (cleanup)" $r 202
    } else { Skip "durasi PIN dari pengaturan" "gagal buat pengaturan default (mungkin sudah ada)" }
}

# ──────────────────────────────────────────────
#  PHASE 16.9 — JEJAK AUDIT UNTUK AKSI ISTIMEWA
#  Ditempatkan SETELAH semua fase: aksinya baru terjadi di atas (ekspor di 14.7,
#  pin/buka di 16). Versi pertama tes ini diletakkan di 14.10 dan gagal bukan
#  karena auditnya hilang, melainkan karena aksinya belum dijalankan saat itu.
# ──────────────────────────────────────────────
#  PHASE 16.8 — FITUR BARU: ACARA, PETUGAS ACARA, /nama, MODE FOTO, NAMA RELASI
# ──────────────────────────────────────────────
Section "Phase 16.8: Acara, Petugas Acara, /nama, Mode Foto"

# --- Acara: CRUD + bentuk kontrak ---
$acaraIds = @()
# Tahun 2039 sengaja: suite ini hanya pernah menulis acara di 2035, jadi
# rentang ini tak bisa tercemar sisa run sebelumnya yang mati sebelum
# cleanup. Sebelumnya memakai Jan 2035 dan sempat FAIL palsu karena 3 acara
# tertinggal dari run yang terputus.
$r = Api GET "akademik/acara`?dari=2039-01-01&sampai=2039-01-31"
Chk "GET acara rentang kosong (harus 200)" $r 200; if ($script:LAST_CHK) {
    # Bulan tanpa acara itu keadaan normal — kalender tak boleh dianggap error.
    if (($r.data -is [array]) -and @($r.data).Count -eq 0) { $script:PASS++; Write-Host "  [PASS] rentang kosong balas [] bukan 404" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] rentang kosong tidak balas array kosong" -ForegroundColor Red }
}

$r = Api POST "akademik/acara" @{ judul="Upacara $TS"; kategori='upacara'; tanggal_mulai='2035-01-06'; tanggal_selesai='2035-01-06'; seharian=$true; lokasi='Lapangan' }
Chk "POST acara seharian (harus 201)" $r 201; if ($script:LAST_CHK) {
    $acaraIds += $r.data.idAcara
    $d = $r.data
    $ok = ($d.tanggalMulai -eq '2035-01-06') -and ($d.seharian -eq $true) -and ($null -eq $d.jamMulai) -and ($d.kategori -eq 'upacara')
    if ($ok) { $script:PASS++; Write-Host "  [PASS] bentuk camelCase sesuai kontrak app" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] bentuk tidak sesuai: $($d | ConvertTo-Json -Compress)" -ForegroundColor Red }
}

$r = Api POST "akademik/acara" @{ judul="Rapat $TS"; kategori='rapat'; tanggal_mulai='2035-01-10'; tanggal_selesai='2035-01-10'; seharian=$false; jam_mulai='13:00'; jam_selesai='15:00' }
Chk "POST acara berjam (harus 201)" $r 201; if ($script:LAST_CHK) { $acaraIds += $r.data.idAcara }
$r = Api POST "akademik/acara" @{ judul='X'; kategori='rapat'; tanggal_mulai='2035-01-11'; tanggal_selesai='2035-01-11'; seharian=$false }
Chk "POST seharian=false tanpa jam (harus 422)" $r 422
$r = Api POST "akademik/acara" @{ judul='X'; kategori='pesta'; tanggal_mulai='2035-01-12'; tanggal_selesai='2035-01-12' }
Chk "POST kategori tak dikenal (harus 422)" $r 422

# Acara multi-hari harus muncul di KEDUA bulan yang disinggungnya, bukan hanya
# bulan yang memuatnya utuh — kalender bulanan bergantung pada ini.
$r = Api POST "akademik/acara" @{ judul="Lintas Bulan $TS"; kategori='kegiatan'; tanggal_mulai='2035-01-28'; tanggal_selesai='2035-02-03' }
Chk "POST acara lintas bulan (harus 201)" $r 201; if ($script:LAST_CHK) {
    $idLintas = $r.data.idAcara; $acaraIds += $idLintas
    $jan = Api GET "akademik/acara`?dari=2035-01-01&sampai=2035-01-31"
    $feb = Api GET "akademik/acara`?dari=2035-02-01&sampai=2035-02-28"
    $adaJan = @($jan.data | Where-Object { $_.idAcara -eq $idLintas }).Count -eq 1
    $adaFeb = @($feb.data | Where-Object { $_.idAcara -eq $idLintas }).Count -eq 1
    if ($adaJan -and $adaFeb) { $script:PASS++; Write-Host "  [PASS] acara lintas bulan muncul di kedua bulan" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] lintas bulan: Jan=$adaJan Feb=$adaFeb" -ForegroundColor Red }
}

# --- Anti-bentrok dengan periode ujian (inti permintaan) ---
$per = Api POST "akademik/periode" @{ nama="Ujian Uji $TS"; tahun_ajaran=$tahun; semester=[int]$semester; jenis='ujian'; berlaku_dari='2035-06-01'; berlaku_sampai='2035-06-10'; kbm_normal=$false }
if ($per.resCode -eq 201) {
    $idPer = if ($per.data.idPeriode) { $per.data.idPeriode } else { $per.data.id }
    $r = Api POST "akademik/acara" @{ judul='Study Tour'; kategori='kegiatan'; tanggal_mulai='2035-06-05'; tanggal_selesai='2035-06-07' }
    Chk "acara DI DALAM pekan ujian (harus 422)" $r 422; if ($script:LAST_CHK) {
        # Pesan buntu tak cukup: app harus bisa menampilkan periode mana yang menghalangi.
        $adaDetail = (@($r.data.bentrok).Count -ge 1) -and ($r.data.bentrok[0].jenis -eq 'ujian')
        if (("$($r.resMsg)" -match 'Ujian Uji') -and $adaDetail) { $script:PASS++; Write-Host "  [PASS] pesan + detail periode bentrok disertakan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] detail bentrok kurang: $($r.resMsg)" -ForegroundColor Red }
    }
    $r = Api POST "akademik/acara" @{ judul='Sebelum Ujian'; kategori='kegiatan'; tanggal_mulai='2035-05-20'; tanggal_selesai='2035-05-31' }
    Chk "acara berakhir sehari sebelum ujian (harus 201)" $r 201; if ($script:LAST_CHK) {
        $idSblm = $r.data.idAcara; $acaraIds += $idSblm
        $r = Api PATCH "akademik/acara/$idSblm" @{ tanggal_selesai='2035-06-02' }
        Chk "PATCH menggeser acara masuk ke ujian (harus 422)" $r 422
    }
    if ($idPer) { Api DELETE "akademik/periode/$idPer" | Out-Null }
} else { Skip "Anti-bentrok acara vs ujian" "gagal membuat periode ujian ($($per.resCode))" }

# --- Gating acara ---
if ($siswaTestToken) { Chk "Siswa BACA acara (harus 200)" (Api GET "akademik/acara`?dari=2035-01-01&sampai=2035-01-31" -Token $siswaTestToken) 200 }
if ($kwTestToken)    { Chk "Karyawan biasa BACA acara (harus 200)" (Api GET "akademik/acara`?dari=2035-01-01&sampai=2035-01-31" -Token $kwTestToken) 200 }
if ($siswaTestToken) { Chk "Siswa TULIS acara (harus 403)" (Api POST "akademik/acara" @{judul='X';kategori='rapat';tanggal_mulai='2035-03-01';tanggal_selesai='2035-03-01'} -Token $siswaTestToken) 403 }

# --- Petugas Acara: hanya boleh acara ---
$paEmail = "petugas.acara_$TS@example.com"; $paPw = "PetugasAcara123"
$r = Api POST "register" @{ name="Petugas Acara $TS"; email=$paEmail; password=$paPw; confirm_password=$paPw; role='Karyawan'; isPetugasAcara=$true }
Chk "register Petugas Acara (harus 201)" $r 201
if ($script:LAST_CHK) {
    $lg = Api POST "login" @{ email=$paEmail; password=$paPw; device_name='pa' }
    $paTok = $lg.data.token
    if ($lg.data.isPetugasAcara -eq $true) { $script:PASS++; Write-Host "  [PASS] penanda isPetugasAcara ada di respons login" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] login tanpa penanda isPetugasAcara" -ForegroundColor Red }

    if ($lg.data.mustChangePassword -eq $true) {
        Api POST "password" @{ current_password=$paPw; new_password='PetugasBaru456'; confirm_password='PetugasBaru456' } -Token $paTok | Out-Null
        $paTok = (Api POST "login" @{ email=$paEmail; password='PetugasBaru456'; device_name='pa' }).data.token
    }

    if ($paTok) {
        $r = Api POST "akademik/acara" @{ judul="Oleh Petugas $TS"; kategori='kegiatan'; tanggal_mulai='2035-04-05'; tanggal_selesai='2035-04-05' } -Token $paTok
        Chk "Petugas Acara BOLEH buat acara (harus 201)" $r 201; if ($script:LAST_CHK) { $acaraIds += $r.data.idAcara }
        Chk "Petugas Acara boleh baca periode (rujukan tanggal)" (Api GET "akademik/periode" -Token $paTok) 200

        # Inti (0a): 403 di SEMUA endpoint lain. Termasuk rute yang sengaja tanpa
        # check.role — itulah sebabnya ada middleware pembatas terpisah.
        $bocor = @()
        foreach ($ep in @('guru/all','siswa/all','karyawan/all','class/all','mapel/all','users',
                          'akademik/jadwal/kelas/1','akademik/kelas/1/siswa','akademik/nilai/kelas/1')) {
            $rr = Api GET $ep -Token $paTok
            if ($rr.resCode -ne 403) { $bocor += "$ep=$($rr.resCode)" }
        }
        if ($bocor.Count -eq 0) { $script:PASS++; Write-Host "  [PASS] Petugas Acara 403 di 9 endpoint di luar acara" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] Petugas Acara masih bisa: $($bocor -join ', ')" -ForegroundColor Red }

        $rp = Api POST "akademik/periode" @{nama='X'} -Token $paTok
        Chk "Petugas Acara TULIS periode (harus 403)" $rp 403
        # Pesan dibaca pengguna: tanpa rute mentah "(akademik/acara)"
        if ($script:LAST_CHK -and "$($rp.resMsg)" -notmatch '^Akun Petugas Acara hanya dapat mengelola agenda sekolah\.$') {
            $script:FAIL++; Write-Host "  [FAIL] pesan 403 Petugas Acara tak sesuai: $($rp.resMsg)" -ForegroundColor Red
        }
    }
    # Penanda hanya boleh diberikan SuperAdmin/Admin
    if ($asTU) {
        $r = Api POST "register" @{ name='Esc'; email="esc.pa_$TS@example.com"; password='Rahasia123'; confirm_password='Rahasia123'; role='Karyawan'; isPetugasAcara=$true } -Token $asTU.tok
        if ($r.resCode -eq 201) {
            if ($r.data.isPetugasAcara -eq $false) { $script:PASS++; Write-Host "  [PASS] Adm. Sekolah tidak dapat mengangkat Petugas Acara" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] Adm. Sekolah BERHASIL mengangkat Petugas Acara — eskalasi hak!" -ForegroundColor Red }
        }
    }
}

# --- /nama bulk: harus memuat entitas NON-AKTIF (inti masalah "#id") ---
foreach ($m in @(@('siswa','idSiswa'), @('guru','idGuru'), @('karyawan','idKaryawan'), @('mapel','idPelajaran'), @('class','idKelas'))) {
    $r = Api GET "$($m[0])/nama"
    Chk "GET /$($m[0])/nama (harus 200)" $r 200; if ($script:LAST_CHK) {
        $row = @($r.data)[0]
        if ($row -and ($row.PSObject.Properties.Name -contains $m[1])) { $script:PASS++; Write-Host "  [PASS] /$($m[0])/nama memakai key $($m[1])" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] /$($m[0])/nama key tidak sesuai" -ForegroundColor Red }
    }
}
$aktif = (Api GET "siswa/all`?per_page=1").data.total
$semua = @((Api GET "siswa/nama").data).Count
if ($semua -ge $aktif) { $script:PASS++; Write-Host "  [PASS] /siswa/nama ($semua) >= roster aktif ($aktif) — entitas non-aktif ikut" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] /siswa/nama ($semua) < aktif ($aktif) — nama historis tak akan ter-resolve" -ForegroundColor Red }
# ids= yang tak menyisakan angka valid harus balas kosong, bukan seluruh tabel
$r = Api GET "siswa/nama`?ids=abc"
if (@($r.data).Count -eq 0) { $script:PASS++; Write-Host "  [PASS] ids= tak valid balas kosong, bukan seluruh tabel" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] ids=abc menarik $(@($r.data).Count) baris" -ForegroundColor Red }

# --- Nama relasi ikut di endpoint ID-only ---
foreach ($t in @(
    @{ ep="akademik/kelas/$(NullOr $kelasId 1)/siswa`?tahun_ajaran=$tahun&semester=$semester"; f='namaLengkap' }
    @{ ep="akademik/kelas/$(NullOr $kelasId 1)/siswa/riwayat"; f='namaLengkap' }
    @{ ep="akademik/guru/$(NullOr $guruId 1)/mapel/riwayat";   f='namaGuru' }
    @{ ep="akademik/mapel/$(NullOr $mapelId 1)/guru/riwayat";  f='namaMapel' }
    @{ ep="akademik/jadwal/kelas/$(NullOr $kelasId 1)`?tahun_ajaran=$tahun&semester=$semester"; f='namaMapel' }
)) {
    $r = Api GET $t.ep
    if ($r.resCode -ne 200) { Skip "nama relasi $($t.ep)" "resCode=$($r.resCode)"; continue }
    $rows = if ($r.data -is [array]) { $r.data } else { $r.data.data }
    $row = @($rows)[0]
    if (-not $row) { Skip "nama relasi $($t.ep)" "tidak ada baris"; continue }
    if ($row.PSObject.Properties.Name -contains $t.f) { $script:PASS++; Write-Host "  [PASS] $($t.ep) memuat $($t.f)" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] $($t.ep) TANPA $($t.f) — klien akan menampilkan #id" -ForegroundColor Red }
}

# --- Mode foto pada daftar ---
$r = Api GET "siswa/all`?foto=1&per_page=5"
Chk "GET siswa/all?foto=1 (harus 200)" $r 200; if ($script:LAST_CHK) {
    $row = @($r.data.data)[0]
    $punya = $row.PSObject.Properties.Name -contains 'foto'
    $urlBukanBase64 = -not ("$($row.foto)" -like 'data:image*')
    if ($punya -and $urlBukanBase64) { $script:PASS++; Write-Host "  [PASS] foto=1 balas URL, bukan Base64: $($row.foto)" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] foto=1 tidak sesuai (punyaField=$punya)" -ForegroundColor Red }
}
Chk "foto=1 per_page=26 (di atas batas 25, harus 422)" (Api GET "siswa/all`?foto=1&per_page=26") 422
Chk "foto=1 per_page=25 (batas, harus 200)" (Api GET "siswa/all`?foto=1&per_page=25") 200

# Setiap URL foto di daftar harus bisa dibuka. Dulu baris yang path-nya tercatat tapi
# berkasnya hilang tetap diberi URL -> 404 per baris (temuan app 2026-10-25).
$akarUrl = $CFG.BaseUrl -replace '/api/?$', ''
foreach ($modul in 'guru', 'siswa', 'karyawan') {
    $r = Api GET "$modul/all`?foto=1&per_page=25"
    if ($r.resCode -ne 200) { Skip "URL foto $modul bisa dibuka" "resCode=$($r.resCode)"; continue }
    $urlFoto = @($r.data.data | Where-Object { $_.foto } | ForEach-Object { $_.foto })
    $rusak = @()
    foreach ($u in $urlFoto) {
        try {
            $res = Invoke-WebRequest -Uri "$akarUrl$u" -Headers @{ Authorization = "Bearer $($script:TOKEN)" } -UseBasicParsing -TimeoutSec $CFG.Timeout
            if ($res.StatusCode -ne 200) { $rusak += "$u=$($res.StatusCode)" }
        } catch { $rusak += "$u=$([int]$_.Exception.Response.StatusCode)" }
    }
    if ($rusak.Count -eq 0) { $script:PASS++; Write-Host "  [PASS] $modul/all?foto=1: $($urlFoto.Count) URL foto, semua bisa dibuka" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] $modul/all?foto=1 mengirim URL foto yang gagal: $($rusak -join ', ')" -ForegroundColor Red }
}

# URL foto menunjuk endpoint BER-AUTENTIKASI, bukan /storage publik. Kalau suatu
# saat foto dipindah ke disk publik, tes ini yang menangkapnya.
Chk "GET /siswa/foto/{id} tanpa token (harus 401)" (Api GET "siswa/foto/1" -Token " ") 401
$r = Api GET "siswa/all`?per_page=200"
Chk "tanpa foto per_page=200 tetap boleh (mode cache)" $r 200; if ($script:LAST_CHK) {
    $row = @($r.data.data)[0]
    if (-not ($row.PSObject.Properties.Name -contains 'foto')) { $script:PASS++; Write-Host "  [PASS] mode default tetap tanpa foto (ringan)" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] mode default ikut membawa foto" -ForegroundColor Red }
}

# --- Email immutable: pesan jelas, bukan "tidak ada data" ---
# Guru uji kartu (16-A), bukan seed: uji ini ikut menimpa `agama`.
if ($kartuGuruId) {
    $emailGuru = (Api GET "guru`?idGuru=$kartuGuruId").data.email
    $r = Api POST "guru/update" @{ idGuru=$kartuGuruId; email=$emailGuru }
    Chk "update dengan email saja (harus 400)" $r 400; if ($script:LAST_CHK) {
        if ("$($r.resMsg)" -match 'Email tidak dapat diubah') { $script:PASS++; Write-Host "  [PASS] pesan email-spesifik, bukan 'tidak ada data'" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] pesan masih generik: $($r.resMsg)" -ForegroundColor Red }
    }
    $r = Api POST "guru/update" @{ idGuru=$kartuGuruId; email='beda@example.com'; agama='Islam' }
    Chk "update email BEDA + field lain (harus 202, bukan 500)" $r 202; if ($script:LAST_CHK) {
        if ("$($r.resMsg)" -match 'Email TIDAK ikut diubah') { $script:PASS++; Write-Host "  [PASS] pemanggil diberi tahu email diabaikan" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] email diabaikan diam-diam: $($r.resMsg)" -ForegroundColor Red }
    }
}


# --- Pemulihan akun/record yang emailnya pernah dipakai ---
# `users.email` dan `{tabel}.email` unik di level DB sementara modelnya soft-delete,
# jadi baris yang "dihapus" menahan emailnya. Dulu itu berarti email tak pernah bisa
# dipakai ulang. Sekarang baris lamanya DIPULIHKAN (bukan dibuat baru) supaya tautan
# ke record domain & riwayat akademik tetap utuh.
$pulihEmail = "pulih.suite_$TS@example.com"
$r = Api POST "register" @{ name="Asli $TS"; email=$pulihEmail; password='Rahasia123'; confirm_password='Rahasia123'; role='Guru' }
Chk "register akun untuk uji pemulihan (harus 201)" $r 201
if ($script:LAST_CHK) {
    $pulihUid = @((Api GET "users`?search=$([uri]::EscapeDataString($pulihEmail))&per_page=5").data.data)[0].id
    Api DELETE "users/$pulihUid" | Out-Null

    $r = Api POST "register" @{ name="Pemilik Baru $TS"; email=$pulihEmail; password='Rahasia456'; confirm_password='Rahasia456'; role='Siswa' }
    Chk "register ulang email akun TERHAPUS (harus 201)" $r 201; if ($script:LAST_CHK) {
        if ($r.data.dipulihkan -eq $true) { $script:PASS++; Write-Host "  [PASS] ditandai dipulihkan, bukan dibuat baru" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] tidak ditandai dipulihkan" -ForegroundColor Red }

        $u2 = @((Api GET "users`?search=$([uri]::EscapeDataString($pulihEmail))&per_page=5").data.data)[0]
        # Baris yang SAMA harus hidup kembali — kalau id berubah, tautan ke record
        # domain (yang berkunci email) putus dan riwayatnya hilang.
        if ("$($u2.id)" -eq "$pulihUid" -and $u2.role -eq 'Siswa') { $script:PASS++; Write-Host "  [PASS] baris sama dipulihkan (id $pulihUid) & data ditimpa" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] id=$($u2.id) (harusnya $pulihUid) role=$($u2.role)" -ForegroundColor Red }
    }
    # Kredensial lama HARUS mati: akun ini kini milik pendaftaran baru.
    Chk "login pakai password LAMA (harus 400)" (Api POST "login" @{ email=$pulihEmail; password='Rahasia123'; device_name='pulih' }) 400
    Chk "login pakai password BARU (harus 200)" (Api POST "login" @{ email=$pulihEmail; password='Rahasia456'; device_name='pulih' }) 200

    $ux = @((Api GET "users`?search=$([uri]::EscapeDataString($pulihEmail))&per_page=5").data.data)[0]
    if ($ux) { Api DELETE "users/$($ux.id)" | Out-Null }
}

# Record DOMAIN juga dipulihkan (bukan hanya akun)
$pulihKar = "pulih.kar_$TS@example.com"
$r = Api POST "karyawan" @{ email=$pulihKar; nip="71$TS"; namaLengkap="Kar $TS"; jabatan='Satpam' }
Chk "buat karyawan untuk uji pemulihan (harus 201)" $r 201
if ($script:LAST_CHK) {
    $idKar = $r.data.idKaryawan
    Api DELETE "karyawan/$idKar" | Out-Null
    $r = Api POST "karyawan" @{ email=$pulihKar; nip="72$TS"; namaLengkap="Kar Baru $TS"; jabatan='Kebersihan' }
    Chk "buat ulang karyawan email TERHAPUS (harus 201)" $r 201; if ($script:LAST_CHK) {
        if ($r.data.dipulihkan -eq $true -and "$($r.data.idKaryawan)" -eq "$idKar") {
            $script:PASS++; Write-Host "  [PASS] record domain dipulihkan dengan id sama ($idKar)" -ForegroundColor Green
        } else { $script:FAIL++; Write-Host "  [FAIL] dipulihkan=$($r.data.dipulihkan) id=$($r.data.idKaryawan) (harusnya $idKar)" -ForegroundColor Red }
        $script:CREATED['karyawan_as'] = @($script:CREATED['karyawan_as']) + $idKar
    }
    # NIP milik record LAIN tidak boleh ikut ditimpa diam-diam — datanya orang berbeda.
    Chk "NIP milik record lain (harus tetap 422)" (Api POST "karyawan" @{ email="lain_$TS@example.com"; nip="72$TS"; namaLengkap='X'; jabatan='Satpam' }) 422
}

# Email milik akun yang MASIH AKTIF tetap ditolak
Chk "register email akun aktif (harus 422)" (Api POST "register" @{ name='X'; email='akuntest.admin@example.com'; password='Rahasia123'; confirm_password='Rahasia123'; role='Guru' }) 422

# Pemulihan wajib meninggalkan jejak audit — aksi istimewa tanpa jejak = tidak bisa
# dipertanggungjawabkan saat ditanya "kenapa akun ini ada lagi?".
$q = "echo App\Models\AuditLog::where('action','restored')->count();"
$n = (& php Gateway/artisan tinker --execute=$q 2>$null | Select-Object -Last 1)
if ("$n" -match '^\s*([0-9]+)\s*$' -and [int]$Matches[1] -gt 0) {
    $script:PASS++; Write-Host "  [PASS] pemulihan tercatat di audit log ($($Matches[1]) baris 'restored')" -ForegroundColor Green
} else {
    $script:FAIL++; Write-Host "  [FAIL] pemulihan TIDAK tercatat (hasil: '$n')" -ForegroundColor Red
}

# --- Bersih-bersih acara + akun petugas ---
foreach ($i in $acaraIds) { if ($i) { Api DELETE "akademik/acara/$i" | Out-Null } }
foreach ($pola in @("petugas.acara_$TS", "esc.pa_$TS")) {
    $uu = Api GET "users`?search=$([uri]::EscapeDataString($pola))&per_page=10"
    foreach ($x in @($uu.data.data)) { Api DELETE "users/$($x.id)" | Out-Null }
}
Info "acara & akun petugas uji dibersihkan"

# ──────────────────────────────────────────────
Section "Phase 16.9: Jejak Audit"

# Tidak ada endpoint audit, jadi diperiksa langsung ke tabelnya. Dua aksi ini
# yang paling perlu jejak: membuka jendela PIN (memberi orang lain jalur absensi
# TANPA kartu) dan mengekspor peringkat se-angkatan (satu-satunya endpoint yang
# mengeluarkan nama + NISN + nilai satu angkatan sebagai berkas yang dibawa pergi).
foreach ($res in @('pin_window', 'ranking_angkatan', 'acara')) {
    $q = "echo App\Models\AuditLog::where('resource','$res')->count();"
    $n = (& php Gateway/artisan tinker --execute=$q 2>$null | Select-Object -Last 1)
    if ("$n" -match '^\s*([0-9]+)\s*$' -and [int]$Matches[1] -gt 0) {
        $script:PASS++; Write-Host "  [PASS] audit '$res' tercatat ($($Matches[1]) baris)" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] audit '$res' TIDAK tercatat (hasil: '$n') - aksi istimewa tanpa jejak" -ForegroundColor Red
    }
}

# ──────────────────────────────────────────────
#  Fase 19 — Pemulihan akun restore-only
# ──────────────────────────────────────────────
# Pemulihan lewat `register` email yang sama MENIMPA nama, role, dan password
# dengan isi form — operator yang cuma ingin menghidupkan akun bisa tak sengaja
# mengganti role-nya. Jalur ini memulihkan APA ADANYA. Yang paling penting diuji
# bukan status 200-nya, melainkan bahwa password LAMA masih berlaku sesudahnya:
# itu satu-satunya bukti tak ada field yang ditimpa.
Write-Host ""
Write-Host "== Fase 19: Pemulihan akun (restore-only) ==" -ForegroundColor Cyan

$emPulih = "restore.uji_$TS@example.com"
$pwAsli  = 'RahasiaAsli123'
$r = Api POST "register" @{ name = "Guru Asli $TS"; email = $emPulih; password = $pwAsli; confirm_password = $pwAsli; role = 'Guru' }
Chk "siapkan akun untuk uji restore (harus 201)" $r 201
if ($script:LAST_CHK) {
    $uidP = @((Api GET "users`?search=$([uri]::EscapeDataString($emPulih))&per_page=5").data.data)[0].id
    Api DELETE "users/$uidP" | Out-Null

    $rt = Api GET "users/terhapus`?per_page=100"
    Chk "GET users/terhapus (harus 200)" $rt 200; if ($script:LAST_CHK) {
        # Kalau route `terhapus` didaftarkan SESUDAH `/users/{id}`, Laravel
        # mencocokkan `{id}` lebih dulu dan "terhapus" jadi id — gejalanya 404,
        # bukan error yang jelas. Baris ini yang menjaganya.
        $brs = @($rt.data.data | Where-Object { $_.email -eq $emPulih })[0]
        if ($brs -and $brs.deletedAt -and $brs.role -eq 'Guru') {
            $script:PASS++; Write-Host "  [PASS] akun terhapus terdaftar lengkap dengan deletedAt & role asli" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] baris akun terhapus tidak lengkap (deletedAt=$($brs.deletedAt) role=$($brs.role))" -ForegroundColor Red
        }

        # Dicari lewat `search=`, BUKAN memindai halaman pertama: `per_page` dibatasi
        # 200, jadi pemindaian lulus hampa begitu sekolah punya >200 akun aktif.
        $masihAktif = @((Api GET "users`?search=$([uri]::EscapeDataString($emPulih))&per_page=5").data.data | Where-Object { $_.email -eq $emPulih })
        if (@($masihAktif).Count -eq 0) { $script:PASS++; Write-Host "  [PASS] akun terhapus tidak bocor ke /users biasa" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] akun terhapus masih muncul di /users" -ForegroundColor Red }
    }

    $rr = Api POST "users/$uidP/restore"
    Chk "POST users/{id}/restore (harus 200)" $rr 200; if ($script:LAST_CHK) {
        if ($rr.data.role -eq 'Guru' -and $rr.data.name -eq "Guru Asli $TS") {
            $script:PASS++; Write-Host "  [PASS] role & nama TIDAK ditimpa" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] data lama ikut berubah (role=$($rr.data.role) name=$($rr.data.name))" -ForegroundColor Red
        }
        if ($rr.data.catatan) { $script:PASS++; Write-Host "  [PASS] menyertakan catatan record domain" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] catatan record domain hilang — operator bisa salah kira 404 = bug izin" -ForegroundColor Red }

        # Catatannya harus MELARANG memakai endpoint ini lebih dulu, bukan sekadar
        # memberi tahu. Versi pertama menyuruh "buat ulang lewat POST /{modul}"
        # SESUDAH restore — dan itu buntu: begitu akunnya aktif, POST /{modul}
        # ditolak 422 "email dipakai akun aktif", sehingga restore justru memblokir
        # satu-satunya jalan memulihkan record domain. Terbukti saat diuji.
        if ("$($rr.data.catatan)" -match 'JANGAN pakai endpoint ini' -and "$($rr.data.catatan)" -match 'masih terhapus') {
            $script:PASS++; Write-Host "  [PASS] catatan memperingatkan urutan yang benar, bukan menyesatkan" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] catatan tidak memperingatkan urutan — operator diarahkan ke 422 buntu" -ForegroundColor Red
        }
    }

    # Pembeda inti dari register: kredensial lama harus selamat.
    $lgLama = Api POST "login" @{ email = $emPulih; password = $pwAsli; device_name = 'restore' }
    if ($lgLama.resCode -eq 200) { $script:PASS++; Write-Host "  [PASS] password LAMA masih berlaku — tidak ada yang ditimpa" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] password lama tidak berlaku ($($lgLama.resCode)) — restore ikut menimpa" -ForegroundColor Red }

    Chk "restore akun yang sudah aktif (harus 409)" (Api POST "users/$uidP/restore") 409
    Chk "restore id tidak ada (harus 404)" (Api POST "users/99999999/restore") 404

    # Password boleh diganti saat memulihkan — plaintext lama tak bisa dikembalikan
    Api DELETE "users/$uidP" | Out-Null
    $rr = Api POST "users/$uidP/restore" @{ password = 'RahasiaBaru456' }
    Chk "restore + password baru (harus 200)" $rr 200; if ($script:LAST_CHK) {
        if ($rr.data.role -eq 'Guru') { $script:PASS++; Write-Host "  [PASS] role tetap utuh meski password diganti" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] role berubah jadi $($rr.data.role)" -ForegroundColor Red }
    }
    Api DELETE "users/$uidP" | Out-Null
    Chk "restore password lemah (harus 422)" (Api POST "users/$uidP/restore" @{ password = '123' }) 422

    # Anti-eskalasi: Administrator Sekolah boleh mendaftarkan user, tapi TIDAK
    # boleh menghidupkan kembali akun yang sudah disingkirkan.
    #
    # Fase ini sengaja berjalan SEBELUM Cleanup: akun Adm. Sekolah di $asTU dibuat
    # oleh suite dan ikut dihapus saat cleanup. Kalau fase ini ditaruh sesudahnya,
    # tokennya sudah mati dan asersi gating membalas 401, bukan 403 — terbaca
    # seperti gating yang bocor padahal cuma fixture yang sudah dibereskan.
    if ($asTU) {
        Chk "Adm. Sekolah GET users/terhapus (harus 403)" (Api GET "users/terhapus" -Token $asTU.tok) 403
        Chk "Adm. Sekolah POST restore (harus 403)" (Api POST "users/$uidP/restore" -Token $asTU.tok) 403
    }
    if ($guruTok) {
        Chk "Guru POST restore (harus 403)" (Api POST "users/$uidP/restore" -Token $guruTok) 403
    }

    # Batas role SETARA destroy()/resetPassword(). Versi pertama endpoint ini
    # TIDAK punya penjaga role sama sekali, dan itu menggabungkan dua kewenangan
    # yang masing-masing dilarang untuk Admin: menghidupkan akun Admin yang sudah
    # dihapus DAN menetapkan passwordnya. Jalurnya nyata: SuperAdmin menghapus
    # akun Admin, lalu Admin lain memulihkannya dengan password pilihan sendiri.
    #
    # Akun Admin-nya dibuat sendiri di sini, BUKAN mengandalkan
    # `akuntest.admin@example.com`: akun itu lahir dari seed-test-accounts.ps1,
    # bukan seeder Laravel, jadi di DB yang masih bersih asersi ini akan lenyap
    # diam-diam dan suite tetap hijau dengan jumlah lebih sedikit — persis cara
    # celah eskalasi ini lolos pertama kali. `register` membuat akun dengan
    # must_change_password = false, jadi tokennya langsung bisa dipakai.
    $emAdmUji = "restore.penguji_$TS@example.com"
    $pwAdmUji = 'PengujiAdm123'
    $rAdm = Api POST "register" @{ name = "Penguji Adm $TS"; email = $emAdmUji; password = $pwAdmUji; confirm_password = $pwAdmUji; role = 'Admin' }
    Chk "siapkan akun Admin penguji eskalasi (harus 201)" $rAdm 201
    $admTok = $null
    if ($script:LAST_CHK) {
        $admTok = (Api POST "login" @{ email = $emAdmUji; password = $pwAdmUji; device_name = 'restore-guard' }).data.token
    }
    if (-not $admTok) {
        $script:FAIL++
        Write-Host "  [FAIL] token Admin penguji tidak didapat — asersi eskalasi TIDAK dijalankan" -ForegroundColor Red
    } else {
        # id SuperAdmin dicari, tidak dipatok 1: pada DB hasil restore dump
        # id-nya bisa berbeda dan asersi gagal palsu terhadap penjaga yang sehat.
        $sa = @((Api GET "users`?role=SuperAdmin&per_page=5").data.data)[0]
        if ($sa) {
            # Yang diuji penjaganya, BUKAN keadaan akunnya — karena itu penjaga
            # role harus berjalan sebelum cek 409; kalau terbalik, Admin bisa
            # memetakan akun mana yang ada dari beda 409 vs 404.
            Chk "Admin memulihkan akun SuperAdmin (harus 403, bukan 409)" (Api POST "users/$($sa.id)/restore" -Token $admTok) 403
        } else {
            $script:FAIL++; Write-Host "  [FAIL] akun SuperAdmin tidak ditemukan untuk uji eskalasi" -ForegroundColor Red
        }

        $emAdm = "restore.adm_$TS@example.com"
        $ra = Api POST "register" @{ name = "Adm $TS"; email = $emAdm; password = 'RahasiaAdm123'; confirm_password = 'RahasiaAdm123'; role = 'Admin' }
        Chk "siapkan akun Admin korban (harus 201)" $ra 201
        if ($script:LAST_CHK) {
            $uidA = @((Api GET "users`?search=$([uri]::EscapeDataString($emAdm))&per_page=5").data.data)[0].id
            Api DELETE "users/$uidA" | Out-Null
            Chk "Admin memulihkan akun Admin lain (harus 403)" (Api POST "users/$uidA/restore" @{ password = 'Diambil123' } -Token $admTok) 403
            # Penjaganya membatasi Admin, bukan mengunci total: SuperAdmin tetap boleh.
            Chk "SuperAdmin memulihkan akun Admin (harus 200)" (Api POST "users/$uidA/restore") 200
            Api DELETE "users/$uidA" | Out-Null
        }

        # Token lama harus mati sesudah restore. Penghapusannya HARUS lewat DB,
        # BUKAN `DELETE /users/{id}`: `destroy()` sudah mencabut token duluan,
        # sehingga 401-nya dijamin muncul entah `restore()` mencabut atau tidak —
        # asersinya jadi hampa dan tetap hijau meski pencabutannya dibuang.
        # Penghapusan langsung di DB justru skenario yang dijaga komentar di
        # `restore()`: baris ter-soft-delete tanpa tokennya ikut mati.
        $uidAdmUji = @((Api GET "users`?search=$([uri]::EscapeDataString($emAdmUji))&per_page=5").data.data)[0].id
        & php Gateway/artisan tinker --execute="App\Models\User::where('id',$uidAdmUji)->delete();" 2>$null | Out-Null

        # Prasyarat diperiksa di DB, BUKAN dengan memanggil API: selama barisnya
        # ter-soft-delete, Passport tidak bisa meresolusi user-nya sehingga token
        # yang MASIH SAH pun membalas 401. Mengukur prasyarat lewat API karena itu
        # akan gagal palsu. Yang benar-benar perlu dipastikan: tokennya belum
        # dicabut, supaya 401 sesudah restore memang buah dari `restore()`.
        # withTrashed WAJIB: barisnya baru saja di-soft-delete, jadi find() biasa
        # mengembalikan null, `?->` korslet, `echo null` tidak mencetak apa pun, dan
        # asersi ini akan MERAH di setiap run — prasyaratnya tak pernah terbukti.
        $qTok = "echo App\Models\User::withTrashed()->find($uidAdmUji)?->tokens()->where('revoked',false)->count();"
        $nTok = (& php Gateway/artisan tinker --execute=$qTok 2>$null | Select-Object -Last 1)
        if ("$nTok" -match '^\s*([1-9][0-9]*)\s*$') {
            $script:PASS++; Write-Host "  [PASS] token belum dicabut sebelum restore ($($Matches[1]) aktif) — prasyarat uji sahih" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] tidak ada token aktif sebelum restore (hasil: '$nTok') — uji pencabutan jadi hampa" -ForegroundColor Red
        }

        $rp = Api POST "users/$uidAdmUji/restore"
        Chk "pulihkan akun penguji (harus 200)" $rp 200; if ($script:LAST_CHK) {
            if ($rp.data.tokenDicabut -eq $true) { $script:PASS++; Write-Host "  [PASS] respons menyatakan token dicabut" -ForegroundColor Green }
            else { $script:FAIL++; Write-Host "  [FAIL] tokenDicabut=$($rp.data.tokenDicabut)" -ForegroundColor Red }
        }
        Chk "token LAMA mati setelah restore (harus 401)" (Api GET "user" -Token $admTok) 401
        Api DELETE "users/$uidAdmUji" | Out-Null
    }

    Chk "users/terhapus?search[]= (harus 422, bukan 500)" (Api GET "users/terhapus`?search[]=a") 422

    # Jejak audit — aksi istimewa tanpa jejak tidak bisa dipertanggungjawabkan
    $q = "echo App\Models\AuditLog::where('action','restored')->where('payload','like','%users/{id}/restore%')->count();"
    $n = (& php Gateway/artisan tinker --execute=$q 2>$null | Select-Object -Last 1)
    if ("$n" -match '^\s*([0-9]+)\s*$' -and [int]$Matches[1] -gt 0) {
        $script:PASS++; Write-Host "  [PASS] restore tercatat di audit log ($($Matches[1]) baris)" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] restore TIDAK tercatat di audit (hasil: '$n')" -ForegroundColor Red
    }

    # bersih-bersih
    $rx = Api POST "users/$uidP/restore"
    if ($rx.resCode -eq 200) { Api DELETE "users/$uidP" | Out-Null }
}


# ──────────────────────────────────────────────
#  Fase 20 — Kebocoran penanda & higiene paginasi
# ──────────────────────────────────────────────
Write-Host ""
Write-Host "== Fase 20: Kebocoran penanda & higiene paginasi ==" -ForegroundColor Cyan

# Penanda Administrator Sekolah TIDAK pernah diberikan lewat `register` — asalnya
# hanya record karyawan. Dulu jalur pemulihan di register tidak menyentuh kolom
# itu sama sekali, sehingga menghapus akun Adm. Sekolah lalu mendaftarkan ulang
# emailnya sebagai Karyawan BIASA menghasilkan akun yang tetap berpenanda: hak
# manajemen akademik berpindah ke orang baru tanpa ada yang memberikannya.
$emBocor = "flagbocor_$TS@example.com"
$rk = Api POST "karyawan" @{ email = $emBocor; nip = "93$TS"; namaLengkap = "AS Asli $TS"; jabatan = 'Tata Usaha'; isAdminSekolah = $true }
Chk "siapkan karyawan Administrator Sekolah (harus 201)" $rk 201
if ($script:LAST_CHK) {
    $idKB = $rk.data.idKaryawan
    $uB = @((Api GET "users`?search=$([uri]::EscapeDataString($emBocor))&per_page=5").data.data)[0]
    if ($uB.isAdminSekolah -eq $true) { $script:PASS++; Write-Host "  [PASS] penanda menyala pada pemilik asli" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] penanda tidak menyala — fixture tidak sahih, uji berikutnya jadi hampa" -ForegroundColor Red }

    Api DELETE "users/$($uB.id)" | Out-Null
    $rr = Api POST "register" @{ name = "Orang Baru $TS"; email = $emBocor; password = 'OrangBaru123'; confirm_password = 'OrangBaru123'; role = 'Karyawan' }
    Chk "daftar ulang email bekas Adm. Sekolah (harus 201)" $rr 201; if ($script:LAST_CHK) {
        $uB2 = @((Api GET "users`?search=$([uri]::EscapeDataString($emBocor))&per_page=5").data.data)[0]
        if ($uB2.isAdminSekolah -eq $false) {
            $script:PASS++; Write-Host "  [PASS] penanda Adm. Sekolah TIDAK terbawa ke pemilik baru" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] penanda BOCOR — pemilik baru dapat hak manajemen akademik" -ForegroundColor Red
        }
    }
    if ($idKB) { Api DELETE "karyawan/$idKB" | Out-Null }
    $ux = @((Api GET "users`?search=$([uri]::EscapeDataString($emBocor))&per_page=5").data.data)[0]
    if ($ux) { Api DELETE "users/$($ux.id)" | Out-Null }
}

# Tautan paginasi harus membawa parameter aslinya. Tanpa itu klien yang mengikuti
# `next_page_url` diam-diam kembali ke 10/halaman DAN kehilangan filternya —
# melompati baris sekaligus menampilkan data yang sengaja disaring.
foreach ($ep in @("users`?per_page=3&role=Guru", "users/terhapus`?per_page=3&role=Karyawan")) {
    $rp = Api GET $ep
    if ($rp.resCode -eq 200) {
        $nx = "$($rp.data.next_page_url)"
        if ($nx -eq '') {
            $script:PASS++; Write-Host "  [PASS] $ep - satu halaman saja, tak ada tautan untuk diperiksa" -ForegroundColor Green
        } elseif ($nx -match 'per_page=3' -and $nx -match 'role=') {
            $script:PASS++; Write-Host "  [PASS] next_page_url mempertahankan per_page & role" -ForegroundColor Green
        } else {
            $script:FAIL++; Write-Host "  [FAIL] next_page_url kehilangan parameter: $nx" -ForegroundColor Red
        }
    } else { $script:FAIL++; Write-Host "  [FAIL $($rp.resCode)] GET $ep" -ForegroundColor Red }
}

# Password yang dipilih admin sudah diketahui admin; pemiliknya harus menggantinya
# saat login pertama, memakai mekanisme force.pwd yang sudah ada.
$emWajib = "wajibganti_$TS@example.com"
$rw = Api POST "register" @{ name = "Wajib $TS"; email = $emWajib; password = 'AwalnyaBebas123'; confirm_password = 'AwalnyaBebas123'; role = 'Guru' }
Chk "siapkan akun uji wajib-ganti (harus 201)" $rw 201
if ($script:LAST_CHK) {
    $uW = @((Api GET "users`?search=$([uri]::EscapeDataString($emWajib))&per_page=5").data.data)[0]
    Api DELETE "users/$($uW.id)" | Out-Null
    $rr = Api POST "users/$($uW.id)/restore" @{ password = 'DitentukanAdmin123' }
    Chk "restore + password dari admin (harus 200)" $rr 200; if ($script:LAST_CHK) {
        if ($rr.data.wajibGantiPassword -eq $true) { $script:PASS++; Write-Host "  [PASS] respons menandai wajib ganti password" -ForegroundColor Green }
        else { $script:FAIL++; Write-Host "  [FAIL] wajibGantiPassword=$($rr.data.wajibGantiPassword)" -ForegroundColor Red }
    }
    $lgW = Api POST "login" @{ email = $emWajib; password = 'DitentukanAdmin123'; device_name = 'wajib' }
    if ($lgW.data.mustChangePassword -eq $true) {
        $script:PASS++; Write-Host "  [PASS] login menuntut ganti password (kredensial pilihan admin tidak dipakai selamanya)" -ForegroundColor Green
    } else {
        $script:FAIL++; Write-Host "  [FAIL] mustChangePassword=$($lgW.data.mustChangePassword) — password yang diketahui admin berlaku terus" -ForegroundColor Red
    }
    Api DELETE "users/$($uW.id)" | Out-Null
}


# ──────────────────────────────────────────────
#  PHASE 16.95 — SATU SEKOLAH UTUH
# ──────────────────────────────────────────────
# Fase lain memakai data yang kebetulan ada, jadi sebagian rute hanya pernah diuji jalur
# PENOLAKANNYA (2026-12-13: 24 dari 139 rute belum pernah dijawab sukses di server live).
# Di sini semuanya dibuat sendiri pada tahun ajaran 2098/2099: kelas, mapel, guru, siswa,
# jadwal, nilai, absensi. Yang diperiksa ISI jawabannya, bukan hanya kode statusnya.
Section "Phase 16.95: Satu Sekolah Utuh (tahun ajaran uji 2098/2099)"

function Sama([string]$Label, $Dapat, $Harap) {
    if ("$Dapat" -eq "$Harap") { $script:PASS++; Write-Host "  [PASS] $Label = $Dapat" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] $Label = '$Dapat' (harusnya '$Harap')" -ForegroundColor Red }
}
# Login akun baru dengan password awalnya, lalu ganti password (wajib sebelum fitur lain terbuka).
function Masuk([string]$Email, [string]$PwAwal) {
    $lg = Api POST "login" @{ email = $Email; password = $PwAwal; device_name = 'uji-sekolah' }
    if ($lg.resCode -ne 200) { return $null }
    $g = Api POST "password" @{ current_password = $PwAwal; new_password = "Sekolah$TS"; confirm_password = "Sekolah$TS" } -Token $lg.data.token
    if ($g.resCode -eq 429) { Start-Sleep -Seconds 62; $g = Api POST "password" @{ current_password = $PwAwal; new_password = "Sekolah$TS"; confirm_password = "Sekolah$TS" } -Token $lg.data.token }
    return $lg.data.token
}

$U = @{}                                    # semua id buatan fase ini
$uTa = '2098/2099'; $uQ = "tahun_ajaran=2098/2099&semester=1"
$uPer = @{ tahun_ajaran = $uTa; semester = 1 }
$uUid = '9' + (Get-Date -Format 'yyMMddHHmmss').Substring(1)
# Baris tanpa endpoint hapus (bobot nilai, absensi) hanya bisa dibuang langsung di database, jadi
# hanya dibuat bila server yang diuji ada di mesin ini.
$uLokal = (-not $env:TEST_BASE_URL) -and (Test-Path 'AkademikService/artisan')
$uFoto = Join-Path ([System.IO.Path]::GetTempPath()) "uji-sekolah-$uUid.jpg"
New-JpegExif6 $uFoto 600

try {
    # ── Data induk ──
    $r = Api POST "class" @{ noKelas = 97; tingkat = 3; jurusan = "IPS"; limitSiswa = 2 }
    Chk "buat kelas XII IPS 97" $r 201; $U.kelas = $r.data.idKelas
    $r = Api POST "mapel" @{ kode = "TST9$TS"; namaPelajaran = "Test Mapel $TS" }
    Chk "buat mapel" $r 201; $U.mapel = $r.data.idPelajaran
    $r = Api-Upload "guru" @{
        email = "kt.$uUid@example.com"; nik = "37$uUid"; nip = "197001$uUid"; namaLengkap = "Uji Kartu $TS"
        telephone = '081234567890'; jenisKelamin = 'Perempuan'; tempatLahir = 'Solo'; tanggalLahir = '1990-01-01'
        alamat = 'Jl. Uji'; statusKepegawaian = 'PNS'; tanggalMasuk = '2020-01-01'; jabatan = 'Guru'
        pendidikanTerakhir = 'S1'; jurusan = 'Matematika'; universitas = 'Univ Uji'; tahunLulus = '2012'
    } $uFoto -FileMime 'image/jpeg'
    Chk "buat guru" $r 201; $U.guru = $r.data.idGuru; $uPwGuru = "$($r.data.passwordAwal)"
    $r = Api-Upload "siswa" @{
        email = "ks.$uUid@example.com"; nisn = "38$uUid"; namaLengkap = "Uji Kartu $TS"; telephone = '081234567890'
        jenisKelamin = 'Laki-Laki'; tempatLahir = 'Solo'; tanggalLahir = '2010-01-01'; tanggalMasuk = '2024-07-01'
        alamat = 'Jl. Uji'; namaIbu = 'Ibu Uji'
    } $uFoto -FileMime 'image/jpeg'
    Chk "buat siswa" $r 201; $U.siswa = $r.data.idSiswa; $uPwSiswa = "$($r.data.passwordAwal)"
    $r = Api POST "karyawan" @{ email = "as.biasa.9$TS@sekolah.test"; nip = "79$TS"; namaLengkap = "Uji Kartu $TS"; jabatan = 'Satpam' }
    Chk "buat karyawan" $r 201; $U.karyawan = $r.data.idKaryawan

    # ── Ubah data orang: yang dikirim berubah, yang tidak dikirim tetap ──
    $r = Api POST "siswa/update" @{ idSiswa = $U.siswa; alamat = 'Jl. Pindah 5'; status = 'Pindah' }
    Chk "POST /siswa/update" $r 202
    $d = (Api GET "siswa`?idSiswa=$($U.siswa)").data
    Sama "alamat siswa sesudah diubah" $d.alamat 'Jl. Pindah 5'; Sama "status siswa sesudah diubah" $d.status 'Pindah'; Sama "NISN siswa tidak ikut berubah" $d.nisn "38$uUid"
    Api POST "siswa/update" @{ idSiswa = $U.siswa; status = 'Aktif' } | Out-Null
    $r = Api POST "karyawan/update" @{ idKaryawan = $U.karyawan; jabatan = 'Staf TU' }
    Chk "POST /karyawan/update" $r 202
    $d = (Api GET "karyawan`?idKaryawan=$($U.karyawan)").data
    Sama "jabatan karyawan sesudah diubah" $d.jabatan 'Staf TU'; Sama "NIP karyawan tidak ikut berubah" $d.nip "79$TS"

    # ── Kartu pegawai ──
    foreach ($m in @(@{ u = 'guru'; k = 'idGuru'; id = $U.guru; awal = 'GUR-' }, @{ u = 'karyawan'; k = 'idKaryawan'; id = $U.karyawan; awal = 'KAR-' })) {
        $r = Api POST "$($m.u)/kartu/terbitkan" @{ $m.k = $m.id }
        Chk "POST /$($m.u)/kartu/terbitkan" $r 200; Sama "awalan UID kartu $($m.u)" "$($r.data.kartuUid)".Substring(0, [Math]::Min(4, "$($r.data.kartuUid)".Length)) $m.awal
        $r = Api POST "$($m.u)/kartu/blokir" @{ $m.k = $m.id; status = 'hilang' }
        Chk "POST /$($m.u)/kartu/blokir" $r 200; Sama "status kartu $($m.u)" $r.data.kartuStatus 'hilang'
    }

    # ── Pembagian kelas, wali, pengampu, jadwal ──
    $r = Api POST "akademik/kelas/assign" (@{ siswa_id = $U.siswa; kelas_id = $U.kelas } + $uPer)
    Chk "tempatkan siswa di kelas" $r 201; $U.siswaKelas = $r.data.idSiswaKelas
    $r = Api POST "akademik/wali" (@{ guru_id = $U.guru; kelas_id = $U.kelas } + $uPer)
    Chk "tetapkan wali kelas" $r 201; $U.wali = $r.data.idWaliKelas
    if ($guruId) {
        $r = Api PATCH "akademik/wali/$($U.wali)" @{ guru_id = $guruId }
        Chk "PATCH /akademik/wali/{id} (ganti wali)" $r 200
        $r = Api GET "akademik/guru/$guruId/wali`?$uQ"
        Chk "GET /akademik/guru/{id}/wali" $r 200; Sama "kelas perwalian guru pengganti" @($r.data)[0].kelasId $U.kelas
        Api PATCH "akademik/wali/$($U.wali)" @{ guru_id = $U.guru } | Out-Null
    } else { Skip "ganti wali" "tidak ada guru kedua" }
    $r = Api POST "akademik/pengampu" (@{ guru_id = $U.guru; mapel_id = $U.mapel; kelas_id = $U.kelas } + $uPer)
    Chk "POST /akademik/pengampu" $r 201; $U.pengampu = $r.data.idPengampuMapel
    $uJam = @((Api GET "akademik/jam").data | Where-Object { -not $_.hari })[0].idJam
    $r = Api POST "akademik/jadwal" @{ pengampu_mapel_id = $U.pengampu; hari = 'Senin'; jam_mulai_id = $uJam; jam_selesai_id = $uJam; ruangan = 'R-Uji' }
    Chk "buat jadwal" $r 201; $U.jadwal = $r.data.idJadwal

    # ── Bobot nilai 50/25/25 ──
    if ($uLokal) {
        $r = Api POST "akademik/pengaturan-nilai" (@{ bobot_harian = 50; bobot_uts = 25; bobot_uas = 25 } + $uPer)
        Chk "POST /akademik/pengaturan-nilai" $r 201
    } else { Skip "POST /akademik/pengaturan-nilai" "tidak ada endpoint hapus; hanya diuji di mesin server" }

    # ── Guru: nilai & absensi pelajaran di kelasnya sendiri ──
    $uGuruTok = Masuk "kt.$uUid@example.com" $uPwGuru
    if ($uGuruTok) {
        $r = Api POST "akademik/nilai" @{ siswa_kelas_id = $U.siswaKelas; pengampu_mapel_id = $U.pengampu; nilai_harian_1 = 80; nilai_uts = 60; nilai_uas = 100 } -Token $uGuruTok
        Chk "guru menginput nilai" $r 201; $U.nilai = $r.data.idNilai
        if ($uLokal) { Sama "nilai akhir (80x50% + 60x25% + 100x25%)" ([double]$r.data.nilaiAkhir) 80 }
        $r = Api POST "absensi/pin/atur" @{ pin = '2468' } -Token $uGuruTok
        Chk "POST /absensi/pin/atur (guru, PIN sendiri)" $r 200
        $r = Api GET "akademik/absensi/pelajaran/sekarang" -Token $uGuruTok
        Chk "GET /akademik/absensi/pelajaran/sekarang (guru)" $r 200
        $r = Api GET "akademik/absensi/pelajaran/$($U.jadwal)/siswa" -Token $uGuruTok
        Chk "GET /akademik/absensi/pelajaran/{jadwal}/siswa (guru)" $r 200
        if ($uLokal) {
            $r = Api POST "akademik/absensi/pelajaran/tandai" @{ jadwal_id = $U.jadwal; absensi = @(@{ siswa_id = $U.siswa; status = 'izin'; keterangan = 'uji' }, @{ siswa_id = 999999999; status = 'hadir' }) } -Token $uGuruTok
            Chk "POST /akademik/absensi/pelajaran/tandai (guru)" $r 200
            Sama "tersimpan (hanya anggota kelas)" $r.data.tersimpan 1; Sama "siswa di luar kelas dilewati" @($r.data.dilewati).Count 1
        } else { Skip "POST /akademik/absensi/pelajaran/tandai" "tidak ada endpoint hapus; hanya diuji di mesin server" }
        if ($testPengampuId) { Chk "guru mengubah jadwal (harus 403)" (Api PATCH "akademik/jadwal/$($U.jadwal)" @{ ruangan = 'X' } -Token $uGuruTok) 403 }
    } else { $script:FAIL++; Write-Host "  [FAIL] guru uji tidak bisa login dengan password awalnya" -ForegroundColor Red }

    # ── Siswa: melihat miliknya sendiri ──
    $uSiswaTok = Masuk "ks.$uUid@example.com" $uPwSiswa
    if ($uSiswaTok) {
        $r = Api GET "akademik/nilai/saya`?$uQ" -Token $uSiswaTok
        Chk "GET /akademik/nilai/saya" $r 200; Sama "jumlah nilai siswa" @($r.data).Count 1; Sama "id nilai siswa" @($r.data)[0].idNilai $U.nilai
        $r = Api GET "akademik/raport/saya`?$uQ" -Token $uSiswaTok
        Chk "GET /akademik/raport/saya" $r 200
        $r = Api GET "akademik/nilai/ranking/saya`?$uQ" -Token $uSiswaTok
        Chk "GET /akademik/nilai/ranking/saya" $r 200; $uRank = ($r.data | ConvertTo-Json -Depth 8 -Compress)
        if ($uRank -match '"(ranking|peringkat)":1\b') { $script:PASS++; Write-Host "  [PASS] satu-satunya siswa di kelas = peringkat 1" -ForegroundColor Green } else { $script:FAIL++; Write-Host "  [FAIL] peringkat siswa: $uRank" -ForegroundColor Red }
        $r = Api GET "akademik/absensi/rekap/harian/saya`?$uQ" -Token $uSiswaTok
        Chk "GET /akademik/absensi/rekap/harian/saya" $r 200
        $r = Api GET "akademik/absensi/rekap/pelajaran/saya`?$uQ" -Token $uSiswaTok
        Chk "GET /akademik/absensi/rekap/pelajaran/saya" $r 200
        if ($uLokal) {
            $uRekap = ($r.data | ConvertTo-Json -Depth 8 -Compress)
            if ($uRekap -match '"izin":1\b') { $script:PASS++; Write-Host "  [PASS] izin yang ditandai guru muncul di rekap siswa" -ForegroundColor Green } else { $script:FAIL++; Write-Host "  [FAIL] rekap pelajaran siswa: $uRekap" -ForegroundColor Red }
        }
        Chk "siswa membuka jadwal siswa lain (harus 403)" (Api GET "akademik/jadwal/siswa/$([int]$U.siswa + 1)" -Token $uSiswaTok) 403
    } else { $script:FAIL++; Write-Host "  [FAIL] siswa uji tidak bisa login dengan password awalnya" -ForegroundColor Red }

    # ── Periode khusus + ambang absensinya, dan acara ──
    $r = Api POST "akademik/periode" (@{ nama = "Uji Ramadan $TS"; jenis = 'ramadan'; berlaku_dari = '2098-08-01'; berlaku_sampai = '2098-08-20' } + $uPer)
    Chk "buat periode khusus" $r 201; $U.periode = $r.data.idPeriode
    $r = Api PATCH "akademik/periode/$($U.periode)" @{ berlaku_sampai = '2098-08-25' }
    Chk "PATCH /akademik/periode/{id}" $r 200; Sama "akhir periode sesudah diubah" "$($r.data.berlakuSampai)".Substring(0, [Math]::Min(10, "$($r.data.berlakuSampai)".Length)) '2098-08-25'
    Chk "periode: tanggal selesai sebelum mulai (harus 422)" (Api PATCH "akademik/periode/$($U.periode)" @{ berlaku_sampai = '2098-07-01' }) 422
    $r = Api POST "akademik/pengaturan-absensi" (@{ periode_id = $U.periode; jam_masuk_sekolah = '07:30'; batas_terlambat_siswa = '07:45' } + $uPer)
    Chk "buat pengaturan absensi untuk periode itu" $r 201; $U.absensi = $r.data.idPengaturanAbsensi
    $r = Api PATCH "akademik/pengaturan-absensi/$($U.absensi)" @{ batas_terlambat_siswa = '08:00' }
    Chk "PATCH /akademik/pengaturan-absensi/{id}" $r 200
    $r = Api GET "akademik/pengaturan-absensi/efektif`?$uQ&tanggal=2098-08-10"
    Sama "ambang yang berlaku selama periode" "$($r.data.pengaturan.batasTerlambatSiswa)".Substring(0, [Math]::Min(5, "$($r.data.pengaturan.batasTerlambatSiswa)".Length)) '08:00'
    $r = Api POST "akademik/acara" @{ judul = "Uji Acara $TS"; kategori = 'kegiatan'; tanggal_mulai = '2098-09-01'; tanggal_selesai = '2098-09-02' }
    Chk "buat acara" $r 201; $U.acara = $r.data.idAcara
    $r = Api PATCH "akademik/acara/$($U.acara)" @{ judul = "Uji Acara Baru $TS" }
    Chk "PATCH /akademik/acara/{id}" $r 200; Sama "judul acara sesudah diubah" $r.data.judul "Uji Acara Baru $TS"

    # ── Menghapus pengampu: ditolak selama masih punya nilai, boleh sesudahnya ──
    Chk "hapus pengampu yang masih punya nilai (harus 409)" (Api DELETE "akademik/pengampu/$($U.pengampu)") 409
    Chk "hapus nilai" (Api DELETE "akademik/nilai/$($U.nilai)") 202
    Chk "hapus jadwal" (Api DELETE "akademik/jadwal/$($U.jadwal)") 202
    Chk "DELETE /akademik/pengampu/{id}" (Api DELETE "akademik/pengampu/$($U.pengampu)") 202
} finally {
    Remove-Item $uFoto -ErrorAction SilentlyContinue
    if (-not $CFG.SkipCleanup) {
        # 404 = sudah dihapus uji di atas
        foreach ($h in @(@('acara', 'akademik/acara'), @('absensi', 'akademik/pengaturan-absensi'), @('periode', 'akademik/periode'), @('nilai', 'akademik/nilai'), @('jadwal', 'akademik/jadwal'),
                @('pengampu', 'akademik/pengampu'), @('wali', 'akademik/wali'), @('siswaKelas', 'akademik/kelas/assign'), @('siswa', 'siswa'), @('guru', 'guru'), @('karyawan', 'karyawan'), @('mapel', 'mapel'), @('kelas', 'class'))) {
            if (-not $U[$h[0]]) { continue }
            $r = Api DELETE "$($h[1])/$($U[$h[0]])"
            if ($r.resCode -notin 200, 202, 404) { Write-Host "  [WARN] DELETE $($h[1])/$($U[$h[0]]) gagal ($($r.resCode)): $($r.resMsg)" -ForegroundColor Yellow }
        }
        if ($uLokal) {
            $q = "App\Models\PengaturanNilai::where('tahun_ajaran','2098/2099')->delete();" + $(if ($U.siswa) { "App\Models\AbsensiPelajaran::where(['siswa_id'=>$([int]$U.siswa),'tahun_ajaran'=>'2098/2099'])->delete();" })
            & php AkademikService/artisan tinker --execute=$q 2>$null | Out-Null
        }
        Write-Host "  [CLEAN] sekolah uji dihapus" -ForegroundColor DarkGray
    }
}

} finally {
# Cleanup di `finally`: tetap jalan walau suite terhenti di tengah (Ctrl+C, error
# fatal). Dulu run yang terhenti meninggalkan kelas/mapel/karyawan & AKUN uji aktif.
Section "Phase 17: Cleanup"

if ($CFG.SkipCleanup) {
    Write-Host "  [SKIP] Cleanup dilewati (SkipCleanup=`$true)" -ForegroundColor Yellow
} else {
    # Hapus karyawan uji Administrator Sekolah (menghapus akun user-nya juga)
    if ($script:CREATED['karyawan_as']) {
        foreach ($kid in @($script:CREATED['karyawan_as'])) {
            if (-not $kid) { continue }
            $r = Api DELETE "karyawan/$kid"
            $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
            if ($ok) { Write-Host "  [CLEAN] DELETE karyawan id=$kid" -ForegroundColor DarkGray }
        }
    }

    # Bobot nilai semester aktif yang diubah sementara di 12-D3 (bila suite terhenti di antaranya)
    if ($script:PULIHKAN_BOBOT) {
        $b = $script:PULIHKAN_BOBOT
        $r = Api PATCH "akademik/pengaturan-nilai/$($b.id)" @{ bobot_harian = $b.h; bobot_uts = $b.u; bobot_uas = $b.a }
        if ($r.resCode -eq 200) { Write-Host "  [CLEAN] bobot nilai semester dipulihkan ke $($b.h)/$($b.u)/$($b.a)" -ForegroundColor DarkGray }
        else { Write-Host "  [WARN] gagal memulihkan bobot nilai ($($r.resCode)) -- set manual ke $($b.h)/$($b.u)/$($b.a)" -ForegroundColor Yellow }
    }

    # Guru & siswa uji kartu (Phase 16-A)
    foreach ($modul in 'guru', 'siswa') {
        foreach ($rid in @($script:CREATED[$modul])) {
            if (-not $rid) { continue }
            $r = Api DELETE "$modul/$rid"
            $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
            if ($ok) { Write-Host "  [CLEAN] DELETE $modul id=$rid" -ForegroundColor DarkGray }
            else { Write-Host "  [WARN] DELETE $modul id=$rid gagal ($($r.resCode)) -- hapus manual" -ForegroundColor Yellow }
        }
    }

    # Hapus nilai test
    if ($script:CREATED['nilai']) {
        $r = Api DELETE "akademik/nilai/$($script:CREATED['nilai'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE nilai id=$($script:CREATED['nilai'])" -ForegroundColor DarkGray }
    }

    # Hapus jadwal test
    if ($script:CREATED['jadwal']) {
        $r = Api DELETE "akademik/jadwal/$($script:CREATED['jadwal'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE jadwal id=$($script:CREATED['jadwal'])" -ForegroundColor DarkGray }
    }

    # Hapus pengampu test (jika dibuat baru)
    if ($script:CREATED['pengampu']) {
        $r = Api DELETE "akademik/pengampu/$($script:CREATED['pengampu'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE pengampu id=$($script:CREATED['pengampu'])" -ForegroundColor DarkGray }
    }

    # Hapus siswa dari kelas (siswa_kelas)
    if ($script:CREATED['siswaKelas']) {
        $r = Api DELETE "akademik/kelas/assign/$($script:CREATED['siswaKelas'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE siswa_kelas id=$($script:CREATED['siswaKelas'])" -ForegroundColor DarkGray }
    }

    # Hapus mapel test
    if ($script:CREATED['mapel']) {
        $r = Api DELETE "mapel/$($script:CREATED['mapel'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE mapel id=$($script:CREATED['mapel'])" -ForegroundColor DarkGray }
    }

    # Hapus kelas test
    if ($script:CREATED['kelas']) {
        $r = Api DELETE "class/$($script:CREATED['kelas'])"
        $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
        if ($ok) { Write-Host "  [CLEAN] DELETE kelas id=$($script:CREATED['kelas'])" -ForegroundColor DarkGray }
    }

    # Hapus user test
    foreach ($uid in @($testUserId, $siswaTestUserId, $kwTestUserId)) {
        if ($uid) {
            $r = Api DELETE "users/$uid"
            $ok = ($r.resCode -eq 202 -or $r.resCode -eq 200 -or $r.resCode -eq 404)
            if ($ok) { Write-Host "  [CLEAN] DELETE user id=$uid" -ForegroundColor DarkGray }
        }
    }

    Write-Host "  Cleanup selesai." -ForegroundColor DarkGray
}
}  # akhir try/finally Phase 1-17



# ──────────────────────────────────────────────
#  Fase 18 — Rate limit API benar-benar terpasang
# ──────────────────────────────────────────────
# Pernah terjadi: RateLimiter::for('api') terdefinisi rapi di RouteServiceProvider
# tapi TIDAK pernah dipakai. Sejak Laravel 11 grup `api` bawaan hanya menyisipkan
# throttle kalau apiLimiter diset, dan itu cuma terjadi lewat $middleware->
# throttleApi(). Tanpa baris itu seluruh API tak berbatas — 75 permintaan
# beruntun, nol 429 — padahal konfigurasinya terbaca aktif. Header di bawah
# adalah bukti paling murah bahwa middleware-nya benar-benar jalan.
Write-Host ""
Write-Host "== Fase 18: Rate limit API ==" -ForegroundColor Cyan

function RateHead($path, $tok) {
    $h = @{ Accept = 'application/json' }
    if ($tok) { $h['Authorization'] = "Bearer $tok" }
    try {
        $r = Invoke-WebRequest -Uri "$($CFG.BaseUrl)/$path" -Headers $h -UseBasicParsing -TimeoutSec $CFG.Timeout
        return @{ lim = $r.Headers['X-RateLimit-Limit']; rem = $r.Headers['X-RateLimit-Remaining'] }
    } catch {
        $e = $_.Exception.Response
        if ($e) { return @{ lim = $e.Headers['X-RateLimit-Limit']; rem = $e.Headers['X-RateLimit-Remaining'] } }
        return @{ lim = $null; rem = $null }
    }
}

$rl1 = RateHead "user" $script:TOKEN
if ($rl1.lim) { $script:PASS++; Write-Host "  [PASS] throttle API terpasang (X-RateLimit-Limit=$($rl1.lim))" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] TIDAK ada header rate limit — throttleApi() hilang, API tak berbatas" -ForegroundColor Red }

# 240 = cabang per-user. Kalau 300, kuncinya jatuh ke IP: seluruh sekolah di
# balik satu NAT berbagi satu ember dan bisa saling mengunci.
if ("$($rl1.lim)" -eq "240") { $script:PASS++; Write-Host "  [PASS] batas per-user (240/menit), bukan cadangan per-IP" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] batas=$($rl1.lim), harusnya 240 — kunci limiter tidak per-user" -ForegroundColor Red }

# Ember dihitung lintas endpoint, bukan per-route
$rl2 = RateHead "siswa/nama" $script:TOKEN
if ([int]$rl2.rem -lt [int]$rl1.rem) { $script:PASS++; Write-Host "  [PASS] ember dihitung lintas endpoint ($($rl1.rem) -> $($rl2.rem))" -ForegroundColor Green }
else { $script:FAIL++; Write-Host "  [FAIL] sisa kuota tidak turun ($($rl1.rem) -> $($rl2.rem))" -ForegroundColor Red }

# Ember TIDAK boleh dibagi antar user — ini yang menentukan aman/tidaknya di
# jaringan sekolah ber-NAT, tempat ratusan perangkat memakai satu IP publik.
if ($guruTok) {
    $rlG = RateHead "user" $guruTok
    if ([int]$rlG.rem -gt [int]$rl2.rem) { $script:PASS++; Write-Host "  [PASS] ember terpisah per user (guru $($rlG.rem) vs admin $($rl2.rem))" -ForegroundColor Green }
    else { $script:FAIL++; Write-Host "  [FAIL] ember tampak dibagi antar user (guru $($rlG.rem), admin $($rl2.rem))" -ForegroundColor Red }
}
# ──────────────────────────────────────────────
#  SUMMARY
# ──────────────────────────────────────────────
$total = $script:PASS + $script:FAIL
Write-Host ""
Write-Host "══════════════════════════════════════════" -ForegroundColor White
Write-Host "  TEST SUMMARY" -ForegroundColor White
Write-Host "  PASS : $($script:PASS)" -ForegroundColor Green
if ($script:FAIL -gt 0) {
    Write-Host "  FAIL : $($script:FAIL)" -ForegroundColor Red
} else {
    Write-Host "  FAIL : 0" -ForegroundColor Green
}
Write-Host "  SKIP : $($script:SKIP)" -ForegroundColor Yellow
Write-Host "  TOTAL: $total" -ForegroundColor White
if ($script:FAIL -eq 0) {
    Write-Host "  Semua test PASS!" -ForegroundColor Green
} else {
    Write-Host "  Ada $($script:FAIL) test GAGAL." -ForegroundColor Red
}
Write-Host "══════════════════════════════════════════" -ForegroundColor White
