<?php

namespace App\Http\Controllers\Master;

use App\Models\User;
use App\Services\Layanan;
use App\Services\UserService;
use Bersama\Tolak;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guru, siswa, karyawan: record di service + akun login di Gateway, dihubungkan lewat email.
 *
 * Direktorinya info sekolah yang boleh dibuka, tapi data pribadi (NIK, NISN, email, alamat, telepon,
 * orang tua) hanya untuk yang berhak. Disaring DI SERVER dan dengan daftar yang BOLEH keluar: kolom
 * baru di service otomatis tersaring, bukan otomatis bocor.
 */
abstract class OrangController extends MasterController
{
    protected const SARING = ['page', 'per_page', 'search', 'foto'];

    /** Role akun login yang dibuat bersama record-nya. */
    protected const ROLE = '';

    /** Field untuk pemanggil yang tak berhak atas data pribadi. */
    protected const PUBLIK = [];

    /** Field tambahan HANYA di baris milik pemanggil (app mengenali "guru saya" dari email itu). */
    protected const MILIK_SENDIRI = ['email'];

    public function __construct(protected UserService $akun)
    {
    }

    protected function bolehPribadi(User $u): bool
    {
        return $u->isPengelola();
    }

    public function index(Request $request): Response
    {
        $penuh = $this->bolehPribadi($request->user());
        // Membuang kolom dari respons saja tak cukup: selama masih bisa dicari, ada/tidaknya hasil
        // memulihkan NISN atau email huruf demi huruf.
        $r = $this->layanan()->kirim('GET', 'all', $request->only(static::SARING) + ($penuh ? [] : ['search_publik' => '1']));

        return $this->ubahData($r, function (array $halaman) use ($penuh) {
            $halaman['data'] = array_map(fn ($b) => $this->saring($this->urlFoto($b), $penuh, static::MILIK_SENDIRI), $halaman['data']);

            return $halaman;
        });
    }

    public function show(Request $request): Response
    {
        $r = parent::show($request);
        // Record milik pemanggil sendiri tak disaring: yang dilindungi adalah data ORANG LAIN.
        return $this->bolehPribadi($request->user()) ? $r : $this->ubahData($r, fn ($data) => $this->saring($data, false, array_keys($data)));
    }

    public function store(Request $request): Response
    {
        // Diperiksa SEBELUM record dibuat; sesudahnya record terlanjur tersimpan tanpa akun.
        if (is_string($request->email) && $this->akun->emailDipakaiAktif($request->email)) {
            throw new Tolak('Email sudah terpakai akun lain yang masih aktif. Pakai email berbeda.', 422);
        }
        $r = $this->layanan()->kirim('POST', '', $this->isiBuat($request));
        if ($r->getStatusCode() !== 201) {
            return $r;
        }
        ['resMsg' => $pesan, 'data' => $data] = Layanan::isi($r);

        try {
            [$akun, $pulih, $password] = $this->akun->create($request->namaLengkap, $request->email, static::ROLE, $this->adminSekolah($request));
        } catch (\Throwable $e) {
            // Tak ada transaksi lintas service: batalkan record-nya supaya tak ada orang tanpa akun.
            $this->layanan()->kirim('DELETE', $data[static::ID]);
            throw $e;
        }
        $this->auditBuat($request, $data, $this->catatanHak($request, true));
        if ($pulih) {
            // Identitas lama hidup kembali: kelak harus terjawab kenapa akun ini ada lagi.
            $this->audit('restored', 'user', $akun->id, ['email' => $akun->email, 'roleBaru' => $akun->role, 'tokenDicabut' => 'true']);
        }

        // Satu-satunya kesempatan admin melihat password awal: tak disimpan polos, tak masuk log.
        return $this->response($pesan, 201, $data + ['passwordAwal' => $password])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request): Response
    {
        return $this->bilaBerhasil($this->layanan()->kirim('POST', 'update', $this->isiUbah($request)), function ($data) use ($request) {
            if ($request->filled('namaLengkap')) {
                $this->akun->update($data['email'], $request->namaLengkap);
            }
            $this->sesudahUbah($request, $data);
            $this->auditUbah($request, $this->catatanHak($request, false));
        });
    }

    public function destroy(Request $request, $id): Response
    {
        $ada = $this->layanan()->kirim('GET', '', [static::ID => $id]);
        if ($ada->getStatusCode() !== 200) {
            return $ada;
        }
        $email  = Layanan::isi($ada)['data']['email'];
        $target = User::where('email', $email)->first();
        $saya   = $request->user();
        // Menghapus record ikut menghapus akunnya, jadi batasnya sama dengan DELETE /users/{id}.
        if ($saya->role === 'Admin' && in_array($target?->role, ['Admin', 'SuperAdmin'], true)) {
            throw new Tolak('Admin tidak dapat menghapus data milik Admin atau SuperAdmin.', 403);
        }
        if ($saya->isAdminSekolah() && $target?->isAdminSekolah()) {
            throw new Tolak('Administrator Sekolah tidak dapat menghapus sesama Administrator Sekolah.', 403);
        }

        // Akun dihapus lebih dulu di dalam transaksi: kalau service menolak, akunnya kembali; kalau
        // penghapusan akun gagal, record-nya belum tersentuh. Dulu urutan sebaliknya bisa
        // menyisakan akun yang tetap bisa login untuk orang yang datanya sudah dihapus.
        return DB::transaction(function () use ($id, $email) {
            $this->akun->delete($email);
            $r = $this->layanan()->kirim('DELETE', $id);
            if (!$r->isSuccessful()) {
                throw new HttpResponseException($r);
            }
            $this->audit('deleted', static::SUMBER, $id, ['email' => $email]);

            return $r;
        });
    }

    public function terbitkanKartu(Request $request): Response
    {
        return $this->kartu($request, 'terbitkan', ['kartu' => 'diterbitkan']);
    }

    public function blokirKartu(Request $request): Response
    {
        return $this->kartu($request, 'blokir', ['kartu' => 'diblokir', 'status' => $request->input('status', 'hilang')]);
    }

    private function kartu(Request $request, string $aksi, array $catatan): Response
    {
        return $this->bilaBerhasil(
            $this->layanan()->kirim('POST', "kartu/{$aksi}", $request->all()),
            fn () => $this->audit('updated', static::SUMBER, $request->input(static::ID), $catatan),
        );
    }

    /** Berkas foto. URL di daftar memuat versi berkasnya, jadi boleh disimpan klien selama-lamanya. */
    public function foto(Request $request, $id): Response
    {
        $r = $this->layanan()->kirim('GET', "foto/{$id}");

        return $r->isSuccessful() && $request->filled('v') ? $r->header('Cache-Control', 'private, max-age=31536000, immutable') : $r;
    }

    /** Payload ke service; turunannya menyaring penanda istimewa. */
    protected function isiBuat(Request $request): array
    {
        return $request->all();
    }

    protected function isiUbah(Request $request): array
    {
        return $request->all();
    }

    protected function adminSekolah(Request $request): bool
    {
        return false;
    }

    protected function sesudahUbah(Request $request, array $data): void
    {
    }

    /** Pemberian hak istimewa yang harus terekam di audit. */
    protected function catatanHak(Request $request, bool $baru): array
    {
        return [];
    }

    /** @param list<string> $milikSendiri field tambahan bila baris ini milik pemanggil */
    private function saring(array $baris, bool $penuh, array $milikSendiri): array
    {
        if ($penuh) {
            return $baris;
        }
        // Dicocokkan lewat email di payload SERVICE vs akun di token, bukan id kiriman klien. Tak peka
        // huruf besar, sama dengan indeks unik email di MySQL.
        $email  = is_string($baris['email'] ?? null) ? mb_strtolower(trim($baris['email'])) : '';
        $sendiri = $email !== '' && $email === mb_strtolower(trim((string) auth()->user()->email));

        return array_intersect_key($baris, array_flip([...static::PUBLIK, ...($sendiri ? $milikSendiri : [])]));
    }

    /**
     * Penanda foto dari service -> URL yang bisa dipanggil klien. Menunjuk endpoint ber-autentikasi,
     * bukan /storage. `v` berubah setiap foto diganti: klien menyimpan gambar menurut URL-nya, dan
     * tanpa `v` foto lama terus tampil.
     */
    private function urlFoto(array $baris): array
    {
        if (array_key_exists('versiFoto', $baris)) {
            $baris['foto'] = $baris['versiFoto'] ? '/api/' . static::LAYANAN . '/foto/' . $baris[static::ID] . '?v=' . $baris['versiFoto'] : null;
            unset($baris['versiFoto']);
        }

        return $baris;
    }
}
