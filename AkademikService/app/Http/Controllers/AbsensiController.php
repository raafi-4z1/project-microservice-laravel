<?php

namespace App\Http\Controllers;

use App\Models\AbsensiHarian;
use App\Models\AbsensiKeluar;
use App\Models\AbsensiPegawai;
use App\Models\AbsensiPelajaran;
use App\Models\JadwalPelajaran;
use App\Models\JamPelajaran;
use App\Models\PengaturanAbsensi;
use App\Models\PeriodeKhusus;
use App\Models\SemesterAktif;
use App\Models\SiswaKelas;
use App\Models\WaliKelas;
use App\Traits\OtorisasiGuru;
use Bersama\Tolak;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Pencatatan absensi. Waktunya selalu jam SERVER (WIB), bukan jam yang dikirim terminal, agar tak
 * bisa dimanipulasi. Satu catatan per subjek per hari: scan ulang mengembalikan catatan pertama.
 */
class AbsensiController extends Controller
{
    use OtorisasiGuru;

    private const STATUS_HARIAN    = ['hadir', 'terlambat', 'izin', 'sakit', 'alpa'];
    private const STATUS_PELAJARAN = ['hadir', 'izin', 'sakit', 'alpa'];
    private const STATUS_PEGAWAI   = ['hadir', 'terlambat', 'izin', 'sakit', 'dinas_luar', 'alpa'];

    private const ID = 'nullable|integer|min:1';

    // ── Scan masuk ───────────────────────────────────────────────────────────

    public function scanSiswa(Request $request)
    {
        $d = $request->validate(['siswa_id' => 'required|integer|min:1', 'terminal_id' => self::ID, 'metode' => 'nullable|in:scan,manual', 'dicatat_oleh' => self::ID]);
        $semester = SemesterAktif::aktifAtauTolak();

        return $this->masuk(AbsensiHarian::class, ['siswa_id' => $d['siswa_id']], $d + [
            'tahun_ajaran' => $semester->tahun_ajaran, 'semester' => $semester->semester,
        ], $semester, 'Siswa');
    }

    public function scanPegawai(Request $request)
    {
        $d = $request->validate([
            'subjek_tipe' => 'required|in:guru,karyawan', 'subjek_id' => 'required|integer|min:1', 'terminal_id' => self::ID,
            'metode' => 'nullable|in:scan,pin,manual', 'pin_window_id' => self::ID, 'dicatat_oleh' => self::ID,
        ]);

        return $this->masuk(AbsensiPegawai::class, ['subjek_tipe' => $d['subjek_tipe'], 'subjek_id' => $d['subjek_id']], $d, SemesterAktif::aktifAtauTolak(), 'Pegawai');
    }

    private function masuk(string $model, array $subjek, array $isi, SemesterAktif $semester, string $sebutan)
    {
        $kini    = now();
        $tanggal = $kini->toDateString();
        $ambang  = PengaturanAbsensi::efektif($semester->tahun_ajaran, $semester->semester, PeriodeKhusus::untukTanggal($tanggal)?->id)
            ?? new PengaturanAbsensi(PengaturanAbsensi::BAWAAN);
        $batas   = Carbon::parse("{$tanggal} " . $ambang->{'batas_terlambat_' . strtolower($sebutan)});

        // Dua tempelan kartu bersamaan: firstOrCreate membaca ulang baris yang menang di indeks unik.
        $r = $model::firstOrCreate($subjek + ['tanggal' => $tanggal], [
            'metode' => $isi['metode'] ?? 'scan', 'jam_masuk' => $kini, 'status' => $kini->lte($batas) ? 'hadir' : 'terlambat',
        ] + $isi);

        return $this->response(
            match (true) {
                !$r->wasRecentlyCreated     => "{$sebutan} sudah absen masuk hari ini.",
                $r->status === 'terlambat' => 'Absen tercatat — TERLAMBAT.',
                default                    => 'Absen masuk tercatat.',
            },
            $r->wasRecentlyCreated ? 201 : 200,
            ['idAbsensi' => $r->id] + ($r instanceof AbsensiHarian ? ['subjek' => 'siswa', 'siswaId' => $r->siswa_id] : ['subjek' => $r->subjek_tipe, 'subjekId' => $r->subjek_id]) + [
                'tanggal' => $r->tanggal->toDateString(), 'jamMasuk' => $r->jam_masuk?->toDateTimeString(), 'status' => $r->status,
                'metode' => $r->metode, 'terminalId' => $r->terminal_id, 'sudahAbsen' => !$r->wasRecentlyCreated,
            ]
        );
    }

    // ── Absensi per pelajaran (guru menceklis siswa di jam pelajarannya) ──────

    /** Jadwal guru yang berlangsung SEKARANG + siswanya; [] bila tidak ada. */
    public function pelajaranSekarang(Request $request)
    {
        $guruId   = $this->guruId($request) ?? (int) ($request->validate(['guru_id' => self::ID])['guru_id'] ?? 0) ?: throw new Tolak('guru_id tidak diketahui.');
        $semester = SemesterAktif::aktifAtauTolak();
        $kini     = now();
        $hari     = self::hari($kini);
        $jam      = $kini->format('H:i:s');
        if ($kini->isWeekend()) {
            return $this->response('Bukan hari sekolah.');
        }
        $periode = PeriodeKhusus::untukTanggal($kini->toDateString());
        if ($periode && !$periode->kbm_normal) {
            return $this->response("{$periode->nama}: KBM normal tidak berjalan, absensi pelajaran nonaktif.");
        }

        $peta   = JamPelajaran::peta($periode?->id);
        $jadwal = JadwalPelajaran::with(['jamMulai', 'jamSelesai', 'pengampuMapel'])->where('hari', $hari)
            ->whereHas('pengampuMapel', fn ($q) => $q->where(['guru_id' => $guruId, 'tahun_ajaran' => $semester->tahun_ajaran, 'semester' => $semester->semester]))
            ->get()
            ->first(function ($j) use ($peta, $hari, $jam) {
                $mulai   = JamPelajaran::slot($peta, $hari, $j->jamMulai?->ke);
                $selesai = JamPelajaran::slot($peta, $hari, $j->jamSelesai?->ke);

                return $mulai && $selesai && $mulai->jam_mulai <= $jam && $selesai->jam_selesai >= $jam;
            });

        return $jadwal
            ? $this->response('Jam pelajaran berlangsung.', 200, $this->lembarAbsen($jadwal, $kini->toDateString(), $peta))
            : $this->response('Tidak ada jam pelajaran Anda saat ini.');
    }

    public function daftarSiswaJadwal(Request $request, $jadwalId)
    {
        $tanggal = $this->tanggal($request);
        $jadwal  = $this->jadwalGuru($request, $jadwalId);

        return $this->response("Daftar siswa jadwal id:{$jadwalId}.", 200,
            $this->lembarAbsen($jadwal, $tanggal, JamPelajaran::peta(PeriodeKhusus::untukTanggal($tanggal)?->id)));
    }

    public function tandaiPelajaran(Request $request)
    {
        $d = $request->validate([
            'jadwal_id'            => 'required|integer|min:1',
            'tanggal'              => self::ATURAN_TANGGAL,
            'absensi'              => 'required|array|min:1',
            'absensi.*.siswa_id'   => 'required|integer|min:1',
            'absensi.*.status'     => 'required|in:' . implode(',', self::STATUS_PELAJARAN),
            'absensi.*.keterangan' => 'nullable|string|max:255',
        ]);
        $tanggal  = $d['tanggal'] ?? now()->toDateString();
        $jadwal   = $this->jadwalGuru($request, $d['jadwal_id']);
        $pengampu = $jadwal->pengampuMapel;

        // Hanya siswa kelas ini. Siswa yang dikirim dua kali: kiriman terakhir yang berlaku.
        $anggota  = $this->anggota($pengampu)->flip();
        $dilewati = [];
        $baris    = [];
        foreach ($d['absensi'] as $a) {
            if (!$anggota->has($a['siswa_id'])) {
                $dilewati[] = $a['siswa_id'];
                continue;
            }
            $baris[(int) $a['siswa_id']] = [
                'jadwal_id' => $jadwal->id, 'siswa_id' => (int) $a['siswa_id'], 'tanggal' => $tanggal, 'status' => $a['status'],
                'keterangan' => $a['keterangan'] ?? null, 'dicatat_oleh' => $this->guruId($request),
                'tahun_ajaran' => $pengampu->tahun_ajaran, 'semester' => $pengampu->semester,
            ];
        }
        AbsensiPelajaran::upsert(array_values($baris), ['jadwal_id', 'siswa_id', 'tanggal'], ['status', 'keterangan', 'dicatat_oleh', 'tahun_ajaran', 'semester']);

        return $this->response('Absensi pelajaran tersimpan.', 200, [
            'jadwalId' => $jadwal->id, 'tanggal' => $tanggal, 'tersimpan' => count($d['absensi']) - count($dilewati), 'dilewati' => $dilewati,
        ]);
    }

    private function jadwalGuru(Request $request, $id): JadwalPelajaran
    {
        $jadwal = JadwalPelajaran::with(['jamMulai', 'jamSelesai', 'pengampuMapel'])->whereHas('pengampuMapel')->find($id)
            ?? throw new Tolak("Jadwal pelajaran id:{$id} tidak ditemukan.", 404);
        $guruId = $this->guruId($request);
        if ($guruId && (int) $jadwal->pengampuMapel->guru_id !== $guruId) {
            throw new Tolak('Bukan jam pelajaran Anda.', 403);
        }

        return $jadwal;
    }

    /** @return Collection<int,int> siswa_id anggota kelas penugasan itu pada semesternya */
    private function anggota($pengampu): Collection
    {
        return SiswaKelas::where(['kelas_id' => $pengampu->kelas_id, 'tahun_ajaran' => $pengampu->tahun_ajaran, 'semester' => $pengampu->semester])->pluck('siswa_id');
    }

    private function lembarAbsen(JadwalPelajaran $j, string $tanggal, array $peta): array
    {
        $pm      = $j->pengampuMapel;
        $mulai   = JamPelajaran::slot($peta, $j->hari, $j->jamMulai?->ke);
        $selesai = JamPelajaran::slot($peta, $j->hari, $j->jamSelesai?->ke);
        $tanda   = AbsensiPelajaran::where('jadwal_id', $j->id)->where('tanggal', $tanggal)->get()->keyBy('siswa_id');

        return [
            'jadwalId'    => $j->id,
            'guruId'      => $pm->guru_id,
            'mapelId'     => $pm->mapel_id,
            'kelasId'     => $pm->kelas_id,
            'hari'        => $j->hari,
            'keMulai'     => $j->jamMulai?->ke,
            'keSelesai'   => $j->jamSelesai?->ke,
            'pukul'       => $mulai && $selesai ? "{$mulai->jam_mulai} - {$selesai->jam_selesai}" : null,
            'tahunAjaran' => $pm->tahun_ajaran,
            'semester'    => $pm->semester,
            'tanggal'     => $tanggal,
            'siswa'       => $this->anggota($pm)->map(fn ($id) => ['siswaId' => $id, 'status' => $tanda->get($id)?->status, 'keterangan' => $tanda->get($id)?->keterangan]),
        ];
    }

    // ── Izin keluar (disetujui wali kelas / admin) ───────────────────────────

    public function catatKeluar(Request $request)
    {
        $d = $request->validate([
            'siswa_id'       => 'required|integer|min:1',
            'jenis'          => 'required|in:pulang_awal,izin_kegiatan,lomba,pulang_sakit',
            'keterangan'     => 'nullable|string|max:255',
            'jam_keluar'     => 'nullable|date',
            'terminal_id'    => self::ID,
            'disetujui_oleh' => self::ID,
        ]);
        // Penyetuju = user yang login (X-User-Id dari Gateway).
        $d['disetujui_oleh'] = (int) ($request->header('X-User-Id') ?: $d['disetujui_oleh'] ?? 0) ?: throw new Tolak('Penyetuju tidak diketahui.');
        if ($guruId = $this->guruId($request)) {
            $this->pastikanWaliSiswa($guruId, (int) $d['siswa_id']);   // admin tak mengirim X-Guru-Id
        }
        $d['jam_keluar'] = Carbon::parse($d['jam_keluar'] ?? 'now');
        $d['tanggal']    = $d['jam_keluar']->toDateString();

        return $this->response('Izin keluar tercatat.', 201, $this->baris(AbsensiKeluar::create($d)));
    }

    /**
     * Batalkan izin yang salah catat. Admin: izin mana pun; guru: hanya izin yang ia setujui sendiri.
     * Hanya selama tanggal izinnya belum lewat: hari yang sudah lewat = catatan final.
     */
    public function batalKeluar(Request $request, $id)
    {
        $izin = $this->cari(AbsensiKeluar::class, $id, "Izin keluar id:{$id} tidak ditemukan.");
        if ($this->guruId($request) && (int) $izin->disetujui_oleh !== (int) $request->header('X-User-Id')) {
            throw new Tolak('Hanya Admin atau wali kelas yang menyetujui izin ini yang dapat membatalkannya.', 403);
        }
        $tanggal = $izin->tanggal->toDateString();
        if ($tanggal < now()->toDateString()) {
            throw new Tolak("Izin keluar tanggal {$tanggal} sudah lewat dan tidak bisa dibatalkan.", 409);
        }
        // Bersyarat: dari dua pembatalan bersamaan hanya satu yang 202, yang lain 404.
        if (!AbsensiKeluar::whereKey($izin->id)->delete()) {
            throw new Tolak("Izin keluar id:{$id} tidak ditemukan.", 404);
        }

        return $this->response('Izin keluar dibatalkan.', 202);
    }

    private function pastikanWaliSiswa(int $guruId, int $siswaId): void
    {
        $semester = SemesterAktif::aktif() ?? throw new Tolak('Belum ada semester aktif untuk verifikasi wali kelas.');
        $periode  = ['tahun_ajaran' => $semester->tahun_ajaran, 'semester' => $semester->semester];
        $kelasId  = SiswaKelas::where($periode)->where('siswa_id', $siswaId)->value('kelas_id')
            ?? throw new Tolak('Siswa belum terdaftar di kelas pada semester ini — tidak dapat memverifikasi wali kelas.', 403);
        $wali     = WaliKelas::where($periode)->where('kelas_id', $kelasId)->value('guru_id')
            ?? throw new Tolak('Kelas siswa ini belum memiliki wali kelas. Minta admin menetapkan wali atau setujui melalui admin.', 403);
        if ((int) $wali !== $guruId) {
            throw new Tolak('Hanya wali kelas siswa ini yang dapat menyetujui izin keluar.', 403);
        }
    }

    /** Guru hanya melihat siswa kelas yang ia WALI-i: hanya itu yang bisa ia tindak. */
    public function daftarKeluar(Request $request)
    {
        $tanggal = $this->tanggal($request, ['siswa_id' => self::ID] + self::FILTER_PERIODE);
        $q = AbsensiKeluar::where('tanggal', $tanggal)->orderBy('jam_keluar');
        if ($request->filled('siswa_id')) {
            $q->where('siswa_id', $request->input('siswa_id'));
        }
        if ($guruId = $this->guruId($request)) {
            [$ta, $sem] = $this->periode($request);
            $periode = ['tahun_ajaran' => $ta, 'semester' => $sem];
            $q->whereIn('siswa_id', SiswaKelas::where($periode)->whereIn('kelas_id', WaliKelas::where($periode)->where('guru_id', $guruId)->select('kelas_id'))->select('siswa_id'));
        }

        return $this->response("Daftar izin keluar tanggal {$tanggal}.", 200, $q->get()->map($this->baris(...)));
    }

    protected function baris(mixed $r): array
    {
        return [
            'idKeluar' => $r->id, 'siswaId' => $r->siswa_id, 'tanggal' => $r->tanggal->toDateString(), 'jamKeluar' => $r->jam_keluar->toDateTimeString(),
            'jenis' => $r->jenis, 'keterangan' => $r->keterangan, 'disetujuiOleh' => $r->disetujui_oleh, 'terminalId' => $r->terminal_id,
        ];
    }

    // ── Rekap. Rentang bawaan: awal bulan berjalan s.d. hari ini ─────────────

    private function rentang(Request $request): array
    {
        $request->validate(['tanggal_dari' => self::ATURAN_TANGGAL, 'tanggal_sampai' => self::ATURAN_TANGGAL]);

        return ['dari' => $request->input('tanggal_dari') ?? now()->startOfMonth()->toDateString(), 'sampai' => $request->input('tanggal_sampai') ?? now()->toDateString()];
    }

    private function hitung(Builder $q, array $status): array
    {
        $jumlah = $q->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        return array_map(fn ($s) => (int) ($jumlah[$s] ?? 0), array_combine($status, $status)) + ['total' => (int) $jumlah->sum()];
    }

    public function rekapHarianKelas(Request $request, $kelasId)
    {
        $request->validate(self::FILTER_PERIODE, self::PESAN_PERIODE);
        $this->pastikanWali($request, (int) $kelasId);
        [$ta, $sem] = $this->periode($request);
        if ($ta === null) {
            SemesterAktif::aktifAtauTolak();
        }
        $rentang = $this->rentang($request);
        $siswa   = SiswaKelas::where(['kelas_id' => $kelasId, 'tahun_ajaran' => $ta, 'semester' => $sem])->pluck('siswa_id');
        $jumlah  = AbsensiHarian::whereIn('siswa_id', $siswa)->whereBetween('tanggal', array_values($rentang))
            ->selectRaw('siswa_id, status, COUNT(*) as c')->groupBy('siswa_id', 'status')->get()
            ->groupBy('siswa_id')->map(fn ($g) => $g->pluck('c', 'status'));

        return $this->response("Rekap harian kelas id:{$kelasId}.", 200, ['kelasId' => (int) $kelasId, 'tahunAjaran' => $ta, 'semester' => (int) $sem] + $rentang + [
            'siswa' => $siswa->map(function ($id) use ($jumlah) {
                $baris = array_map(fn ($s) => (int) ($jumlah[$id][$s] ?? 0), array_combine(self::STATUS_HARIAN, self::STATUS_HARIAN));

                return ['siswaId' => $id] + $baris + ['total' => array_sum($baris)];
            }),
        ]);
    }

    public function rekapHarianSiswa(Request $request, $siswaId)
    {
        return $this->rekap($request, AbsensiHarian::where('siswa_id', $siswaId), self::STATUS_HARIAN, "Rekap harian siswa id:{$siswaId}.", ['siswaId' => (int) $siswaId], ['jam_masuk' => 'jamMasuk']);
    }

    public function rekapPelajaranSiswa(Request $request, $siswaId)
    {
        return $this->rekap($request, AbsensiPelajaran::where('siswa_id', $siswaId), self::STATUS_PELAJARAN, "Rekap pelajaran siswa id:{$siswaId}.", ['siswaId' => (int) $siswaId]);
    }

    public function rekapPegawai(Request $request, $tipe, $id)
    {
        if (!in_array($tipe, ['guru', 'karyawan'], true)) {
            throw new Tolak('subjek_tipe harus guru atau karyawan.');
        }

        return $this->rekap($request, AbsensiPegawai::where(['subjek_tipe' => $tipe, 'subjek_id' => $id]), self::STATUS_PEGAWAI, "Rekap pegawai {$tipe} id:{$id}.",
            ['subjekTipe' => $tipe, 'subjekId' => (int) $id], ['jam_masuk' => 'jamMasuk', 'jam_pulang' => 'jamPulang']);
    }

    /** @param array<string,string>|null $jam kolom jam yang ikut di `detail`; null = tanpa detail */
    private function rekap(Request $request, Builder $q, array $status, string $pesan, array $subjek, ?array $jam = null)
    {
        $rentang = $this->rentang($request);
        $q->whereBetween('tanggal', array_values($rentang));

        return $this->response($pesan, 200, $subjek + $rentang + ['ringkasan' => $this->hitung($q->clone(), $status)] + ($jam === null ? [] : [
            'detail' => $q->orderBy('tanggal')->get()->map(fn ($r) => ['tanggal' => $r->tanggal->toDateString()]
                + array_combine($jam, array_map(fn ($k) => $r->{$k}?->toDateTimeString(), array_keys($jam)))
                + ['status' => $r->status, 'metode' => $r->metode]),
        ]));
    }
}
