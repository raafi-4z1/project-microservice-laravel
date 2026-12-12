# KaryawanService

Microservice manajemen data karyawan/staf sekolah (TU, keamanan, kebersihan, dll.) beserta **kartu absensi**. Hanya dapat diakses dari **Gateway** melalui autentikasi **HMAC SHA-256** — tidak ada akses langsung dari klien.

**Domain lokal:** `http://karyawanservice.test` (internal only)
**Database:** `microservice-karyawan`

---

## Konfigurasi Environment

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

---

## Endpoints (via Gateway)

Base URL: `https://gateway.test/api`

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/karyawan/all` | SuperAdmin, Admin, Guru, Karyawan (Siswa **403**) | List karyawan (paginated, `?search=` nama/NIP/email/jabatan). Non-pengelola (Guru, karyawan biasa) menerima field publik saja — tanpa `kartuStatus` dan tanpa `email` (kecuali di barisnya sendiri), dan pencariannya tidak mencocokkan email; pengelola penuh |
| GET | `/karyawan/nama` | SuperAdmin, Admin, Guru, Karyawan (Siswa **403**) | **id + nama saja, TERMASUK yang sudah dihapus** (`withTrashed`). Tanpa batas halaman — ringan (2 kolom, tanpa foto/PII). `?ids=1,2,3` menyaring; `ids=` yang tak menyisakan angka valid balas kosong, bukan seluruh tabel. Dipakai klien sebagai cache resolusi id→nama; entitas non-aktif ikut agar nama historis di riwayat tak tampil `#<id>`. **Bukan pengganti `/all` untuk dropdown** |
| GET | `/karyawan/foto/{id}` | SuperAdmin, Admin, Guru, Karyawan (sama dengan detail; Siswa 403) | **Berkas gambar** (image/webp), bukan Base64 dan bukan URL publik. Foto disimpan di disk `private`; memindahkannya ke disk publik berarti foto siapa pun bisa diambil yang menebak URL. `Cache-Control: private, max-age=86400`. Tanpa header Authorization → **401** |
| GET | `/karyawan?idKaryawan={id}` | SuperAdmin, Admin, Karyawan, Guru | Detail karyawan. Untuk **non-pengelola** (Guru, karyawan biasa) field pribadi (email, alamat, `noTelp`, dll.) disaring — hanya SuperAdmin/Admin/**Administrator Sekolah** yang menerima profil lengkap. Role Siswa **403** |
| POST | `/karyawan` | SuperAdmin, Admin | Tambah karyawan (foto opsional). `email` & `nip` wajib unik — duplikat dibalas **422**, dan Gateway menolak lebih dulu bila email sudah dipakai akun user lain |
| POST | `/karyawan/update` | SuperAdmin, Admin | Update (kirim `idKaryawan` + field berubah) |
| DELETE | `/karyawan/{id}` | SuperAdmin, Admin | Hapus (soft delete) |
| POST | `/karyawan/kartu/terbitkan` | SuperAdmin, Admin | Terbitkan/ganti kartu absensi (UID prefix `KAR-`) |
| POST | `/karyawan/kartu/blokir` | SuperAdmin, Admin | Blokir kartu (`status`: `hilang`/`blokir`) |


**Mode foto pada `/karyawan/all`.** Tanpa param: tidak ada field `foto`, `per_page` 1–200 (mode cache nama). Dengan `?foto=1`: tiap baris membawa `foto` berupa **URL** ke `/karyawan/foto/{id}` — atau **`null`** bila tak ada foto **atau berkasnya tidak ada di disk** (jadi URL yang dikirim selalu bisa dibuka) — dan `per_page` dibatasi 1–**25** (default 5) karena foto berat. Di luar batas → **422** dengan pesan yang menyebut batasnya, bukan dipaksa diam-diam.

**Email bisa dipakai ulang.** `karyawans.email` unik di level DB sementara modelnya soft-delete, jadi baris yang "dihapus" menahan emailnya. `POST /karyawan` kini **memulihkan** baris itu alih-alih menolak: respons `201` + `dipulihkan: true`, dan **`id` yang dikembalikan adalah id LAMA** — disengaja, supaya tautan ke riwayat akademik tetap utuh. Data lama ditimpa data baru. Email milik record **aktif** tetap **422**; `nip` milik record lain (termasuk terhapus) juga tetap **422** — nomor itu milik orang berbeda, menimpanya diam-diam lebih berbahaya daripada menolak.
**Internal (dipanggil Gateway, tidak diekspos ke klien):**

| Method | Endpoint | Keterangan |
|--------|----------|------------|
| GET | `/karyawan/lookup?email=` | Resolve `karyawan_id` dari email (untuk absensi/RBAC) |
| GET | `/karyawan/lookup-kartu?uid=` | Resolve kartu absensi (scan) → karyawan |
| POST | `/karyawan/pin/set` | Set PIN absensi (di-hash) — user-facing: `POST /absensi/pin/atur` |
| POST | `/karyawan/pin/verify` | Verifikasi NIP+PIN saat absen PIN di terminal |

> Tabel `karyawans` memiliki kolom absensi: `kartu_uid`, `kartu_status` (`belum_terbit`/`aktif`/`hilang`/`blokir`), `kartu_diterbitkan_at` — di **respons API** (detail & terbitkan/blokir) bernama `kartuUid`, `kartuStatus`, `kartuDiterbitkanAt` di ketiga service (guru & siswa dulu snake_case, diseragamkan 2026-10-31), `pin_hash` (hidden). Alur absensi lengkap: lihat [Gateway/README.md](../Gateway/README.md) & [AkademikService/README.md](../AkademikService/README.md).

Saat `POST /karyawan`, Gateway otomatis membuat akun user role `Karyawan` (password awal **acak**, dikirim sekali di respons sebagai `data.passwordAwal` → wajib ganti saat login pertama), sama seperti alur Guru/Siswa.

---

## Request Fields

### POST /karyawan (multipart/form-data)

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `email` | ✅ | Email unik (penghubung ke akun user), maks 50 karakter |
| `nip` | ✅ | Nomor induk pegawai, unik (maks 20 karakter) |
| `namaLengkap` | ✅ | Nama lengkap, maks 75 karakter |
| `jabatan` | ✅ | Mis. "Staf TU", "Keamanan", "Kebersihan" — maks 50 karakter |
| `isAdminSekolah` | ❌ | `true` = staf **Administrator Sekolah** (Tata Usaha) yang berhak manajemen akademik. Default `false`. **Hanya SuperAdmin/Admin yang boleh mengirim field ini** — Gateway membuangnya dari pemanggil lain agar tidak terjadi eskalasi hak |
| `statusKepegawaian` | ❌ | PNS / Honorer / dll. — maks 35 karakter |
| `jenisKelamin` | ❌ | `Laki-Laki` / `Perempuan` |
| `noTelp` | ❌ | Nomor telepon, digit saja, maks 15 digit |
| `alamat` | ❌ | Alamat, maks 1000 karakter |
| `foto` | ❌ | JPEG/PNG/JPG maks 2 MB, min 360×480 px |

Batas = lebar kolom database; melebihinya dibalas **422** per field (dulu 500). Pada
`POST /karyawan/update`, `nip` milik karyawan **lain** (termasuk yang dihapus) juga 422.

**Response:** `idKaryawan`, `namaLengkap`, `nip`, `email`, `jabatan`, `isAdminSekolah` (boolean), `statusKepegawaian`, `jenisKelamin`, `noTelp`, `alamat`, `foto` (data-URI base64), `kartuStatus`.

> **Administrator Sekolah.** Kolom `is_admin_sekolah` di sini bersifat **data domain**
> (agar daftar/detail karyawan menampilkan siapa staf TU). Keputusan **otorisasi**
> dibaca Gateway dari `users.is_admin_sekolah`; Gateway menulis keduanya dalam satu
> operasi saat karyawan dibuat/diubah. Rincian hak aksesnya ada di
> [Gateway/README.md](../Gateway/README.md#administrator-sekolah-staf-tata-usaha).

---

## Kartu Absensi

| Kolom | Isi |
|-------|-----|
| `kartu_uid` | UID opaque acak (prefix `KAR-`), di-encode ke barcode/QR kartu |
| `kartu_status` | `belum_terbit` / `aktif` / `hilang` / `blokir` |
| `kartu_diterbitkan_at` | Waktu kartu aktif diterbitkan |
| `pin_hash` | PIN absensi (bcrypt) — fallback lupa kartu; **bukan** password akun |

Penerbitan kartu (generate UID + QR), blokir, dan PIN dikelola lewat alur absensi di Gateway (bukan CRUD biasa). Lihat `absensi-schema.md` di root project.

---

## Setup (sekali)

```sh
cd KaryawanService
composer install
copy .env.example .env      # lalu isi APP_KEY & ACCEPTED_SECRETS
php artisan key:generate
php artisan migrate
```

Daftarkan vhost `karyawanservice.test` (localhost-only, `127.0.0.1:80`) seperti service internal lain — lihat README root.
