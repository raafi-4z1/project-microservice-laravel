# Microservice Laravel — School Management System

Arsitektur microservice berbasis Laravel 12 dengan API Gateway terpusat. Seluruh request dari klien/frontend masuk melalui **Gateway**, yang kemudian meneruskannya ke masing-masing service menggunakan autentikasi **HMAC SHA-256**.

## Arsitektur

```
Klien / Frontend
      │
      ▼ Bearer Token (Laravel Passport OAuth2)
┌─────────────┐
│   Gateway   │  https://gateway.test
└─────┬───────┘
      │ HMAC SHA-256 (X-Timestamp + X-Nonce + X-Signature: method, path & isi)
      ├──────────────► ClassMicroservices  http://classmicroservices.test
      ├──────────────► MapelService        http://mapelservice.test
      ├──────────────► GuruService         http://guruservice.test
      ├──────────────► SiswaService        http://siswaservice.test
      ├──────────────► KaryawanService     http://karyawanservice.test
      └──────────────► AkademikService     http://akademikservice.test
```

| Folder | Domain lokal | Fungsi | README |
|--------|-------------|--------|--------|
| `Gateway` | `gateway.test` | Auth (OAuth2 Passport), routing, RBAC, audit log, **terminal absensi** | [Gateway/README.md](Gateway/README.md) |
| `ClassMicroservices` | `classmicroservices.test` | Manajemen ruang kelas | [ClassMicroservices/README.md](ClassMicroservices/README.md) |
| `MapelService` | `mapelservice.test` | Manajemen mata pelajaran | [MapelService/README.md](MapelService/README.md) |
| `GuruService` | `guruservice.test` | Manajemen data guru + foto + kartu/PIN absensi | [GuruService/README.md](GuruService/README.md) |
| `SiswaService` | `siswaservice.test` | Manajemen data siswa + foto + kartu absensi | [SiswaService/README.md](SiswaService/README.md) |
| `KaryawanService` | `karyawanservice.test` | Manajemen data karyawan + foto + kartu/PIN absensi | [KaryawanService/README.md](KaryawanService/README.md) |
| `AkademikService` | `akademikservice.test` | Pembagian kelas, pengampu mapel, jam & jadwal, nilai, raport, ranking, **absensi** (harian, pelajaran, keluar, rekap) | [AkademikService/README.md](AkademikService/README.md) |
| `bersama` | — | Kode yang dipakai ketujuh aplikasi di atas (bukan aplikasi tersendiri) | bagian berikut |

### Folder `bersama/`

Kode yang dulu disalin ke tiap service kini ada di satu tempat dan dimuat lewat Composer
(`"Bersama\\": "../bersama/src/"`). **Ketujuh folder aplikasi harus berdampingan dengan
`bersama/`** — memindahkan satu service sendirian membuatnya gagal jalan.

| Isi | Untuk |
|---|---|
| `src/Tanda.php`, `src/HanyaGateway.php` | Tanda tangan HMAC: pembuat (Gateway) dan pemeriksa (service) memakai kelas yang sama |
| `src/AplikasiService.php`, `src/Penyedia.php`, `src/Penyambung.php` | Kerangka keenam service, aturan validasi tambahan, sambungan MySQL |
| `src/Amplop.php`, `src/Tolak.php` | Bentuk respons `resCode/resMsg/data`; `throw new Tolak('…', 409)` menghentikan request dari mana pun |
| `src/KontrolerRekaman.php`, `src/KontrolerOrang.php`, `src/Foto.php` | CRUD kelas/mapel dan guru/siswa/karyawan (foto, kartu, PIN) |
| `src/Halaman.php`, `src/Angka.php`, `src/Kunci.php` | Paginasi, angka desimal, kunci antar-request |
| `config/`, `lang/id/` | Konfigurasi dan pesan validasi bersama keenam service; Gateway punya `config/` sendiri |
| `uji/` | Alat uji properti (lihat *Uji properti*) |

Mengubah sesuatu di `bersama/` berlaku untuk **semua** aplikasi: jalankan uji ketujuhnya.

---

## Prasyarat

- **[Laragon](https://laragon.org/download/)** versi Full (sudah termasuk Apache, MySQL, PHP)
- **PHP ≥ 8.2.35** (atau 8.3.36 / 8.4.27 / 8.5.12) — rilis 21 Okt 2026 yang menambal
  **CVE-2026-109618 & CVE-2026-109619** (RCE tanpa login, terpicu saat PHP mem-parsing
  request multipart — *sebelum* kode Laravel jalan, jadi auth/validasi aplikasi tidak
  menolong). Versi di bawahnya **jangan** dipakai. Cek: klik kanan ikon Laragon → PHP → versi.
  - **Versi yang dipakai & teruji: PHP 8.5.12** (NTS x64) — dukungan keamanan s/d 31 Des
    2029, didukung Laravel 12 *maupun* 13; seluruh `run-tests.ps1` lulus di atasnya. Dukungan
    PHP 8.2 sendiri berakhir **31 Des 2026**. Di 8.5 OPcache sudah built-in dan **aktif**
    (perubahan kode terbaca ±2 detik setelah disimpan) — **jangan** tambahkan
    `zend_extension=opcache` di `php.ini` (memunculkan warning). Ukuran bawaannya terlalu
    kecil untuk tujuh aplikasi; lihat *Kinerja Server*.
  - Saat ganti versi PHP, **jangan salin `php.ini` dari versi lama.** Opsi yang sudah usang
    (mis. `session.sid_length`, `session.sid_bits_per_character` di 8.5) mencetak "Deprecated"
    di setiap perintah `php`/`artisan`/`composer`. Buat dari `php.ini-development` versi baru,
    lalu terapkan pengaturan di bawah.
  - **Laravel 12** hanya menerima perbaikan keamanan s/d **24 Feb 2027** — rencanakan
    upgrade ke Laravel 13 (butuh PHP ≥ 8.3).
- **Ekstensi PHP yang wajib aktif:** `pdo_mysql`, `gd`, `exif`, `mbstring`, `openssl`, `fileinfo`, `sodium`, `curl`
  (dianjurkan juga: `intl`, `zip`, `pdo_sqlite` untuk unit test `:memory:`, `mysqli` untuk phpMyAdmin)
  - Cek di Laragon: klik kanan ikon Laragon di area notifikasi taskbar → PHP → Extensions
  - `sodium` **wajib** — dependensi Laravel Passport (`lcobucci/jwt`); tanpa ini `composer install` Gateway gagal. `curl` dipakai komunikasi HMAC antar-service. `exif` membaca orientasi foto kamera HP (tanpa ini foto potret tersimpan miring).
  - Cara aktifkan: buka `php.ini` (klik kanan Laragon → PHP → php.ini), hapus `;` di depan baris `extension=...` yang belum aktif, simpan, lalu Reload Laragon.
  - `php.ini` baru (hasil salin `php.ini-development`) **tidak** mengaktifkan ekstensi apa pun dan
    `extension_dir`-nya menunjuk `C:\php\ext` — set `extension_dir` ke folder `ext` versi PHP itu
    (path absolut), kalau tidak semua endpoint 500 (`Call to undefined function mb_split()`).
  - Di `php.ini` itu set juga `upload_tmp_dir` dan `sys_temp_dir` ke `C:/laragon/tmp`. Kalau
    kosong, PHP-CGI memakai `C:\Windows\Temp` — bisa ditulisi tapi tidak bisa di-*list* user
    biasa, sehingga `realpath()` berkas upload gagal dan **setiap upload foto 500**
    (Passport membuka path kosong saat membaca token).
  - Set juga `display_startup_errors = Off` (nilai `-development` adalah On). Peringatan fase
    startup request — mis. `POST Content-Length ... exceeds the limit` saat foto > `post_max_size`
    — kalau tidak dicetak sebagai **HTML di depan JSON**, sehingga app gagal mem-parse respons.
    `display_errors = stderr` tidak menolong: opsi itu diabaikan oleh php-cgi di bawah fcgid
    (nama SAPI-nya `cgi-fcgi`). Error tetap tercatat di `error_log`.
- **`memory_limit` ≥ 256M** — decode foto 6000×6000 (batas validasi) butuh ~150 MB; default 128M membuat upload foto valid gagal 500.
- **Composer ≥ 2.10** — download di [getcomposer.org](https://getcomposer.org). Versi lama (2.4)
  mencetak puluhan baris "Deprecated" di PHP 8.5 dan gagal mengunduh paket dist dari GitHub,
  lalu diam-diam memasang lewat `git clone` (lambat, dan `vendor/` jadi berisi berkas yang
  biasanya dibuang dari rilis). Laragon membawa Composer **sendiri** di `C:\laragon\bin\composer`
  (dipakai terminal Laragon) selain hasil installer resmi — jalankan `composer self-update` di keduanya.
- **Git**

---

## Instalasi

### 1. Clone Repository

Clone ke folder manapun di komputer kamu (tidak harus di dalam folder `www` Laragon):

```sh
git clone https://github.com/raafi-4z1/project-microservice-laravel.git
cd project-microservice-laravel
```

---

### 2. Konfigurasi Virtual Host di Laragon

Karena project ini punya 5 service dengan domain berbeda, kamu perlu mendaftarkan setiap service secara manual di Laragon. **Gateway dikonfigurasi HTTPS**, service lain tetap HTTP internal.

> **Catatan:** Konfigurasi HTTPS dengan mkcert ini hanya untuk **pengembangan lokal**.

#### 2a. Generate Sertifikat SSL dengan mkcert (sekali saja)

Laragon versi baru tidak menyertakan server certificate siap pakai. Gunakan **mkcert** untuk generate sertifikat lokal yang dipercaya browser secara otomatis.

**Install mkcert:**

Pilih salah satu cara:

```powershell
# Cara 1 – via Scoop (direkomendasikan jika sudah punya Scoop)
scoop install mkcert

# Cara 2 – via Chocolatey
choco install mkcert

# Cara 3 – download manual
# Buka https://github.com/FiloSottile/mkcert/releases
# Download mkcert-v*-windows-amd64.exe → rename jadi mkcert.exe
# Letakkan file di C:\Windows\System32\ (folder ini sudah ada di PATH secara default)
# Atau letakkan di folder lain, lalu tambahkan folder tersebut ke PATH:
# Settings Windows → "Edit the system environment variables" → Environment Variables
# → pilih "Path" di System Variables → Edit → New → masukkan path folder tersebut
```

**Generate sertifikat untuk `gateway.test`:**

```powershell
# Install CA lokal mkcert ke Windows (sekali saja, perlu dijalankan sebagai Administrator)
mkcert -install

# Buat folder untuk menyimpan sertifikat
mkdir C:\laragon\etc\ssl\mkcert

# Generate sertifikat gateway.test
cd C:\laragon\etc\ssl\mkcert
mkcert gateway.test
```

Perintah di atas menghasilkan dua file:
- `gateway.test.pem` — sertifikat
- `gateway.test-key.pem` — private key

> Setelah `mkcert -install`, browser (Chrome/Edge/Firefox) otomatis mempercayai sertifikat yang dibuat mkcert — tidak perlu install manual ke Windows.

**Kalau server diakses dari perangkat lain di LAN (HP/tablet, app Android):**
sertakan IP server saat generate, supaya tidak kena *hostname mismatch* ketika
diakses lewat IP:

```powershell
cd C:\laragon\etc\ssl\mkcert
..\mkcert.exe -cert-file gateway-lan.pem -key-file gateway-lan-key.pem `
  gateway.test localhost 127.0.0.1 192.168.12.162 192.168.12.173 192.168.12.174 192.168.12.179 192.168.12.185 192.168.12.186 192.168.12.188 192.168.12.189
```

**Pakai nama berkas tetap** (`-cert-file`/`-key-file`), bukan nama bawaan mkcert:
nama bawaan berubah mengikuti jumlah nama (`gateway.test+1.pem`, `+4.pem`, …),
sehingga tiap penerbitan ulang memaksa vhost ikut diedit. Dengan nama tetap, vhost
cukup menunjuk `gateway-lan.pem` sekali dan seterusnya hanya perlu restart Apache.

**Cantumkan semua IP yang pernah dipakai server**, bukan hanya yang sekarang. IP
LAN-nya berasal dari DHCP dan sudah berpindah `.185` → `.173` → `.162` → … → `.174` → `.189` → `.188`; tiap IP
yang tidak tercantum membuat app Android ditolak *hostname mismatch* — sementara
`curl -k` dan skrip uji tetap hijau, jadi kerusakannya baru ketahuan di HP. Solusi
sebenarnya tetap **DHCP reservation** di router.

> **Penting:** ini hanya mengatasi *hostname mismatch*. CA milik mkcert tetap
> tidak dikenal perangkat lain, jadi HP/app Android masih akan menolak dengan
> `Trust anchor for certification path not found`. Untuk klien Android: pakai
> trust-all di build **debug** saja, atau pasang `rootCA.pem` mkcert ke device
> lewat `network_security_config.xml` (`<debug-overrides>`). Build rilis wajib
> sertifikat yang benar-benar tepercaya.

#### 2b. Buat file konfigurasi Virtual Host

1. Klik kanan ikon Laragon di area notifikasi taskbar (pojok kanan bawah layar, di sebelah jam) → **Apache** → **sites-enabled** → folder akan terbuka
2. Buat file baru bernama `microservice.conf` di folder tersebut
3. Isi dengan konfigurasi berikut (sesuaikan path ke lokasi project kamu):

```apache
# Ganti path di baris "Define BASE" dengan lokasi project kamu — CUKUP SEKALI.
# Contoh: Define BASE "C:/Users/NamaKamu/Documents/project-microservice-laravel"
Define BASE "C:/path/to/project-microservice-laravel"

# Aturan direktori ditulis SEKALI — berlaku rekursif untuk semua service di bawah BASE
<Directory "${BASE}">
    AllowOverride All
    Require all granted
</Directory>

# ─── GATEWAY: HTTP → HTTPS redirect ─────────────────────────────────────────
# Pakai %{HTTP_HOST}, JANGAN hardcode "https://gateway.test/". Client LAN/HP
# menembak lewat IP; kalau di-hardcode mereka dilempar ke nama gateway.test yang
# tidak bisa di-resolve di device. Dengan %{HTTP_HOST}, http://<IP>/api/... akan
# diarahkan ke https://<IP>/api/... (host aslinya dipertahankan).
<VirtualHost *:80>
    ServerName gateway.test
    RewriteEngine On
    RewriteRule ^/?(.*) https://%{HTTP_HOST}/$1 [R=301,L]
</VirtualHost>

# ─── GATEWAY: HTTPS (satu-satunya yang diakses client/browser) ───────────────
# Untuk akses dari HP/LAN (mis. demo Android via IP), tambahkan alias HANYA di sini:
#   ServerAlias 192.168.x.x
<VirtualHost *:443>
    ServerName gateway.test
    DocumentRoot "${BASE}/Gateway/public"
    SSLEngine on
    # gateway-lan.pem: memuat gateway.test DAN IP LAN (lihat 2a). Pakai
    # gateway.test.pem hanya kalau server memang tidak pernah diakses dari LAN —
    # sertifikat itu tidak memuat IP, dan app Android akan ditolak.
    SSLCertificateFile    "C:/laragon/etc/ssl/mkcert/gateway-lan.pem"
    SSLCertificateKeyFile "C:/laragon/etc/ssl/mkcert/gateway-lan-key.pem"
</VirtualHost>

# ─── SERVICE INTERNAL: hanya localhost (127.0.0.1), TIDAK diekspos ke LAN ──────
# Jangan ubah ke *:80 atau tambah alias IP — otorisasi antar-service via HMAC
# mengandalkan service ini hanya bisa dijangkau lewat Gateway.
<VirtualHost 127.0.0.1:80>
    ServerName classmicroservices.test
    DocumentRoot "${BASE}/ClassMicroservices/public"
</VirtualHost>

<VirtualHost 127.0.0.1:80>
    ServerName mapelservice.test
    DocumentRoot "${BASE}/MapelService/public"
</VirtualHost>

<VirtualHost 127.0.0.1:80>
    ServerName guruservice.test
    DocumentRoot "${BASE}/GuruService/public"
</VirtualHost>

<VirtualHost 127.0.0.1:80>
    ServerName siswaservice.test
    DocumentRoot "${BASE}/SiswaService/public"
</VirtualHost>

<VirtualHost 127.0.0.1:80>
    ServerName karyawanservice.test
    DocumentRoot "${BASE}/KaryawanService/public"
</VirtualHost>

<VirtualHost 127.0.0.1:80>
    ServerName akademikservice.test
    DocumentRoot "${BASE}/AkademikService/public"
</VirtualHost>
```

4. Simpan file, lalu klik kanan ikon Laragon di area notifikasi taskbar → **Reload** (atau restart Apache)

#### 2c. Konfigurasi DNS / hosts file

**Menggunakan Laragon:** Laragon memiliki DNS server built-in yang secara otomatis me-resolve semua domain `*.test` ke `127.0.0.1`. Kamu tidak perlu mengedit file `hosts` secara manual — Laragon menanganinya.

Jika domain `.test` tidak terbaca (error "server not found") meskipun sudah di-reload, DNS Laragon mungkin tidak aktif. Tambahkan baris berikut ke file `C:\Windows\System32\drivers\etc\hosts` secara manual (perlu dibuka sebagai Administrator):

```
127.0.0.1    gateway.test
127.0.0.1    classmicroservices.test
127.0.0.1    mapelservice.test
127.0.0.1    guruservice.test
127.0.0.1    siswaservice.test
127.0.0.1    karyawanservice.test
127.0.0.1    akademikservice.test
```

**Menggunakan web server lain (IIS, XAMPP, Nginx standalone, dll.):** Web server selain Laragon tidak memiliki DNS management otomatis. Kamu **wajib** menambahkan entri hosts di atas secara manual agar domain `.test` dapat dikenali sistem.

---

> **Bahasa pesan (semua service).** `.env.example` berisi `APP_LOCALE=id`, sehingga pesan
> validasi 422 berbahasa Indonesia dengan nama field manusiawi (mis. *"NISN sudah dipakai
> data lain."*) dari `bersama/lang/id/validation.php` — satu berkas untuk ketujuh aplikasi.
> App menampilkan `resMsg` apa adanya ke pengguna, jadi **jangan** ubah ke `en`.

### 3. Setup Gateway

Buka terminal di folder `Gateway`:

```sh
cd Gateway
composer install
cp .env.example .env
```

Edit file `.env` dan isi bagian berikut:

```env
APP_URL=https://gateway.test

SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=gateway_db
DB_USERNAME=root
DB_PASSWORD=

# Secret HMAC per service (nilai di bawah adalah default)
CLASS_SERVICE_BASE_URL=http://classmicroservices.test
CLASS_SERVICE_SECRET=base64:...

MAPEL_SERVICE_BASE_URL=http://mapelservice.test
MAPEL_SERVICE_SECRET=base64:...

GURU_SERVICE_BASE_URL=http://guruservice.test
GURU_SERVICE_SECRET=base64:...

SISWA_SERVICE_BASE_URL=http://siswaservice.test
SISWA_SERVICE_SECRET=base64:...

KARYAWAN_SERVICE_BASE_URL=http://karyawanservice.test
KARYAWAN_SERVICE_SECRET=base64:...

AKADEMIK_SERVICE_BASE_URL=http://akademikservice.test
AKADEMIK_SERVICE_SECRET=base64:...

# Kredensial akun SuperAdmin pertama (dipakai oleh seeder)
SUPERADMIN_NAME="Nama Admin Kamu"
SUPERADMIN_EMAIL="email_kamu@domain.com"
SUPERADMIN_PASSWORD="MinimalDuabelasKarakter1"
```

> **Penting:**
> - `SUPERADMIN_EMAIL` dan `SUPERADMIN_PASSWORD` wajib diganti — seeder akan **gagal** jika masih menggunakan nilai default atau password kurang dari 12 karakter
> - Ganti juga semua nilai `*_SERVICE_SECRET` dengan secret baru (lihat [Catatan Keamanan HMAC](#catatan-keamanan-hmac))

Jalankan setup:

```sh
php artisan key:generate
php artisan migrate
php artisan passport:keys
php artisan passport:client --personal
php artisan db:seed
```

---

### 4. Setup ClassMicroservices

```sh
cd ../ClassMicroservices
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://classmicroservices.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=class_db
DB_USERNAME=root
DB_PASSWORD=

# Harus sama persis dengan CLASS_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 5. Setup MapelService

```sh
cd ../MapelService
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://mapelservice.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=mapel_db
DB_USERNAME=root
DB_PASSWORD=

# Harus sama persis dengan MAPEL_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 6. Setup GuruService

```sh
cd ../GuruService
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://guruservice.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=guru_db
DB_USERNAME=root
DB_PASSWORD=

FILESYSTEM_DISK=private

# Harus sama persis dengan GURU_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 7. Setup SiswaService

```sh
cd ../SiswaService
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://siswaservice.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=siswa_db
DB_USERNAME=root
DB_PASSWORD=

FILESYSTEM_DISK=private

# Harus sama persis dengan SISWA_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 8. Setup KaryawanService

```sh
cd ../KaryawanService
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://karyawanservice.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=microservice-karyawan
DB_USERNAME=root
DB_PASSWORD=

FILESYSTEM_DISK=private

# Harus sama persis dengan KARYAWAN_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 9. Setup AkademikService

```sh
cd ../AkademikService
composer install
cp .env.example .env
```

Edit `.env`:

```env
APP_URL=http://akademikservice.test

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=akademik_db
DB_USERNAME=root
DB_PASSWORD=

# Harus sama persis dengan AKADEMIK_SERVICE_SECRET di Gateway
ACCEPTED_SECRETS=base64:...
```

```sh
php artisan key:generate
php artisan migrate
```

---

### 10. Verifikasi

Buka browser dan akses:
- `https://gateway.test/api/login` — harus memunculkan respons JSON (bukan halaman error 404/500)
- Jika muncul halaman "403 Forbidden" atau "404", cek kembali konfigurasi virtual host dan pastikan Laragon sudah di-reload
- Jika muncul peringatan SSL "Not Secure", pastikan langkah 2a (install CA mkcert) sudah dijalankan

---

## Catatan Keamanan HMAC

Setiap service hanya bisa diakses dari Gateway, bukan langsung dari klien. Mekanismenya:

- Gateway menambahkan header `X-Timestamp`, `X-Nonce` (acak, sekali pakai), dan `X-Signature`
  di setiap request ke service (`App\Services\Layanan` — satu-satunya penanda tangan).
- Signature v2 (2026-11-01): `HMAC-SHA256(secret, "{timestamp}\n{nonce}\n{METHOD}\n{path}\n{sha256(isi)}")`
  — isi = body JSON mentah (POST/PATCH), `http_build_query` query (method lain), atau untuk
  **multipart**: field (di-trim) + **sha256 tiap berkas**. Dulu hanya `timestamp + body`:
  method & path tidak ikut (tanda tangan GET tanpa parameter sah juga untuk DELETE di service
  yang sama) dan multipart ditandatangani kosong (isi & foto bisa diganti).
- Service (`Bersama\HanyaGateway`, satu kelas untuk keenam service) memverifikasi dengan
  `ACCEPTED_SECRETS`, menolak timestamp lebih dari **120 detik**, nonce yang sudah pernah dipakai
  (disimpan di tabel `cache` 5 menit), dan method override (`_method`/`X-HTTP-Method-Override`).
- Format tanda tangan ada di satu kelas, `Bersama\Tanda`, yang dipakai kedua sisi. Bila service
  berada di mesin lain, perbarui semuanya bersamaan; versi campuran ditolak (401 "Anda tidak
  memiliki akses.").

**Nilai `ACCEPTED_SECRETS` di setiap service harus sama persis dengan nilai `*_SERVICE_SECRET` di Gateway yang terhubung.**

Untuk generate secret baru:

```sh
cd Gateway
php artisan tinker
>>> echo base64_encode(random_bytes(32));
```

## Rate Limit

| Cakupan | Batas | Kunci |
|---|---|---|
| `POST /login`, `/refresh`, `/password` | **5/menit** | per IP |
| Seluruh endpoint lain (sudah login) | **240/menit** | per **user** |
| Route tanpa `auth` | 300/menit | per IP |

Melewati batas membalas **429**; header `X-RateLimit-Limit` dan
`X-RateLimit-Remaining` ada di setiap respons, jadi klien bisa mengerem sendiri
sebelum ditolak.

**240/menit sengaja longgar.** Satu layar daftar berfoto = 1 permintaan daftar +
25 permintaan foto (foto disajikan satu-per-request dari disk `private`), jadi
batas 60/menit akan memutus pemakaian normal. Angka ini tetap memotong pengerukan
massal: menguras direktori lewat `/foto/{id}` jadi berjam-jam, bukan sedetik.

**Kuncinya per user, bukan per IP** — di sekolah ratusan perangkat berbagi satu IP
publik, jadi ember per-IP membuat satu kelas bisa saling mengunci.

> **Jangan hapus `$middleware->throttleApi()` di `Gateway/bootstrap/app.php`.**
> Sejak Laravel 11 grup `api` bawaan TIDAK memuat throttle kecuali baris itu
> dipanggil. Tanpanya `RateLimiter::for('api')` tetap terbaca rapi di
> `AppServiceProvider` tapi tak pernah dipakai — dan API berjalan tanpa batas
> sama sekali. Fase 18 di `run-tests.ps1` menjaga ini.

Request **tanpa token ke route terproteksi tidak ikut dibatasi**: Laravel
mengurutkan middleware lewat `$middlewarePriority`, dan di sana autentikasi berada
di atas throttle, jadi `auth:api` menolak lebih dulu. Yang dihasilkan hanya 401
murah, dan percobaan menebak kredensial tetap terkunci di `/login`.

**Penghitungnya disimpan di cache** (`CACHE_STORE=database`, tabel `cache` di DB
yang sama dengan data aplikasi — bukan dependensi baru). Dua konsekuensi praktis:

- `php artisan cache:clear` **mengosongkan seluruh kuota** — semua user kembali ke
  240 penuh. Itu langkah deploy yang normal, bukan tanda ada yang rusak.
- Barisnya **tidak menumpuk**: satu pasang baris per ember (per user / per
  IP+route) yang dipakai ulang tiap jendela, bukan baris baru tiap permintaan.
  Sekolah 500 user berhenti di sekitar 1.000 baris. Tidak perlu prune terjadwal.

---

## Testing dengan Postman

1. Import file `Microservice Laravel.postman_collection.json` ke Postman
2. Buka tab **Variables** collection — pastikan:
   - `baseURL` = `https://gateway.test/api`
   - `superadmin_email` dan `superadmin_password` diisi di kolom **Current Value**
3. Di Settings Postman → centang **"SSL certificate verification" → Off** (karena sertifikat lokal mkcert)
4. Jalankan request **Login** — token tersimpan otomatis ke `{{token}}`
5. Semua request lain sudah menggunakan `{{token}}` secara otomatis

### Urutan test yang direkomendasikan

```
1.  Auth → Login
2.  Auth → Register (buat akun Admin / Guru / Siswa baru)
3.  Mata Pelajaran → Tambah → GET All → GET by ID → Update → Hapus
4.  Kelas → Tambah → GET All → GET by ID → Update → Hapus
5.  Guru → Tambah (dengan foto) → GET All → GET by ID → Update → Hapus
6.  Siswa → Tambah (dengan foto) → GET All → GET by ID → Update → Hapus
7.  Akademik (Semester) → GET Semester Aktif → Set Semester Aktif
8.  Akademik (Kelas) → Assign Siswa ke Kelas → GET Siswa di Kelas → Pindah Kelas
9.  Akademik (Pengampu) → Assign Guru Pengampu → GET Mapel Guru → Ganti Guru Pengampu
10. Akademik (Jam) → Tambah Slot Jam → GET Semua Jam → Update Jam
11. Akademik (Jadwal) → Buat Jadwal → GET Jadwal Kelas → GET Jadwal Guru → Update → Hapus
12. Akademik (Pengaturan Nilai) → Tambah → GET → Update
13. Akademik (Nilai) → Tambah Nilai → Update Nilai → GET by Pengampu → GET by Kelas
14. Akademik (Raport) → GET Raport Siswa → GET Raport Kelas → GET Ranking Kelas
15. Auth → Logout
```

Untuk detail endpoint per service, lihat README masing-masing service:

- [Gateway/README.md](Gateway/README.md) — Auth, User Management, Audit Log, Kartu & Terminal Absensi
- [ClassMicroservices/README.md](ClassMicroservices/README.md) — Ruang Kelas
- [MapelService/README.md](MapelService/README.md) — Mata Pelajaran
- [GuruService/README.md](GuruService/README.md) — Guru + kartu/PIN
- [SiswaService/README.md](SiswaService/README.md) — Siswa + kartu
- [KaryawanService/README.md](KaryawanService/README.md) — Karyawan + kartu/PIN
- [AkademikService/README.md](AkademikService/README.md) — Semester, Kelas, Pengampu, Jam, Jadwal, **Acara/kalender**, Nilai, Raport, Absensi (harian/pelajaran/keluar/rekap)

### Audit dependensi (jalankan sebelum tiap deploy)

Suite otomatis menguji perilaku aplikasi, **bukan** kerentanan di paket pihak
ketiga. Keduanya perlu dijalankan:

```bash
cd Gateway && composer audit          # ulangi di tiap service
```

Pernah terjadi: audit ini tidak pernah dijalankan sampai jauh setelah sistem
dianggap selesai, dan menemukan **dua advisory high severity yang menyerang
lapisan otorisasi** — `laravel/passport` (CVE-2026-39976, TokenGuard
mengautentikasi user yang tidak berkaitan) dan `symfony/http-foundation`
(CVE-2025-64500, parsing PATH_INFO salah → authorization bypass). Keduanya
membatalkan sebagian gating yang dibangun di lapisan aplikasi, dan tidak akan
pernah tertangkap oleh `run-tests.ps1` sebanyak apa pun asersinya.

Perbaikan terarah (tanpa mengubah constraint di `composer.json`) biasanya cukup:

```bash
composer update laravel/passport symfony/http-foundation --no-interaction
```

Selalu jalankan `run-tests.ps1` sesudahnya. Kalau ada regresi,
`git checkout -- composer.lock && composer install` mengembalikannya.

> **Setelah update massal, `composer install` bukan langkah opsional.** Pernah
> terjadi: `composer update -W` menulis `composer.lock` tapi tidak menuntaskan
> `vendor/` di satu service. `symfony/translation` ada di lock, tidak ada di disk,
> autoloader tetap me-`require` file yang hilang — service membalas **warning HTML,
> bukan JSON**, dan Gateway meneruskannya apa adanya. Exit code composer tetap 0.
>
> Jadi pemeriksaannya bukan "composer sukses", melainkan "tiap service benar-benar
> membalas envelope JSON":
>
> ```bash
> for h in classmicroservices mapelservice guruservice siswaservice karyawanservice akademikservice; do
>   printf "%-20s " "$h"
>   curl -s "http://$h.test/api/tidak-ada" -H 'Accept: application/json' | grep -q resCode && echo OK || echo RUSAK
> done
> ```

### Uji properti (PHPUnit, tanpa server)

Setiap aplikasi punya `tests/Properti`: ribuan request acak dikirim langsung ke aplikasinya, lalu
aturan yang harus **selalu** berlaku diperiksa pada respons dan isi database. Setiap bug yang pernah
diperbaiki dijaga di sini. Contoh aturannya: tidak ada input yang menghasilkan 500, satu email satu
orang, dua jadwal tidak menempati kelas atau guru yang sama, kelas tidak melebihi kapasitas walau
diisi bersamaan, tanda tangan HMAC tidak sah untuk isi lain, setiap endpoint menolak role yang salah.

```powershell
cd AkademikService        # atau aplikasi lain
php vendor/bin/phpunit
```

Uji membuat database sendiri berawalan `uji_` (kredensial dari `.env` aplikasi itu) dan menolak
berjalan di database lain, jadi data asli tidak tersentuh. Yang dibutuhkan hanya MySQL.

| Variabel | Arti |
|---|---|
| `PROPERTI_SEED` | Mengulang urutan acak yang sama. Nilainya dicetak saat uji gagal |
| `PROPERTI_KALI` | Pengali jumlah percobaan (bawaan 1). Pakai `10` sebelum rilis |

Saat menemukan bug baru: tulis dulu aturannya di `tests/Properti`, pastikan gagal, baru perbaiki.

### Testing Otomatis (PowerShell)

Selain Postman, tersedia `run-tests.ps1` — suite end-to-end (**617 asersi**;
terakhir 617 PASS / 0 FAIL / 0 SKIP dengan terminal terdaftar, 2026-12-13). **Semua 139 rute
Gateway** pernah dijawab sukses dalam satu kali jalan, bukan hanya diuji penolakannya.
Cakupannya: auth, CRUD semua service, akademik,
**upload foto asli** (6000×6000 ber-EXIF orientasi, sampai tersimpan tegak 360×480),
**batas ukuran upload** (3 MB → 422, 9 MB → 413, keduanya JSON — bukan 500),
**batas panjang field & duplikat saat update** (melebihi kolom / NIP milik record lain → 422),
nilai & ranking hanya **anggota aktif** kelas (siswa yang pindah tak ikut kelas lama),
**absensi** (kartu/QR, keluar, rekap, jendela PIN, wali kelas, autentikasi
terminal), RBAC 5 akun (termasuk pasangan pembanding karyawan biasa vs
Administrator Sekolah), **privasi baca** (penyaringan PII direktori + oracle
pencarian NISN), **batas paginasi**, sesi multi-device, dan validasi
cross-service. Kredensial dibaca dari environment variable (tidak ditulis di file).

**Phase 16.95 (Satu Sekolah Utuh)** membuat sekolah kecil sendiri di tahun ajaran `2098/2099`
— kelas, mapel, guru, siswa, jadwal, nilai, absensi, PIN — lalu memeriksa *isi* jawabannya
(nilai akhir, raport, peringkat, rekap). Bobot nilai dan absensi pelajaran tak punya endpoint
hapus, jadi bagian itu hanya jalan di mesin server (tanpa `TEST_BASE_URL`) dan dibersihkan
lewat `artisan tinker`.

Tanpa variabel terminal di bawah, ada **satu SKIP yang wajar** — uji scan
terminal, yang butuh `php artisan terminal:register` manual.

**Data uji tidak menumpuk.** Suite membuat record & akunnya sendiri (data seed tidak
diubah), menghapusnya di Phase 17 yang berada di blok `finally` — tetap jalan walau suite
terhenti di tengah (Ctrl+C, error fatal) — dan di awal run (0-G) **menyapu sisa run lama**
yang sempat lolos (mis. proses dibunuh paksa): kelas `X MIPA 99`/`XI IPS 98`/`XII IPS 97`, mapel `TST…`/`Uji AS…`,
karyawan `as.*@sekolah.test`, guru/siswa `Uji Kartu …`, akun `testuser_…`. Polanya sempit
dan lewat API (soft delete), jadi bisa dipulihkan. Pernah terjadi sebelum ini: 70 residu,
termasuk 7 akun Admin uji yang masih aktif dengan password yang tertulis di skrip.
Izin keluar yang dibuat suite dibatalkan lagi di langkah yang sama (sejak 2026-12-19; sebelumnya
tertinggal karena belum ada endpoint batal) — soft delete, seperti data uji lainnya.

```powershell
$env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"
powershell -ExecutionPolicy Bypass -File run-tests.ps1
```

Uji **scan kartu di terminal** (opsional) — daftarkan terminal dulu
(`php artisan terminal:register` di Gateway), lalu set:

```powershell
$env:TEST_TERMINAL_ID    = "1"
$env:TEST_TERMINAL_TOKEN = "term_xxx"   # ditampilkan sekali saat register
$env:TEST_TERMINAL_LAT   = "-6.200000"  # untuk terminal mode demo (geofence)
$env:TEST_TERMINAL_LNG   = "106.816666"
```

Tanpa variabel ini, uji scan positif otomatis di-*skip* (uji negatif tanpa
terminal → 401 tetap jalan).

Menguji dari PC lain di LAN — arahkan ke IP server (tambahkan hosts entry
`<IP-server> gateway.test` di PC penguji agar Host header benar):

```powershell
$env:TEST_BASE_URL       = "https://192.168.x.x/api"
$env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"
powershell -ExecutionPolicy Bypass -File run-tests.ps1
```

### Akun Test untuk App (`seed-test-accounts.ps1`)

Menyiapkan **6 akun test** yang dipakai sesi app Android dan `capture-api-samples.ps1`
— idempoten, aman dijalankan berulang:

| Akun | Password | Untuk menguji |
|---|---|---|
| `akuntest.admin@example.com` | `AdminTest123` | Admin |
| `akuntest.karyawan@example.com` | `KaryawanTest123` | Karyawan **biasa** (pembanding), tertaut ke record karyawan |
| `akuntest.adminsekolah@example.com` | `AdminSekolahTest123` | Karyawan bertanda **Administrator Sekolah** |
| `akuntest.petugasacara@example.com` | `PetugasAcaraTest123` | Karyawan bertanda **Petugas Acara** |
| guru asli pertama yang punya pengampu | `GuruTest123` | Guru (endpoint `/saya`, nilai) |
| siswa asli pertama yang terdaftar di kelas | `SiswaTest123` | Siswa |

```powershell
$env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"
$env:SEED_NILAI          = "1"     # opsional: isi nilai siswa test di semester aktif
powershell -ExecutionPolicy Bypass -File seed-test-accounts.ps1
```

> **HANYA untuk server pengembangan/uji.** Skrip ini **mereset password** guru &
> siswa *asli* pertama yang ditemukannya, dan dengan `SEED_NILAI=1` menulis nilai
> karangan ke siswa asli itu — masuk raport dan menggeser peringkat seluruh teman
> sekelasnya. Jangan pernah dijalankan di server sekolah yang sudah dipakai.

Kode keluar **0** bila semua langkah berhasil, **1** bila ada baris `[GAGAL]` —
ringkasan akhirnya menyatakan `BELUM SIAP` alih-alih `SIAP DIPAKAI`. Skrip ini
bertahan terhadap batas login 5/menit (menunggu `Retry-After`), dan tidak pernah
menghapus atau menimpa apa pun berdasarkan pencarian yang gagal: GET yang gagal
dilaporkan, bukan dibaca sebagai "data belum ada". Nilai yang sudah ada tidak
ditimpa, sehingga editan penguji selamat saat skrip dijalankan ulang.

---

## Membangun App Android (klien)

App Android dibangun dari spesifikasi (`android-app-prompt.md`) + panduan fase
(`android-build-phases.md`) memakai Claude Code — tidak ada kode Android di repo
ini. Untuk merakit folder dokumen yang dibutuhkan:

```powershell
# generate dulu referensi DTO (regenerasi WAJIB tiap kali bentuk respons berubah —
# capture yang usang lebih menyesatkan daripada tidak ada)
$env:TEST_ADMIN_PASSWORD = "PasswordSuperAdmin"
powershell -ExecutionPolicy Bypass -File capture-api-samples.ps1

# rakit bundle project Android (buat folder + CLAUDE.md + .gitignore)
powershell -ExecutionPolicy Bypass -File setup-android-project.ps1
```

Menghasilkan `../sim-sekolah-android/` berisi `CLAUDE.md` + `docs/`
(android-app-prompt, android-build-phases, api-sample-responses, Postman,
ui-ux/).

**Urutan kerja (penting):**

1. **Sekali di awal** — buat kerangka project lewat Android Studio **New Project**
   (Empty Activity/Compose, package `id.sch.sman1tanjung.sim`, minSdk 26, Kotlin
   DSL) di folder `sim-sekolah-android`. Wizard dipakai karena `gradle-wrapper.jar`
   adalah file biner dan pemilihan versi AGP/Kotlin/Compose paling aman diserahkan
   ke Studio. Pastikan **Run ▶** berhasil sebelum lanjut.
   (Folder harus kosong saat wizard jalan — pindahkan `CLAUDE.md` + `docs/`
   sementara, kembalikan setelah project jadi.)
2. Buka folder itu di **VS Code** → jalankan Claude Code → salin prompt Fase 1
   dari `docs/android-build-phases.md` (Plan Mode). Claude Code merombak struktur,
   menambah dependensi, memasang tema/font/icon.
3. Lanjut fase demi fase. Android Studio selanjutnya hanya untuk Compose Preview,
   emulator, Logcat, dan Gradle Sync.

Catatan: `api-sample-responses.md` berisi akun test → dikirim lewat jalur lain,
jangan commit. Aset desain (tema Material 3 final, font, app icon) sudah
disiapkan di `docs/ui-ux/` dan dipakai otomatis di Fase 1.

---

## Hardening Sebelum Dipakai Produksi

`.env.example` disetel untuk **development**. Sebelum server dipakai sungguhan
(dipasang di sekolah), wajib ubah di **SETIAP** service:

```env
APP_ENV=production
APP_DEBUG=false        # WAJIB — kalau true, setiap error menampilkan stack trace
                       # berisi path file, query SQL, dan potongan konfigurasi
```

Checklist lain:

- [ ] `SUPERADMIN_PASSWORD` diganti (jangan pakai contoh di `.env.example`)
- [ ] `APP_KEY` di-generate tiap service (`php artisan key:generate`)
- [ ] Secret HMAC (`*_SERVICE_SECRET` ↔ `ACCEPTED_SECRETS`) diisi nilai acak yang
      kuat dan **sama persis** antar pasangan — jangan pakai placeholder
- [ ] Service internal tetap `127.0.0.1` di vhost (jangan `*:80`) — hanya Gateway
      yang boleh diakses klien
- [ ] **MySQL jangan dengar di LAN.** Semua service ada di mesin yang sama, jadi
      port 3306 tidak perlu terbuka keluar. Di `my.ini` set `bind-address=127.0.0.1`
      lalu restart MySQL. Cek dari PC lain — harus GAGAL konek:
      `Test-NetConnection <IP-SERVER> -Port 3306`
      (Terdeteksi terbuka saat uji server; akses tetap ditolak oleh grant user-host,
      tapi permukaan serangannya tidak perlu ada.)
- [ ] Setelah `git pull` di server: bersihkan cache config & route
      (lihat *Deploy / Update ke Server*) — kode baru tidak aktif tanpa ini
- [ ] OPcache diperbesar dan proses PHP disiapkan (lihat *Kinerja Server*)
- [ ] Backup terjadwal (`backup-databases.ps1`) + auto-alpa terjadwal
- [ ] Kalau nanti ada frontend web: batasi CORS (`config/cors.php`) ke domain
      sekolah saja — default Laravel mengizinkan semua origin (aman untuk API
      Bearer, tapi sebaiknya diperketat)
- [ ] **Sertifikat HTTPS harus memuat IP LAN server.** Sertifikat mkcert dibuat
      untuk nama tertentu; kalau IP server berganti (DHCP) dan IP barunya tidak ada
      di SAN, setiap klien menolak koneksi dengan `RemoteCertificateNameMismatch` —
      app Android tidak bisa konek sama sekali, sementara `curl -k` tetap jalan
      sehingga mudah dikira backend baik-baik saja. Regenerasi:
      ```powershell
      cd C:\laragon\etc\ssl\mkcert
      ..\mkcert.exe -cert-file gateway-lan.pem -key-file gateway-lan-key.pem `
        gateway.test localhost 127.0.0.1 <SEMUA-IP-LAN-YANG-PERNAH-DIPAKAI>
      ```
      Cantumkan **semua** IP yang pernah dipakai, bukan hanya yang sekarang (lihat
      bagian 2a). Nama berkasnya tetap, jadi vhost tidak perlu disunting — cukup
      reload Apache. **Lebih baik lagi: kunci IP server lewat DHCP
      reservation** supaya tidak perlu diulang.
- [ ] **CA mkcert harus dipercaya perangkat klien.** Android tidak mempercayai CA
      mkcert secara bawaan. Pasang `rootCA.pem`
      (`%LOCALAPPDATA%\mkcert\rootCA.pem`) sebagai CA pengguna di perangkat, atau
      beri app `network_security_config.xml`. Tanpa itu app tetap ditolak meski SAN
      sudah benar.
- [ ] **Sembunyikan header versi server.** `security-tests.ps1` menandai
      `X-Powered-By`/`Server` yang membocorkan versi PHP dan Apache — itu memberi
      penyerang daftar exploit yang cocok tanpa perlu menebak. Di `php.ini` set
      `expose_php = Off`; di konfigurasi Apache set `ServerTokens Prod` dan
      `ServerSignature Off`, lalu restart keduanya.
- [ ] **PHP harus versi tertambal CVE-2026-109618/109619.** `php -v` di server
      minimal 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12 (paket distro boleh bernomor lebih
      rendah *asal* vendornya menyatakan sudah backport). Celahnya terpicu saat
      parsing request, jadi setiap URL Gateway adalah pintu masuk. Lapisan tambahan
      di `php.ini`: `session.upload_progress.enabled = Off` — API ini tidak
      memakainya, dan itu menutup jalur use-after-free yang sudah terkonfirmasi
      (`ini_set()`/`.user.ini` terlambat, harus di `php.ini`). Setelah ganti versi
      atau `php.ini`, **restart Apache** — worker `php-cgi` yang sudah jalan tetap
      memakai binary & konfigurasi lama. Di server pakai `php.ini-production` sebagai
      dasar (bukan `-development`, yang menampilkan error ke klien).
- [ ] **Jangan pakai `root` tanpa password untuk aplikasi.** Contoh `.env` di atas
      (`DB_USERNAME=root`, `DB_PASSWORD=` kosong) hanya untuk development. Di server:
      beri `root` password, lalu buat satu user per service yang hanya punya hak atas
      database service itu — kalau satu service jebol (mis. RCE seperti CVE PHP di
      atas), penyerang tidak otomatis memegang semua database.
      Naikkan juga `max_connections` (lihat *Kinerja Server* butir 5).
- [ ] **`composer audit` bersih di setiap service** sebelum deploy — paket dengan
      advisory keamanan (mis. ReDoS lewat header `Cache-Control` di
      `symfony/http-foundation` < 7.4.19, bisa dipicu tanpa login) diperbaiki dengan
      `composer update <paket> -w`, lalu jalankan ulang `run-tests.ps1`.
- [ ] **Upgrade MySQL 8.0 → 8.4 LTS** (8.0 habis dukungan April 2026). Sebelum
      start versi baru: backup (`backup-databases.ps1`), hapus
      `default_authentication_plugin` dari `my.ini` (dihapus di 8.4 — server menolak
      start), dan karena user lama memakai `mysql_native_password` yang di 8.4
      **nonaktif secara default**, tambahkan `mysql_native_password=ON` di `[mysqld]`
      atau ubah user ke `caching_sha2_password`.

---

## Maintenance / Operasional

### Deploy / Update ke Server (WAJIB: bersihkan cache)

Setelah `git pull` di server, **selalu** jalankan ini di **setiap** service +
Gateway. Kalau dilewat, Laravel tetap memakai `vendor/` dan
`bootstrap/cache/config.php` lama — kode baru sudah ada di disk tapi tidak dipakai:

```bash
composer install          # vendor/ tidak ikut git; dependensi baru & jalur ke bersama/ tidak ada tanpa ini
php artisan migrate --force   # WAJIB duluan — lihat catatan di bawah
php artisan config:clear
php artisan route:clear
php artisan cache:clear
```

> **`migrate` harus SEBELUM `cache:clear`.** `CACHE_STORE=database`, jadi
> `cache:clear` menghapus baris dari tabel `cache` — dan tabel itu dibuat oleh
> migrasi. Di KaryawanService dan AkademikService tabelnya belum pernah ada
> (migrasinya dulu cuma dipasang di Gateway), sehingga urutan lama membuat
> `cache:clear` gagal dengan `SQLSTATE[42S02]: Table ... doesn't exist` sebelum
> `migrate` sempat membuatnya. Migrasi `2026_09_05_000001_create_cache_table`
> kini ada di keenam service dan aman diulang (`hasTable` dijaga).

Setelah semuanya selesai, jalankan `.\optimalkan.ps1` di root (lihat *Kinerja Server*).

**Gejala kalau `composer install` dilewat setelah folder `bersama/` ada:** semua endpoint gagal dengan
`Class "Bersama\..." not found`.

**Gejala kalau `composer install` dilewat:** `GET /api/kartu/qr` membalas
**501** `"Package QR belum terpasang"` — package `simplesoftwareio/simple-qrcode`
sudah tercatat di `composer.json`/`composer.lock` tapi belum ter-install di server.

**Gejala kalau lupa** (pernah terjadi, terdeteksi saat uji server):
`config('gateway.karyawan_prefix')` terbaca kosong karena config cache dibuat
sebelum KaryawanService ada. Akibatnya seluruh route Karyawan turun satu level —
`/api/karyawan/all` jadi **404**, dan `Route::delete('/{id}')` merosot jadi
**`DELETE /api/{id}`**, sebuah catch-all yang mencocoki path apa pun.

Cara cek cepat dari PC lain (tanpa perlu login):

```powershell
# Harus 404. Kalau 401/405 -> ada route yang bocor ke akar /api, cache basi.
curl.exe -sk -o NUL -w "%{http_code}`n" https://<IP-SERVER>/api/endpoint-ngawur

# Harus 401 (route ada, butuh token). Kalau 404 -> prefix karyawan hilang.
curl.exe -sk -o NUL -w "%{http_code}`n" https://<IP-SERVER>/api/karyawan/all
```

### Kinerja Server

**1. Cache konfigurasi dan rute** — langkah dengan hasil terbesar, 1,2–1,5× lebih cepat:

```powershell
powershell -ExecutionPolicy Bypass -File optimalkan.ps1          # buat
powershell -ExecutionPolicy Bypass -File optimalkan.ps1 -Hapus   # hapus (mode pengembangan)
```

Selama cache ada, perubahan `.env`, `config/`, dan `routes/` **tidak berlaku** sampai skrip ini
dijalankan lagi.

**2. OPcache.** Tujuh aplikasi memuat lebih dari 4.400 berkas dan memenuhi bawaan 128 MB. Selama hanya
ketujuh aplikasi ini yang berjalan, memperbesarnya hampir tidak terasa (0,9–1,2×), tetapi cache ini
**dibagi semua situs Laragon** dengan `php.ini` yang sama. Begitu ada proyek lain ikut memuat kodenya,
yang tidak kebagian tempat dikompilasi ulang setiap request (terukur 10× lebih lambat).
Di `php.ini`:

```ini
opcache.memory_consumption = 256
opcache.interned_strings_buffer = 32
opcache.max_accelerated_files = 20000
```

**3. Proses PHP (mod_fcgid).** Setelah sekitar 5 menit sepi, setelan bawaan mematikan **semua** proses
PHP, lalu membuatnya lagi satu per satu saat pengguna kembali. Selama semua proses sibuk, mod_fcgid
2.3.9 menunggu satu detik penuh sebelum mencoba lagi. Akibatnya terasa di pergantian jam pelajaran:
20 pengguna serentak setelah server sepi menunggu **6–13 detik** (p90); dengan setelan di bawah ini
**1,1 detik**. Selama prosesnya masih hangat, kedua setelan sama cepat. Di
`C:\laragon\etc\apache2\fcgid.conf` (ganti baris yang sudah ada):

```apache
FcgidMaxProcesses 60
FcgidMaxProcessesPerClass 30
FcgidSpawnScoreUpLimit 100
FcgidIdleTimeout 0
FcgidProcessLifeTime 0
```

`FcgidMinProcessesPerClass` **tidak** menolong: sudah dicoba dengan nilai 20, dan semua proses tetap
dimatikan saat sepi.

Lalu beri Gateway kelompok prosesnya sendiri, di dalam `<VirtualHost>` miliknya (sesuaikan path PHP):

```apache
<Files ~ "\.php$">
    FcgidWrapper "C:/laragon/bin/php/php-8.5.12-nts-Win32-vs17-x64/php-cgi.exe -d user_agent=gateway" .php
</Files>
```

`-d user_agent=gateway` tidak mengubah perilaku PHP; baris perintah yang berbeda membuat mod_fcgid
memisahkan kelompoknya. Tanpa pemisahan, Gateway bisa memakai semua proses lalu menunggu service yang
tidak kebagian proses. Satu proses memakai ±20 MB memori sendiri, jadi 60 proses butuh ±1,2 GB RAM.

**4. Jangan memanggil service secara paralel dari Gateway** (`Http::pool`, `async`). Pernah dicoba:
`jadwal/kelas` menjadi 4× lebih **lambat**, karena panggilan serentak menghabiskan proses PHP dan
terkena jeda satu detik di atas. `App\Services\Layanan` sengaja memanggil satu per satu, dan uji
Gateway menolak panggilan asinkron.

**5. Sambungan MySQL dipertahankan antar-request** (`Bersama\Penyambung`), karena membuka sambungan
baru di Windows memakan 1–16 ms per service. Akibatnya kode aplikasi **tidak boleh meninggalkan
keadaan di sambungan**: `GET_LOCK`, `LOCK TABLES`, `SET SESSION`, dan tabel sementara dilarang, dan
dijaga oleh uji. Untuk kunci antar-request pakai `Bersama\Kunci`.

Tiap proses PHP memegang satu sambungan **per user MySQL**. Dengan satu user untuk semua service,
jumlahnya tidak melebihi jumlah proses. Dengan user terpisah per service (dianjurkan untuk produksi)
bisa mencapai ±210, di atas bawaan MySQL 151 — set `max_connections = 500` di `my.ini` lebih dulu,
kalau tidak pengguna menerima 500 saat ramai ("Too many connections").

Hasil ukur 2026-12-13 (1.080 siswa, 15.120 nilai, 185.760 baris absensi; median dalam ms, kode lama
dan baru diukur berselang-seling, tiga putaran, charger terpasang):

| Endpoint | Kode lama | Kode baru | Kode baru + `optimalkan.ps1` | Total |
|---|--:|--:|--:|--:|
| `GET /user` | 48 | 29 | 21 | 2,3× |
| `GET /mapel/all` | 89 | 52 | 37 | 2,4× |
| `GET /siswa/all` | 96 | 69 | 49 | 2,0× |
| `GET /akademik/semester/aktif` | 99 | 66 | 45 | 2,2× |
| `GET /akademik/jadwal/kelas/{id}` | 356 | 224 | 148 | 2,4× |
| `GET /akademik/nilai/kelas/{id}` | 142 | 94 | 80 | 1,8× |
| `GET /akademik/nilai/ranking/angkatan` | 461 | 302 | 262 | 1,8× |

Saat mengukur: pastikan **charger terpasang** (di baterai laptop ini 5× lebih lambat), dan beri server
uji `opcache.cache_id` sendiri bila server lain sedang menyala.

### Cek Skrip Sebelum Commit

```powershell
powershell -ExecutionPolicy Bypass -File lint-scripts.ps1
```

Memeriksa semua `.ps1` di root terhadap bug halus yang pernah lolos ke runtime:

| Kode | Arti |
|------|------|
| `UNDEF` | Fungsi dipakai tapi tidak terdefinisi di file itu (mis. helper milik skrip lain) |
| `COLLIDE` | Parameter tertimpa variabel lokal — PowerShell **tidak** membedakan huruf besar/kecil, jadi `$Headers` dan `$headers` adalah variabel yang **sama** |
| `RESERVED` | Assignment ke variabel otomatis (`$pid`, `$host`, `$error`, dll.) |
| `ENCODING` | Karakter non-ASCII di dalam string pada file **tanpa BOM** — PowerShell 5.1 membaca `.ps1` sebagai ANSI sehingga string putus dan parser kacau |
| `PARSE` | Error sintaks |

Exit code 0 = bersih, 1 = ada temuan. Kalau kena `ENCODING`: simpan file sebagai **UTF-8 with BOM**, atau pakai ASCII saja di dalam string (karakter non-ASCII di **komentar** tetap aman).

### Auto-alpa Absensi (wajib dijadwalkan)

Siswa yang tidak punya catatan absensi pada hari sekolah ditandai `alpa`
otomatis. **Tidak berjalan sendiri** — daftarkan lewat **Windows Task Scheduler**
sebagai tugas harian tiap sore setelah jam pulang (mis. 15:00), menjalankan:

```
php artisan absensi:tandai-alpa
```

dari folder `AkademikService`. Uji dulu dengan `--dry-run` (tidak menyimpan apa pun).

Otomatis melewati akhir pekan dan tanggal yang masuk **periode libur**, serta
tidak menyentuh siswa yang sudah punya catatan (hadir/terlambat/izin/sakit).
Idempotent — aman jalan berkali-kali. Isi kalender libur & periode khusus
(Ramadan/pekan ujian) via `POST /akademik/periode` — lihat
[AkademikService/README.md](AkademikService/README.md).

### Backup Database

`backup-databases.ps1` mem-backup ketujuh database (nama & kredensial dibaca dari
`.env` tiap service), kompres ke `.zip` bertanggal, lalu bersihkan backup lama.

```powershell
# Harian — pemulihan bencana; retensi 14 hari, auto-hapus. Disimpan di db-backups\
powershell -ExecutionPolicy Bypass -File backup-databases.ps1

# Per semester — arsip permanen; diberi label semester aktif (dibaca dari DB),
# disimpan di db-backups\archive\, TIDAK pernah dihapus otomatis.
# Jalankan saat menutup/ganti semester.
$env:BACKUP_MODE = "semester"; powershell -ExecutionPolicy Bypass -File backup-databases.ps1
```

Opsi: `$env:BACKUP_DIR` (lokasi backup — idealnya drive/lokasi terpisah),
`$env:RETENTION_DAYS` (default 14, mode harian saja), `$env:MYSQLDUMP` (bila host DB lain).

Skrip memakai `mysqldump` dari instalasi MySQL yang **sedang berjalan** — versi yang lebih tua
gagal login setelah MySQL di-upgrade. Backup lama hanya dihapus bila **semua** database sukses
di-dump; baris `[TAHAN]` berarti ada yang gagal dan perlu dicek.

**Memulihkan** — ekstrak `.zip`, lalu untuk tiap berkas `.sql` (tabel yang ada **ditimpa**):

```powershell
cmd /c "mysql -u root -p --default-character-set=utf8mb4 < gateway_db.sql"
```

> Arsip yang dibuat **sebelum 2026-12-13 sore** berisi baris `GTID_PURGED` yang ditolak MySQL
> (`ERROR 3546`), sehingga pemulihan berhenti di situ. Tambahkan `--force` pada perintah di atas:
> baris itu dilewati, sisanya pulih utuh. Sesudah memulihkan, cocokkan jumlah barisnya — backup
> yang belum pernah dicoba dipulihkan belum terbukti bisa dipakai.

**Jadwalkan backup harian** via Task Scheduler:

```powershell
schtasks /create /tn "Backup SIM Sekolah" /sc daily /st 02:00 ^
  /tr "powershell -ExecutionPolicy Bypass -File C:\path\ke\backup-databases.ps1"
```

> ⚠️ MySQL harus **berjalan** saat backup. Agar backup terjadwal (mis. 02:00)
> selalu berhasil meski Laragon belum dibuka, jadikan MySQL auto-start:
> Laragon → Menu → **MySQL → Install service** (atau Preferences → auto-start).

Output `db-backups/` berisi data dan sudah di-`.gitignore`.

> ⚠️ **Foto TIDAK ikut backup ini, juga tidak ikut git.** Foto guru/siswa/karyawan
> disimpan sebagai berkas di `GuruService/`, `SiswaService/`, dan `KaryawanService/`
> `storage/app/private/profiles/`; database hanya menyimpan path-nya. Backup ketiga
> folder itu bersama dump DB, dan **salin juga saat memindah atau meng-clone ulang
> proyek**. Kalau tidak, path di DB menunjuk berkas yang sudah tidak ada. Ini pernah
> terjadi: proyek disalin ulang 2026-06-20 dan foto 12 guru/siswa aktif yang
> diunggah sebelumnya hilang. Daftar & detail mengirim `foto: null` untuk berkas yang hilang; unggah
> ulang fotonya lewat form ubah.

### Rotasi Log

Log Laravel dikonfigurasi rotasi **harian**, retensi **14 hari** (channel `daily`
di `bersama/config/logging.php`; Gateway di `Gateway/config/logging.php`). File menjadi `laravel-YYYY-MM-DD.log`
dan terhapus otomatis setelah 14 hari. Ubah retensi via `LOG_DAILY_DAYS` di `.env`
bila perlu.

> Rotasi hanya berjalan bila `.env` berisi `LOG_STACK=daily`. Sebelum 2026-12-13 `.env.example`
> berisi `single`, jadi `.env` yang disalin darinya menulis ke satu `laravel.log` yang tumbuh terus.
> Ubah barisnya di ketujuh `.env`, lalu hapus atau arsipkan `laravel.log` lama.

---

## Referensi

- Inspirasi arsitektur: [ismail17719/apigateway-based-microservices-in-laravel-and-lumen](https://github.com/ismail17719/apigateway-based-microservices-in-laravel-and-lumen)
