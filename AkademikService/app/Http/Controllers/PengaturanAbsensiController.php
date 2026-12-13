<?php

namespace App\Http\Controllers;

use App\Models\PengaturanAbsensi;
use App\Models\PeriodeKhusus;
use App\Models\SemesterAktif;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Http\Request;

/** Radius geofence TIDAK di sini: tiap terminal punya lokasinya sendiri (`terminals.radius_m` di Gateway). */
class PengaturanAbsensiController extends Controller
{
    private const ATURAN = [
        'jam_masuk_sekolah'       => 'sometimes|date_format:H:i',
        'batas_terlambat_siswa'   => 'sometimes|date_format:H:i',
        'jam_masuk_pegawai'       => 'sometimes|date_format:H:i',
        'batas_terlambat_pegawai' => 'sometimes|date_format:H:i',
        'durasi_pin_window_menit' => 'sometimes|integer|min:1|max:60',
    ];

    public function index(Request $request)
    {
        $request->validate(self::FILTER_PERIODE, self::PESAN_PERIODE);
        $q = PengaturanAbsensi::with('periode')->orderBy('tahun_ajaran')->orderBy('semester')->orderBy('periode_id');

        return $this->response('Daftar pengaturan absensi.', 200, $this->saring($request, $q)->get()->map($this->baris(...)));
    }

    /** Yang BENAR-BENAR berlaku pada ?tanggal=, sudah memperhitungkan periode khusus & bawaan sistem. */
    public function efektif(Request $request)
    {
        $tanggal = $this->tanggal($request, self::FILTER_PERIODE);
        $aktif   = $request->filled('tahun_ajaran') && $request->filled('semester') ? null : SemesterAktif::aktifAtauTolak();
        $ta      = $request->input('tahun_ajaran') ?? $aktif->tahun_ajaran;
        $sem     = $request->input('semester') ?? $aktif->semester;
        $periode = PeriodeKhusus::untukTanggal($tanggal);
        $row     = PengaturanAbsensi::efektif($ta, $sem, $periode?->id);

        return $this->response("Pengaturan absensi berlaku pada {$tanggal}.", 200, [
            'tanggal'     => $tanggal,
            'tahunAjaran' => $ta,
            'semester'    => (int) $sem,
            'periode'     => $periode ? array_slice($periode->ringkas(), 0, 3) + ['kbmNormal' => $periode->kbm_normal] : null,
            'sumber'      => $row ? ($row->periode_id ? 'periode' : 'default_semester') : 'default_sistem',
            'pengaturan'  => self::ambang($row ?? new PengaturanAbsensi(PengaturanAbsensi::BAWAAN)),
        ]);
    }

    public function store(Request $request)
    {
        $d = $request->validate($this->wajibPeriode() + ['periode_id' => 'nullable|integer|exists:periode_khusus,id,deleted_at,NULL'] + self::ATURAN, self::PESAN_PERIODE);

        return Kunci::pegang('pengaturan-absensi', function () use ($d) {
            if (PengaturanAbsensi::where(['tahun_ajaran' => $d['tahun_ajaran'], 'semester' => $d['semester']])->where('periode_id', $d['periode_id'] ?? null)->exists()) {
                throw new Tolak('Pengaturan untuk semester/periode ini sudah ada. Ubah lewat tombol Edit.', 409);
            }

            return $this->response('Pengaturan absensi berhasil dibuat.', 201, $this->baris(PengaturanAbsensi::create($d)->fresh('periode')));
        });
    }

    public function update(Request $request, $id)
    {
        $record = $this->milik($id);
        $d = $request->validate(['tahun_ajaran' => 'prohibited', 'semester' => 'prohibited', 'periode_id' => 'prohibited'] + self::ATURAN);
        $d = array_intersect_key($d, self::ATURAN) ?: throw new Tolak('Tidak ada field yang diubah.');
        $record->update($d);

        return $this->response('Pengaturan absensi berhasil diperbarui.', 200, $this->baris($record->fresh('periode')));
    }

    public function destroy($id)
    {
        $this->milik($id)->delete();

        return $this->response('Pengaturan absensi berhasil dihapus.', 202);
    }

    private function milik($id): PengaturanAbsensi
    {
        return $this->cari(PengaturanAbsensi::class, $id, "Pengaturan absensi id:{$id} tidak ditemukan.");
    }

    private static function ambang(PengaturanAbsensi $r): array
    {
        return [
            'jamMasukSekolah'       => $r->jam_masuk_sekolah,
            'batasTerlambatSiswa'   => $r->batas_terlambat_siswa,
            'jamMasukPegawai'       => $r->jam_masuk_pegawai,
            'batasTerlambatPegawai' => $r->batas_terlambat_pegawai,
            'durasiPinWindowMenit'  => $r->durasi_pin_window_menit,
        ];
    }

    protected function baris(mixed $r): array
    {
        return [
            'idPengaturanAbsensi' => $r->id,
            'tahunAjaran'         => $r->tahun_ajaran,
            'semester'            => $r->semester,
            'periodeId'           => $r->periode_id,
            'periodeNama'         => $r->periode?->nama,
            'lingkup'             => $r->periode_id ? 'periode' : 'default_semester',
        ] + self::ambang($r);
    }
}
