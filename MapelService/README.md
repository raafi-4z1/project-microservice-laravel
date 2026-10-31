# MapelService

Microservice untuk manajemen mata pelajaran. Hanya dapat diakses dari **Gateway** melalui autentikasi **HMAC SHA-256** — tidak ada akses langsung dari klien.

**Domain lokal:** `http://mapelservice.test` (internal only)  
**Database:** `mapel_db`

---

## Konfigurasi Environment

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

---

## Endpoints (via Gateway)

Base URL: `https://gateway.test/api`

| Method | Endpoint | Role | Keterangan |
|--------|----------|------|------------|
| GET | `/mapel/all` | Semua | List seluruh mata pelajaran. Query: `page`, `per_page`, `search` (cari di kode/nama pelajaran) |
| GET | `/mapel/nama` | Semua | **id + nama saja, TERMASUK yang sudah dihapus** (`withTrashed`). Tanpa batas halaman — ringan (2 kolom, tanpa foto/PII). `?ids=1,2,3` menyaring; `ids=` yang tak menyisakan angka valid balas kosong, bukan seluruh tabel. Dipakai klien sebagai cache resolusi id→nama; entitas non-aktif ikut agar nama historis di riwayat tak tampil `#<id>`. **Bukan pengganti `/all` untuk dropdown** |
| GET | `/mapel` | Semua | Detail mapel by `idPelajaran` (query param) |
| POST | `/mapel` | SuperAdmin, Admin | Tambah mata pelajaran baru |
| POST | `/mapel/update` | SuperAdmin, Admin | Update data mata pelajaran |
| DELETE | `/mapel/{id}` | SuperAdmin, Admin | Hapus mata pelajaran |

---

## Request Fields

### POST /mapel (tambah mapel)

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `kode` | ✅ | Kode unik mapel, maks **50** karakter (otomatis UPPERCASE; `mtk` = `MTK`) |
| `namaPelajaran` | ✅ | Nama mata pelajaran, maks **128** karakter |
| `keterangan` | ❌ | Deskripsi tambahan, maks **255** karakter |

Kode yang sudah dipakai → **422** *"Kode mapel sudah dipakai data lain."* — termasuk kode milik
mapel yang sudah **dihapus** (indeks unik `mapels.kode` tetap memegangnya). Melebihi batas → 422
per field. Dulu keduanya jatuh ke MySQL → **500** (temuan app 2026-10-31).

### POST /mapel/update (update mapel)

| Field | Wajib | Keterangan |
|-------|-------|------------|
| `idPelajaran` | ✅ | ID mata pelajaran yang diupdate |
| `kode` | ❌ | Kode unik mapel (maks 50; kode mapel lain → 422) |
| `namaPelajaran` | ❌ | Nama mata pelajaran (maks 128) |
| `keterangan` | ❌ | Deskripsi tambahan (maks 255) |

---

## Response Fields

**List (`GET /mapel/all`)** dan **Detail (`GET /mapel`):**

| Field | Keterangan |
|-------|------------|
| `idPelajaran` | ID unik mata pelajaran |
| `kode` | Kode mapel (uppercase) |
| `namaPelajaran` | Nama mata pelajaran |
| `keterangan` | Deskripsi tambahan (nullable) |
