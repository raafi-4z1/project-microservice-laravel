<?php

namespace Bersama;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Guru, siswa, karyawan: profil + foto, kartu absensi, PIN. Bedanya hanya konstanta di turunannya. */
abstract class KontrolerOrang extends KontrolerRekaman
{
    /**
     * Isian profil selain email & foto: kunci JSON => aturan. "required" berarti wajib saat dibuat;
     * "unik" berarti tak boleh sama dengan orang lain, termasuk yang sudah dihapus (indeks DB mencakupnya).
     * Batas panjang = lebar kolom: tanpa itu MySQL menolak dan klien menerima 500, bukan 422.
     */
    protected const ISIAN = [];

    /** Isian yang hanya ada saat mengubah. */
    protected const ISIAN_UBAH = [];

    /** Isian wajib yang saat diubah tak boleh dikirim kosong. */
    protected const TAK_KOSONG = ['jenisKelamin', 'tanggalLahir', 'tanggalMasuk'];

    /** Diisi ulang ke nilai ini saat baris terhapus dipulihkan. */
    protected const SAAT_PULIH = [];

    /** Kolom pribadi yang ikut dicari kecuali Gateway mengirim search_publik. */
    protected const CARI_PRIBADI = 'email';

    protected const AWALAN_KARTU = '';
    protected const FOTO_WAJIB = 'required';
    protected const FOTO_MIMES = 'jpeg,png,jpg,gif';

    /** Daftar berfoto berat, jadi halamannya kecil; tanpa foto dipakai klien sebagai cache nama. */
    private const MAKS_BERFOTO = 25;

    private const KARTU = ['kartu_uid' => 'kartuUid', 'kartu_status' => 'kartuStatus', 'kartu_diterbitkan_at' => 'kartuDiterbitkanAt'];

    public function store(Request $request): JsonResponse
    {
        // Email milik baris TERHAPUS dipulihkan, bukan ditolak: siswa yang pindah lalu kembali harus
        // bisa didaftarkan lagi, dan riwayatnya (nilai, kelas, absensi) ikut tertaut kembali. Karena
        // orangnya sama, NISN/NIP miliknya sendiri tak dihitung ganda; milik orang lain tetap ditolak.
        $email = is_string($request->email) ? $request->email : null;
        $request->validate([
            'email' => ['bail', 'required', 'string', 'email', 'max:50', Rule::unique(static::MODEL, 'email')->whereNull('deleted_at')],
        ] + $this->aturan(static::ISIAN, true, static::MODEL::onlyTrashed()->where('email', $email)->value('id')) + [
            'foto' => Foto::aturan(static::FOTO_WAJIB, static::FOTO_MIMES),
        ]);

        $isi  = ['email' => $email] + $this->isi($request, static::ISIAN, true);
        $baru = $request->hasFile('foto') ? Foto::simpan($request->file('foto')) : null;
        $isi += $baru ? ['foto' => $baru] : [];

        [$orang, $pulih] = $this->denganFoto($baru, function () use ($email, $isi) {
            $lama = static::MODEL::onlyTrashed()->where('email', $email)->lockForUpdate()->first();
            if (!$lama) {
                return [static::MODEL::create($isi), false, null];
            }
            $fotoLama = $lama->pathFoto();
            $lama->fill($isi + static::SAAT_PULIH)->restore();

            return [$lama, true, $fotoLama];
        });

        // `dipulihkan` diteruskan ke audit Gateway: riwayat lama ikut hidup kembali.
        return $this->response(
            'Data ' . static::SEBUTAN . ($pulih ? ' dipulihkan dari record yang sebelumnya dihapus.' : ' berhasil disimpan.'),
            201,
            [static::ID => $orang->id, 'dipulihkan' => $pulih],
        );
    }

    public function update(Request $request): JsonResponse
    {
        $isian = static::ISIAN + static::ISIAN_UBAH;
        $id    = filter_var($request->input(static::ID), FILTER_VALIDATE_INT) ?: null;
        $request->validate([
            static::ID => ['bail', 'required', 'integer', Rule::exists(static::MODEL, 'id')],
        ] + $this->aturan($isian, false, $id) + [
            'foto' => Foto::aturan('sometimes', static::FOTO_MIMES),
        ], [static::ID . '.exists' => static::SEBUTAN . ' dengan id :input tidak ada di database.']);
        if (!static::MODEL::whereKey($id)->exists()) {
            throw new Tolak('Data sudah dihapus.', 404);
        }

        // `email` kunci penghubung ke akun login (Gateway) dan tak ada transaksi lintas service:
        // mengubahnya di satu sisi memutus tautan itu tanpa galat. Pemanggil diberi tahu, bukan didiamkan.
        $isi = $this->isi($request, $isian, false);
        if (!$isi && !$request->hasFile('foto')) {
            throw new Tolak($request->filled('email') ? 'Email tidak dapat diubah di sini. Tidak ada data lain yang diperbarui.' : 'Tidak ada data yang diperbarui.', 400);
        }

        $baru = $request->hasFile('foto') ? Foto::simpan($request->file('foto')) : null;
        $isi += $baru ? ['foto' => $baru] : [];
        [$orang] = $this->denganFoto($baru, function () use ($id, $isi, $baru) {
            $kini     = static::MODEL::lockForUpdate()->find($id) ?? throw new Tolak('Data sudah dihapus.', 404);
            $fotoLama = $baru ? $kini->pathFoto() : null;
            $kini->update($isi);

            return [$kini, false, $fotoLama];
        });

        $emailLain = is_string($request->email) && strcasecmp(trim($request->email), $orang->email) !== 0;

        return $this->response(
            static::SEBUTAN . " dengan id:{$id} berhasil diupdate." . ($emailLain ? ' Email TIDAK ikut diubah — email adalah kunci penghubung ke akun login.' : ''),
            202,
            $this->namai($orang->fresh()->toArray()),
        );
    }

    /**
     * Berkas dan baris berubah bersama: foto lama dihapus hanya SESUDAH commit, foto baru dibuang
     * bila penyimpanan gagal. Jadi path di database selalu menunjuk berkas yang ada.
     *
     * @param callable():array{0:Orang,1:bool,2:?string} $simpan [baris, dipulihkan, path foto lama]
     */
    private function denganFoto(?string $baru, callable $simpan): array
    {
        try {
            // Mengunci baris yang belum ada membuat dua pendaftaran bersamaan saling menunggu: deadlock, diulang.
            $hasil = DB::transaction($simpan, 5);
        } catch (\Throwable $e) {
            Foto::hapus($baru);
            throw $e;
        }
        if ($baru) {
            Foto::hapus($hasil[2]);
        }

        return $hasil;
    }

    /** Berkas foto apa adanya. Hanya lewat endpoint ber-otorisasi ini; diskunya tak dilayani web server. */
    public function foto($id)
    {
        $path = (static::MODEL::withTrashed()->find($id) ?? throw new Tolak('Data tidak ditemukan.', 404))->pathFoto();
        $disk = Storage::disk('private');
        if (!$path || !$disk->exists($path)) {
            throw new Tolak('Foto tidak tersedia.', 404);
        }

        return response($disk->get($path), 200, [
            'Content-Type'  => $disk->mimeType($path) ?: 'image/webp',
            'Cache-Control' => 'private, max-age=86400',   // private: proxy bersama tak ikut menyimpan
        ]);
    }

    public function lookupByEmail(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|string|email']);
        $orang = static::MODEL::where('email', $request->email)->first() ?? throw new Tolak(static::SEBUTAN . ' tidak ditemukan.', 404);

        return $this->response(static::SEBUTAN . ' ditemukan.', 200, $this->ringkas($orang) + ['email' => $orang->email]);
    }

    public function lookupByKartu(Request $request): JsonResponse
    {
        $request->validate(['uid' => 'required|string|max:32']);
        $orang = static::MODEL::where('kartu_uid', $request->uid)->first() ?? throw new Tolak('Kartu tidak dikenali.', 404);

        return $this->response('Kartu ditemukan.', 200, $this->ringkas($orang) + ['kartuStatus' => $orang->kartu_status]);
    }

    /** Kartu baru menimpa UID lama, jadi kartu fisik lama otomatis mati. */
    public function terbitkanKartu(Request $request): JsonResponse
    {
        $orang = $this->temukan($request->input(static::ID));
        $orang->update(['kartu_uid' => static::AWALAN_KARTU . strtoupper(Str::random(12)), 'kartu_status' => 'aktif', 'kartu_diterbitkan_at' => now()]);

        return $this->response('Kartu diterbitkan.', 200, [static::ID => $orang->id] + $this->namai($orang->only(array_keys(self::KARTU))));
    }

    public function blokirKartu(Request $request): JsonResponse
    {
        $request->validate(['status' => 'sometimes|in:hilang,blokir']);
        $orang = $this->temukan($request->input(static::ID));
        if (!$orang->kartu_uid) {
            throw new Tolak(static::SEBUTAN . ' belum memiliki kartu.', 422);
        }
        $status = $request->input('status', 'hilang');
        $orang->update(['kartu_status' => $status]);

        return $this->response("Kartu diblokir ({$status}).", 200, [static::ID => $orang->id, 'kartuStatus' => $status]);
    }

    /** PIN absensi (dipakai saat lupa kartu), disimpan ter-hash. */
    public function setPin(Request $request): JsonResponse
    {
        $request->validate(['pin' => ['required', 'regex:/\A\d{4,6}\z/']], ['pin.regex' => 'PIN harus 4-6 digit angka.']);
        $orang = $this->temukan($request->input(static::ID));
        $orang->update(['pin_hash' => Hash::make((string) $request->pin)]);

        return $this->response('PIN absensi berhasil diatur.', 200, [static::ID => $orang->id]);
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $request->validate(['nip' => 'required|string', 'pin' => 'required|string']);
        $orang = static::MODEL::where('nip', $request->nip)->first() ?? throw new Tolak('Pegawai tidak ditemukan.', 404);
        if (!$orang->pin_hash) {
            throw new Tolak('PIN belum diatur.', 422);
        }
        if (!Hash::check($request->pin, $orang->pin_hash)) {
            throw new Tolak('PIN salah.', 401);
        }

        return $this->response('PIN valid.', 200, $this->ringkas($orang));
    }

    private function ringkas(Orang $orang): array
    {
        return [static::ID => $orang->id, 'namaLengkap' => $orang->nama_lengkap];
    }

    /** @param int|null $sendiri id yang tak dihitung saat memeriksa "unik" */
    private function aturan(array $isian, bool $baru, ?int $sendiri): array
    {
        $hasil = [];
        foreach ($isian as $kunci => $aturan) {
            $aturan = explode('|', $aturan);
            $wajib  = in_array('required', $aturan, true);
            if (!$baru && $wajib) {
                $aturan = array_diff($aturan, ['required']);
                $aturan = in_array($kunci, static::TAK_KOSONG, true) ? $aturan : ['nullable', ...$aturan];
            }
            if (!$baru || !$wajib) {
                $aturan = ['sometimes', ...$aturan];
            }
            $hasil[$kunci] = ['bail', ...array_map(
                fn ($a) => $a === 'unik' ? Rule::unique(static::MODEL, $this->kolom($kunci))->ignore($sendiri) : $a,
                array_values($aturan),
            )];
        }

        return $hasil;
    }

    /** Hanya isian yang berisi; boolean memakai has() supaya "false" bisa MENCABUT, dan default false saat dibuat. */
    private function isi(Request $request, array $isian, bool $baru): array
    {
        $hasil = [];
        foreach ($isian as $kunci => $aturan) {
            if (str_contains($aturan, 'boolean')) {
                if ($baru || $request->has($kunci)) {
                    $hasil[$this->kolom($kunci)] = $request->boolean($kunci);
                }
            } elseif ($request->filled($kunci)) {
                $hasil[$this->kolom($kunci)] = $request->input($kunci);
            }
        }

        return $hasil;
    }

    private function kolom(string $kunci): string
    {
        return array_search($kunci, static::PETA, true) ?: Str::snake($kunci);
    }

    protected function peta(): array
    {
        $kunci = array_keys(static::ISIAN + static::ISIAN_UBAH);

        return parent::peta() + self::KARTU + array_combine(array_map($this->kolom(...), $kunci), $kunci);
    }

    protected function aturanDaftar(): array
    {
        return ['foto' => 'sometimes|in:0,1', 'search_publik' => 'sometimes|in:0,1'];
    }

    /**
     * Pemanggil yang tak menerima kolom pribadi juga tak boleh mencarinya: ada/tidaknya hasil
     * memulihkan NISN atau email huruf demi huruf. Flag-nya dipasang Gateway dari token.
     */
    protected function kolomCari(Request $request): array
    {
        return $request->boolean('search_publik') ? static::CARI : [...static::CARI, static::CARI_PRIBADI];
    }

    /** foto=1: versi berkas fotonya (null bila tak ada); Gateway menyusun URL-nya dari sini. */
    protected function lengkapi(array $isi, Request $request): array
    {
        if ($request->input('foto') == 1) {
            $path = static::MODEL::toBase()->whereIn('id', array_column($isi['data'], static::ID))->pluck('foto', 'id');
            $isi['data'] = array_map(function ($r) use ($path) {
                $foto = $path[$r[static::ID]] ?? null;

                return $r + ['versiFoto' => $foto && Storage::disk('private')->exists($foto) ? hash('crc32b', $foto) : null];
            }, $isi['data']);
        }

        return $isi;
    }

    public function index(Request $request): JsonResponse
    {
        if ($request->input('foto') == 1 && (int) $request->integer('per_page') > self::MAKS_BERFOTO) {
            $request->validate(Halaman::ATURAN);
            throw new Tolak('Jumlah per halaman maksimal ' . self::MAKS_BERFOTO . ' saat memuat foto.', 422);
        }

        return parent::index($request);
    }

    protected function sisaHapus(Model $baris): array
    {
        return ['email' => $baris->email];
    }
}
