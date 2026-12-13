<?php

namespace App\Http\Controllers;

use App\Models\JadwalPelajaran;
use App\Models\JamPelajaran;
use App\Models\PengaturanAbsensi;
use App\Models\PeriodeKhusus;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/** Rentang tanggal yang mengubah aturan akademik sementara (Ramadan, pekan ujian, libur, kegiatan khusus). */
class PeriodeKhususController extends Controller
{
    private const JENIS = 'ramadan,ujian,libur,khusus';

    private const PESAN_TANGGAL = 'Tanggal selesai tidak boleh sebelum tanggal mulai.';

    public function store(Request $request)
    {
        $d = $request->validate(['nama' => 'required|string|max:100'] + $this->wajibPeriode() + [
            'jenis'          => 'required|in:' . self::JENIS,
            'berlaku_dari'   => 'required|date',
            'berlaku_sampai' => ['required', 'date', 'after_or_equal:berlaku_dari'],
            'kbm_normal'     => 'nullable|boolean',
            'keterangan'     => 'nullable|string|max:255',
        ], self::PESAN_PERIODE + ['berlaku_sampai.after_or_equal' => self::PESAN_TANGGAL]);

        // Bila tidak ditentukan: pekan ujian & libur menghentikan KBM normal.
        $d['kbm_normal'] = array_key_exists('kbm_normal', $d) ? (bool) $d['kbm_normal'] : !in_array($d['jenis'], ['ujian', 'libur'], true);

        return $this->response('Periode khusus berhasil dibuat.', 201, $this->baris(PeriodeKhusus::create($d)));
    }

    public function update(Request $request, $id)
    {
        $record = $this->milik($id);
        $d = $request->validate([
            'nama'           => 'sometimes|string|max:100',
            'jenis'          => 'sometimes|in:' . self::JENIS,
            'berlaku_dari'   => 'sometimes|date',
            'berlaku_sampai' => 'sometimes|date',
            'kbm_normal'     => 'sometimes|boolean',
            'keterangan'     => 'nullable|string|max:255',
        ]);
        if ($record->fill($d)->berlaku_sampai->lt($record->berlaku_dari)) {
            throw new Tolak(self::PESAN_TANGGAL);
        }
        if (!$d) {
            throw new Tolak('Tidak ada field yang diubah.');
        }
        $record->save();

        return $this->response('Periode khusus berhasil diperbarui.', 200, $this->baris($record->fresh()));
    }

    // Set jam & ambang absensinya ikut dihapus: FK cascade tak terpicu karena periode soft delete.
    public function destroy($id)
    {
        $record = $this->milik($id);

        return Kunci::pegang('jadwal', function () use ($record) {
            $this->lepaskanJadwal(JamPelajaran::where('periode_id', $record->id)->pluck('ke', 'id')->all());
            JamPelajaran::where('periode_id', $record->id)->delete();
            PengaturanAbsensi::where('periode_id', $record->id)->delete();
            $record->delete();

            return $this->response('Periode khusus berhasil dihapus.', 202);
        });
    }

    /**
     * Jadwal lama (juga yang sudah dihapus) pernah boleh menunjuk jam milik periode, dan foreign
     * key-nya lalu menggagalkan penghapusan periode itu (500). Alihkan ke jam normal bernomor sama.
     *
     * @param array<int,int> $jam id jam periode => ke
     */
    private function lepaskanJadwal(array $jam): void
    {
        $normal = JamPelajaran::whereNull('periode_id')->orderByRaw('hari IS NOT NULL')->get()->unique('ke')->pluck('id', 'ke');
        foreach (['jam_mulai_id', 'jam_selesai_id'] as $kolom) {
            foreach (JadwalPelajaran::withTrashed()->whereIn($kolom, array_keys($jam))->get() as $j) {
                $ke    = $jam[$j->{$kolom}];
                $tolak = new Tolak("Jam ke-{$ke} periode ini masih dipakai jadwal id:{$j->id} dan tidak bisa dialihkan ke jam normal. Ubah jadwalnya dulu.", 409);
                try {
                    $j->forceFill([$kolom => $normal[$ke] ?? throw $tolak])->save();
                } catch (UniqueConstraintViolationException) {
                    throw $tolak;
                }
            }
        }
    }

    private function milik($id): PeriodeKhusus
    {
        return $this->cari(PeriodeKhusus::class, $id, "Periode khusus id:{$id} tidak ditemukan.");
    }

    public function index(Request $request)
    {
        $request->validate(self::FILTER_PERIODE + ['jenis' => 'nullable|in:' . self::JENIS], self::PESAN_PERIODE);

        return $this->response('Daftar periode khusus.', 200, $this->saring($request, PeriodeKhusus::orderBy('berlaku_dari'), ['jenis'])->get()->map($this->baris(...)));
    }

    public function aktif(Request $request)
    {
        $tanggal = $this->tanggal($request);
        $periode = PeriodeKhusus::untukTanggal($tanggal);

        return $periode
            ? $this->response("Periode berlaku pada {$tanggal}.", 200, $this->baris($periode))
            : $this->response("Tidak ada periode khusus pada {$tanggal} (aturan normal berlaku).");
    }

    protected function baris(mixed $r): array
    {
        return $r->ringkas() + ['tahunAjaran' => $r->tahun_ajaran, 'semester' => $r->semester, 'kbmNormal' => $r->kbm_normal, 'keterangan' => $r->keterangan];
    }
}
