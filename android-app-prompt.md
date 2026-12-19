# Prompt: Aplikasi Android "SIM Sekolah" (Kotlin + MVVM + Jetpack Compose Material 3)

Buatkan aplikasi Android native manajemen sekolah yang menjadi klien dari backend
microservice Laravel yang sudah ada. Aplikasi TIDAK membuat backend sendiri —
seluruh data diambil dari satu API Gateway.

## Tech Stack (wajib)

- **Jenis aplikasi: NATIVE Android (Kotlin)** — bukan Flutter/React Native/WebView.
  Alasan: Mode Terminal butuh akses kamera (CameraX + ML Kit) yang stabil dan
  kiosk-friendly, plus struktur KMP-ready agar layer domain/data bisa dipakai
  ulang kelak.
- **Target perangkat & versi:**
  - `minSdk 26` (Android 8.0) — dinaikkan dari 24 pada 2026-10-31: app memakai
    `java.time` (Kalender, Jadwal, pemilih tanggal, Absensi) yang baru ada di API 26;
    di Android 7.x crash (lint 78× `NewApi`). Jangan turunkan tanpa desugaring
  - `compileSdk` & `targetSdk` = versi stabil terbaru saat build (jangan tebak
    angkanya — pakai yang terpasang di SDK Manager lalu verifikasi lewat build)
  - **JDK 17**, Gradle Kotlin DSL + version catalog
  - Satu APK untuk semua role; **Mode Terminal adalah layar di dalam app yang
    sama** (dipicu setelah provisioning), bukan aplikasi terpisah
- Kotlin, struktur project KMP-ready: layer domain/data (model, repository,
  networking, session) dipisah dari layer UI agar kelak bisa di-share ke iOS/desktop
- Arsitektur MVVM + Repository pattern, unidirectional data flow (UI State via StateFlow)
- Jetpack Compose dengan Material 3, Navigation Compose
- Ktor Client + kotlinx.serialization untuk networking (multiplatform)
- Koin untuk dependency injection (multiplatform, jangan pakai Hilt/Dagger)
- Coroutines + Flow
- multiplatform-settings (atau DataStore di sisi Android) untuk menyimpan
  access token & data sesi
- Coil 3 untuk menampilkan gambar (foto dikirim sebagai data-URI base64 WebP);
  aktifkan dukungan **SVG** (coil-svg) untuk menampilkan QR kartu dari `/kartu/qr`
- **Mode Terminal (kiosk absensi):** CameraX + ML Kit Barcode Scanning untuk
  memindai QR kartu; Play Services Location (FusedLocationProvider) untuk lat/lng
  saat terminal mode demo (geofence). Deklarasikan izin `CAMERA` dan
  `ACCESS_FINE_LOCATION` (lokasi hanya diminta di alur Mode Terminal demo).

## Struktur Folder (wajib diikuti)

**Single-module Android yang "KMP-ready"** — BUKAN project KMP dengan source set
(`commonMain`/`androidMain`/`iosMain`). Alasannya: target saat ini hanya Android,
dan fitur beratnya (Mode Terminal: CameraX + ML Kit, FusedLocation, Keystore)
memang Android-only sehingga tak ada yang bisa dibagi dari sana. Source set KMP
sekarang hanya menambah kerumitan Gradle tanpa manfaat nyata.

Yang dijaga adalah **disiplin batas layer**, supaya `core/network`, `core/session`,
`domain`, dan `data` bisa dipindah ke `commonMain` kelak **tanpa refactor**.
Karena itu library yang dipakai sudah multiplatform semua (Ktor,
kotlinx.serialization, Koin, multiplatform-settings — sebabnya Hilt/Dagger
dilarang).

**Dua aturan keras (ini yang menentukan migrasi KMP berhasil atau tidak):**

1. **Ke bawah:** composable dan ViewModel TIDAK boleh memakai Ktor/DTO secara
   langsung — semua akses data lewat interface repository di `domain`.
2. **Ke atas:** `domain/` dan `data/` DILARANG meng-import `android.*` atau
   `androidx.*` (termasuk `Context`, `Uri`, `Bitmap`, `android.util.Log`).
   Pakai Kotlin murni + `kotlinx-datetime`; untuk logging pakai abstraksi
   sendiri. Satu import Android di layer ini membuat migrasi ke `commonMain`
   gagal — dan biasanya baru ketahuan saat sudah terlambat.

**Yang memang TIDAK akan pindah ke `commonMain`** (Android-only, dan itu wajar):
`feature/` (UI Compose), `core/designsystem`, seluruh Mode Terminal (kamera/QR/
lokasi), dan penyimpanan token berbasis Keystore — kelak jadi `expect/actual`
kalau benar-benar ada target iOS.

```
app/src/main/java/id/sch/sman1tanjung/sim/
├── core/
│   ├── di/              # Koin modules (networkModule, repositoryModule, viewModelModule)
│   ├── network/         # Ktor HttpClient (Bearer + handler 401) + client TERPISAH
│   │                    #   untuk Mode Terminal (header X-Terminal-Id/Token)
│   ├── session/         # SessionManager (token, role) — multiplatform-settings
│   ├── designsystem/    # Theme M3, Color, Type, komponen reusable (AppCard, EmptyState…)
│   └── util/            # Result wrapper, formatter tanggal, validator
├── domain/
│   ├── model/           # Model murni Kotlin (Siswa, Guru, Nilai, Jadwal…)
│   └── repository/      # Interface (SiswaRepository, AkademikRepository…)
├── data/
│   ├── remote/dto/      # DTO @Serializable (request snake_case, response camelCase)
│   ├── remote/api/      # Fungsi Ktor per service (AuthApi, SiswaApi, AkademikApi…)
│   └── repository/      # Implementasi interface domain, mapping DTO → model
├── feature/
│   ├── auth/            # LoginScreen + LoginViewModel
│   ├── dashboard/
│   ├── siswa/           # list/, detail/, form/
│   ├── guru/
│   ├── karyawan/        # list/, detail/, form/
│   ├── mapel/
│   ├── kelas/
│   ├── akademik/        # pembagian kelas, pengampu, wali kelas, jam, jadwal
│   ├── nilai/           # input nilai, pengaturan bobot
│   ├── raport/          # raport + ranking
│   ├── absensi/         # kartu/, terminal/ (kiosk scan+PIN), pelajaran/,
│   │                    #   pinwindow/, keluar/, rekap/
│   ├── usermanagement/
│   └── profil/
└── navigation/          # NavHost, route sealed class, bottom bar / nav rail
```

Setiap package feature berisi Screen (composable), ViewModel, dan UiState-nya
sendiri. Komponen UI yang dipakai lebih dari satu feature diletakkan di
`core/designsystem`, bukan saling impor antar feature.

## Backend / API

- Satu base URL Gateway. Untuk deployment ini backend ada di SERVER LAN, bukan PC
  dev, jadi debug default = `https://192.168.12.188/api` per 2026-12-19 (HP fisik &
  emulator sama-sama menjangkaunya di LAN). **IP-nya dari DHCP dan sudah berpindah**
  (`.185` → `.173` → `.162` → `.179` → `.173` → `.179` → `.173` → `.174` → `.189` → `.188`), jadi base URL WAJIB configurable via
  BuildConfig/setting — jangan dipatok. Sediakan opsi trust-all HANYA untuk build
  debug.
  **DUA masalah TLS terpisah — sering tertukar:**
  1. *Hostname mismatch*: app menembak IP yang tidak tercantum di sertifikat
     → `SSLPeerUnverifiedException: Hostname 192.168.12.x not verified`.
     **Sudah diselesaikan di server:** sertifikat kini memuat `gateway.test`,
     `localhost`, `127.0.0.1`, `192.168.12.188`, `.189`, `.174`, `.173`, `.162`, `.179`, `.185`, `.186`. Masalah ini
     hanya muncul lagi kalau DHCP memberi IP **baru** di luar daftar itu — backend
     lalu harus menerbitkan ulang sertifikatnya (`mkcert gateway.test <IP>`).
     Mematikan hostname verification di build debug (OkHttp:
     `hostnameVerifier { _, _ -> true }`) tetap mungkin, tapi kini tidak perlu.
  2. *CA tidak dipercaya*: mkcert memakai CA lokal yang HANYA ter-install di PC dev.
     Perangkat Android tidak mengenalnya → `Trust anchor for certification path not
     found`, **bahkan setelah cert memuat IP**. Menerbitkan ulang cert TIDAK
     menyelesaikan ini.
     Pilihan: (a) trust-all TrustManager di build debug — paling praktis; atau
     (b) salin `rootCA.pem` mkcert ke device lalu percayai lewat
     `network_security_config.xml` dengan `<debug-overrides>` — lebih bersih,
     tanpa trust-all.
  Build release WAJIB validasi normal (tanpa bypass apa pun).
- Autentikasi: OAuth2 Laravel Passport — `POST /login` (body: email, password,
  device_name). **Kirim `device_name: "android"`** agar sesi app tidak saling
  tendang dengan sesi web. Respons sukses: `data.token` (Bearer token),
  `data.user` (nama), `data.email`, `data.role`, `data.mustChangePassword`
  (boolean). Login gagal mengembalikan HTTP **400** dengan
  `resMsg: "Email atau kata sandi salah."` (sebelum 2026-10-25: "Invalid user
  credentials."). Semua request lain memakai header
  `Authorization: Bearer {token}`.
- **Wajib ganti password saat login pertama**: akun guru/siswa dibuat otomatis
  dengan password awal ACAK (2026-11-01; dulu = email). Jika `data.mustChangePassword == true`, arahkan user
  ke layar Ganti Password WAJIB (tidak bisa di-skip, back ditahan, hanya tombol
  logout sebagai jalan keluar) sebelum masuk dashboard. Selama flag aktif,
  server memblokir semua endpoint lain dengan 403 +
  `data.mustChangePassword: true` — jika 403 berbentuk ini diterima kapan pun,
  arahkan ke layar yang sama (jangan tampilkan pesan "tidak berhak" biasa).
  Setelah `POST /password` sukses, lanjut ke dashboard.
- Token berlaku 8 jam; **satu sesi aktif per device**: login baru hanya mencabut
  token lama dari `device_name` yang sama (login ulang di HP lain menendang sesi
  android sebelumnya, tapi sesi web tetap hidup) → jika respons 401, arahkan user
  kembali ke layar Login.
- **Perpanjangan sesi**: `POST /refresh` (dengan Bearer token yang masih valid)
  mengembalikan token baru 8 jam dengan bentuk respons sama seperti login
  (`data.token`, `data.user`, `data.email`, `data.role`); token lama otomatis
  dicabut dan `device_name` diwarisi dari token lama. Simpan waktu login/refresh
  terakhir; saat app dibuka dan umur token > 6 jam, panggil `/refresh` di
  background dan ganti token tersimpan. Token yang sudah kedaluwarsa tidak bisa
  di-refresh (401) → login ulang.
- `POST /logout` mencabut token device ini saja. `POST /logout-all` mencabut
  semua sesi di semua device (sediakan di menu keamanan/profil, untuk kasus akun
  dicurigai dipakai orang lain). `POST /password` ganti password sendiri
  (current_password, new_password, confirm_password).
- `GET /user` mengembalikan profil akun yang login: `data.id`, `data.name`,
  `data.email`, `data.role`, `data.must_change_password` (snake_case di sini,
  berbeda dari `mustChangePassword` di response login). Saat Splash memvalidasi
  token tersimpan via `GET /user`, cek field ini juga — jika `true`, arahkan ke
  layar Ganti Password wajib, bukan dashboard.

## Role & RBAC (UI harus menyesuaikan role dari GET /user)

- **SuperAdmin / Admin**: akses penuh CRUD semua modul, register akun baru
  (`POST /register`: name, email, password, confirm_password, role=Admin|Guru|Siswa|Karyawan;
  Admin tidak bisa membuat Admin lain), manajemen user
  (`GET /users` — paginated, mendukung `?role=` dan `?search=`; `GET /users/{id}`,
  `POST /users/{id}/password`, `DELETE /users/{id}`).
  **Pemulihan akun** (`GET /users/terhapus`, `POST /users/{id}/restore`) — **SuperAdmin
  & Admin saja**, Administrator Sekolah **403**. Lihat *Layar Pulihkan Akun* di bawah.
- **Guru**: read-only data master; boleh input/update/hapus nilai — HANYA untuk
  mapel yang diampunya sendiri (server memvalidasi via lookup email, 403 jika
  bukan pengampunya); lihat jadwal mengajar.
  **Data SE-KELAS hanya untuk WALI kelas.** Server menolak (403) bila guru bukan
  wali kelas itu — berlaku pada `raport/kelas/{id}`, `nilai/kelas/{id}`,
  `nilai/ranking/kelas/{id}`, `absensi/rekap/harian/kelas/{id}`. **Mengampu satu
  mapel di kelas itu TIDAK cukup.** Untuk mapel yang ia ampu, guru memakai
  `nilai/pengampu/{id}` (403 bila bukan pengampunya).
  Konsekuensi UI:
  - Layar **Nilai (Input/Daftar)** untuk guru → berbasis **mapel sendiri**:
    ambil daftar pengampu via `GET /akademik/guru/{id}/mapel`, lalu
    `nilai/pengampu/{id}`. Jangan pakai `nilai/kelas/{id}`.
  - Dropdown kelas pada **Raport · Ranking · Rekap kelas** → **hanya kelas yang
    ia WALI-i** (`GET /akademik/guru/{id}/wali`), bukan gabungan ampu+wali.
  - Tetap tangani 403 dengan anggun sebagai jaring pengaman.
  `GET /akademik/absensi/keluar` untuk guru **difilter server-side** ke siswa di
  kelas yang ia **wali**-i — klien tidak perlu memfilter lagi. (Wajar: hanya wali
  yang boleh menyetujui izin keluar.)
  **Absensi per pelajaran tidak berubah** — `absensi/pelajaran/sekarang` dan
  `absensi/pelajaran/tandai` tetap untuk guru **pengampu** di jam pelajarannya.
- **Siswa**: read-only terbatas; punya endpoint khusus `nilai/saya`, `raport/saya`,
  `ranking/saya`, `GET /siswa/saya` (profil diri + `foto`), dan jadwal kelasnya.
  **Privasi**: Siswa boleh membuka direktori siswa lain (`GET /siswa/all`,
  `GET /siswa?idSiswa=`) tapi hanya menerima **info publik** — `namaLengkap`,
  `jenisKelamin`, `status`, `foto` (detail saja); tanpa NISN, tempat/tanggal lahir,
  alamat, telepon, dan data orang tua. Detail guru juga sudah disaring (lihat modul
  Guru). Untuk foto/avatar siswa sendiri (header beranda, layar Profil) pakai
  `GET /siswa/saya` — di situ datanya **lengkap**, karena itu profil diri sendiri.
- **Karyawan (biasa)**: satpam, kebersihan, dsb. — `isAdminSekolah: false`.
  Read-only **info publik** direktori guru/karyawan/kelas/mapel. Ikut **absen
  sebagai pegawai** (kartu/PIN), mengatur PIN sendiri, dan melihat rekap absensinya
  (`rekap/pegawai/saya`).
  **TIDAK boleh** (server membalas **403**, jangan tampilkan menunya):
  seluruh nilai/raport/ranking, rekap absensi **siswa**, dan seluruh direktori
  siswa (`GET /siswa/all` maupun `GET /siswa?idSiswa=`). Detail guru/karyawan yang
  ia terima juga **sudah disaring** — tanpa NIK, alamat, telepon, tanggal lahir.
- **Karyawan — Administrator Sekolah** (staf Tata Usaha): karyawan yang ditandai
  `isAdminSekolah: true`. **Role-nya tetap `Karyawan`**, jadi jangan mengandalkan
  `role` untuk gating — pakai flag `isAdminSekolah` yang ada di respons **login**
  dan **`GET /user`**.
  Ia berhak **menulis** seperti Admin untuk urusan operasional: manajemen akademik
  (pembagian kelas, pengampu, jadwal, jam, periode, pengaturan absensi, wali kelas),
  **pergantian semester aktif** (`POST /akademik/semester/aktif`), CRUD data induk
  (siswa, guru, karyawan, kelas, mapel, bobot nilai), kartu absensi + QR, membuka
  jendela PIN, rekap absensi pegawai lain, laporan peringkat se-angkatan + ekspor,
  serta `POST /register` untuk Guru/Siswa/Karyawan.
  **Tetap dikunci** (server menolak **403** — jangan tampilkan menunya):
  - urusan akun istimewa: membuat/menghapus/mereset akun Admin & SuperAdmin,
    menyentuh sesama Administrator Sekolah, menandai orang sebagai Administrator
    Sekolah;
  - **pemulihan akun** (`GET /users/terhapus`, `POST /users/{id}/restore`);
  - **input/ubah/hapus nilai** (`POST/PATCH/DELETE /akademik/nilai`) — tetap
    SuperAdmin/Admin/Guru pengampu; Adm. Sekolah hanya **membaca** nilai & raport;
  - **mencatat / membatalkan izin keluar** (`POST /akademik/absensi/keluar`,
    `DELETE /akademik/absensi/keluar/{id}`) — tetap SuperAdmin/Admin/Guru wali.

  > Versi lama dokumen ini menyebut "mengubah semester aktif" sebagai terkunci. Itu
  > keliru sejak 2026-08-17: route-nya dibuka untuk Adm. Sekolah **atas permintaan
  > sekolah**, karena pergantian semester memang pekerjaan TU. Terverifikasi LIVE:
  > Adm. Sekolah lolos ke validasi (body kosong → **422**), Guru & karyawan biasa
  > **403**. Tampilkan formnya untuk `isAdminSekolah == true`.
  Konsekuensi UI: menu **Akademik** yang sekarang admin-only harus ditampilkan
  juga ketika `isAdminSekolah == true`.
- **Petugas Acara** (`isPetugasAcara: true`, role tetap mis. `Karyawan`): HANYA
  boleh mengelola agenda. **403 di hampir semua endpoint** — yang boleh cuma
  `akademik/acara*`, BACA `akademik/periode`/`periode/aktif`/`semester/aktif`, dan
  profil/sesi sendiri (`/user`, `/password`, `/logout`, `/refresh`).
  Gating menu: `boleh = role in ("SuperAdmin","Admin") || isAdminSekolah || isPetugasAcara`.
  **Konsekuensi yang mudah terlewat:** jangan warm-up `MasterDataCache` untuk akun
  ini — ia akan menerima serentetan 403. Layar awalnya langsung Kalender.
- **Absensi (lintas role):** SuperAdmin/Admin mengelola kartu, wali kelas,
  jendela PIN, dan pendaftaran terminal; **Guru** menandai absensi siswa saat
  jam pelajarannya dan — sebagai **wali kelas** — menyetujui izin keluar siswa
  kelas asuhannya; **Siswa** melihat rekap absensinya (`/rekap/*/saya`);
  **Guru/Karyawan** mengatur PIN sendiri & melihat rekap pegawainya. Scan kartu
  di gerbang/kantor dilakukan lewat **Mode Terminal** (perangkat sekolah dengan
  autentikasi terminal, bukan login user — lihat modul Absensi).

Sembunyikan menu & tombol aksi yang tidak sesuai role.


### Layar Pulihkan Akun

Menghapus akun itu **soft delete**, jadi akun terhapus masih bisa dihidupkan. Ada
dua jalur, dan bedanya menentukan apakah layar ini perlu ada:

| | `POST /register` email sama | `POST /users/{id}/restore` |
|---|---|---|
| Nama, role | **DITIMPA** isi form | tidak disentuh |
| Password | **DITIMPA** | tetap lama |
| Token lama | dicabut | **juga dicabut** — sesi yang sudah diputus tidak boleh bangkit sendiri |
| id & riwayat akademik | dipertahankan | dipertahankan |

Operator yang cuma ingin menghidupkan akun bisa **tak sengaja mengganti role**-nya
lewat register. Karena itu sediakan layar terpisah:

1. `GET /users/terhapus?per_page=20` → daftar (`id`, `name`, `email`, `role`,
   `deletedAt`). Terbaru dihapus di atas. Mendukung `?search=` dan `?role=`.
2. Pilih satu → `POST /users/{id}/restore`.
3. Opsional: kirim `{ "password": "..." }` kalau passwordnya perlu diganti
   (plaintext lama tidak bisa dikembalikan). Min 8 karakter, huruf + angka,
   kalau tidak **422**.

**Sesudah restore, user itu harus login ulang** — token lamanya dicabut (respons
membawa `tokenDicabut: true`). Kalau kebetulan operator memulihkan akunnya sendiri
di perangkat lain, sesi itu ikut mati.

Bila operator mengirim `password`, target **wajib ganti password** saat login
berikutnya — login-nya membalas `mustChangePassword: true` dan seluruh endpoint
lain diblokir 403 sampai `POST /password` dilakukan. Alur ini sudah ada di app
(layar Ganti Password wajib); yang baru hanyalah ia kini juga terpicu setelah
`restore` **dan** setelah `POST /users/{id}/password`.

**Kode yang perlu ditangani:**

- **409** — akun sudah aktif. Bukan error; tampilkan "akun ini sudah aktif" lalu
  muat ulang daftar. Aman dipanggil berkali-kali.
- **403** — Admin memulihkan akun Admin/SuperAdmin. Batasnya sama persis dengan
  hapus dan reset password, jadi jangan tampilkan tombolnya untuk baris yang
  role-nya di luar Guru/Siswa/Karyawan bila operator ber-role Admin.
- **404** — id tidak ada.

⚠️ **`data.catatan`** muncul bila role-nya Guru/Siswa/Karyawan — **tampilkan apa
adanya**. Isinya memperingatkan bahwa endpoint ini hanya memulihkan akun login.
Kalau akun itu dulu dihapus lewat `DELETE /{modul}/{id}`, urutan yang benar adalah
`POST /{modul}` dengan email yang sama **selagi akunnya masih terhapus** — itu
memulihkan record domain dan akunnya sekaligus. Memulihkan akunnya lebih dulu
memblokir jalan itu (`POST /{modul}` jadi **422**), dan akunnya harus dihapus lagi
untuk keluar dari keadaan itu.

## Modul & Endpoint (semua relatif ke base URL)

### 1. Mata Pelajaran

- `GET /mapel/all`, `GET /mapel?idPelajaran={id}`
- `POST /mapel` (tambah: kode, namaPelajaran, keterangan?), `POST /mapel/update`
  (update, kirim idPelajaran + field berubah), `DELETE /mapel/{id}`
- **Respons**: `idPelajaran`, `kode`, `namaPelajaran`, `keterangan`

### 2. Kelas (ruang kelas)

- `GET /class/all`, `GET /class?idKelas={id}`
- `POST /class` (noKelas, tingkat 1–3, jurusan, limitSiswa), `POST /class/update`
  (idKelas + field berubah), `DELETE /class/{id}`
- **Respons**: `idKelas`, `namaKelas` (nama jadi, contoh `"X MIPA 1"` — dibentuk
  server dari tingkat+jurusan+noKelas), `tingkat`, `jurusan`, `limitSiswa`,
  `deletedAt` (null jika aktif)

### 3. Guru (dengan foto, multipart/form-data)

- `GET /guru/all` (list tanpa foto), `GET /guru?idGuru={id}` (detail + foto)
- `POST /guru` multipart (data + file foto), `POST /guru/update` (idGuru + field berubah,
  foto opsional), `DELETE /guru/{id}`
- **Batas panjang field = lebar kolom** (berlaku juga di Siswa & Karyawan — pakai sebagai
  `maxLength` di form): NIK ≤ 16 digit, **NIP ≤ 20 digit (NIP PNS 18 diterima)**, NISN ≤ 16
  digit, telepon ≤ 15 digit, email ≤ 50, nama/tempat lahir/nama orang tua ≤ 75, jabatan
  guru ≤ 25 (karyawan ≤ 50), alamat ≤ 1000. Nomor = digit saja. Melebihi → **422** dengan
  pesan per field (sebelum 2026-10-25 → 500). `agama` harus salah satu: Islam, Budha,
  Kristen Protestan, Katolik, Hindu. Detail per field: README GuruService/SiswaService/
  KaryawanService.
  **Mapel & Kelas (2026-10-31):** `kode` mapel ≤ 50 & unik (huruf besar/kecil sama; kode
  mapel yang sudah dihapus tetap terpakai) → 422 *"Kode mapel sudah dipakai data lain."*;
  `namaPelajaran` ≤ 128, `keterangan` ≤ 255. Kelas: `noKelas` bilangan bulat 1–99; kelas
  aktif bernama sama (tingkat+jurusan+nomor) → **409** *"Kelas X MIPA 1 sudah ada."*.
- Foto upload: JPEG/PNG/JPG maks 2 MB, **360×480 s/d 6000×6000 px**.
  **WAJIB perkecil sebelum unggah.** Batas atas 6000 px itu nyata terlewati oleh
  HP kelas atas: iPhone 48 MP = 8064×6048, sebagian Android jauh di atas itu.
  Crop 3:4 saja TIDAK cukup — memotong 8064×6048 menghasilkan ±4536×6048, tetap
  di atas 6000 dan dibalas **422 "invalid image dimensions"**. Setelah crop,
  perkecil sisi terpanjang ke ±1600 px (server toh menyimpannya sebagai 360×480).
  Itu sekaligus menyelesaikan batas 2 MB tanpa menurunkan kualitas yang terlihat.
  Kalau berkas tetap terlalu besar, server membalas JSON biasa (tampilkan `resMsg`):
  > 2 MB → **422** "Ukuran berkas foto melebihi batas unggah server (maks 2 MB)";
  > 8 MB (seluruh request) → **413** "Ukuran permintaan melebihi batas server".
  (Sebelum 2026-10-24 keduanya keliru dibalas 500.)
  Batas atas ini ada untuk mencegah *decompression bomb*: berkas kecil tapi
  dimensinya raksasa akan menghabiskan memori server saat di-decode.
  Foto pada respons detail berupa string `data:image/webp;base64,...` — render dengan Coil.
- **Respons list**: `idGuru`, `namaLengkap`, `nip`, `jabatan`, `statusKepegawaian`, dan `email`
  **hanya untuk pengelola** — non-pengelola (Guru, Siswa, karyawan biasa) menerima `email`
  cuma di **barisnya sendiri** (2026-12-12; pakai itu untuk mengenali "guru saya"). Field
  `email` tidak dikirim sama sekali di baris lain → DTO wajib nullable.
- **Respons detail — bergantung role!** Hanya **pengelola** (SuperAdmin, Admin,
  **Administrator Sekolah**) menerima profil lengkap (tambah: `nik`, `telephone`,
  `jenisKelamin`, `tempatLahir`, `tanggalLahir`, `alamat`, `agama`,
  `statusPernikahan`, `tanggalMasuk`, `pendidikanTerakhir`, `jurusan`,
  `universitas`, `tahunLulus`, `nomorSKPengangkatan`, `nomorSertifikasi`,
  `pelatihan`, `foto`). Semua viewer lain — **Guru, Siswa, dan karyawan biasa** —
  menerima HANYA (tanpa `email` sejak 2026-12-12): `idGuru`, `namaLengkap`, `nip`, `jabatan`,
  `statusKepegawaian`, `pendidikanTerakhir`, `foto`. Buat SEMUA field DTO detail
  nullable; field yang disaring **tidak dikirim sama sekali**, dan DTO
  non-nullable akan melempar `MissingFieldException` (layar blank, bukan kosong).

### 4. Siswa (dengan foto, multipart/form-data)

- `GET /siswa/all` (list) dan `GET /siswa?idSiswa={id}` (detail) — **akses:
  SuperAdmin, Admin, Administrator Sekolah, Guru, Siswa; karyawan biasa 403**.
  `POST /siswa`, `POST /siswa/update`, `DELETE /siswa/{id}` (pengelola saja).
- `GET /siswa/saya` (**role Siswa saja**) — profil diri sendiri, bentuk sama
  dengan detail `GET /siswa?idSiswa=` (termasuk `foto` base64). `idSiswa`
  diresolve dari email token. Inilah satu-satunya cara siswa mengambil fotonya
  sendiri; `GET /siswa/all` tidak memuat foto dan `GET /user` tidak memuat data
  domain siswa.
- Field tambah siswa (multipart): email, nisn, namaLengkap, telephone,
  jenisKelamin (Laki-Laki|Perempuan), tempatLahir, tanggalLahir (YYYY-MM-DD),
  tanggalMasuk, alamat, namaIbu, foto (wajib); opsional: agama, namaAyah,
  pekerjaanAyah, pekerjaanIbu, noTelpAyah, noTelpIbu, namaWali, hubunganWali, noTelpWali.
- **Respons list**: `idSiswa`, `namaLengkap`, `nisn`, `jenisKelamin`, `tempatLahir`,
  `tanggalLahir`, `tanggalMasuk`, `status`
- **Respons detail** (menambah): `email`, `telephone`, `alamat`, `agama`,
  `namaAyah`, `namaIbu`, `pekerjaanAyah`, `pekerjaanIbu`, `noTelpAyah`, `noTelpIbu`,
  `namaWali`, `hubunganWali`, `noTelpWali`, `foto`
- **Pencarian juga dibatasi untuk viewer Siswa**: `?search=` hanya mencocokkan
  **nama**, tidak NISN (kalau NISN ikut jadi kunci cari, jumlah hasil membocorkan
  NISN itu sendiri). Pada layar direktori siswa untuk role Siswa pakai placeholder
  "Cari nama siswa"; untuk pengelola & guru boleh "Cari nama atau NISN".
- **Untuk viewer role Siswa keduanya disaring** menjadi info publik:
  list → `idSiswa`, `namaLengkap`, `jenisKelamin`, `status`;
  detail → keempat itu + `foto`. Meta paginasi list tidak berubah.
  Pengecualian: `GET /siswa/saya` **tidak** disaring (profil diri sendiri).

### 4b. Karyawan (dengan foto, multipart/form-data)

- `GET /karyawan/all` (list), `GET /karyawan?idKaryawan={id}` (detail),
  `POST /karyawan` multipart, `POST /karyawan/update` (idKaryawan + field berubah),
  `DELETE /karyawan/{id}`
- Field tambah (multipart): email, nip, namaLengkap, jabatan (wajib); opsional:
  statusKepegawaian, jenisKelamin (Laki-Laki|Perempuan), noTelp, alamat, foto.
- **Respons list**: `idKaryawan`, `namaLengkap`, `nip`, `jabatan`, `statusKepegawaian`, dan
  `email` dengan aturan yang sama seperti Guru (pengelola, atau baris milik sendiri)
  (+ `isAdminSekolah`; + `kartuStatus` **hanya untuk pengelola** — Guru & karyawan biasa
  menerima field publik saja sejak 2026-10-31). `GET /karyawan/all` & `/karyawan/nama`:
  Siswa **403** (dulu terbuka) — perlakukan sebagai "tak berhak → kosong".
- **Respons detail — bergantung role!** Hanya **pengelola** (SuperAdmin, Admin,
  **Administrator Sekolah**) menerima profil lengkap (tambah: `jenisKelamin`,
  `noTelp`, `alamat`, `kartuUid`, `kartuStatus`, `foto`). **Guru dan karyawan
  biasa** hanya menerima field publik: `idKaryawan`, `namaLengkap`, `nip`,
  `jabatan`, `isAdminSekolah`, `statusKepegawaian`, `foto`.
  Role **Siswa** mendapat **403** (modul Karyawan memang tidak ada di menu siswa).
  Buat field DTO detail nullable.
- Membuat karyawan otomatis membuat akun user role Karyawan (`mustChangePassword=true`),
  sama seperti Guru/Siswa.
- **Password awal akun otomatis (Guru/Siswa/Karyawan, sejak 2026-11-01)**: respons 201
  `POST /guru`, `POST /siswa`, `POST /karyawan` membawa `data.passwordAwal` (10 karakter
  acak, tanpa huruf/angka yang mirip). **Tampilkan SEKALI** setelah simpan — dialog berisi
  email + password awal + tombol Salin, dengan peringatan "catat/serahkan sekarang, tidak
  bisa dilihat lagi". JANGAN simpan ke cache/DataStore/log/crash report. Server tak bisa
  menampilkannya ulang; hilang/lupa → admin memakai Reset Password (`POST /users/{id}/password`).
  Dulu password awal = email (bisa diambil alih siapa pun yang tahu emailnya).

### 5. Akademik (prefix `/akademik`)

- **`dipulihkan` (boolean) di respons CREATE** (`POST /register|guru|siswa|karyawan`):
  email milik akun/record yang sudah **dihapus** akan **dipulihkan**, bukan ditolak.
  Kalau `true`, `id` yang dikembalikan adalah **id LAMA** dan riwayat akademiknya
  ikut hidup kembali — tampilkan konfirmasi berbeda, jangan diam saja. Email milik
  akun **aktif** tetap 422; `nip`/`nisn` milik record lain juga tetap 422.
- **`GET {modul}/nama`** (siswa, guru, karyawan, mapel, class) — hanya id + nama,
  **tanpa batas halaman**, dan **termasuk entitas yang sudah dihapus**. Inilah
  sumber yang benar untuk `MasterDataCache`: `/all` dibatasi `per_page<=200`
  sehingga sekolah besar terpotong dan sisanya tampil `#id`. `?ids=1,2,3` menyaring.
  **Bukan pengganti `/all` untuk dropdown** — memuat entitas non-aktif.
- **Mode foto pada daftar**: `GET siswa|guru|karyawan/all?foto=1` menyertakan `foto`
  berupa **URL** (`/api/siswa/foto/1?v=a1b2c3d4`; `v` berubah saat foto diganti, jadi pakai
  URL-nya apa adanya sebagai kunci cache Coil), bukan Base64. `per_page` 1–**25** (default 5)
  di mode ini; tanpa `foto=1` batasnya 200 dan field `foto` tidak ada.
  `foto: null` = tak ada foto **atau berkasnya hilang di server** (2026-10-25) → langsung
  tampilkan inisial; URL yang dikirim selalu bisa dibuka. Tetap tangani 404 dengan inisial
  sebagai jaring pengaman (berkas bisa terhapus di antara daftar dimuat dan foto diminta).
  URL-nya endpoint **ber-autentikasi** — kirim header `Authorization` (Coil:
  `httpHeaders`), tanpa itu **401**. Foto ada di disk private, jadi tidak ada URL publik.
- **Nama relasi sudah disertakan** di `akademik/kelas/{id}/siswa`, `siswa/{id}/kelas`,
  `guru/{id}/mapel`, `mapel/{id}/guru`, `kelas/{id}/pengampu`, seluruh `jadwal/*`,
  dan semua varian `/riwayat`: `namaLengkap`/`namaGuru`/`namaMapel`/`namaKelas`.
  Diambil dengan `withTrashed` sehingga entitas non-aktif ikut ter-resolve. Untuk
  layar-layar itu, **berhenti** me-resolve dari cache. Bila service nama bermasalah
  barisnya tetap datang TANPA field nama — sediakan fallback `#id`.
- **Paginasi (berlaku di SEMUA endpoint berpaginasi)**: `per_page` maksimum
  **200**, minimum 1, harus numerik. Di luar itu **422** — bukan diam-diam
  dipaksa ke batas. Berlaku di `/users`, `/siswa/all`, `/guru/all`,
  `/karyawan/all`, `/class/all`, `/mapel/all`, dan keempat `/riwayat`.
  Untuk mencari satu baris tertentu pakai `?search=` atau `?role=`, jangan
  `per_page` besar lalu menyaring di klien.
- **Semester**: `GET /akademik/semester/aktif`, `GET /akademik/semester/riwayat`,
  `POST /akademik/semester/aktif` (tahun_ajaran "YYYY/YYYY", semester 1|2, tanggal_mulai,
  tanggal_selesai?). Semester baru → 201; semester lama dihidupkan lagi di baris yang sama
  → **200** (2026-12-13), jadi riwayat tak lagi berulang. `tanggal_selesai` tidak dikirim =
  tanggal tersimpan dipertahankan; `null` = dikosongkan.
  Respons: `idSemesterAktif`, `tahunAjaran`, `semester`, `tanggalMulai`,
  `tanggalSelesai`, `isAktif`. Ambil semester aktif sekali saat app start dan
  pakai sebagai default `tahun_ajaran`/`semester` di semua layar akademik.
- **Pembagian kelas**: `POST /akademik/kelas/assign` (siswa_id, kelas_id, tahun_ajaran,
  semester), `PATCH /akademik/kelas/assign/{id}` (kelas_id tujuan),
  `DELETE /akademik/kelas/assign/{id}`,
  `GET /akademik/kelas/{id}/siswa`, `GET /akademik/siswa/{id}/kelas` (keduanya
  pengelola/Guru/Siswa saja — karyawan biasa **403**, sama dengan `siswa/all`),
  `GET /akademik/siswa/belum-terdaftar`, plus varian `/riwayat` (SuperAdmin/Admin/Adm. Sekolah; menerima `page` & `per_page` opsional — tanpa keduanya balasannya array datar seperti biasa, dengan salah satunya berubah jadi envelope paginasi seperti `/guru/all`, default `per_page`=25, maks 200).
  Respons: `idSiswaKelas`, `siswaId`, `kelasId`, `tahunAjaran`, `semester`
  (+`deletedAt` di varian riwayat).
- **Pengampu mapel**: `POST /akademik/pengampu` (guru_id, mapel_id, kelas_id,
  tahun_ajaran, semester), `PATCH /akademik/pengampu/{id}` (guru_id pengganti),
  `DELETE /akademik/pengampu/{id}` (masih punya nilai → **409** + `data.jumlahNilai`, dulu
  202 dan nilainya yatim; untuk ganti pengajar pakai PATCH — nilai tetap),
  `GET /akademik/kelas/{id}/pengampu`, `GET /akademik/guru/{id}/mapel`,
  `GET /akademik/mapel/{id}/guru`, plus varian `/riwayat` (SuperAdmin/Admin/Adm. Sekolah; menerima `page` & `per_page` opsional — tanpa keduanya balasannya array datar seperti biasa, dengan salah satunya berubah jadi envelope paginasi seperti `/guru/all`, default `per_page`=25, maks 200).
  Respons: `idPengampuMapel`, `guruId`, `mapelId`, `kelasId`, `tahunAjaran`, `semester`.
- **Periode khusus** (Ramadan/ujian/libur/kegiatan) — rentang tanggal yang
  mengubah aturan sementara lalu otomatis kembali normal:
  `GET /akademik/periode` (filter tahun_ajaran/semester/jenis),
  `GET /akademik/periode/aktif?tanggal=` (periode yang berlaku; **rentang
  terpendek menang** — libur 1 hari mengalahkan Ramadan),
  `POST /akademik/periode` (nama, tahun_ajaran, semester, jenis
  `ramadan|ujian|libur|khusus`, berlaku_dari, berlaku_sampai, kbm_normal?,
  keterangan?), `PATCH|DELETE /akademik/periode/{id}` (SuperAdmin/Admin).
  Respons: `idPeriode`, `nama`, `tahunAjaran`, `semester`, `jenis`,
  `berlakuDari`, `berlakuSampai`, `kbmNormal`, `keterangan`.
  **`kbmNormal:false`** (ujian/libur) → endpoint absensi pelajaran mengembalikan
  `data: []` + pesan periode; tampilkan sebagai empty state, bukan error.
- **Acara / agenda sekolah** (kalender bulanan) — TERPISAH dari periode: periode
  mengubah aturan KBM, acara hanya agenda yang ditampilkan.
  `GET /akademik/acara?dari=&sampai=` (**semua role**, read-only),
  `POST|PATCH|DELETE /akademik/acara[/{id}]` (pengelola + **Petugas Acara**).
  Respons: `idAcara`, `judul`, `kategori` (libur|ujian|kegiatan|rapat|upacara|lainnya),
  `tanggalMulai`, `tanggalSelesai`, `seharian`, `jamMulai`, `jamSelesai`, `lokasi`,
  `keterangan`. Body snake_case, PATCH parsial.
  - **Query BERSINGGUNGAN, bukan termuat**: acara 28 Jan–3 Feb muncul di query
    Januari DAN Februari. De-duplikasi pakai `idAcara` bila menggabungkan bulan.
  - Rentang kosong → `data: []`, **bukan 404**.
  - `seharian=true` memaksa jam jadi `null`; `seharian=false` mewajibkan jam.
  - **Anti-bentrok**: 422 bila bersinggungan dengan periode `jenis=ujian`; detail
    periode penghalang ada di `data.bentrok` — pakai untuk menandai rentang
    terlarang di date-picker, jangan hanya menampilkan pesan.

- **Pengaturan absensi**: `GET /akademik/pengaturan-absensi/efektif?tanggal=`
  (semua role — aturan yang benar-benar berlaku; `sumber` =
  `periode|default_semester|default_sistem`, isi `pengaturan{jamMasukSekolah,
  batasTerlambatSiswa, jamMasukPegawai, batasTerlambatPegawai,
  durasiPinWindowMenit}`); `GET|POST /akademik/pengaturan-absensi`,
  `PATCH|DELETE /akademik/pengaturan-absensi/{id}` (SuperAdmin/Admin —
  `periode_id` null = default semester, terisi = override periode; 409 bila
  kombinasi sudah ada).
- **Jam pelajaran**: `GET /akademik/jam?tanggal=` → **set jam EFEKTIF** pada
  tanggal itu (sudah ikut periode + hari) — respons `{tanggal, hari, periode,
  jam:[...]}`. `GET /akademik/jam` (list mentah, filter `periode_id`/`hari`),
  `POST /akademik/jam` (ke 1–10, jam_mulai/jam_selesai "HH:MM", `periode_id?`,
  `hari?`), `PATCH|DELETE /akademik/jam/{id}`.
  Respons: `idJam`, `periodeId`, `hari`, `ke`, `jamMulai`, `jamSelesai`.
  - `periode_id` null = set normal; `hari` null = semua hari (baris ber-`hari`
    spesifik **menang**, mis. Jumat lebih pendek).
  - `DELETE /akademik/jam/{id}` → **409** hanya bila slot itu masih dipakai jadwal
    **aktif**; hapus jadwalnya dulu, lalu jamnya bisa dihapus (202). Jadwal yang sudah
    dihapus tidak menahan (sejak 2026-12-19). Riwayat jadwal tetap memuat
    `keMulai`/`keSelesai` walau jamnya kemudian dihapus.
  - **Jangan cache jam lintas tanggal** — jam bisa berbeda per tanggal (Ramadan)
    dan per hari (Jumat). Untuk menampilkan jadwal hari tertentu, ambil jam
    efektif tanggal itu; `pukul` di respons absensi pelajaran sudah ter-resolve.
- **Jadwal**: `POST /akademik/jadwal` (pengampu_mapel_id, hari Senin–Jumat,
  jam_mulai_id, jam_selesai_id, ruangan?, catatan? — server menolak 409 jika
  bentrok kelas/guru). Jam selesai **inklusif**: `jam_selesai` = `jam_mulai` sah
  (1 JP, mis. BK/Mulok); hanya jam selesai *sebelum* jam mulai yang 422.
  `PATCH|DELETE /akademik/jadwal/{id}`,
  `GET /akademik/jadwal/kelas/{id}`, `/jadwal/guru/{id}`, `/jadwal/siswa/{id}` (pengelola;
  **Siswa hanya id miliknya**, Guru & karyawan biasa 403 — 2026-12-12),
  `/jadwal/pengampu/{id}`, plus varian `/riwayat` (SuperAdmin/Admin).
  Respons: `idJadwal`, `pengampuMapelId`, `guruId`, `mapelId`, `kelasId`,
  `tahunAjaran`, `semester`, `hari`, `jamMulaiId`, `jamSelesaiId`, `keMulai`,
  `keSelesai`, `pukul` (string siap tampil, contoh `"07:00:00 - 08:30:00"`),
  `ruangan`, `catatan`.
  - **`pukul` mengikuti tanggal**: semua GET jadwal menerima query `tanggal`
    (default hari ini WIB). `pukul` di-resolve dari periode + hari — saat
    Ramadan otomatis jam Ramadan, hari Jumat otomatis jam Jumat. Untuk layar
    jadwal mingguan, kirim `tanggal` sesuai minggu yang ditampilkan.
  - Kalau slot **ditiadakan** pada periode itu (mis. Ramadan hanya sampai ke-6),
    field `pukul` **tidak ada** di respons → tampilkan sebagai "tidak ada
    pelajaran", bukan crash. Identitas slot tetap di `keMulai`/`keSelesai`.
- **Pengaturan nilai** (SuperAdmin/Admin saja, termasuk GET):
  `GET|POST /akademik/pengaturan-nilai`, `PATCH /akademik/pengaturan-nilai/{id}`
  (bobot_harian + bobot_uts + bobot_uas = 100).
  Respons: `idPengaturan`, `tahunAjaran`, `semester`, `bobotHarian`, `bobotUts`, `bobotUas`,
  + `nilaiDihitungUlang` (POST/PATCH, 2026-11-01): bobot baru **menghitung ulang** nilai akhir
  SEMUA nilai semester itu (dulu hanya nilai yang diinput sesudahnya) — muat ulang daftar
  nilai/raport/ranking setelah menyimpan bobot.
- **Nilai**: `POST /akademik/nilai` (siswa_kelas_id, pengampu_mapel_id,
  **nilai_harian_1..nilai_harian_5**?, nilai_uts?, nilai_uas? — masing-masing 0–100;
  nilai_akhir dihitung otomatis server), `PATCH|DELETE /akademik/nilai/{id}`,
  `GET /akademik/nilai/pengampu/{id}`, `/nilai/kelas/{id}`, `/nilai/siswa/{id}`,
  `/nilai/saya` (khusus Siswa). `nilai/pengampu`, `nilai/kelas`, dan `ranking/kelas`
  hanya memuat **anggota aktif** kelas itu — siswa yang sudah pindah/dikeluarkan tidak
  lagi muncul di Daftar Nilai & ranking kelas lamanya, tapi nilainya tetap ada di
  `nilai/siswa`, `nilai/saya`, dan raport siswa itu. Tak perlu penyaringan di app.
  **Akses baca nilai: SuperAdmin, Admin, Administrator Sekolah, Guru (sesuai
  lingkup wali/pengampu). Karyawan biasa → 403** — sembunyikan seluruh modul Nilai
  untuk akun itu.
  Query `tahun_ajaran`/`semester` di GET nilai bersifat OPSIONAL (filter).
  Respons: `idNilai`, `siswaKelasId`, `pengampuMapelId`, `nilaiHarian`,
  `ulanganHarian`, `jumlahUlangan`, `nilaiUts`, `nilaiUas`, `nilaiAkhir`
  (null sampai ketiga komponen terisi).
  - **Ulangan harian maksimal 5 per semester.** Layar input nilai menyediakan
    **5 kotak** ulangan harian; yang belum berlangsung dibiarkan **kosong (null)**.
  - Slot kosong **TIDAK ikut dihitung**: 3 ulangan terisi → rata-rata dibagi 3.
    Jangan mengirim `0` untuk ulangan yang belum ada — itu akan menurunkan
    rata-rata siswa secara keliru.
  - `nilaiHarian` pada respons adalah **rata-rata slot terisi** (dihitung server,
    read-only); `ulanganHarian` array 5 nilai (`null` = belum ada);
    `jumlahUlangan` = banyaknya slot terisi. Tampilkan mis. "Rata-rata harian 80
    (3 ulangan)".
  - **PATCH parsial**: hanya slot yang dikirim yang berubah. Untuk MENGHAPUS satu
    ulangan, kirim `"nilai_harian_2": null` secara eksplisit — jangan hanya
    menghilangkan field-nya.
  - `nilai_harian` tunggal masih diterima server sebagai alias slot 1 (kompatibilitas
    klien lama) — **jangan dipakai** di kode baru.
- **Raport & ranking**: `GET /akademik/raport/siswa/{id}`, `/raport/kelas/{id}`,
  `/raport/saya`, `GET /akademik/nilai/ranking/kelas/{id}`, `/nilai/ranking/saya`.
  Query `tahun_ajaran` dan `semester` **WAJIB** di semua endpoint raport/ranking
  (422 jika kosong) — isi otomatis dari semester aktif.
  **Akses sama dengan Nilai: karyawan biasa → 403.**
- **Laporan peringkat SE-ANGKATAN** (layar khusus **SuperAdmin/Admin**):
  `GET /akademik/nilai/ranking/angkatan?tingkat=3&jurusan=MIPA&tahun_ajaran=..&semester=..&detail=0|1`
  - `tingkat` **wajib** (1=X, 2=XI, 3=XII); `jurusan` opsional (kosong = gabungan
    se-tingkat); periode opsional (default semester aktif); `detail=1` menambah
    array `nilai` per siswa untuk cetak laporan lengkap.
  - Respons: `{ tingkat, jurusan, tahunAjaran, semester, rataRataAngkatan,
    totalSiswa, ranking: [{ peringkat, siswaId, namaLengkap, nisn, kelas,
    rataRata, predikat, jumlahMapel, belumDinilai, nilai?: [{pengampuMapelId,
    mapelId, nilaiAkhir, dinilai, predikat}] }] }`
  - **Perilaku yang harus ditampilkan apa adanya, jangan "diperbaiki" di klien:**
    mapel yang belum dinilai dihitung **0** (lihat `belumDinilai`/`jumlahMapel` —
    tampilkan sebagai peringatan bahwa nilai belum lengkap); siswa non-aktif sudah
    dibuang server; **peringkat bisa kembar dan melompat** (mis. 1, 2, 2, 4, 5) —
    jangan pakai indeks baris sebagai nomor peringkat.
  - Predikat: A ≥90, B ≥80, C ≥70, D ≥60, E <60.
  - Daftar kelas satu angkatan untuk dropdown: `GET /class/all?tingkat=3&jurusan=MIPA`.
  - **Unduh laporan**: `GET /akademik/nilai/ranking/angkatan/export?...&format=csv|pdf`
    (parameter lain sama). Respons berupa **berkas**, bukan JSON —
    `Content-Disposition: attachment` dengan nama otomatis. Di Android: simpan
    lewat MediaStore/SAF, jangan di-parse sebagai JSON. Format lain → 422.
    Sel CSV yang diawali `=`, `+`, `-`, `@` (atau tab/CR) diberi awalan `'` oleh server —
    mencegah nama berisi rumus dijalankan Excel/Sheets (2026-10-31).
  - Respons raport siswa: `{ siswaId, tahunAjaran, semester, bobot: {bobotHarian,
    bobotUts, bobotUas}, nilai: [{idNilai, pengampuMapelId, guruId, mapelId,
    nilaiHarian, ulanganHarian, nilaiUts, nilaiUas, nilaiAkhir}], rataRata }`
  - Respons raport kelas: `{ kelasId, tahunAjaran, semester, bobot,
    siswa: [{siswaId, siswaKelasId, nilai: [...], rataRata}] }`
  - Respons ranking kelas: `{ kelasId, tahunAjaran, semester, totalSiswa,
    ranking: [{peringkat, siswaId, rataRata}] }` — rata-rata sama = **peringkat sama**, berikutnya
    melompat (aturan yang sama dengan laporan se-angkatan)
  - Respons `ranking/saya`: `{ kelasId, tahunAjaran, semester, totalSiswa,
    peringkat, rataRata }` (posisi diri sendiri saja, tanpa daftar siswa lain)

**PENTING — respons akademik hanya berisi ID relasi** (`guruId`, `mapelId`,
`kelasId`, `siswaId`), TIDAK ada nama guru/mapel/siswa ter-embed. App wajib
me-resolve nama dengan mengambil master data (`/guru/all`, `/mapel/all`,
`/class/all`, `/siswa/all` per kelas) lalu join di repository layer — lihat
[Strategi Cache & Data Lokal](#strategi-cache--data-lokal). (Pengecualian:
absensi pelajaran & rekap kelas **sudah** menyertakan `namaLengkap` siswa, jadi
dua layar itu tidak perlu master data sama sekali.)

- **Wali kelas** (SuperAdmin/Admin): `POST /akademik/wali` (guru_id, kelas_id,
  tahun_ajaran, semester — satu wali per kelas/semester, 409 jika sudah ada),
  `PATCH /akademik/wali/{id}` (guru_id pengganti), `DELETE /akademik/wali/{id}`,
  `GET /akademik/kelas/{id}/wali`, `GET /akademik/guru/{id}/wali`.
  Respons: `idWaliKelas`, `guruId`, `kelasId`, `tahunAjaran`, `semester`.
  Wali kelas dipakai untuk enforcement persetujuan izin keluar (lihat modul Absensi).

### 6. Absensi

Modul absensi kartu/QR untuk siswa (gerbang) dan pegawai (guru/karyawan, kantor),
absensi per pelajaran oleh guru, PIN saat lupa kartu, izin keluar/pulang awal,
dan rekap. **Waktu & ambang terlambat dihitung WIB (Asia/Jakarta) oleh server.**

**6a. Kartu absensi** (SuperAdmin/Admin) — Bearer:
- `POST /siswa/kartu/terbitkan` (`{idSiswa}`), `POST /siswa/kartu/blokir`
  (`{idSiswa, status:"hilang"|"blokir"}`); guru & karyawan serupa via
  `/guru/kartu/*` (`idGuru`) dan `/karyawan/kartu/*` (`idKaryawan`).
  Respons terbitkan: `idSiswa`, `kartuUid` (opaque, prefix SIS-/GUR-/KAR-),
  `kartuStatus`, `kartuDiterbitkanAt`. Terbit-ulang menimpa UID lama.
  **Detail** `guru?idGuru=`, `siswa?idSiswa=`, `karyawan?idKaryawan=` kini SERAGAM memakai
  `kartuUid`/`kartuStatus`/`kartuDiterbitkanAt` (2026-10-31; guru & siswa dulu snake_case
  `kartu_uid`/…). Body request scan tetap `kartu_uid` (request = snake_case).
- `GET /kartu/qr?data=<kartuUid>` → **image/svg+xml** (BUKAN JSON) — untuk dicetak
  ke kartu fisik. Render SVG (mis. tampilkan via WebView/`AndroidSvg`/Coil-SVG).

**6b. Mode Terminal (scan di gerbang/kantor)** — autentikasi **terminal**, bukan
Bearer. Kirim header `X-Terminal-Id` + `X-Terminal-Token` (disimpan aman di
perangkat terminal, di-set sekali saat setup kiosk). Body pakai snake_case.
- `POST /absensi/scan` (`{kartu_uid, lat?, lng?}`) — pindai QR kartu lalu kirim
  `kartu_uid`. `lat`/`lng` HANYA untuk terminal mode demo (geofence); mode
  produksi memakai allowlist IP LAN. Respons sukses: `idAbsensi`, `subjek`
  (siswa|guru|karyawan), `siswaId`/`subjekId`, `tanggal`, `jamMasuk`, `status`
  (`hadir`|`terlambat`), `metode`, `sudahAbsen` (true bila sudah absen hari ini).
- `POST /absensi/pin/absen` (`{subjek_tipe:"guru"|"karyawan", nip, pin, lat?, lng?}`)
  — absen pegawai saat lupa kartu; hanya berhasil jika ada jendela PIN aktif.
- **Kode status terminal**: `401` tanpa/`X-Terminal-*` salah, `403` di luar
  geofence (demo) atau di luar LAN (produksi) atau kartu tidak aktif,
  `404` kartu tidak dikenali. Tampilkan pesan `resMsg` di layar terminal.

**6c. Absensi per pelajaran** (Guru) — Bearer; server resolve guru dari akun:
- `GET /akademik/absensi/pelajaran/sekarang` → jadwal yang sedang berlangsung +
  daftar siswa: `{jadwalId, mapelId, kelasId, hari, pukul, tahunAjaran, semester,
  tanggal, siswa:[{siswaId, namaLengkap, status|null, keterangan|null}]}`;
  `data: []` jika tak ada jam pelajaran saat ini.
- `GET /akademik/absensi/pelajaran/{jadwal_id}/siswa?tanggal=` → sama untuk jadwal
  tertentu (guru hanya boleh jadwalnya sendiri, 403 jika bukan).
- `POST /akademik/absensi/pelajaran/tandai`
  (`{jadwal_id, tanggal?, absensi:[{siswa_id, status:"hadir"|"izin"|"sakit"|"alpa", keterangan?}]}`)
  → `{jadwalId, tanggal, tersimpan, dilewati:[siswa_id di luar kelas]}`.

**6d. Jendela PIN (lupa kartu)**:
- `POST /absensi/pin/atur` (`{pin}` 4-6 digit) — **Guru/Karyawan** atur PIN sendiri.
- `POST /absensi/pin/buka` (`{subjek_tipe, subjek_id, durasi_menit?}`) —
  **SuperAdmin/Admin** buka jendela (default 10 mnt, sekali pakai). Respons:
  `idPinWindow`, `subjekTipe`, `subjekId`, `berlakuSampai`, `durasiMenit`.
  `durasi_menit` di luar **1–60** → **422** (2026-10-31; dulu dipangkas diam-diam ke 60).

**6e. Izin keluar / pulang awal** — Bearer:
- `POST /akademik/absensi/keluar`
  (`{siswa_id, jenis:"pulang_awal"|"izin_kegiatan"|"lomba"|"pulang_sakit", keterangan?}`)
  — **SuperAdmin/Admin/Guru**. **Enforcement wali kelas:** jika penyetuju seorang
  Guru, ia HANYA boleh menyetujui siswa di kelas asuhannya → `403` jika bukan
  wali (atau kelas belum punya wali); Admin/SuperAdmin override. Respons:
  `idKeluar`, `siswaId`, `tanggal`, `jamKeluar`, `jenis`, `keterangan`,
  `disetujuiOleh`, `terminalId`.
- `GET /akademik/absensi/keluar?tanggal=&siswa_id=` — daftar izin keluar.
- `DELETE /akademik/absensi/keluar/{id}` (tanpa body; **sejak 2026-12-19**) — batalkan
  izin yang salah catat. **Admin/SuperAdmin**: izin siapa pun. **Guru**: hanya izin
  yang **ia setujui sendiri** (`disetujuiOleh` = id user-nya), selain itu `403`.
  Izin bertanggal **sebelum hari ini** (WIB) → `409` (catatan final). Sudah batal /
  tidak ada → `404`. Sukses → `202` "Izin keluar dibatalkan.", `data` kosong; izin
  itu hilang dari daftar (soft delete, pelakunya tercatat di audit). Tampilkan tombol
  Batal hanya pada izin hari ini/mendatang yang `disetujuiOleh`-nya = user login (Guru)
  atau semua izin tersebut (Admin); tetap tangani 403/409/404 dari `resMsg`.

**6f. Rekap absensi** (rentang default = awal bulan s/d hari ini WIB; override
`tanggal_dari`/`tanggal_sampai`):
- `GET /akademik/absensi/rekap/harian/kelas/{id}` (Admin/Adm. Sekolah/Guru wali; karyawan biasa 403) → per
  siswa `{siswaId, namaLengkap, hadir, terlambat, izin, sakit, alpa, total}`.
- `GET /akademik/absensi/rekap/harian/siswa/{id}` (karyawan biasa 403) → `{ringkasan:{...counts,total},
  detail:[{tanggal, jamMasuk, status, metode}]}`.
- `GET /akademik/absensi/rekap/harian/saya` (Siswa) — rekap harian sendiri.
- `GET /akademik/absensi/rekap/pelajaran/siswa/{id}` (karyawan biasa 403), `/pelajaran/saya` (Siswa).
- `GET /akademik/absensi/rekap/pegawai/{tipe}/{id}` (Admin; `tipe`=guru|karyawan).
- `GET /akademik/absensi/rekap/pegawai/saya` (**Guru/Karyawan**) — rekap absensi
  DIRI SENDIRI. Subjek diresolve dari email token (guru dulu, lalu karyawan), jadi
  klien **tidak perlu** tahu id domain-nya. Bentuk respons identik dengan
  `rekap/pegawai/{tipe}/{id}`: `{subjekTipe, subjekId, dari, sampai, ringkasan:
  {hadir,terlambat,izin,sakit,dinas_luar,alpa,total}, detail:[...]}` — pakai DTO
  yang sama. **404** kalau akun tidak terhubung ke record guru/karyawan.
  Pegawai tetap **403** untuk `rekap/pegawai/{tipe}/{id}` milik orang lain.

**6g. Enum & catatan DTO absensi (untuk menampilkan record):**
- `status` harian/pegawai: `hadir` | `terlambat` | `izin` | `sakit` | `alpa`
  (pegawai juga `dinas_luar`). `status` pelajaran: `hadir` | `izin` | `sakit` | `alpa`.
- `metode`: `scan` (kartu di terminal) | `pin` (lupa kartu) | `manual` (dicatat
  petugas) | **`turunan`** (ditandai OTOMATIS oleh sistem — auto-alpa). Tampilkan
  `alpa` bermetode `turunan` sebagai mis. "Alpa (otomatis)".
- **`jamMasuk` bisa `null`** — untuk `izin`/`sakit`/`alpa` (termasuk auto-alpa)
  tidak ada jam scan. JANGAN asumsikan selalu ada; tampilkan "-" bila null.
- **Auto-alpa** dijalankan backend terjadwal (bukan aksi app). App tidak pernah
  memicunya — hanya menampilkan hasilnya. Hari **libur** & akhir pekan tidak
  ditandai (tidak ada record) → di rekap, tanggal itu wajar kosong, bukan alpa.

## Konvensi data (penting)

- **Semua respons Gateway memakai envelope tetap** — buat satu generic wrapper
  `ApiResponse<T>` untuk ini:

  ```json
  {
    "resCode": 200,
    "resPhrase": "Ok",
    "resStatus": "success",   // "success" atau "fail"
    "resMsg": "Login berhasil.",
    "data": { ... }           // isi sebenarnya; bisa objek, array, atau []
  }
  ```

- **Error validasi (422)**: `resMsg` selalu berisi pesan error pertama —
  tampilkan `resMsg` sebagai error utama di form/snackbar. Sejak 2026-10-25 pesannya
  **Bahasa Indonesia** dengan nama field manusiawi di ketujuh service, mis. *"NISN sudah
  dipakai data lain."*, *"Nama lengkap maksimal 75 karakter."*, *"Tanggal lahir harus
  sesuai format TTTT-BB-HH (mis. 2010-12-31)."*. Pesan 401/404/405 Gateway juga
  Indonesia. `resPhrase` tetap frasa HTTP teknis berbahasa Inggris — **jangan
  ditampilkan** ke pengguna. Bentuk `data`-nya
  TIDAK konsisten antar modul (endpoint auth mengirim array string, endpoint
  master/akademik mengirim map field→array pesan) — jangan parsing `data` untuk
  error 422, cukup andalkan `resMsg`; buat field `data` di DTO error bertipe
  `JsonElement?`/dinamis agar tidak gagal deserialisasi.
- **Endpoint list (`/siswa/all`, `/guru/all`, dst.) menggunakan pagination
  gaya Laravel**: query param `page` dan `per_page` (default server = 5,
  kirim `per_page` yang lebih besar, mis. 20). Respons berisi field paginator
  (`current_page`, `last_page`, `total`, `data: [...]`). Implementasikan
  infinite scroll / load-more berdasarkan `current_page < last_page`.
- **Search**: endpoint list mendukung query param `search` (partial match,
  maks 100 karakter, bisa digabung `page`/`per_page`):
  `/guru/all?search=` (nama/NIP/jabatan; email hanya untuk pengelola), `/siswa/all?search=` (nama/NISN),
  `/mapel/all?search=` (kode/nama pelajaran), `/class/all?search=`
  (nama kelas/jurusan), `/users?search=` (nama/email, juga ada filter `role`).
  Buat search bar dengan debounce (~400ms) yang mengirim `search` sebagai query
  param dan me-reset pagination ke halaman 1.
- **Konvensi penamaan field (campuran — ikuti persis):**
  - REQUEST modul **akademik** (`/akademik/*`): snake_case
    (`siswa_id`, `tahun_ajaran`, `pengampu_mapel_id`, `bobot_harian`)
  - REQUEST modul **master** (guru/siswa/kelas/mapel): camelCase
    (`namaLengkap`, `limitSiswa`, `jenisKelamin`, `idGuru`, `namaPelajaran`)
  - REQUEST modul **auth/user**: snake_case
    (`device_name`, `current_password`, `new_password`, `confirm_password`)
  - RESPONSE: camelCase di semua modul (`idSiswa`, `namaLengkap`, `nilaiAkhir`,
    `tahunAjaran`). Pengecualian: `GET /akademik/siswa/belum-terdaftar` yang
    mengembalikan `tahun_ajaran`, `semester`, `total_siswa`, `total_terdaftar`,
    `total_belum`, `siswa: [...]`.
  - REQUEST modul **absensi** campuran: endpoint **kartu**
    (`/siswa|guru|karyawan/kartu/*`) camelCase (`idSiswa`, `status`); endpoint
    **scan/PIN** (`/absensi/*`) dan **absensi akademik** (`/akademik/absensi/*`)
    snake_case (`kartu_uid`, `subjek_tipe`, `siswa_id`, `jadwal_id`,
    `tanggal_dari`, `durasi_menit`). RESPONSE tetap camelCase.
- **Autentikasi terminal (Mode Terminal):** buat Ktor client / interceptor
  TERPISAH dari client Bearer user, yang menyisipkan header `X-Terminal-Id` +
  `X-Terminal-Token` (bukan Authorization). Token terminal disimpan terenkripsi
  (Keystore/EncryptedDataStore) dan di-set sekali saat provisioning kiosk —
  jangan campur dengan sesi login user.
- **Zona waktu:** semua waktu absensi (`jamMasuk`, `jamKeluar`, `tanggal`,
  `berlakuSampai`) sudah dalam WIB (Asia/Jakarta). Tampilkan apa adanya —
  JANGAN konversi zona waktu perangkat.
- **QR kartu:** `GET /kartu/qr` mengembalikan `image/svg+xml` (bukan envelope
  `ApiResponse`) — tangani sebagai respons biner/teks SVG terpisah.
- Update guru/siswa/kelas/mapel memakai `POST .../update` (bukan PUT/PATCH),
  kirim hanya field yang berubah; update akademik memakai `PATCH`.
- Detail guru/siswa/kelas/mapel memakai query param (`?idGuru=`), bukan path param;
  DELETE memakai path param (`/guru/{id}`).
- Login gagal = HTTP 400 (bukan 401) — jangan menganggap 400 sebagai sesi
  kedaluwarsa; hanya 401 yang memicu auto-logout.
- Kode status lain yang harus ditangani: **403** = role tidak berhak (tampilkan
  `resMsg`, jangan logout — KECUALI jika `data.mustChangePassword ==
  true`: arahkan ke layar Ganti Password wajib), **409** = konflik bisnis (jadwal
  bentrok, kelas penuh, siswa sudah terdaftar, slot jam / periode / wali sudah
  ada — tampilkan `resMsg` apa adanya), **422** = error validasi,
  **429** = rate limit, **503** = server dalam pemeliharaan (bukan sesi habis).
  - Semua `resMsg` galat berbahasa Indonesia (2026-10-25). 403 role:
    *"Anda tidak berhak mengakses fitur ini."*; 403 Petugas Acara: *"Akun Petugas
    Acara hanya dapat mengelola agenda sekolah."*; 503: *"Server sedang dalam
    pemeliharaan. Coba lagi nanti."*. `resPhrase` tetap frasa HTTP Inggris —
    jangan ditampilkan.
  - Catatan: duplikat **jam pelajaran** (`periode_id`+`hari`+`ke` sama) menjawab
    **409** (bukan 422) — samakan penanganannya dengan konflik lain.
- `POST /login`, `POST /refresh`, dan `POST /password` dibatasi 5 percobaan/menit
  → tangani 429 dengan pesan yang ramah (`resMsg` berisi instruksi tunggu).

## Strategi Cache & Data Lokal

**Prinsip pemilahan:** jangan pakai "seberapa sering berubah", tapi **"seberapa
buruk kalau datanya basi"**. Basi = nama salah tampil sebentar → boleh cache.
Basi = orang mengambil keputusan salah → jangan cache.

| Data | Simpan lokal? | Refresh kapan |
|------|---------------|---------------|
| Token, role, profil user | ✅ wajib (terenkripsi) | login + app start |
| Semester aktif | ✅ | app start (ganti ~2x/tahun) |
| Master data **id → nama** (guru/mapel/kelas/siswa) | ✅ | app start / TTL ~15 mnt / pull-to-refresh |
| Periode aktif + pengaturan absensi efektif | ✅ **di-key per tanggal** | app start & saat tanggal berganti |
| Jam efektif | ✅ **per (tanggal, hari)** | saat tanggal berubah |
| Struktur jadwal (mapel/kelas/hari/slot `ke`) | ✅ | app start / per semester |
| Foto profil | ✅ disk, key `id + updatedAt` | saat berubah |
| Terminal Id + Token (Mode Terminal) | ✅ permanen, terenkripsi | hanya saat provisioning ulang |
| **Absensi, nilai, rekap** | ❌ jangan jadikan sumber kebenaran | tiap layar dibuka |
| **Scan / tandai / PIN / izin keluar** (semua write) | ❌ | wajib online |

Alasan baris merah: kalau guru melihat daftar absensi yang basi, ia bisa menandai
ulang siswa yang sudah ditandai, atau mengira siswa belum hadir padahal sudah
scan. Itu keputusan salah, bukan sekadar tampilan salah.

**Alur agar panggilan Gateway minim.** Saat app start (splash) cukup 4 panggilan,
lalu hasilnya dipakai seharian:

```
GET /user                                   -> validasi token + role
GET /akademik/semester/aktif                -> default tahun_ajaran/semester
GET /akademik/periode/aktif                 -> badge Ramadan/ujian/libur
GET /akademik/pengaturan-absensi/efektif    -> jam masuk & ambang hari ini
```

Master data diambil **lazy** (saat pertama dibutuhkan) lalu dipakai ulang.
Layar transaksional selalu ambil segar.

**Aturan keras:**
- **Cache HANYA `id → nama`.** JANGAN simpan detail pribadi siswa (`alamat`,
  `noTelpAyah`/`noTelpIbu`, data wali, `tanggalLahir`) di penyimpanan lokal —
  itu data pribadi anak di bawah umur; kalau perangkat hilang, ikut bocor. Ambil
  detail lengkap hanya saat layar detail dibuka, jangan diendapkan.
- **Cache yang bergantung tanggal wajib di-key oleh tanggal** (jam efektif,
  periode, pengaturan). Saat tengah malam lewat / tanggal berubah, buang cache
  itu. Menampilkan jam Ramadan di hari biasa adalah bug.
- **Jangan bangun offline-first sync engine.** Server berada di LAN sekolah;
  kompleksitasnya tidak sepadan. Untuk aksi tulis: wajib online, tampilkan error
  yang jelas ("tidak ada koneksi ke server sekolah"), jangan antrekan diam-diam.

**Implementasi:** v1 cukup **in-memory per sesi** (map di repository, hidup
selama proses app). Naikkan ke DataStore/Room + TTL hanya kalau memang terasa
kurang — jangan mulai dari sana.

## Layar yang dibutuhkan

1. Splash (cek token tersimpan) → Login → (jika `mustChangePassword`)
   layar Ganti Password wajib → Dashboard
2. Home/Dashboard per role (menu grid sesuai hak akses, kartu semester aktif)
3. Daftar + detail + form (create/edit) untuk: Mapel, Kelas, Guru (dengan
   image picker + crop 3:4), Siswa (dengan image picker + crop 3:4),
   **Karyawan** (dengan image picker + crop 3:4)
4. Akademik: pembagian kelas (assign/pindah siswa), pengampu mapel,
   **wali kelas** (tetapkan/ganti wali per kelas — Admin),
   **periode khusus** (Ramadan/pekan ujian/libur — Admin: kalender rentang
   tanggal + set jam periode + ambang absensi periode),
   kelola jam pelajaran (set normal + per hari + per periode),
   kelola jadwal (tampilan jadwal mingguan per kelas/guru — jam mengikuti
   tanggal yang dipilih)
5. Nilai: input nilai per kelas+mapel (khusus Guru/Admin, tabel siswa dengan
   kolom harian/UTS/UAS), pengaturan bobot nilai (Admin)
6. Raport & ranking (tabel per kelas; untuk Siswa tampilkan raport & ranking diri sendiri)
7. **Absensi:**
   - **Kelola kartu** (Admin): terbitkan/blokir/terbit-ulang kartu siswa/guru/
     karyawan, tampilkan & cetak/bagikan QR (render SVG dari `/kartu/qr`)
   - **Mode Terminal / Kiosk** (perangkat sekolah): layar scan QR kamera →
     `POST /absensi/scan`, umpan balik besar & jelas (hijau hadir / kuning
     terlambat / merah ditolak); tombol "Lupa kartu" → input NIP+PIN
     (`/absensi/pin/absen`); provisioning: input Terminal Id + Token sekali;
     mode demo mengirim lat/lng (izin lokasi)
   - **Absensi pelajaran** (Guru): layar "Jam sekarang" — auto-load daftar siswa
     kelas yang sedang diajar, ceklis status (hadir/izin/sakit/alpa) lalu submit
     (`/pelajaran/tandai`); bisa pilih jadwal lain
   - **Jendela PIN** (Admin): pilih pegawai → buka jendela; **Atur PIN** (Guru/
     Karyawan di menu profil)
   - **Izin keluar / pulang awal** (Guru wali / Admin): pilih siswa + jenis +
     keterangan → simpan; daftar izin keluar hari ini, dengan tombol **Batal**
     (`DELETE .../keluar/{id}`, sejak 2026-12-19)
   - **Rekap absensi**: harian per kelas & per siswa, pelajaran, pegawai (Admin/
     Guru/Karyawan); Siswa & pegawai melihat **"Absensi Saya"** (`/rekap/*/saya`)
8. Profil & Pengaturan: data diri (+ nomor kartu & tombol Atur PIN untuk pegawai),
   ganti password, pilihan tema (Terang / Gelap / Ikuti Sistem), logout, dan
   "Keluar dari semua perangkat" (`POST /logout-all`, dengan dialog konfirmasi)
9. Manajemen user (Admin/SuperAdmin): list, register akun, reset password, hapus akun

## Desain UI/UX

Gaya visual: modern-edukatif, bersih, dan ramah — mengacu pada kualitas desain
Google "Now in Android". Ikuti panduan Material 3 (m3.material.io).

- **Warna**: seed color biru kepercayaan (contoh `#1565C0`) atau teal edukasi
  (contoh `#00695C`) — turunkan seluruh skema warna Material 3 dari seed ini
  (light & dark). Gunakan warna semantik: hijau = nilai tuntas/aktif,
  kuning = perlu perhatian, merah = di bawah KKM/error.
- **Bentuk & elevasi**: kartu rounded 12–16dp, elevasi rendah (tonal, bukan
  bayangan tebal), spacing konsisten grid 8dp.
- **Tipografi**: hierarki jelas (headlineSmall untuk judul layar, titleMedium
  untuk kartu, bodyMedium untuk isi); angka nilai/ranking ditonjolkan dengan
  displaySmall.
- **Dashboard**: sapaan + nama & role user, kartu semester aktif di atas,
  grid menu 2 kolom dengan ikon berwarna lembut (tonal container), ringkasan
  cepat sesuai role (Guru: jadwal mengajar hari ini; Siswa: jadwal hari ini +
  rata-rata nilai terakhir).
  - **Info hari ini (semua role):** panggil `GET /akademik/periode/aktif` dan
    `GET /akademik/pengaturan-absensi/efektif` saat start. Bila ada periode aktif,
    tampilkan **badge** (mis. "Ramadan — jam disesuaikan", "Pekan Ujian — KBM
    normal libur", "Libur"); tampilkan jam masuk & ambang terlambat efektif hari
    ini dari `/efektif`. Jadwal "hari ini" di dashboard harus memakai jam efektif
    (kirim `tanggal` hari ini) agar ikut Ramadan/hari Jumat.
- **Navigasi**: bottom navigation maksimal 4–5 item sesuai role
  (mis. Beranda, Akademik, Nilai, Profil); di layar lebar berubah jadi
  navigation rail (sudah diatur di bagian responsif).
- **List** (siswa/guru/mapel/kelas): item dengan avatar/inisial, judul +
  teks pendukung, search bar menempel di atas + filter chips (mis. status,
  jenis kelamin); FAB untuk tambah data (hanya role yang berhak).
- **Jadwal pelajaran**: tab per hari (Senin–Jumat) dengan tampilan timeline
  vertikal per jam; setiap sesi berupa kartu berwarna berisi mapel, guru,
  ruangan, dan jam; hari ini ter-highlight.
- **Input nilai**: tabel siswa dengan kolom Harian/UTS/UAS yang bisa diedit
  inline per baris, indikator tersimpan, dan validasi 0–100 langsung di field.
- **Raport & ranking**: kartu ringkasan (rata-rata, peringkat, total siswa)
  di atas, diikuti tabel nilai per mapel; ranking memakai list bernomor dengan
  highlight 3 besar.
- **Foto profil**: avatar bulat di list, foto 3:4 rounded di halaman detail
  dengan placeholder inisial saat kosong/loading.
- **State**: skeleton/shimmer saat loading, empty state dengan ilustrasi
  sederhana + call-to-action, error state dengan tombol coba lagi; konfirmasi
  destructive (hapus) selalu pakai dialog; snackbar untuk feedback sukses.

## Keamanan

- Simpan access token secara terenkripsi: EncryptedSharedPreferences atau
  DataStore yang dienkripsi dengan kunci dari Android Keystore — JANGAN
  simpan token dalam plain text.
- Semua komunikasi wajib HTTPS. Trust-all/bypass sertifikat hanya boleh ada
  di build debug (untuk sertifikat mkcert lokal) — build release wajib
  validasi sertifikat normal, siapkan juga opsi certificate pinning via
  Network Security Config.
- `android:allowBackup="false"` dan `android:usesCleartextTraffic="false"`
  di manifest.
- Jangan tulis token, password, atau data siswa ke Log/logcat.
- Aktifkan R8/ProGuard (minify + obfuscation) di build release.
- Tidak ada secret apapun yang ditanam di APK (HMAC antar-service murni
  urusan backend, bukan klien).
- Ingat: menyembunyikan menu berdasarkan role hanyalah UX — otorisasi
  sesungguhnya tetap divalidasi server. App harus menangani 403 dengan
  pesan "tidak berhak" secara anggun, bukan crash.
- Logout harus memanggil `POST /logout` (mencabut token di server), bukan
  sekadar menghapus token lokal. Saat token kedaluwarsa/401, bersihkan sesi
  lokal dan kembali ke Login.
- Layar sensitif (nilai, raport, data pribadi siswa) opsional dilindungi
  `FLAG_SECURE` agar tidak bisa di-screenshot (jadikan setting yang bisa
  dimatikan).

## Kualitas

- Loading/error/empty state konsisten di semua layar, pull-to-refresh pada list
- Ktor plugin/interceptor: sisipkan header Bearer token di semua request;
  pada respons 401 hapus sesi dan navigasi ke Login
- **Tema**: Material 3 dengan tiga mode — Terang, Gelap, dan Ikuti Sistem
  (default: Ikuti Sistem). Pilihan user disimpan di settings/DataStore dan
  langsung diterapkan tanpa restart. Dukung dynamic color (Material You)
  di Android 12+ dengan fallback palet statis di versi lama.
- **Orientasi & ukuran layar (wajib responsif)**:
  - Dukung portrait DAN landscape — jangan kunci `screenOrientation` di manifest
  - State tidak boleh hilang saat rotasi (state di ViewModel + `rememberSaveable`
    untuk state UI lokal seperti input form dan posisi scroll)
  - Gunakan `WindowSizeClass` (material3-adaptive): compact = single pane
    (bottom navigation), medium/expanded = navigation rail + layout dua pane
    (list-detail) untuk tablet/foldable/landscape
  - Semua ukuran pakai `dp`/`sp`, tidak ada nilai pixel hardcode; layout memakai
    weight/fill/scroll sehingga aman di berbagai resolusi dan kepadatan layar
    (ldpi–xxxhdpi), termasuk layar kecil ≤5" dan tablet
  - Teks mengikuti font scale sistem (aksesibilitas) tanpa terpotong;
    edge-to-edge dengan insets yang benar (status/navigation bar)
