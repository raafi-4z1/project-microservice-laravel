# Gateway

Service utama yang menjadi pintu masuk seluruh request. Menangani autentikasi OAuth2 (Laravel Passport), otorisasi berbasis role, routing ke service internal via HMAC, dan audit log.

**Domain lokal:** `https://gateway.test`  
**Database:** `gateway_db`

---

## Konfigurasi Environment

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

# Secret HMAC — harus sama dengan ACCEPTED_SECRETS di tiap service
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

# Akun SuperAdmin awal (dipakai seeder — wajib diganti)
SUPERADMIN_NAME="Nama Admin Kamu"
SUPERADMIN_EMAIL="email@domain.com"
SUPERADMIN_PASSWORD="MinimalDuabelasKarakter1"
```

---

## Endpoints

Base URL: `https://gateway.test/api`

> **Baca kolom Role begini:** di seluruh tabel di bawah, **"SuperAdmin, Admin"
> juga mencakup karyawan bertanda [Administrator Sekolah](#administrator-sekolah-staf-tata-usaha)**
> (staf TU) — mereka berrole `Karyawan` tapi lolos lewat pseudo-role
> `AdminSekolah`. Karyawan biasa (satpam, kebersihan) tetap **403**.
> Konvensi yang sama dipakai di [AkademikService/README.md](../AkademikService/README.md).
>
> Kolom Role hanya menyatakan siapa yang boleh **memanggil**. **Isi** respons bisa
> berbeda per role — data pribadi disaring untuk non-pengelola, lihat
> [Privasi BACA](#privasi-baca--direktori-publik-vs-data-pribadi).

### Auth

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/login` | Publik | Login (per device via `device_name`), max 5x/menit |
| POST | `/refresh` | Semua | Tukar token yang masih valid dengan token baru (perpanjang sesi), max 5x/menit |
| POST | `/logout` | Semua | Cabut token aktif (device ini saja) |
| POST | `/logout-all` | Semua | Cabut semua sesi aktif di semua device |
| POST | `/register` | SuperAdmin, Admin | Daftar akun baru (wajib login) |
| GET | `/user` | Semua | Profil diri sendiri — hanya mengembalikan data milik user yang sedang login |
| POST | `/password` | Semua | Ganti password sendiri, max 5x/menit |

### Manajemen User

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/users` | SuperAdmin, Admin | List semua akun user. Query: `page`, `per_page`, `role` (filter exact), `search` (cari di nama/email) |
| GET | `/users/{id}` | SuperAdmin, Admin | Detail akun user by ID |
| POST | `/users/{id}/password` | SuperAdmin, Admin | Reset password user lain (token target dicabut; target **wajib ganti password** saat login berikutnya) |
| DELETE | `/users/{id}` | SuperAdmin, Admin | Hapus akun user (soft delete) |
| GET | `/users/terhapus` | SuperAdmin, Admin **saja** | Daftar akun yang di-soft-delete: `id`, `name`, `email`, `role`, `isAdminSekolah`, `isPetugasAcara`, `deletedAt`. Query: `page`, `per_page` (1–200), `role`, `search`. Terbaru dihapus di atas |
| POST | `/users/{id}/restore` | SuperAdmin, Admin **saja** | Aktifkan ulang akun **apa adanya**. Body opsional `{ "password": "..." }` |

#### Pemulihan akun: `restore` vs `register`

Ada dua jalur menghidupkan akun terhapus, dan bedanya penting:

| | `POST /register` email sama | `POST /users/{id}/restore` |
|---|---|---|
| Nama, role, jabatan | **DITIMPA** isi form | tidak disentuh |
| Password | **DITIMPA** | tetap lama, kecuali body mengirim `password` |
| Token lama | dicabut | **juga dicabut** — sesi yang sudah diputus tidak boleh bangkit sendiri |
| id & riwayat akademik | dipertahankan | dipertahankan |

Operator yang hanya ingin "menghidupkan kembali" akun bisa **tak sengaja mengganti
role**-nya lewat `register` — itulah alasan jalur `restore` ada. Gatingnya
SuperAdmin/Admin **saja**: Administrator Sekolah boleh mendaftarkan user tapi tidak
boleh menghidupkan kembali akun yang sudah disingkirkan (anti-eskalasi, konsisten
dengan `register`).

Bila `password` dikirim, target juga **wajib mengganti password** saat login
berikutnya (`mustChangePassword: true`, respons membawa `wajibGantiPassword`).
Alasannya: password pilihan admin sudah diketahui admin; membiarkannya berarti
satu kredensial dipakai dua orang selamanya. Berlaku sama di
`POST /users/{id}/password`.

Setelah dipulihkan, **user harus login ulang** — token lama dicabut. Responsnya
membawa `tokenDicabut: true`. Ini bukan pelanggaran "pulihkan apa adanya": yang
dijaga adalah field tersimpan (nama, role, jabatan, password), bukan sesi. Tanpa
pencabutan, token terbitan sebelum penghapusan hidup lagi begitu `deleted_at`
kosong, dan password baru pun tidak mengunci pemegang token lama.

Aman diulang: memulihkan akun yang sudah aktif membalas **409**, bukan 500.
Tercatat di audit log (`action = restored`, `payload.via = users/{id}/restore`).

> **Hanya akun login yang dipulihkan, bukan record domainnya.** Menghapus
> guru/siswa/karyawan ikut menghapus akunnya, tapi tidak sebaliknya. Kalau akun
> dulu dihapus lewat `DELETE /{modul}/{id}`, **jangan pakai endpoint ini**:
> panggil `POST /{modul}` dengan email yang sama **selagi akunnya masih terhapus**
> — satu panggilan itu memulihkan record domain DAN akunnya sekaligus, dengan id
> lama. Memulihkan akunnya lebih dulu justru **memblokir** jalan itu: `POST
> /{modul}` lalu ditolak **422** karena emailnya dianggap milik akun yang masih
> hidup, dan akunnya harus dihapus lagi untuk keluar dari keadaan itu.
> Terverifikasi: mengikuti urutan yang salah membalas
> *"Email sudah terpakai akun lain yang masih aktif"*.

### Kartu Absensi

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/siswa/kartu/terbitkan` · `/guru/kartu/terbitkan` · `/karyawan/kartu/terbitkan` | SuperAdmin, Admin | Terbitkan/ganti kartu (UID opaque berprefix SIS-/GUR-/KAR-) |
| POST | `/siswa/kartu/blokir` · `/guru/kartu/blokir` · `/karyawan/kartu/blokir` | SuperAdmin, Admin | Blokir kartu (`status`: `hilang`/`blokir`) |
| GET | `/kartu/qr?data=<uid>` | SuperAdmin, Admin | Render QR kartu sebagai `image/svg+xml` |

### Absensi (Scan & PIN via Terminal)

Endpoint di bawah **tidak** memakai Bearer token — melainkan autentikasi **terminal** (header `X-Terminal-Id` + `X-Terminal-Token`). Lihat bagian [Terminal Absensi](#terminal-absensi).

| Method | Endpoint | Auth | Keterangan |
|--------|----------|------|------------|
| POST | `/absensi/scan` | Terminal | Scan kartu masuk (siswa gerbang / guru & karyawan). Resolve UID→subjek via prefix, catat absensi. Idempotent per hari |
| POST | `/absensi/pin/absen` | Terminal | Absen via NIP+PIN saat lupa kartu (butuh jendela PIN aktif) |
| POST | `/absensi/pin/atur` | Guru, Karyawan | Pegawai mengatur PIN sendiri (4-6 digit) |
| POST | `/absensi/pin/buka` | SuperAdmin, Admin | Buka jendela PIN untuk seorang pegawai (time-boxed, sekali pakai). `durasi_menit` opsional 1–60 (di luar → **422**, dulu dipangkas diam-diam) |

> Absensi per pelajaran, izin keluar, dan rekap berada di prefix `/akademik/absensi/*` — lihat [AkademikService/README.md](../AkademikService/README.md).

---

## Request Fields

### POST /login

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `email` | ✅ | Email akun |
| `password` | ✅ | Password akun |
| `device_name` | ❌ | Identitas perangkat, contoh: `web` / `android` (default: `web`, maks 50 karakter) |

Response menyertakan `access_token` yang disimpan otomatis ke `{{token}}` oleh Postman, plus field `mustChangePassword` (lihat bagian Password Awal di bawah).

### POST /register

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `name` | ✅ | Nama lengkap |
| `email` | ✅ | Email unik |
| `password` | ✅ | Min 8 karakter, harus mengandung huruf dan angka |
| `confirm_password` | ✅ | Harus sama dengan `password` |
| `role` | ✅ | `Admin` / `Guru` / `Siswa` / `Karyawan` |

### POST /password (ganti password sendiri)

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `current_password` | ✅ | Password saat ini |
| `new_password` | ✅ | Min 8 karakter, harus mengandung huruf dan angka |
| `confirm_password` | ✅ | Harus sama dengan `new_password` |

### POST /users/{id}/password (reset password user lain)

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `new_password` | ✅ | Min 8 karakter, harus mengandung huruf dan angka |
| `confirm_password` | ✅ | Harus sama dengan `new_password` |

Semua token aktif milik target user langsung dicabut saat password direset.

---

## Role & Akses

| Role | GET | Write (POST/PATCH) | DELETE | Register |
|------|-----|--------------------|--------|----------|
| SuperAdmin | ✅ | ✅ | ✅ | Admin, Guru, Siswa, Karyawan |
| Admin | ✅ | ✅ | ✅* | Guru, Siswa, Karyawan |
| **Karyawan — Administrator Sekolah** | ✅ | ✅ (akademik + master data + kartu) | ✅* | Guru, Siswa, Karyawan |
| Guru / Siswa / Karyawan lain | ✅ terbatas — lihat [Privasi BACA](#privasi-baca--direktori-publik-vs-data-pribadi) | ✅ (password sendiri) | ❌ | ❌ |

Role `SuperAdmin` tidak dapat dibuat melalui API — hanya via `php artisan db:seed`.
Kolom GET di tabel ini hanya menyatakan *boleh memanggil*; **isi** yang dikembalikan
berbeda per role — data pribadi disaring untuk non-pengelola.

### Administrator Sekolah (staf Tata Usaha)

Pemetaan peran di sekolah ini: **Admin = Kepala Sekolah**, **SuperAdmin = akun
cadangan/darurat**, dan **Administrator Sekolah = staf TU** yang menjalankan
operasional harian. Karena itu staf TU butuh cakupan tulis yang luas tanpa menjadi
Admin.

**Cara kerjanya.** Akunnya tetap berrole `Karyawan` — sengaja, supaya absensi
pegawai, `rekap/pegawai/saya`, dan hak baca karyawan tidak berubah. Yang
membedakan adalah flag `users.is_admin_sekolah`; middleware `check.role` mengenali
pseudo-role **`AdminSekolah`**:

```php
->middleware('check.role:SuperAdmin,Admin,AdminSekolah')
```

SuperAdmin & Admin lolos lewat role; karyawan lolos hanya bila flag-nya menyala.
Karyawan lain (satpam, kebersihan) tetap **403**.

**Menandai seseorang:** `POST /karyawan` atau `POST /karyawan/update` dengan
`isAdminSekolah: true` — **hanya boleh oleh SuperAdmin/Admin**. Penanda ikut di
respons **login** dan **`GET /user`** sebagai `isAdminSekolah` (boolean), supaya
klien dapat menampilkan menu manajemen tanpa panggilan tambahan.

**Yang BOLEH:** manajemen akademik (pembagian kelas, pengampu, jadwal, jam,
periode, pengaturan absensi, wali kelas), **pergantian semester aktif**, CRUD data
induk (siswa, guru, karyawan, kelas, mapel, bobot nilai), kartu absensi + QR,
membuka jendela PIN, **rekap absensi pegawai lain**, laporan peringkat se-angkatan
+ ekspornya, dan `POST /register` untuk Guru/Siswa/Karyawan.

Singkatnya: seluruh operasional harian sekolah. Batas yang tersisa ada dua
kelompok — urusan **akun istimewa**, dan **tindakan yang melekat pada peran
mengajar** (menilai, mencatat siswa keluar) yang tetap milik guru.

**Yang TETAP DIKUNCI** (diuji di suite):

| Percobaan | Hasil |
|---|---|
| Membuat akun Admin / SuperAdmin | ❌ 422 |
| Menghapus / reset password akun Admin / SuperAdmin | ❌ 403 |
| Menghapus / reset password sesama Administrator Sekolah | ❌ 403 |
| Menghapus karyawan yang juga Administrator Sekolah | ❌ 403 |
| Menandai dirinya/orang lain sebagai Administrator Sekolah | ❌ flag diabaikan |
| Memulihkan akun terhapus (`users/terhapus`, `users/{id}/restore`) | ❌ 403 |
| Input / ubah / hapus nilai (`POST/PATCH/DELETE akademik/nilai`) | ❌ 403 — **baca** nilai & raport tetap boleh |
| Mencatat / membatalkan izin keluar (`POST akademik/absensi/keluar`, `DELETE akademik/absensi/keluar/{id}`) | ❌ 403 |

Sempat ada klaim "satu-satunya batas adalah akun istimewa" di bagian ini. Itu tidak
pernah benar untuk tiga baris terakhir, dan dokumen app ikut keliru karenanya —
ditambah satu kesalahan sebaliknya: menyebut pergantian semester terkunci, padahal
sudah dibuka sejak 2026-08-17.

Mencabut penanda otomatis **mencabut seluruh token aktif** akun tersebut, agar hak
tulis yang sudah dicabut tidak terus dipakai sampai token kedaluwarsa.

**Penanda ada di dua tabel** — `users.is_admin_sekolah` (dipakai otorisasi) dan
`karyawans.is_admin_sekolah` (ditampilkan di daftar karyawan). Gateway menulis
keduanya dalam satu operasi, jadi normalnya selalu selaras. Kalau seseorang
mengubah database langsung, keduanya bisa berbeda; arah kegagalannya aman
(karyawan tampak "TU" tapi hak tulisnya tidak aktif, bukan sebaliknya). Cek
cepatnya — dijalankan di masing-masing DB, lalu bandingkan email yang muncul:

```sql
-- DB Gateway
SELECT email FROM users WHERE role='Karyawan' AND is_admin_sekolah=1;
-- DB KaryawanService
SELECT email FROM karyawans WHERE is_admin_sekolah=1 AND deleted_at IS NULL;
```

Perbaikannya cukup `POST /karyawan/update` dengan `isAdminSekolah` yang benar —
Gateway akan menyelaraskan ulang keduanya.

### Batas paginasi

Seluruh endpoint berpaginasi memakai **satu** batas: `per_page` maksimum **200**,
minimum 1, dan harus numerik. Di luar itu **422** — bukan diam-diam dipaksa ke
batas, supaya klien tahu permintaannya tidak dipenuhi apa adanya.

Berlaku di `GET /users`, `GET /siswa/all`, `/guru/all`, `/karyawan/all`,
`/class/all`, `/mapel/all`, dan keempat endpoint `/riwayat` di AkademikService.

Sebelumnya tidak ada batas sama sekali: `per_page=100000` diterima apa adanya dan
memaksa query tak terbatas. Di `GET /users` lebih buruk — nilainya masuk langsung
ke `paginate()` tanpa diperiksa, sehingga `per_page=abc` dan `per_page=-5`
melempar **500**.

> Kalau butuh menemukan satu baris tertentu, pakai filter server (`?search=`,
> `?role=`) — bukan `per_page` besar lalu menyaring di klien. Pola kedua diam-diam
> gagal begitu jumlah baris melewati ukuran halaman.

### Respons 500 tidak membocorkan detail internal

Gateway dan semua service membangun respons lewat `Bersama\Amplop::buat()`. Untuk kode
**500**, pesan aslinya dicatat ke `storage/logs/laravel.log` dengan kode rujukan,
dan klien hanya menerima kalimat umum:

```json
{ "resCode": 500, "resMsg": "Terjadi kesalahan di server. Sertakan kode A1B2C3D4 saat melaporkannya." }
```

Sebelumnya pesan exception diteruskan apa adanya. Contoh nyata yang pernah sampai
ke klien saat `POST /karyawan` dengan email yang sudah terpakai: **statement SQL
utuh, nama database, host + port, dan hash password bcrypt** dari baris INSERT
yang gagal. Cukup dipicu oleh akun Admin biasa.

Detailnya tidak hilang — cari kode rujukannya di log service yang bersangkutan:

```bash
grep A1B2C3D4 KaryawanService/storage/logs/laravel.log
```

Diuji di suite (Fase 14.10): respons 500 tidak boleh memuat `SQLSTATE`,
`insert into`, `Database:`, `Connection:`, atau `$2y$`.

**Tiga jalur yang harus ditutup semua** — menutup satu saja tidak cukup, karena
error bisa keluar lewat jalur mana pun:

| Jalur | Dulu | Sekarang |
|---|---|---|
| `Bersama\Amplop` | pesan exception mentah di `resMsg` | kalimat umum + kode rujukan |
| Handler Gateway (`App\Galat`) | pesan exception mentah di **`data`** | `data` dikosongkan (`[]`) untuk 5xx |
| Handler keenam service (`Bersama\AplikasiService`; dulu tidak ada) | render bawaan Laravel: `exception`, **path absolut file**, stack trace — dan **bukan** envelope, jadi klien tak bisa mem-parse | envelope `resCode/resMsg` + 5xx disanitasi |

Yang terakhir paling mudah terlewat: body service diteruskan Gateway **apa adanya**
ke klien, jadi render bawaan Laravel di service ikut sampai ke luar. `APP_DEBUG=false`
di produksi memang menutupi sebagian, tapi mengandalkan satu setelan env sebagai
satu-satunya penghalang terlalu rapuh.

Galat validasi dari mana pun berbentuk sama: **422**, `resMsg` = pesan pertama, `data` = daftar
pesan per field (`{"email": ["…"]}`).

### Email bisa dipakai ulang setelah dihapus (pemulihan)

`users.email` dan `{tabel}.email` unik di level DB, sementara modelnya memakai soft
delete — jadi baris yang "dihapus" **menahan emailnya selamanya**. Dulu itu berarti
sebuah email tak pernah bisa dipakai ulang: siswa pindah lalu kembali, atau akun
salah ketik terlanjur dihapus, emailnya mati.

Sekarang baris lamanya **dipulihkan**, bukan ditolak:

| Kondisi | Hasil |
|---|---|
| Email dipegang akun/record **aktif** | **422** |
| Email dipegang akun/record **terhapus** | **201** + `dipulihkan: true` |
| `nip`/`nik`/`nisn` dipegang record **orang lain** (termasuk terhapus) | **422** |
| `nip`/`nik`/`nisn` milik record terhapus **yang sedang dipulihkan** | diterima (orangnya sama) |

**Baris yang SAMA yang dipulihkan**, bukan baris baru — id-nya tetap. Itu disengaja:
tautan ke riwayat akademik (nilai, kelas, absensi) berkunci id, dan membuat baris
baru akan memutusnya diam-diam.

**Nomor identitas sengaja tidak ikut.** Kalau `nip`/`nisn` dipegang record lain,
datanya memang orang berbeda — menimpanya diam-diam jauh lebih berbahaya daripada
menolak.

**Yang dilakukan saat memulihkan:**

1. Baris di-`restore()`, lalu **ditimpa** data baru (nama, role, password, penanda).
   Akun tidak hidup kembali dengan kredensial dan haknya yang dulu.
2. **Token lama dicabut.** Tanpa ini, siapa pun yang masih memegang token sebelum
   penghapusan langsung mendapat akses ke akun yang kini milik orang lain.
3. **Dicatat ke audit log** dengan `action = restored`, berikut pelaku, role, dan
   penanda `tokenDicabut`. Memulihkan akun adalah aksi istimewa — identitas lama
   hidup kembali dan tertaut ke record domain yang sama; kalau suatu saat
   dipertanyakan, inilah jejak yang menjawabnya.

Gagal menulis audit **tidak** menggagalkan pemulihannya, tapi dicatat sebagai
`Log::warning` agar tidak hilang tanpa jejak.

### Email/NIP/NISN ganda → 422, bukan 500 + data yatim

`POST /guru|siswa|karyawan` menulis **dua** tempat: record domain di service, lalu
akun user di Gateway. Tidak ada transaksi lintas-service, jadi urutannya penting.

Dulu Gateway membuat record domain lebih dulu. Kalau emailnya sudah dipakai akun
lain, `User::create()` gagal — record domainnya **terlanjur tersimpan tanpa akun
login**, dan pemanggil hanya menerima 500. Percobaan ulang lalu gagal dengan
alasan berbeda ("duplicate karyawans"), sehingga terlihat seperti buntu.

Sekarang Gateway memeriksa `UserService::emailDipakaiAktif()` **sebelum** menulis
apa pun dan membalas **422**. Yang menghalangi hanya akun **aktif** — email milik
akun terhapus dipulihkan, bukan ditolak (lihat bagian di atas).

Bila pembuatan akun tetap gagal setelah record-nya tersimpan, Gateway menghapus record itu lagi.
Orang tanpa akun hanya mungkin tersisa bila service-nya mati tepat di antara kedua langkah.

Di sisi service, `email`/`nip`/`nik`/`nisn` kini divalidasi `unique:` juga —
sebelumnya kolomnya unik di DB tapi tidak divalidasi, sehingga duplikatnya lolos
validasi lalu meledak sebagai 500 dari driver alih-alih 422 yang bisa ditampilkan.

### Petugas Acara — peran yang dikurung

Penanda `users.is_petugas_acara`, pola sama dengan Administrator Sekolah: role
tetap, penanda menambah hak. Muncul sebagai `isPetugasAcara` di **login** dan
**`GET /user`**. Hanya SuperAdmin/Admin yang boleh memberikannya lewat
`POST /register` (Administrator Sekolah boleh mendaftarkan user, tapi penandanya
diabaikan — anti-eskalasi).

Bedanya dengan penanda lain: peran ini **menyempitkan**, bukan memperluas.

**Kenapa `check.role` saja tidak cukup.** `check.role` hanya MEMBERI hak — ia tak
pernah mencabut. Sebagian besar rute baca di sistem ini sengaja tanpa gate
(direktori guru/kelas/mapel, jadwal, semester), jadi memberi seseorang penanda ini
tidak otomatis menutup apa pun. Karena itu ada middleware terpisah
`BatasiPetugasAcara` dengan **daftar-BOLEH yang ditolak secara default** — bukan
daftar-larang, yang akan bocor tiap kali ada rute baru.

Middleware itu dipasang di **grup route** (sesudah `auth:api`), bukan sebagai
middleware global. Pernah dicoba global dan diam-diam tidak pernah aktif: global
berjalan sebelum autentikasi, sehingga `$request->user()` masih null.

Yang boleh: `akademik/acara*`; **baca saja** `akademik/periode`, `periode/aktif`,
`semester/aktif` (agar ia bisa melihat periode yang memblokir acaranya); serta
`/user`, `/password`, `/logout`, `/logout-all`, `/refresh`. Selain itu **403**.
Akun yang juga Admin/SuperAdmin/Adm. Sekolah tidak ikut disempitkan.

### `GET {modul}/nama` — bulk id + nama

Tersedia di `siswa`, `guru`, `karyawan`, `mapel`, `class`. Dua kebutuhan, satu endpoint:

1. **Resolusi nama historis.** Endpoint akademik hanya menyimpan id; klien
   meresolusinya dari roster **aktif**, sehingga entitas yang sudah lulus/pindah/
   dihapus tampil `#<id>`. Endpoint ini memakai **`withTrashed()`** — justru yang
   non-aktif yang jadi masalah.
2. **Cache sekolah besar.** `/all` dibatasi `per_page<=200`; sekolah ribuan siswa
   akan terpotong. Endpoint ini ringan (2 kolom, tanpa foto/PII) jadi aman dimuat
   sekaligus.

`?ids=1,2,3` menyaring; `ids=` yang tak menyisakan angka valid balas **kosong**,
bukan seluruh tabel. **Bukan pengganti `/all` untuk dropdown** — memuat non-aktif.

### Mode foto pada daftar (`?foto=1`)

`GET siswa|guru|karyawan/all` punya dua mode yang saling tarik:

| Mode | Aktif bila | `foto` | `per_page` |
|---|---|---|---|
| B — ringkas (default) | tanpa param | tidak ada | 1–200 |
| A — berfoto | `?foto=1` | **URL** | 1–25 (default 5) |

URL-nya menunjuk `GET /api/{modul}/foto/{id}` — endpoint **ber-autentikasi**, bukan
`/storage/...`. Foto ada di disk `private`; memindahkannya ke disk publik berarti
foto setiap siswa bisa diambil siapa pun yang menebak URL. Klien mengirim header
`Authorization` seperti biasa.

URL-nya memuat versi berkas: `/api/siswa/foto/12?v=a1b2c3d4`. `v` berubah setiap foto diganti, jadi
klien yang menyimpan gambar menurut URL langsung mendapat foto baru. Dengan `v` responsnya
`Cache-Control: private, max-age=31536000, immutable`; tanpa `v`, `private, max-age=86400`.
Pakai URL itu **apa adanya** — jangan menyusunnya sendiri dari id.

Kolom `foto` sengaja **tidak** di-select lewat model saat menyusun daftar —
accessor-nya mengubah path menjadi Base64, persis beban yang ingin dihindari.

### Privasi BACA — direktori publik vs data pribadi

Penanda Administrator Sekolah mengatur hak **tulis**; bagian ini mengatur hak
**baca**. Keputusan pemilik produk: direktori guru/karyawan/kelas/mapel adalah
**info sekolah** — boleh dilihat semua warga sekolah. Yang tidak ikut adalah
**data pribadi** (NIK, alamat, telepon, tanggal lahir, NISN, data orang tua) dan
**data akademik siswa**.

Karena itu ada dua predikat di `App\Models\User`, dan seluruh keputusan baca
memakainya — bukan daftar role yang ditulis ulang di tiap controller:

| Predikat | Isinya | Dipakai untuk |
|---|---|---|
| `isPengelola()` | SuperAdmin, Admin, Administrator Sekolah | PII pegawai, seluruh data akademik siswa |
| `bolehLihatPiiSiswa()` | `isPengelola()` + Guru | PII siswa (guru butuh kontak orang tua) |

**Matriks detail yang diterima tiap viewer:**

| Detail | Admin / SuperAdmin / Adm. Sekolah | Guru | Karyawan biasa | Siswa |
|---|:-:|:-:|:-:|:-:|
| `GET /guru?idGuru=` · `GET /guru/all` | penuh | publik, tanpa `email` ¹ | publik, tanpa `email` | publik, tanpa `email` |
| `GET /karyawan?idKaryawan=` · `GET /karyawan/all` | penuh | publik, tanpa `email` | publik, tanpa `email` ¹ | ❌ 403 |
| `GET /siswa?idSiswa=` · `GET /siswa/all` | penuh | penuh | ❌ 403 | publik |
| Nilai / raport / ranking kelas · rekap absensi siswa | ✅ | ✅ (sesuai lingkup wali/pengampu) | ❌ 403 | hanya `/saya` |

¹ Sejak 2026-12-12 `email` pegawai hanya untuk pengelola, **kecuali di baris milik pemanggil
sendiri**: app mengenali "guru/karyawan saya" dengan mencocokkan email akun ke daftar ini.
Membuang pengecualian itu merusak beranda Guru, menu wali, dan input nilai di app.

"Publik" = whitelist `PUBLIK` di `GuruController`, `KaryawanController`, dan `SiswaController`,
diterapkan oleh induknya, `App\Http\Controllers\Master\OrangController`.
Whitelist, **bukan** blacklist: kolom baru di service otomatis tersaring, bukan
otomatis bocor. Meta paginasi dipertahankan agar klien memakai satu parser untuk
semua role.

**Karyawan biasa** (satpam, kebersihan — `isAdminSekolah=false`) boleh:
direktori guru/karyawan/kelas/mapel versi publik, `absensi/rekap/pegawai/saya`,
PIN sendiri, dan profil sendiri. Selain itu **403**.

**Pencarian ikut disaring, bukan hanya respons.** `GET /siswa/all?search=` mencari
di nama **dan NISN**. Membuang kolom `nisn` dari respons saja tidak cukup: selama
NISN masih jadi kunci cari, jumlah baris yang cocok menjadi oracle — terbukti bisa
memulihkan NISN utuh digit demi digit (`0` cocok 5 baris, `012` 2 baris,
`0123456784` 1 baris) lengkap dengan nama pemiliknya. Karena itu Gateway
menyalakan `search_publik=1` untuk viewer yang tidak berhak melihat NISN, dan
SiswaService membatasi pencarian ke nama saja. Flag itu ditentukan server dari
token; Gateway hanya meneruskan `page`/`per_page`/`search`, jadi klien tidak bisa
menitipkannya sendiri. Hal yang sama berlaku untuk **email** di `GET /guru/all` dan
`GET /karyawan/all`: non-pengelola tidak menerimanya, jadi tidak bisa mencarinya.

**Record milik pemanggil sendiri tidak disaring.** Seorang guru/karyawan yang
membuka detail dirinya sendiri tetap melihat alamat & nomor teleponnya — yang
dilindungi adalah data orang lain. Kecocokan diambil dari `email` pada payload
service dibandingkan email di token, **bukan** dari `id` yang dikirim klien,
sehingga tidak bisa dipalsukan dengan menebak id.

**`GET /siswa/saya` juga tidak tersaring** — itu profil diri sendiri, dan
subjeknya diresolve dari email token, bukan dari input klien.

Catatan penulisan: kondisi penyaringan menyebut pihak yang **berhak penuh**
(`if (!auth()->user()->isPengelola())`), bukan pihak yang disaring. Versi lama
menyebut role yang disaring (`in_array($role, ['Guru','Siswa'])`) — itulah sebab
role `Karyawan` ikut menerima PII penuh tanpa ada yang menyadarinya.

### Proteksi DELETE /users/{id}

| Kondisi | Hasil |
|---------|-------|
| Admin hapus Guru / Siswa / Karyawan | ✅ Diizinkan |
| Admin hapus Admin lain | ❌ 403 |
| Admin hapus SuperAdmin | ❌ 403 |
| Administrator Sekolah hapus Guru / Siswa / Karyawan biasa | ✅ Diizinkan |
| Administrator Sekolah hapus Admin / SuperAdmin | ❌ 403 |
| Administrator Sekolah hapus sesama Administrator Sekolah | ❌ 403 |
| SuperAdmin hapus Admin / Guru / Siswa / Karyawan | ✅ Diizinkan |
| Siapapun hapus SuperAdmin | ❌ 403 (tidak bisa via API) |
| Menghapus akun sendiri | ❌ 403 |

Hapus bersifat **soft delete** — kolom `deleted_at` terisi, data tetap di database. Token aktif milik user yang dihapus langsung dicabut.

### Proteksi Reset Password

- Admin hanya dapat reset password Guru, Siswa, Karyawan — tidak bisa reset Admin/SuperAdmin
- Administrator Sekolah dibatasi sama seperti Admin, **plus** tidak boleh mereset
  password sesama Administrator Sekolah — reset password adalah jalan pintas
  mengambil alih akun, jadi dijaga seketat penghapusan
- Password SuperAdmin tidak dapat direset via API
- `new_password` tidak boleh sama dengan password lama

---

## Password Awal & Wajib Ganti Password

### Kapan penanda wajib-ganti dinyalakan

Tersebar di beberapa jalur, dan nilainya sengaja berbeda:

| Jalur | `must_change_password` | Alasan |
|---|---|---|
| `POST /register` (akun baru) | **false** | Admin menentukan passwordnya secara eksplisit lalu menyerahkannya |
| `POST /register` (memulihkan email terhapus) | **false** | Sama dengan di atas — penanda milik pemilik LAMA tidak boleh diwariskan |
| `POST /guru\|siswa\|karyawan` (`UserService::create`) | **true** | Password awal acak yang dilihat admin (diserahkan sekali) — pemilik wajib menggantinya |
| `POST /users/{id}/password` | **true** | Akun milik orang yang sudah ada; kredensial pilihan admin tidak boleh menetap |
| `POST /users/{id}/restore` dengan `password` | **true** | Sama seperti reset |

Pembedanya: **apakah akunnya sedang diserahkan kepada pemilik baru** (register —
admin memang harus tahu password awalnya) **atau dikembalikan kepada pemilik yang
sudah ada** (reset/restore — admin tidak boleh ikut memegang kredensialnya).

Penanda yang diwariskan pernah jadi bug nyata: memulihkan email terhapus tanpa
menimpa penandanya membuat pemilik baru login sukses lalu tertahan di layar
ganti-password, padahal admin baru saja menetapkan passwordnya.

Akun guru/siswa/karyawan dibuat **otomatis** saat datanya didaftarkan, dengan
**password awal acak** 10 karakter (huruf + angka, tanpa yang mirip seperti 0/O, 1/l/I),
dikirim **sekali** di respons `POST /guru|siswa|karyawan` sebagai `data.passwordAwal`
(header `Cache-Control: no-store`). Admin menyerahkannya ke pemilik akun. Server tidak
menyimpannya polos, tidak mencatatnya di log/audit, dan tidak bisa menampilkannya lagi —
hilang/lupa → admin memakai `POST /users/{id}/password`. Sebelum 2026-11-01 password
awal = email: siapa pun yang tahu email (terlihat semua role di daftar guru/karyawan)
bisa login lebih dulu, mengganti password, dan mengambil alih akunnya. Akun ini tetap
ditandai `must_change_password` dan **wajib mengganti password saat login pertama**:

- Response `POST /login` menyertakan `mustChangePassword: true/false`
- Selama flag masih `true`, semua endpoint diblokir **403** dengan
  `data: {"mustChangePassword": true}` — kecuali `POST /password`, `GET /user`,
  `POST /logout`, dan `POST /logout-all`
- Setelah `POST /password` sukses, flag terhapus dan akses normal kembali
- Akun yang dibuat via `POST /register` (password dipilih admin) dan SuperAdmin
  tidak terkena kewajiban ini; migration mem-backfill akun lama yang masih
  memakai password default

---

## Token & Sesi

- Token OAuth2 (Bearer) berlaku **8 jam**
- `POST /refresh` menukar token yang **masih valid** dengan token baru 8 jam
  (token lama langsung dicabut, `device_name` diwarisi) — klien dapat memperpanjang sesi tanpa login ulang.
  Token yang sudah kedaluwarsa tidak bisa di-refresh; user harus login kembali
- **Satu sesi aktif per device**: login baru hanya mencabut token lama dari
  `device_name` yang sama. Login di `web` dan `android` bisa berjalan bersamaan;
  login ulang di `android` hanya menendang sesi `android` yang lama
- `POST /logout-all` mencabut **semua** sesi di semua device — gunakan jika akun
  dicurigai dipakai orang lain
- Endpoint `/login`, `/refresh`, `/password`, dan `/oauth/token` dibatasi **5 percobaan per menit**

### Rate limit seluruh API

| Cakupan | Batas | Kunci |
|---|---|---|
| `/login`, `/refresh`, `/password`, `/oauth/token` | 5/menit | per IP |
| **Semua endpoint lain (sudah login)** | **240/menit** | per **user** |
| Route tanpa `auth` | 300/menit | per IP |

429 membawa `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`,
`X-RateLimit-Reset`, dan `data.retryAfter`.

Batasnya **per user** karena ratusan perangkat sekolah berbagi satu IP publik —
ember per-IP membuat satu kelas bisa saling mengunci. Angka 240 dipilih agar layar
daftar berfoto (1 permintaan daftar + 25 permintaan foto) tidak terputus.

> **`$middleware->throttleApi()` di `bootstrap/app.php` wajib ada.** Sejak Laravel
> 11 grup `api` bawaan tidak memuat throttle kecuali baris itu dipanggil; tanpanya
> `RateLimiter::for('api')` terdefinisi tapi tak pernah dipakai dan API berjalan
> tanpa batas. Dijaga Fase 18 di `run-tests.ps1`.

> **Hitungan limiter disimpan di tabel `cache` (`CACHE_STORE=database`) lewat driver
> pengganti `App\Cache\DatabaseStoreTahanDeadlock`** (dipasang di `AppServiceProvider`).
> App memuat beberapa request **paralel** per layar; di awal jendela 1 menit request itu
> serentak menghapus baris kedaluwarsa + `insert ignore` baris baru dan InnoDB memutus
> salah satunya sebagai korban deadlock → **500 acak** (temuan app 2026-10-31; diuji: 66
> dari 160). Driver pengganti mengulang operasi yang kena deadlock (maks 5×, jeda acak)
> → 0 dari 200. **Jangan ganti ke `CACHE_STORE=file` di Windows**: berkas cache yang
> sedang di-unlink proses lain menolak `fopen` ("Permission denied") → tetap 500 (39 dari
> 160). `array`/APCu tidak berbagi state antar proses php-cgi → rate limit mati.

Request **tanpa token ke route terproteksi tidak terbatasi**: `$middlewarePriority`
Laravel menempatkan autentikasi di atas throttle, jadi `auth:api` menolak lebih
dulu. Hasilnya hanya 401 murah.

---

## Terminal Absensi

Absen via scan/PIN hanya diterima dari **terminal terdaftar** (perangkat sekolah di gerbang/ruang guru/TU), bukan dari perangkat pribadi. Autentikasi terminal terpisah dari Bearer token user.

**Header wajib:** `X-Terminal-Id` dan `X-Terminal-Token` (token dicek terhadap hash SHA-256 di DB).

**Mode terminal:**

| Mode | Cara verifikasi lokasi | Untuk |
|------|------------------------|-------|
| `produksi` | IP request harus di `ip_allowlist` (LAN sekolah) | perangkat tetap di sekolah |
| `demo` | `lat`/`lng` di body harus di dalam geofence (radius) terminal | simulasi tanpa jaringan sekolah |

**Daftarkan terminal** (token hanya ditampilkan sekali):

```bash
# Produksi (allowlist IP/CIDR LAN)
php artisan terminal:register --nama="Gerbang Utama" --lokasi=gerbang --mode=produksi --ip="192.168.1.0/24"

# Demo (geofence)
php artisan terminal:register --nama="Gerbang Utama" --lokasi=gerbang --mode=demo --lat=-6.200000 --lng=106.816666 --radius=150
```

**Jendela PIN (lupa kartu):** admin membuka jendela time-boxed (default 10 menit, dari `durasi_pin_window_menit` pengaturan absensi) untuk seorang pegawai; pegawai lalu absen dengan NIP+PIN di terminal. Jendela **sekali pakai** — hangus setelah dipakai atau kedaluwarsa.

---

## Audit Log

Semua aksi tulis (create, update, delete, login, register) dicatat di tabel `audit_logs`.

| Kolom | Isi |
|-------|-----|
| `action` | `login` / `created` / `updated` / `deleted` / `registered` |
| `resource` | `guru` / `siswa` / `mapel` / `kelas` / `user` / dst. |
| `resource_id` | ID record yang diubah |
| `performed_by` | Email pelaku aksi |
| `role` | Role pelaku |
| `ip_address` | IP address pengirim request |
| `payload` | Data yang dikirim (foto dan password otomatis disanitasi) |

---

## Database Index

| Tabel | Index |
|-------|-------|
| `users` | `role`, `deleted_at` |
| `audit_logs` | `(resource, resource_id)`, `performed_by`, `created_at` |
