<?php

namespace App\Http\Controllers\Akademik;

use App\Http\Controllers\Controller;
use App\Services\Layanan;
use Bersama\Tolak;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akademik & absensi milik AkademikService. Alamat di Gateway sama dengan di service (kecuali raport,
 * yang di sana ada di bawah nilai/), jadi rute yang hanya meneruskan cukup disebut di tabel BACA dan
 * TULIS. Siapa yang boleh memanggilnya ada di routes/api.php.
 */
class AkademikController extends Controller
{
    private const PERIODE = ['tahun_ajaran', 'semester'];
    private const RIWAYAT = [...self::PERIODE, 'page', 'per_page'];
    private const JADWAL  = [...self::PERIODE, 'tanggal'];
    private const REKAP   = [...self::PERIODE, 'tanggal_dari', 'tanggal_sampai'];
    private const RELASI  = ['guruId' => 'namaGuru', 'mapelId' => 'namaMapel', 'kelasId' => 'namaKelas'];
    private const SISWA   = ['siswaId' => 'namaLengkap'];
    private const KELAS   = ['kelasId' => 'namaKelas'];

    /**
     * rute => [parameter query yang boleh lewat, nama yang disisipkan (id => field), batasi guru?].
     * "batasi guru": id guru pemanggil dikirim, dan service membatasinya ke kelas/mapelnya sendiri.
     */
    public const BACA = [
        'kelas/{kelas_id}/siswa'                          => [self::PERIODE, self::SISWA],
        'kelas/{kelas_id}/siswa/riwayat'                  => [self::RIWAYAT, self::SISWA],
        'siswa/{siswa_id}/kelas'                          => [self::PERIODE, self::KELAS],
        'siswa/{siswa_id}/kelas/riwayat'                  => [self::RIWAYAT, self::KELAS],
        'kelas/{kelas_id}/pengampu'                       => [self::PERIODE, self::RELASI],
        'guru/{guru_id}/mapel'                            => [self::PERIODE, self::RELASI],
        'guru/{guru_id}/mapel/riwayat'                    => [self::RIWAYAT, self::RELASI],
        'mapel/{mapel_id}/guru'                           => [['kelas_id', ...self::PERIODE], self::RELASI],
        'mapel/{mapel_id}/guru/riwayat'                   => [['kelas_id', ...self::RIWAYAT], self::RELASI],
        'kelas/{kelas_id}/wali'                           => [self::PERIODE],
        'guru/{guru_id}/wali'                             => [self::PERIODE],
        'semester/aktif'                                  => [],
        'semester/riwayat'                                => [],
        'jam'                                             => [['tanggal', 'hari', 'periode_id']],
        'jadwal/pengampu/{pengampu_id}'                   => [['tanggal'], self::RELASI],
        'jadwal/pengampu/{pengampu_id}/riwayat'           => [['tanggal'], self::RELASI],
        'jadwal/kelas/{kelas_id}'                         => [self::JADWAL, self::RELASI],
        'jadwal/kelas/{kelas_id}/riwayat'                 => [self::JADWAL, self::RELASI],
        'jadwal/guru/{guru_id}'                           => [self::JADWAL, self::RELASI],
        'jadwal/guru/{guru_id}/riwayat'                   => [self::JADWAL, self::RELASI],
        'jadwal/siswa/{siswa_id}'                         => [self::JADWAL, self::RELASI],
        'periode'                                         => [[...self::PERIODE, 'jenis']],
        'periode/aktif'                                   => [['tanggal']],
        'acara'                                           => [['dari', 'sampai', 'kategori']],
        'pengaturan-absensi'                              => [self::PERIODE],
        'pengaturan-absensi/efektif'                      => [self::JADWAL],
        'pengaturan-nilai'                                => [self::PERIODE],
        'nilai/pengampu/{pengampu_id}'                    => [[], [], true],
        'nilai/kelas/{kelas_id}'                          => [self::PERIODE, [], true],
        'nilai/siswa/{siswa_id}'                          => [self::PERIODE],
        'nilai/ranking/kelas/{kelas_id}'                  => [self::PERIODE, [], true],
        'raport/kelas/{kelas_id}'                         => [self::PERIODE, [], true],
        'raport/siswa/{siswa_id}'                         => [self::PERIODE],
        'absensi/keluar'                                  => [['tanggal', 'siswa_id'], [], true],
        'absensi/pelajaran/sekarang'                      => [[], self::SISWA, true],
        'absensi/pelajaran/{jadwal_id}/siswa'             => [['tanggal'], self::SISWA, true],
        'absensi/rekap/harian/kelas/{kelas_id}'           => [self::REKAP, self::SISWA, true],
        'absensi/rekap/harian/siswa/{siswa_id}'           => [self::REKAP],
        'absensi/rekap/pelajaran/siswa/{siswa_id}'        => [self::REKAP],
        'absensi/rekap/pegawai/{subjek_tipe}/{subjek_id}' => [self::REKAP],
    ];

    /** rute => [sumber di audit, kunci id baru di respons, field yang dicatat saat dibuat, saat diubah]. */
    public const TULIS = [
        'wali'               => ['wali_kelas', 'idWaliKelas', ['guru_id', 'kelas_id', ...self::PERIODE], ['guru_id']],
        'pengampu'           => ['pengampu_mapel', 'idPengampuMapel', ['guru_id', 'mapel_id', 'kelas_id', ...self::PERIODE], ['guru_id']],
        'jam'                => ['jam_pelajaran', 'idJam', ['ke', 'jam_mulai', 'jam_selesai'], ['ke', 'jam_mulai', 'jam_selesai']],
        'jadwal'             => ['jadwal_pelajaran', 'idJadwal', ['pengampu_mapel_id', 'hari'], ['hari', 'jam_mulai_id', 'jam_selesai_id', 'ruangan', 'catatan']],
        'periode'            => ['periode_khusus', 'idPeriode', ['nama', 'jenis', 'berlaku_dari', 'berlaku_sampai'], ['nama', 'jenis', 'berlaku_dari', 'berlaku_sampai', 'kbm_normal']],
        'acara'              => ['acara', 'idAcara', ['judul', 'kategori', 'tanggal_mulai', 'tanggal_selesai'], ['judul', 'kategori', 'tanggal_mulai', 'tanggal_selesai']],
        'pengaturan-nilai'   => ['pengaturan_nilai', 'idPengaturan', [...self::PERIODE, 'bobot_harian', 'bobot_uts', 'bobot_uas'], ['bobot_harian', 'bobot_uts', 'bobot_uas']],
        'pengaturan-absensi' => ['pengaturan_absensi', 'idPengaturanAbsensi', [...self::PERIODE, 'periode_id', 'batas_terlambat_siswa', 'batas_terlambat_pegawai'], ['batas_terlambat_siswa', 'batas_terlambat_pegawai', 'durasi_pin_window_menit']],
        'nilai'              => ['nilai', 'idNilai', ['siswa_kelas_id', 'pengampu_mapel_id'], ['nilai_harian_1', 'nilai_harian_2', 'nilai_harian_3', 'nilai_harian_4', 'nilai_harian_5', 'nilai_harian', 'nilai_uts', 'nilai_uas']],
        'kelas/assign'       => ['siswa_kelas', 'idSiswaKelas', ['siswa_id', 'kelas_id', ...self::PERIODE], ['kelas_id']],
    ];

    /** Id milik service lain: field => [service, kunci id, pesan bila tak ada]. */
    private const RUJUKAN = [
        'siswa_id' => ['siswa', 'idSiswa', 'Siswa tidak ditemukan atau sudah tidak aktif.'],
        'guru_id'  => ['guru', 'idGuru', 'Guru tidak ditemukan atau sudah tidak aktif.'],
        'mapel_id' => ['mapel', 'idPelajaran', 'Mata pelajaran tidak ditemukan.'],
        'kelas_id' => ['class', 'idKelas', 'Kelas tidak ditemukan.'],
    ];

    /** Field id di respons => [service, kunci id, kunci nama di /nama]. */
    private const SUMBER_NAMA = [
        'siswaId' => ['siswa', 'idSiswa', 'namaLengkap'],
        'guruId'  => ['guru', 'idGuru', 'namaLengkap'],
        'mapelId' => ['mapel', 'idPelajaran', 'namaPelajaran'],
        'kelasId' => ['class', 'idKelas', 'namaKelas'],
    ];

    // ─── Baca ───────────────────────────────────────────────────────────────────

    public function baca(Request $request): Response
    {
        return $this->ambil($request, Str::after($request->route()->uri(), 'akademik/'), Str::after($request->path(), 'akademik/'));
    }

    /** Pengelola; Siswa hanya jadwalnya sendiri. */
    public function jadwalSiswa(Request $request): Response
    {
        if ($request->user()->role === 'Siswa' && $this->siswaSaya($request) !== (int) $request->route('siswa_id')) {
            throw new Tolak('Anda tidak berhak mengakses fitur ini.', 403);
        }

        return $this->baca($request);
    }

    /** {sesuatu}/saya — Siswa melihat miliknya sendiri; idnya dari token, bukan dari klien. */
    public function milikSiswa(Request $request): Response
    {
        $bagian = Str::between($request->path(), 'akademik/', '/saya') . '/siswa/';

        return $this->ambil($request, "{$bagian}{siswa_id}", $bagian . $this->siswaSaya($request));
    }

    public function rankingSaya(Request $request): Response
    {
        $siswaId = $this->siswaSaya($request);
        $kelasId = $this->akademik()->data("siswa/{$siswaId}/kelas", $request->only(self::PERIODE))[0]['kelasId']
            ?? throw new Tolak('Siswa belum terdaftar di kelas untuk semester ini.', 404);

        // X-Siswa-Id: service hanya mengembalikan posisi siswa ini.
        return $this->akademik()->kirim('GET', "nilai/ranking/kelas/{$kelasId}", $request->only(self::PERIODE), ['X-Siswa-Id' => $siswaId]);
    }

    /** Rekap pegawai pemilik token: guru dulu, lalu karyawan. */
    public function rekapPegawaiSaya(Request $request): Response
    {
        $email = ['email' => $request->user()->email];
        if ($guru = Layanan::dari('guru')->data('lookup', $email)) {
            $path = "guru/{$guru['idGuru']}";
        } elseif ($karyawan = Layanan::dari('karyawan')->data('lookup', $email)) {
            $path = "karyawan/{$karyawan['idKaryawan']}";
        } else {
            throw new Tolak('Akun ini tidak terhubung ke data guru maupun karyawan.', 404);
        }

        return $this->akademik()->kirim('GET', "absensi/rekap/pegawai/{$path}", $request->only(self::REKAP));
    }

    /** Siswa yang belum punya kelas pada satu semester (bawaan: semester aktif). */
    public function siswaBelumTerdaftar(Request $request): Response
    {
        [$ta, $sem] = $this->periode($request, 'Semester aktif tidak ditemukan.', 404);
        $terdaftar  = $this->akademik()->data('siswa-kelas/terdaftar', ['tahun_ajaran' => $ta, 'semester' => $sem])
            ?? throw new \RuntimeException('Gagal mengambil data siswa terdaftar.');
        $semua = Layanan::dari('siswa')->semua('all') ?? throw new \RuntimeException('Gagal mengambil data siswa.');
        $sudah = array_flip($terdaftar);
        $belum = array_values(array_filter($semua, fn ($s) => !isset($sudah[$s['idSiswa']])));

        return $this->response('Siswa belum terdaftar di kelas.', 200, [
            'tahun_ajaran'    => $ta,
            'semester'        => (int) $sem,
            'total_siswa'     => count($semua),
            'total_terdaftar' => count($terdaftar),
            'total_belum'     => count($belum),
            'siswa'           => $belum,
        ]);
    }

    // ─── Tulis ──────────────────────────────────────────────────────────────────

    public function tulis(Request $request): Response
    {
        $rute = Str::before(Str::after($request->route()->uri(), 'akademik/'), '/{id}');
        if (in_array($rute, ['wali', 'pengampu'], true)) {
            $this->rujukan($request);
        }

        return $this->laksanakan($request, $rute, $request->all(), $rute === 'nilai' ? $this->guruSaya($request) : []);
    }

    /** Tempatkan/pindahkan siswa: batas kelasnya diambil dari ClassMicroservices, bukan dari klien. */
    public function tempatkan(Request $request): Response
    {
        if (!$request->filled('kelas_id')) {
            throw new Tolak('Kelas wajib dipilih.', 422);
        }
        $kelas = $this->rujukan($request)['kelas_id'];

        return $this->laksanakan($request, 'kelas/assign', ['limit_siswa' => $kelas['limitSiswa']] + $request->all());
    }

    public function setSemesterAktif(Request $request): Response
    {
        $r = $this->akademik()->kirim('POST', 'semester/aktif', $request->all());

        // 201 = semester baru, 200 = semester lama dihidupkan lagi; dua-duanya mengganti semester aktif.
        return $this->bilaBerhasil($r, fn ($data) => $this->audit(
            $r->getStatusCode() === 201 ? 'created' : 'activated', 'semester_aktif', $data['idSemesterAktif'] ?? null, $request->only(self::PERIODE),
        ));
    }

    /** Guru menandai absensi siswa di jam pelajarannya. */
    public function tandaiPelajaran(Request $request): Response
    {
        return $this->bilaBerhasil(
            $this->akademik()->kirim('POST', 'absensi/pelajaran/tandai', $request->all(), $this->guruSaya($request)),
            fn ($data) => $this->audit('updated', 'absensi_pelajaran', $request->jadwal_id, array_intersect_key($data, ['tanggal' => 1, 'tersimpan' => 1])),
        );
    }

    /** Izin keluar disetujui wali kelas (dicek service lewat id gurunya) atau Admin. */
    public function catatKeluar(Request $request): Response
    {
        return $this->bilaBerhasil(
            $this->akademik()->kirim('POST', 'absensi/keluar', $request->all(), ['X-User-Id' => $request->user()->id] + $this->guruSaya($request)),
            fn ($data) => $this->audit('created', 'absensi_keluar', $data['idKeluar'] ?? null, $request->only(['siswa_id', 'jenis'])),
        );
    }

    /** Batalkan izin keluar: service mengizinkan Admin, atau guru yang dulu menyetujuinya (dicocokkan lewat X-User-Id). */
    public function batalKeluar(Request $request, $id): Response
    {
        return $this->bilaBerhasil(
            $this->akademik()->kirim('DELETE', "absensi/keluar/{$id}", [], ['X-User-Id' => $request->user()->id] + $this->guruSaya($request)),
            fn () => $this->audit('deleted', 'absensi_keluar', $id),
        );
    }

    private function laksanakan(Request $request, string $rute, array $isi, array $header = []): Response
    {
        [$sumber, $kunciId, $saatBuat, $saatUbah] = self::TULIS[$rute];
        $id     = $request->route('id');
        $method = $request->method();
        [$aksi, $catat] = ['POST' => ['created', $saatBuat], 'PATCH' => ['updated', $saatUbah], 'DELETE' => ['deleted', []]][$method];

        return $this->bilaBerhasil(
            $this->akademik()->kirim($method, rtrim("{$rute}/{$id}", '/'), $method === 'DELETE' ? [] : $isi, $header),
            fn ($data) => $this->audit($aksi, $sumber, $id ?? $data[$kunciId] ?? null, $request->only($catat)),
        );
    }

    // ─── Pembantu ───────────────────────────────────────────────────────────────

    private function akademik(): Layanan
    {
        return Layanan::dari('akademik');
    }

    private function ambil(Request $request, string $rute, string $path): Response
    {
        [$query, $nama, $batasiGuru] = self::BACA[$rute] + [[], [], false];
        $header = $batasiGuru ? $this->guruSaya($request) : [];
        $r      = $this->akademik()->kirim('GET', preg_replace('#^raport/#', 'nilai/raport/', $path), $request->only($query), $header);

        return $nama ? $this->ubahData($r, fn ($data) => $this->denganNama($data, $nama)) : $r;
    }

    /**
     * AkademikService hanya menyimpan id; namanya milik service lain. Diambil satu panggilan per JENIS
     * (bukan per baris), termasuk yang sudah dihapus: riwayat justru berisi mereka.
     * Service yang sedang mati tak menggagalkan respons, barisnya hanya tampil tanpa nama.
     */
    private function denganNama(array $data, array $peta): array
    {
        // Tiga bentuk: array datar, amplop paginasi (`data`), dan objek berisi `siswa`.
        $di    = array_is_list($data) ? null : (isset($data['data']) ? 'data' : 'siswa');
        $baris = $di === null ? $data : ($data[$di] ?? []);
        foreach ($peta as $field => $tujuan) {
            [$service, $kunciId, $kunciNama] = self::SUMBER_NAMA[$field];
            $ids = array_values(array_unique(array_filter(array_map('intval', array_column($baris, $field)))));
            if (($nama = Layanan::dari($service)->nama($ids)) === null) {
                continue;
            }
            $kamus = array_column($nama, $kunciNama, $kunciId);
            foreach ($baris as $i => $b) {
                if (!empty($b[$field])) {
                    $baris[$i][$tujuan] = $kamus[(int) $b[$field]] ?? null;
                }
            }
        }
        if ($di === null) {
            return $baris;
        }

        return isset($data[$di]) ? array_replace($data, [$di => $baris]) : $data;
    }

    /**
     * Pastikan id milik service lain yang dikirim benar-benar ada (dan belum dihapus).
     *
     * @return array<string,array> field => datanya
     */
    private function rujukan(Request $request): array
    {
        $hasil = [];
        foreach (self::RUJUKAN as $field => [$service, $kunci, $pesan]) {
            if ($request->filled($field)) {
                $hasil[$field] = Layanan::dari($service)->data('', [$kunci => $request->input($field)]) ?? throw new Tolak($pesan, 404);
            }
        }

        return $hasil;
    }

    /** [tahun ajaran, semester] dari klien, sisanya dari semester aktif. */
    protected function periode(Request $request, string $pesan, int $kode): array
    {
        $request->validate(self::FILTER_PERIODE, self::PESAN_PERIODE);
        [$ta, $sem] = [$request->input('tahun_ajaran'), $request->input('semester')];
        if (!$ta || !$sem) {
            $aktif = $this->akademik()->data('semester/aktif') ?: throw new Tolak($pesan, $kode);
            [$ta, $sem] = [$ta ?: $aktif['tahunAjaran'], $sem ?: $aktif['semester']];
        }

        return [$ta, $sem];
    }

    /** X-Guru-Id untuk role Guru; pengelola tak dibatasi, jadi kosong. */
    private function guruSaya(Request $request): array
    {
        if ($request->user()->role !== 'Guru') {
            return [];
        }
        $guru = Layanan::dari('guru')->data('lookup', ['email' => $request->user()->email]) ?? throw new Tolak('Profil guru tidak ditemukan untuk akun ini.', 404);

        return ['X-Guru-Id' => $guru['idGuru']];
    }

    private function siswaSaya(Request $request): int
    {
        $siswa = Layanan::dari('siswa')->data('lookup', ['email' => $request->user()->email]) ?? throw new Tolak('Profil siswa tidak ditemukan untuk akun ini.', 404);

        return (int) $siswa['idSiswa'];
    }
}
