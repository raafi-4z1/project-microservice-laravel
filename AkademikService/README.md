# AkademikService

Microservice untuk manajemen data akademik sekolah — pembagian kelas, pengampu mapel, jam pelajaran, jadwal, pengaturan nilai, input nilai, raport, dan ranking. Hanya dapat diakses dari **Gateway** melalui autentikasi **HMAC SHA-256** — tidak ada akses langsung dari klien.

**Domain lokal:** `http://akademikservice.test` (internal only)  
**Database:** `akademik_db`

---

## Konfigurasi Environment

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

---

## Endpoints (via Gateway)

Base URL: `https://gateway.test/api`

> **Baca kolom Role begini:** di seluruh tabel dokumen ini, **"SuperAdmin, Admin"
> juga mencakup karyawan bertanda "Administrator Sekolah"** (staf Tata Usaha).
> Mereka berrole `Karyawan` tetapi punya flag `isAdminSekolah` yang membuka hak
> tulis operasional — lihat
> [Gateway/README.md](../Gateway/README.md#administrator-sekolah-staf-tata-usaha).
> Karyawan biasa (satpam, kebersihan) tetap **403**.
>
> Pengecualian yang TIDAK ikut terbuka: input/ubah/hapus **nilai** (tetap
> SuperAdmin/Admin/Guru pengampu) dan endpoint khusus role Siswa/Guru.
>
> **Karyawan biasa tidak boleh membaca data akademik siswa.** Nilai, raport,
> ranking kelas, dan rekap absensi siswa memakai `check.role:...,AdminSekolah,Guru`
> — tanpa role `Karyawan`. Yang tersisa untuk karyawan biasa: `rekap/pegawai/saya`
> (rekap dirinya sendiri) dan direktori sekolah versi publik. Rinciannya di
> [Gateway/README.md](../Gateway/README.md#privasi-baca--direktori-publik-vs-data-pribadi).

### Semester Aktif

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/semester/aktif` | Semua | Semester yang sedang berjalan |
| POST | `/akademik/semester/aktif` | SuperAdmin, Admin, Adm. Sekolah | Set semester aktif (menutup yang lama). Semester baru → **201**; semester yang sudah pernah ada dihidupkan lagi di baris yang sama → **200** |
| GET | `/akademik/semester/riwayat` | Semua | Riwayat semua semester, urut terbaru |

### Pembagian Kelas

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/kelas/assign` | SuperAdmin, Admin | Daftarkan siswa ke kelas |
| PATCH | `/akademik/kelas/assign/{id}` | SuperAdmin, Admin | Pindah kelas siswa (dalam semester yang sama) — record yang **sama** diperbarui (`kelas_id` diganti), bukan record baru |
| DELETE | `/akademik/kelas/assign/{id}` | SuperAdmin, Admin | Keluarkan siswa dari kelas (soft delete) |
| GET | `/akademik/kelas/{id}/siswa` | SuperAdmin, Admin, Guru, Siswa (karyawan biasa **403**) | List siswa aktif dalam kelas |
| GET | `/akademik/siswa/{id}/kelas` | SuperAdmin, Admin, Guru, Siswa (karyawan biasa **403**) | Kelas aktif siswa per semester |
| GET | `/akademik/siswa/belum-terdaftar` | SuperAdmin, Admin | Siswa yang belum masuk kelas manapun |
| GET | `/akademik/kelas/{id}/siswa/riwayat` | SuperAdmin, Admin, Adm. Sekolah | Siswa yang pernah di kelas, termasuk yang **dikeluarkan**. Siswa yang **dipindah** tidak muncul lagi di kelas lamanya (record-nya ikut pindah) |
| GET | `/akademik/siswa/{id}/kelas/riwayat` | SuperAdmin, Admin, Adm. Sekolah | Semua kelas pernah diikuti siswa |

### Pengampu Mapel

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/pengampu` | SuperAdmin, Admin | Tetapkan guru pengampu mapel di kelas |
| PATCH | `/akademik/pengampu/{id}` | SuperAdmin, Admin | Ganti guru pengampu |
| DELETE | `/akademik/pengampu/{id}` | SuperAdmin, Admin | Hapus penugasan pengampu (soft delete). Masih punya **nilai** → **409** + `data.jumlahNilai` (dulu 202 dan nilainya yatim); ganti pengajar cukup `PATCH` |
| GET | `/akademik/kelas/{id}/pengampu` | Semua | Semua pengampu mapel aktif dalam kelas |
| GET | `/akademik/guru/{id}/mapel` | Semua | Mapel aktif yang diampu guru |
| GET | `/akademik/mapel/{id}/guru` | Semua | Guru aktif pengampu mapel |
| GET | `/akademik/guru/{id}/mapel/riwayat` | SuperAdmin, Admin, Adm. Sekolah | Semua mapel pernah diampu guru |
| GET | `/akademik/mapel/{id}/guru/riwayat` | SuperAdmin, Admin, Adm. Sekolah | Semua guru pernah mengampu mapel |

### Wali Kelas

Satu kelas punya satu wali per semester.

> **Wajib diisi tiap semester.** Wali kelas bukan sekadar data administratif — ia
> menentukan hak akses guru:
> - persetujuan **izin keluar** (pulang awal) hanya oleh wali, dan pembatalannya hanya oleh
>   guru yang menyetujuinya (atau Admin);
> - data **se-kelas** (raport, ranking, seluruh nilai, rekap absensi harian) hanya
>   dapat dibuka wali kelas tersebut;
> - daftar izin keluar untuk guru difilter ke kelas yang ia wali-i.
>
> Selama wali belum ditetapkan untuk semester aktif, **guru akan menerima 403** di
> semua endpoint di atas (admin tetap bisa). Jadi setelah pergantian semester,
> tetapkan wali kelas sebelum guru mulai memakai aplikasi.

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/wali` | SuperAdmin, Admin | Tetapkan wali kelas (`guru_id`, `kelas_id`, `tahun_ajaran`, `semester`) |
| PATCH | `/akademik/wali/{id}` | SuperAdmin, Admin | Ganti guru wali |
| DELETE | `/akademik/wali/{id}` | SuperAdmin, Admin | Batalkan penugasan wali (soft delete) |
| GET | `/akademik/kelas/{id}/wali` | Semua | Wali aktif satu kelas |
| GET | `/akademik/guru/{id}/wali` | Semua | Kelas yang diwali seorang guru |

### Periode Khusus (Ramadan / ujian / libur / kegiatan)

Rentang tanggal yang mengubah aturan akademik **sementara**, lalu **otomatis kembali normal** — tidak perlu dikembalikan manual.

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/periode` | Semua | Daftar periode (filter: `tahun_ajaran`, `semester`, `jenis`) |
| GET | `/akademik/periode/aktif?tanggal=` | Semua | Periode yang berlaku pada tanggal (default hari ini WIB) |
| POST | `/akademik/periode` | SuperAdmin, Admin | Buat periode |
| PATCH | `/akademik/periode/{id}` | SuperAdmin, Admin | Ubah periode |
| DELETE | `/akademik/periode/{id}` | SuperAdmin, Admin | Hapus (soft delete) |

### Acara / agenda sekolah

Terpisah dari `periode` — **sengaja**. Keduanya punya rentang tanggal, tapi:

| | `periode_khusus` | `acara` |
|---|---|---|
| Makna | mengubah **aturan KBM** (jam dipendekkan, KBM berhenti, auto-alpa dilewati) | hanya **agenda** yang ditampilkan di kalender |
| Konsekuensi | absensi & jadwal ikut berubah | tidak ada |

Menggabungkannya akan memaksa setiap agenda sepele (rapat, upacara) ikut
memengaruhi mesin absensi.

| Method | Endpoint | Role | Keterangan |
|---|---|---|---|
| GET | `/akademik/acara?dari=&sampai=` | Semua | Acara yang **bersinggungan** rentang (bukan yang termuat). Kosong -> `[]`, bukan 404 |
| POST | `/akademik/acara` | SuperAdmin, Admin, Adm. Sekolah, **Petugas Acara** | |
| PATCH | `/akademik/acara/{id}` | idem | Parsial; konsistensi diperiksa thd nilai gabungan |
| DELETE | `/akademik/acara/{id}` | idem | Soft delete |

Kategori: `libur`, `ujian`, `kegiatan`, `rapat`, `upacara`, `lainnya`.

**Anti-bentrok:** `POST`/`PATCH` menolak **422** bila rentangnya bersinggungan
dengan periode `jenis = ujian`, dengan detail periode di `data.bentrok` supaya
klien bisa menampilkannya. `ramadan` sengaja **tidak** dilindungi — ia sebulan
penuh dan sekolah tetap berjalan, jadi melindunginya akan memblokir seluruh agenda
selama sebulan (pesantren kilat, buka bersama). `libur`/`khusus` juga tidak: acara
memang wajar berbarengan dengan libur.


**Field:** `nama`, `tahun_ajaran`, `semester`, `jenis` (`ramadan`\|`ujian`\|`libur`\|`khusus`), `berlaku_dari`, `berlaku_sampai` (sama = 1 hari), `kbm_normal` (opsional), `keterangan`.
**Response:** `idPeriode`, `nama`, `tahunAjaran`, `semester`, `jenis`, `berlakuDari`, `berlakuSampai`, `kbmNormal`, `keterangan`.

> **Aturan resolusi:** kalau beberapa periode bertumpuk pada satu tanggal, yang menang adalah **rentang terpendek** (paling spesifik). Jadi libur 1 hari di tengah Ramadan otomatis mengalahkan Ramadan. Bila rentang sama panjang, `id` terbesar (terbaru) menang — deterministik.
>
> `kbm_normal` default: `false` untuk `ujian` & `libur` (KBM berhenti → absensi pelajaran nonaktif dengan pesan periode), `true` untuk `ramadan` & `khusus`.
>
> **Hapus periode** ikut menghapus **set jam** & **pengaturan absensi** miliknya (cascade di app layer — FK tidak terpicu karena periode pakai soft delete). Periode di-soft-delete dan langsung tidak lagi dianggap aktif.
>
> **Keterbatasan yang diketahui:** (1) resolusi periode murni berbasis tanggal — tidak memfilter `tahun_ajaran`/`semester`; pastikan rentang antar semester tidak tumpang tindih. (2) Rollback migration `jam_pelajaran` akan gagal bila sudah ada baris berperiode/berhari (memasang ulang `unique('ke')` yang kini duplikat) — rollback bukan alur normal.

### Pengaturan Absensi

Ambang terlambat dll. Baris `periode_id = null` = default semester; `periode_id` terisi = override selama periode itu (mis. Ramadan).

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/pengaturan-absensi/efektif?tanggal=` | Semua | Aturan yang **benar-benar berlaku** pada tanggal (sudah hitung periode) |
| GET | `/akademik/pengaturan-absensi` | SuperAdmin, Admin | Daftar pengaturan |
| POST | `/akademik/pengaturan-absensi` | SuperAdmin, Admin | Buat (409 bila kombinasi semester+periode sudah ada) |
| PATCH | `/akademik/pengaturan-absensi/{id}` | SuperAdmin, Admin | Ubah jam/ambang |
| DELETE | `/akademik/pengaturan-absensi/{id}` | SuperAdmin, Admin | Hapus |

**Field:** `tahun_ajaran`, `semester`, `periode_id` (opsional), `jam_masuk_sekolah`, `batas_terlambat_siswa`, `jam_masuk_pegawai`, `batas_terlambat_pegawai`, `durasi_pin_window_menit`.
**Response efektif:** `tanggal`, `periode`, `sumber` (`periode`\|`default_semester`\|`default_sistem`), `pengaturan{...}`.

> Belum ada baris sama sekali → sistem memakai default bawaan (**07:20** untuk siswa & pegawai). Kolom `radius_geofence_m` tidak diekspos — radius geofence dipegang per-terminal (`terminals.radius_m` di Gateway).

### Jam Pelajaran

Pemetaan slot (`ke`) → jam dinding. Bisa berbeda **per periode** (Ramadan) dan **per hari** (Jumat lebih pendek).

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/jam?tanggal=` | Semua | **Set jam efektif** pada tanggal (ikut periode + hari) |
| GET | `/akademik/jam` | Semua | List mentah (filter: `periode_id`, `hari`) |
| POST | `/akademik/jam` | SuperAdmin, Admin | Tambah slot (`ke`, `jam_mulai`, `jam_selesai`, `periode_id?`, `hari?`) |
| PATCH | `/akademik/jam/{id}` | SuperAdmin, Admin | Update slot |
| DELETE | `/akademik/jam/{id}` | SuperAdmin, Admin | Hapus slot (soft delete). **409** hanya bila masih dipakai jadwal **aktif**; jadwal yang sudah dihapus tidak menahan, dan riwayatnya tetap menampilkan jam ke-berapa (sejak 2026-12-19) |

- `periode_id` null = **set normal**; terisi = set milik periode itu.
- `hari` null = berlaku semua hari; terisi = khusus hari itu (**menang** atas baris semua-hari).
- Kalau sebuah periode punya set jam sendiri, set itu **menggantikan** set normal — slot yang tidak didefinisikan berarti **ditiadakan** (mis. Ramadan hanya sampai ke-6). Kalau periode tidak punya set jam, set normal dipakai.
- **Jadwal tidak perlu diduplikasi** saat Ramadan: jadwal menyimpan slot `ke`, jam dindingnya di-resolve per tanggal.

> **Perubahan kontrak:** duplikat slot (`periode_id` + `hari` + `ke` sama) kini dijawab **409 Conflict** — sebelumnya 422, karena dulu memakai rule `unique:jam_pelajaran,ke` yang harus dilepas saat `ke` boleh berulang antar periode/hari. 409 juga konsisten dengan konflik lain di modul ini (pengampu/wali sudah ada, kelas penuh).

### Jadwal Pelajaran

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/jadwal` | SuperAdmin, Admin | Buat jadwal pelajaran baru |
| PATCH | `/akademik/jadwal/{id}` | SuperAdmin, Admin | Update jadwal |
| DELETE | `/akademik/jadwal/{id}` | SuperAdmin, Admin | Hapus jadwal (soft delete) |
| GET | `/akademik/jadwal/pengampu/{id}` | Semua | Jadwal aktif satu pengampu mapel |
| GET | `/akademik/jadwal/kelas/{id}` | Semua | Jadwal aktif seluruh kelas |
| GET | `/akademik/jadwal/guru/{id}` | Semua | Jadwal aktif seluruh guru |
| GET | `/akademik/jadwal/siswa/{id}` | SuperAdmin, Admin, Adm. Sekolah; **Siswa hanya id miliknya** (lain → 403) | Jadwal aktif siswa berdasarkan kelas yang diikuti |

> **`pukul` mengikuti tanggal.** Semua GET jadwal menerima query `tanggal` (default: hari ini WIB). Field `pukul` di-resolve dari **periode + hari** slot itu — jadi saat Ramadan otomatis menampilkan jam Ramadan, dan baris hari-spesifik (mis. Jumat) ikut terpakai. Jadwal sendiri **tidak diduplikasi**; identitas slot ada di `keMulai`/`keSelesai`.
>
> Kalau slot **ditiadakan** pada periode itu (mis. Ramadan hanya sampai ke-6), `pukul` **tidak disertakan** dalam respons — artinya jadwal tsb tidak berjalan pada tanggal itu.
| GET | `/akademik/jadwal/pengampu/{id}/riwayat` | SuperAdmin, Admin | Riwayat jadwal pengampu |
| GET | `/akademik/jadwal/kelas/{id}/riwayat` | SuperAdmin, Admin | Riwayat jadwal kelas |
| GET | `/akademik/jadwal/guru/{id}/riwayat` | SuperAdmin, Admin | Riwayat jadwal guru |

### Pengaturan Nilai

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/pengaturan-nilai` | SuperAdmin, Admin | List pengaturan bobot nilai |
| POST | `/akademik/pengaturan-nilai` | SuperAdmin, Admin | Buat pengaturan bobot nilai baru |
| PATCH | `/akademik/pengaturan-nilai/{id}` | SuperAdmin, Admin | Update bobot nilai. POST & PATCH **menghitung ulang `nilai_akhir` semua nilai semester itu** (dulu bobot baru hanya berlaku untuk nilai sesudahnya); jumlah yang berubah di `data.nilaiDihitungUlang` |

### Nilai

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/nilai` | SuperAdmin, Admin, Guru | Tambah nilai siswa |
| PATCH | `/akademik/nilai/{id}` | SuperAdmin, Admin, Guru | Update nilai siswa |
| DELETE | `/akademik/nilai/{id}` | SuperAdmin, Admin, Guru | Hapus record nilai |
| GET | `/akademik/nilai/pengampu/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru **pengampunya** | Nilai siswa **anggota aktif** kelas pengampu itu (guru lain → 403) |
| GET | `/akademik/nilai/kelas/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru **wali** | Nilai siswa **anggota aktif** kelas itu (guru non-wali → 403) |
| GET | `/akademik/nilai/siswa/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru | Semua nilai satu siswa |
| GET | `/akademik/nilai/saya` | Siswa | Nilai diri sendiri (khusus role Siswa) |

> **Anggota aktif.** Pindah kelas memperbarui record `siswa_kelas` yang sama, sedang
> nilainya tetap menunjuk pengampu kelas lama. Karena itu tampilan berbasis **kelas**
> (`nilai/pengampu`, `nilai/kelas`, `ranking/kelas`) hanya memuat siswa yang **saat ini**
> tercatat di kelas itu dan belum dikeluarkan — dulu siswa yang sudah pindah tetap
> tampil di Daftar Nilai guru kelas lama dan ikut diperingkat ("2 dari 3" untuk kelas
> berisi 1 siswa). Nilainya **tidak dihapus**: tetap muncul di `nilai/siswa`, `nilai/saya`,
> dan raport siswa tersebut.

### Raport & Ranking

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/raport/siswa/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru | Raport satu siswa (semua mapel). Nilai yang pengampunya sudah terhapus **dilewati** (juga di `raport/kelas` & `nilai/siswa`) |
| GET | `/akademik/raport/kelas/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru **wali** | Raport seluruh siswa dalam kelas (guru non-wali → 403) |
| GET | `/akademik/raport/saya` | Siswa | Raport diri sendiri (khusus role Siswa) |
| GET | `/akademik/nilai/ranking/kelas/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru **wali** | Ranking **anggota aktif** kelas (guru non-wali → 403) |
| GET | `/akademik/nilai/ranking/saya` | Siswa | Posisi ranking diri sendiri (khusus role Siswa) |
| GET | `/akademik/nilai/ranking/angkatan` | SuperAdmin, Admin, Administrator Sekolah | Peringkat **se-angkatan** — lihat di bawah |
| GET | `/akademik/nilai/ranking/angkatan/export` | SuperAdmin, Admin, Administrator Sekolah | Unduh laporan yang sama sebagai **CSV** atau **PDF** |

> **Aturan akses data se-kelas.** Raport, ranking, seluruh nilai kelas, dan rekap
> absensi harian kelas hanya boleh dibuka **wali kelas** yang bersangkutan —
> mengampu satu mapel di kelas itu **tidak cukup** (403). Guru pengampu memakai
> `/akademik/nilai/pengampu/{id}` untuk mapelnya sendiri. Alur `absensi/pelajaran/*`
> tidak terpengaruh: di sana pengampu memang berhak mengabsen di jam pelajarannya.

#### `GET /akademik/nilai/ranking/angkatan` — laporan akhir semester

Query: `tingkat` (**wajib**, 1=X 2=XI 3=XII), `jurusan` (opsional; kosong = gabungan
se-tingkat), `tahun_ajaran` & `semester` (opsional, default semester aktif),
`detail` (`1` = sertakan nilai per mapel tiap siswa).

Aturan perhitungan (dikonfirmasi sekolah):

1. **Mapel yang belum dinilai dihitung 0**, bukan diabaikan → penyebut rata-rata
   adalah jumlah pengampu di kelas, bukan jumlah baris nilai. Dilaporkan lewat
   `jumlahMapel` & `belumDinilai`.
2. **Siswa non-aktif** (`Lulus`/`Berhenti`/`Pindah`) dibuang **sebelum** peringkat dihitung.
3. **Peringkat kompetisi standar**: rata-rata sama → peringkat sama (ditampilkan
   urut alfabet nama), peringkat berikutnya **melompat** → peringkat maksimum =
   jumlah siswa. Contoh `90, 85, 85, 80, 75` → `1, 2, 2, 4, 5`.
4. `rataRataAngkatan` = rata-rata dari rata-rata seluruh siswa aktif.

Predikat: **A** ≥90, **B** ≥80, **C** ≥70, **D** ≥60, **E** <60.

Peringkat dihitung di **Gateway**, bukan service ini: aturan seri memakai urutan
alfabet nama, sedangkan nama ada di SiswaService. Service ini hanya menyediakan
data mentah lewat `GET nilai/angkatan/rekap?kelas_ids=1,2,3&...` (dipanggil internal
oleh Gateway, tidak diekspos ke klien).

#### Unduh laporan — `GET /akademik/nilai/ranking/angkatan/export`

Parameter sama persis dengan endpoint di atas, ditambah `format=csv|pdf`
(default `csv`). Format lain → **422**. Sel CSV yang diawali `=`, `+`, `-`, `@`, tab, atau CR
diberi awalan `'` supaya tidak dijalankan sebagai rumus oleh Excel/Sheets (OWASP *CSV Injection*).

| Format | Content-Type | Catatan |
|---|---|---|
| `csv` | `text/csv; charset=UTF-8` | Diawali BOM UTF-8 dan memakai pemisah `;` agar langsung rapi saat dibuka Excel dengan locale Indonesia |
| `pdf` | `application/pdf` | Siap cetak/arsip (A4 portrait), dirender `barryvdh/laravel-dompdf` dari view `resources/views/laporan/ranking-angkatan.blade.php` |

Nama berkas otomatis, mis. `peringkat-angkatan-XII-MIPA-2024-2025-sem2.pdf`.

Ekspor **memanggil ulang perhitungan yang sama** (bukan menyalin logika), sehingga
angka di layar dan di berkas tidak mungkin berbeda.

> Butuh `composer install` di Gateway (paket `barryvdh/laravel-dompdf`). Tanpa itu
> `format=pdf` akan error; `format=csv` tetap jalan karena murni PHP bawaan.

### Absensi — Per Pelajaran (Guru)

Guru menandai kehadiran siswa saat jam pelajarannya. Gateway meng-inject `X-Guru-Id` dari akun login.

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/absensi/pelajaran/sekarang` | Guru | Jadwal guru yang sedang berlangsung (hari+jam WIB) + daftar siswa & status hari ini |
| GET | `/akademik/absensi/pelajaran/{jadwal_id}/siswa` | SuperAdmin, Admin, Guru | Daftar siswa + status untuk 1 jadwal (guru hanya miliknya) |
| POST | `/akademik/absensi/pelajaran/tandai` | Guru | Tandai status siswa untuk jadwalnya (siswa di luar kelas diabaikan) |

### Absensi — Keluar (Pulang Awal / Izin)

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| POST | `/akademik/absensi/keluar` | SuperAdmin, Admin, Guru | Catat izin keluar; disetujui wali kelas/admin (`disetujui_oleh` = id user penyetuju) |
| GET | `/akademik/absensi/keluar` | SuperAdmin, Admin, Guru | Daftar izin keluar (filter `tanggal`, `siswa_id`). Untuk **Guru** hasilnya difilter server-side ke siswa di **kelas yang ia wali-i** — bukan 403, melainkan daftar yang menyempit; Admin melihat seluruh sekolah. Izin yang dibatalkan tidak ikut |
| DELETE | `/akademik/absensi/keluar/{id}` | SuperAdmin, Admin, Guru | Batalkan izin keluar (sejak 2026-12-19) — lihat [di bawah](#delete-akademikabsensikeluarid) |

**Enforcement wali kelas:** jika penyetuju seorang **Guru**, ia hanya boleh menyetujui siswa di **kelas asuhannya** (Gateway meng-inject `X-Guru-Id`; service mencocokkan ke [Wali Kelas](#wali-kelas) kelas aktif siswa). Bukan wali → `403`. **Admin/SuperAdmin** melewati pengecekan ini (override). Kelas siswa belum punya wali → guru diblokir `403`, admin tetap bisa.

### Absensi — Rekap

Rentang default = awal bulan berjalan s/d hari ini (WIB); override via `tanggal_dari` & `tanggal_sampai`. Semester dari request atau semester aktif.

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/akademik/absensi/rekap/harian/kelas/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru **wali** | Rekap per siswa dalam kelas (guru non-wali → 403) |
| GET | `/akademik/absensi/rekap/harian/siswa/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru | Ringkasan + detail harian 1 siswa |
| GET | `/akademik/absensi/rekap/harian/saya` | Siswa | Rekap harian diri sendiri |
| GET | `/akademik/absensi/rekap/pelajaran/siswa/{id}` | SuperAdmin, Admin, Adm. Sekolah, Guru | Ringkasan absensi per pelajaran 1 siswa |
| GET | `/akademik/absensi/rekap/pelajaran/saya` | Siswa | Rekap pelajaran diri sendiri |
| GET | `/akademik/absensi/rekap/pegawai/{tipe}/{id}` | SuperAdmin, Admin, Administrator Sekolah | Rekap pegawai lain (`tipe` = `guru`\|`karyawan`) |
| GET | `/akademik/absensi/rekap/pegawai/saya` | Guru, Karyawan, SuperAdmin, Admin | Rekap absensi **diri sendiri**; subjek diresolve dari email token (guru dulu, lalu karyawan). Bentuk respons identik dengan baris di atas. 404 bila akun bukan pegawai |

> **Scan kartu & absen PIN** dilayani di prefix Gateway `/absensi/*` (autentikasi **terminal**, bukan Bearer) — lihat [Gateway/README.md](../Gateway/README.md). Secara internal, endpoint scan memanggil `POST absensi/scan-siswa` & `absensi/scan-pegawai` di service ini.

> **Zona waktu:** service ini memakai `Asia/Jakarta`. Waktu masuk, ambang terlambat, dan batas "hari" absensi dihitung WIB.

### Auto-alpa (terjadwal)

Siswa yang tidak punya catatan absensi sama sekali pada hari sekolah ditandai `alpa` (`metode = turunan`, `jam_masuk` null) oleh command:

```bash
php artisan absensi:tandai-alpa                       # hari ini (WIB)
php artisan absensi:tandai-alpa --tanggal=2026-03-02  # tanggal tertentu
php artisan absensi:tandai-alpa --dry-run             # lihat dulu, jangan simpan
```

- **Dilewati** kalau: akhir pekan, atau tanggal masuk periode berjenis `libur`.
- Siswa yang sudah punya catatan apa pun (hadir/terlambat/izin/sakit) **tidak disentuh**.
- **Idempotent** — aman dijalankan berkali-kali (unique `siswa_id` + `tanggal`).
- Hanya siswa (daftarnya ada lokal di `siswa_kelas`); guru/karyawan ada di service lain.

**Penjadwalan:** daftarkan sebagai tugas harian di **Windows Task Scheduler**
(mis. 15:00, setelah jam pulang) yang menjalankan `php artisan absensi:tandai-alpa`
dari folder service ini.

---

## Request Fields

### POST /akademik/semester/aktif

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `tahun_ajaran` | ✅ | Format `YYYY/YYYY`, contoh `2024/2025` |
| `semester` | ✅ | `1` atau `2` |
| `tanggal_mulai` | ✅ | Format `YYYY-MM-DD` |
| `tanggal_selesai` | ❌ | Format `YYYY-MM-DD`, harus setelah `tanggal_mulai`. Mengaktifkan ulang semester lama: tidak dikirim = tanggal tersimpan dipertahankan, `null` = dikosongkan |

Satu baris per `tahun_ajaran` + `semester` (indeks unik, 2026-12-13). Dulu setiap POST menyisipkan
baris baru, jadi mengaktifkan ulang semester lama membuat riwayat berulang.

**Response:** `idSemesterAktif`, `tahunAjaran`, `semester`, `tanggalMulai`, `tanggalSelesai`, `isAktif`

### POST /akademik/kelas/assign

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `siswa_id` | ✅ | ID siswa dari SiswaService |
| `kelas_id` | ✅ | ID kelas dari ClassMicroservices |
| `tahun_ajaran` | ✅ | Format `YYYY/YYYY` |
| `semester` | ✅ | `1` atau `2` |

**Response:** `idSiswaKelas`, `siswaId`, `kelasId`, `tahunAjaran`, `semester`

**Response riwayat** (tambahan): `deletedAt` — `null` jika aktif, timestamp jika sudah dipindah

### GET /akademik/siswa/belum-terdaftar

Query params (opsional, default ke semester aktif): `tahun_ajaran`, `semester`

**Response:** `tahun_ajaran`, `semester`, `total_siswa`, `total_terdaftar`, `total_belum`, `siswa: [...]`

### POST /akademik/pengampu

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `guru_id` | ✅ | ID guru dari GuruService |
| `mapel_id` | ✅ | ID mapel dari MapelService |
| `kelas_id` | ✅ | ID kelas dari ClassMicroservices |
| `tahun_ajaran` | ✅ | Format `YYYY/YYYY` |
| `semester` | ✅ | `1` atau `2` |

**Response:** `idPengampuMapel`, `guruId`, `mapelId`, `kelasId`, `tahunAjaran`, `semester`

**Response riwayat** (tambahan): `deletedAt` — `null` jika aktif, timestamp jika sudah diganti gurunya

### POST /akademik/jam

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `ke` | ✅ | Urutan jam (1–10), unik |
| `jam_mulai` | ✅ | Format `HH:MM`, contoh `07:00` |
| `jam_selesai` | ✅ | Format `HH:MM`, harus setelah `jam_mulai` |

**Response:** `idJam`, `ke`, `jamMulai`, `jamSelesai`

### POST /akademik/jadwal

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `pengampu_mapel_id` | ✅ | ID dari POST /akademik/pengampu |
| `hari` | ✅ | `Senin` / `Selasa` / `Rabu` / `Kamis` / `Jumat` |
| `jam_mulai_id` | ✅ | ID jam mulai (dari GET /akademik/jam) |
| `jam_selesai_id` | ✅ | ID jam selesai (inklusif), ke-nya **≥** `jam_mulai_id`. Sama = 1 JP (mis. BK/Mulok); lebih kecil → 422 |
| `ruangan` | ❌ | Nama ruangan/lab (maks 50 karakter) |
| `catatan` | ❌ | Catatan tambahan (maks 500 karakter) |

Validasi bentrok otomatis: kelas yang sama tidak boleh punya 2 mapel yang overlap pada hari + jam yang sama; guru yang sama tidak boleh mengajar di 2 tempat yang overlap dalam satu semester.

**Response:** `idJadwal`, `pengampuMapelId`, `guruId`, `mapelId`, `kelasId`, `tahunAjaran`, `semester`, `hari`, `jamMulaiId`, `jamSelesaiId`, `keMulai`, `keSelesai`, `pukul` (contoh: `07:00:00 - 08:30:00`), `ruangan`, `catatan`

**Response riwayat** (tambahan): `deletedAt` — `null` jika aktif, timestamp jika sudah dihapus

### POST /akademik/pengaturan-nilai

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `tahun_ajaran` | ✅ | Format `YYYY/YYYY` |
| `semester` | ✅ | `1` atau `2` |
| `bobot_harian` | ✅ | Bobot nilai harian (0–100) |
| `bobot_uts` | ✅ | Bobot nilai UTS (0–100) |
| `bobot_uas` | ✅ | Bobot nilai UAS (0–100) |

Total `bobot_harian + bobot_uts + bobot_uas` harus = 100. Unik per `tahun_ajaran + semester`.

**Response:** `idPengaturan`, `tahunAjaran`, `semester`, `bobotHarian`, `bobotUts`, `bobotUas`

### POST /akademik/nilai

| Field | Wajib | Keterangan |
|-------|-------|------------|
| Field | Wajib | Keterangan |
|-------|-------|------------|
| `siswa_kelas_id` | ✅ | ID dari GET /akademik/kelas/{id}/siswa |
| `pengampu_mapel_id` | ✅ | ID dari POST /akademik/pengampu |
| `nilai_harian_1` … `nilai_harian_5` | ❌ | **Ulangan harian, maksimal 5 per semester** (0–100 masing-masing) |
| `nilai_uts` | ❌ | Nilai UTS (0–100) |
| `nilai_uas` | ❌ | Nilai UAS (0–100) |

#### Ulangan harian (maks. 5)

Komponen "harian" bukan lagi satu angka, melainkan sampai **lima kali ulangan**
dalam satu semester.

- Slot yang **tidak diisi bernilai `null` dan TIDAK ikut dihitung**. Kalau hanya
  3 ulangan yang terisi, rata-ratanya dibagi **3**, bukan 5. (Beda dengan aturan
  laporan se-angkatan, di mana **mapel** yang belum dinilai dihitung 0 — di sini
  yang diabaikan adalah **slot ulangan** yang memang belum berlangsung.)
- Kolom `nilai_harian` **tetap ada** dan kini berisi **rata-rata slot yang terisi**
  (dihitung server, bukan input). Semua pembaca lama tetap berfungsi.
- `nilai_akhir` = (`nilai_harian` × bobotHarian + `nilai_uts` × bobotUts +
  `nilai_uas` × bobotUas) ÷ 100, dan tetap `null` selama salah satu dari ketiga
  komponen itu masih kosong.

> **Alias lama (deprecated):** `nilai_harian` masih diterima sebagai input dan
> dipetakan ke **slot 1**, supaya klien yang belum diperbarui tidak kehilangan
> data diam-diam. Klien baru memakai `nilai_harian_1..5`.

**PATCH /akademik/nilai/{id}:** bersifat parsial — hanya slot yang **dikirim** yang
berubah. Kirim `"nilai_harian_2": null` secara eksplisit untuk **mengosongkan**
ulangan ke-2 (penyebut rata-rata otomatis menyesuaikan).

**Response:** `idNilai`, `siswaKelasId`, `pengampuMapelId`, `nilaiHarian`
(rata-rata), `ulanganHarian` (array 5 slot, `null` = belum ada ulangan),
`jumlahUlangan` (banyaknya slot terisi), `nilaiUts`, `nilaiUas`, `nilaiAkhir`.

Contoh: `ulanganHarian: [90, null, 70, 100, null]` → `jumlahUlangan: 3`,
`nilaiHarian: 86.67`.

### GET Raport

Query params (opsional): `tahun_ajaran`, `semester`

- Raport menggabungkan nilai semua mapel untuk siswa/kelas, beserta rata-rata dan bobot yang dipakai
- Role Siswa hanya dapat mengakses `/akademik/raport/saya`

### GET Ranking

Query params (opsional): `tahun_ajaran`, `semester`

**Response:** array siswa diurutkan dari rata-rata `nilai_akhir` tertinggi, dengan field tambahan `rankingSiswa` dan `totalSiswa`

### POST /akademik/absensi/pelajaran/tandai

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `jadwal_id` | ✅ | ID jadwal pelajaran milik guru yang login |
| `tanggal` | ❌ | Format `YYYY-MM-DD`, default hari ini (WIB) |
| `absensi` | ✅ | Array; tiap item `{ siswa_id, status, keterangan? }` |
| `absensi.*.status` | ✅ | `hadir` \| `izin` \| `sakit` \| `alpa` |

**Response:** `jadwalId`, `tanggal`, `tersimpan` (jumlah tercatat), `dilewati` (siswa_id di luar kelas)

### POST /akademik/absensi/keluar

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `siswa_id` | ✅ | ID siswa |
| `jenis` | ✅ | `pulang_awal` \| `izin_kegiatan` \| `lomba` \| `pulang_sakit` |
| `keterangan` | ❌ | Catatan bebas |
| `jam_keluar` | ❌ | Default sekarang (WIB) |

**Response:** `idKeluar`, `siswaId`, `tanggal`, `jamKeluar`, `jenis`, `keterangan`, `disetujuiOleh`, `terminalId`

### DELETE /akademik/absensi/keluar/{id}

Membatalkan izin yang salah catat (sejak 2026-12-19). Tanpa body. Urutan pemeriksaan:

| Kondisi | Hasil |
|---------|-------|
| Id tidak ada, atau izinnya sudah dibatalkan | `404` |
| Penyetujunya **Guru** dan izin ini disetujui orang lain (`disetujuiOleh` ≠ id user-nya) | `403` |
| `tanggal` izin sudah lewat (sebelum hari ini, WIB) | `409` — hari yang sudah lewat adalah catatan final |
| Selain itu | `202` "Izin keluar dibatalkan." |

**Admin/SuperAdmin** boleh membatalkan izin siapa pun (hari ini atau tanggal mendatang).
**Administrator Sekolah** tidak (`403` di Gateway), sama seperti mencatatnya.

Soft delete: izin batal hilang dari `GET /akademik/absensi/keluar`, barisnya tetap di tabel
(`deleted_at`). Siapa yang membatalkan tercatat di audit log Gateway (`action = deleted`,
`resource = absensi_keluar`). Izin keluar tidak memengaruhi absensi harian maupun rekap, jadi
membatalkannya juga tidak.

---

## Retensi Data & Riwayat

Data akademik dirancang agar tidak ada yang hilang saat siswa naik kelas/semester atau guru berganti penugasan.

| Skenario | Mekanisme | Akses historis |
|----------|-----------|----------------|
| Siswa naik semester/kelas | Record baru dibuat, record lama tetap | `/akademik/siswa/{id}/kelas/riwayat` |
| Siswa pindah kelas dalam semester | Record yang **sama** di-update in-place (`kelas_id` diganti) — kelas lama **tidak** menyimpan jejaknya; nilai di kelas lama tetap milik siswa (lihat *Anggota aktif*) | `/akademik/siswa/{id}/kelas/riwayat` (hanya kelas terkini) |
| Guru berganti mapel/kelas | Record di-update in-place (guru_id diganti) | `/akademik/guru/{id}/mapel/riwayat` |
| Pengampu mapel dihapus | Soft delete pengampu + semua jadwal terkait ikut soft-delete | `/akademik/jadwal/pengampu/{id}/riwayat` |

Endpoint `/riwayat` mengembalikan field tambahan `deletedAt` (`null` = aktif, timestamp = sudah dihapus/dipindah).

### Paginasi opsional pada riwayat

Riwayat lintas-semester bisa tumbuh panjang (kelas lama melintasi banyak tahun
ajaran). Empat endpoint berikut menerima `page` dan `per_page`:

| Endpoint |
|---|
| `GET /akademik/guru/{id}/mapel/riwayat` |
| `GET /akademik/siswa/{id}/kelas/riwayat` |
| `GET /akademik/kelas/{id}/siswa/riwayat` |
| `GET /akademik/mapel/{id}/guru/riwayat` |

Kontraknya dua arah, dan **keduanya diuji di suite**:

- **Tanpa** `page`/`per_page` → `data` tetap **array datar** berisi seluruh baris,
  persis seperti sebelumnya. Klien lama tidak perlu diubah.
- **Dengan** salah satunya → `data` menjadi **envelope paginasi yang sama dengan
  `GET /guru/all`**: `data`, `current_page`, `last_page`, `per_page`, `total`,
  `from`, `to`, `links`.

Bentuk tiap item **tidak berubah** di kedua mode — hanya pembungkusnya. Default
`per_page` = 25 (kalau hanya `page` yang dikirim), batas atas **200** — sama dengan
seluruh endpoint berpaginasi lain; di luar rentang itu **422**, bukan diam-diam
dipaksa ke batas. URL absolut (`next_page_url` dsb.)
sengaja dibuang karena menunjuk ke host service internal, bukan Gateway — klien
memakai `links[].query`.

Implementasinya satu tempat: `Bersama\Halaman`.

---

## Database Index

| Tabel | Index |
|-------|-------|
| `siswa_kelas` | `(kelas_id, tahun_ajaran, semester)`, `deleted_at` |
| `pengampu_mapels` | `(guru_id, tahun_ajaran, semester)`, `(kelas_id, tahun_ajaran, semester)`, `deleted_at` |
| `semester_aktif` | `is_aktif`, `(tahun_ajaran, semester)` |
| `jadwal_pelajaran` | `pengampu_mapel_id`, `deleted_at`, `(pengampu_mapel_id, hari, jam_mulai_id)` |
