<?php

namespace App\Http\Controllers;

use App\Models\JadwalPelajaran;
use App\Models\JamPelajaran;
use App\Models\PengampuMapel;
use App\Models\PeriodeKhusus;
use App\Models\SiswaKelas;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class JadwalPelajaranController extends Controller
{
    private const ISI = ['jamMulai', 'jamSelesai', 'pengampuMapel'];

    private const PESAN = ['hari.in' => 'Hari harus Senin, Selasa, Rabu, Kamis, atau Jumat.'];

    private function aturan(string $wajib): array
    {
        return [
            'hari'           => $wajib . 'in:Senin,Selasa,Rabu,Kamis,Jumat',
            'jam_mulai_id'   => $wajib . 'integer|min:1',
            'jam_selesai_id' => $wajib . 'integer|min:1',
            'ruangan'        => 'nullable|string|max:50',
            'catatan'        => 'nullable|string|max:500',
        ];
    }

    public function store(Request $request)
    {
        $d = $request->validate(['pengampu_mapel_id' => 'required|integer|min:1'] + $this->aturan('required|'), self::PESAN);

        return Kunci::pegang('jadwal', function () use ($d) {
            $pengampu = $this->cari(PengampuMapel::class, $d['pengampu_mapel_id'], "Data pengampu mapel dengan id:{$d['pengampu_mapel_id']} tidak ditemukan.");
            $this->pastikanKosong($pengampu, $d['hari'], $d['jam_mulai_id'], $d['jam_selesai_id']);

            // Baris terhapus dengan slot yang sama dihidupkan lagi: indeks uniknya ikut menghitungnya.
            $kunci  = array_intersect_key($d, ['pengampu_mapel_id' => 0, 'hari' => 0, 'jam_mulai_id' => 0]);
            $record = JadwalPelajaran::withTrashed()->firstOrNew($kunci);
            $record->forceFill(['deleted_at' => null, 'jam_selesai_id' => $d['jam_selesai_id'], 'ruangan' => $d['ruangan'] ?? null, 'catatan' => $d['catatan'] ?? null])->save();

            return $this->response('Jadwal pelajaran berhasil ditambahkan.', 201, $this->baris($record->load(self::ISI)));
        });
    }

    public function update(Request $request, $id)
    {
        $this->milik($id);
        $d = $request->validate($this->aturan(''), self::PESAN);
        if (!$d) {
            throw new Tolak('Tidak ada field yang diubah.');
        }

        return Kunci::pegang('jadwal', function () use ($d, $id) {
            $record = $this->milik($id);
            if (array_intersect_key($d, ['hari' => 0, 'jam_mulai_id' => 0, 'jam_selesai_id' => 0])) {
                $baru = $d + $record->only(['hari', 'jam_mulai_id', 'jam_selesai_id']);
                $this->pastikanKosong($record->pengampuMapel, $baru['hari'], $baru['jam_mulai_id'], $baru['jam_selesai_id'], (int) $id);
                // Baris terhapus yang memegang slot baru ini akan melanggar indeks unik.
                JadwalPelajaran::onlyTrashed()->whereKeyNot($id)->where('pengampu_mapel_id', $record->pengampu_mapel_id)
                    ->where('hari', $baru['hari'])->where('jam_mulai_id', $baru['jam_mulai_id'])->forceDelete();
            }
            $record->update($d);

            return $this->response('Jadwal pelajaran berhasil diperbarui.', 200, $this->baris($record->fresh(self::ISI)));
        });
    }

    public function destroy($id)
    {
        $this->milik($id)->delete();

        return $this->response('Jadwal pelajaran berhasil dihapus.', 202);
    }

    private function milik($id): JadwalPelajaran
    {
        return $this->cari(JadwalPelajaran::class, $id, "Jadwal pelajaran dengan id:{$id} tidak ditemukan.");
    }

    private function pastikanKosong(PengampuMapel $p, string $hari, $mulaiId, $selesaiId, ?int $kecuali = null): void
    {
        $mulai   = $this->cari(JamPelajaran::class, $mulaiId, "Jam mulai dengan id:{$mulaiId} tidak ditemukan.");
        $selesai = $this->cari(JamPelajaran::class, $selesaiId, "Jam selesai dengan id:{$selesaiId} tidak ditemukan.");
        foreach ([$mulai, $selesai] as $j) {
            // Jam periode hilang bersama periodenya; jadwal menunjuk slot NORMAL dan jam dindingnya
            // otomatis mengikuti periode yang sedang berlaku.
            if ($j->periode_id !== null) {
                throw new Tolak("Jam ke-{$j->ke} ini milik periode khusus. Pilih jam dari set normal; saat periode berlaku jamnya menyesuaikan sendiri.");
            }
        }
        if ($mulai->ke > $selesai->ke) {
            throw new Tolak("Jam selesai (ke-{$selesai->ke}) tidak boleh sebelum jam mulai (ke-{$mulai->ke}).");
        }
        if (JadwalPelajaran::bentrok('kelas_id', $p->kelas_id, $p, $hari, $mulai->ke, $selesai->ke, $kecuali)) {
            throw new Tolak("Kelas ini sudah memiliki jadwal yang bentrok di hari {$hari} pada jam tersebut.", 409);
        }
        if (JadwalPelajaran::bentrok('guru_id', $p->guru_id, $p, $hari, $mulai->ke, $selesai->ke, $kecuali)) {
            throw new Tolak("Guru ini sudah mengajar di tempat lain pada hari {$hari} jam tersebut.", 409);
        }
    }

    // ── Baca. `pukul` mengikuti ?tanggal= (bawaan hari ini): saat Ramadan jamnya jam Ramadan ──

    public function getByPengampu(Request $request, $id)
    {
        return $this->jadwal($request, JadwalPelajaran::where('pengampu_mapel_id', $id), "Jadwal pengampu id:{$id}.");
    }

    public function getRiwayatByPengampu(Request $request, $id)
    {
        return $this->jadwal($request, JadwalPelajaran::withTrashed()->where('pengampu_mapel_id', $id), "Riwayat jadwal pengampu id:{$id}.", true);
    }

    public function getByKelas(Request $request, $id)
    {
        return $this->milikPengampu($request, 'kelas_id', $id, "Jadwal kelas id:{$id}.");
    }

    public function getByGuru(Request $request, $id)
    {
        return $this->milikPengampu($request, 'guru_id', $id, "Jadwal guru id:{$id}.");
    }

    public function getRiwayatByKelas(Request $request, $id)
    {
        return $this->milikPengampu($request, 'kelas_id', $id, "Riwayat jadwal kelas id:{$id}.", true);
    }

    public function getRiwayatByGuru(Request $request, $id)
    {
        return $this->milikPengampu($request, 'guru_id', $id, "Riwayat jadwal guru id:{$id}.", true);
    }

    // Lewat kelas yang sedang ditempati siswa itu pada semester yang sama.
    public function getBySiswa(Request $request, $id)
    {
        $request->validate(self::FILTER_PERIODE);

        return $this->jadwal($request, JadwalPelajaran::whereHas('pengampuMapel', fn ($q) => $q->whereExists(
            $this->saring($request, SiswaKelas::where('siswa_id', $id)
                ->whereColumn('siswa_kelas.kelas_id', 'pengampu_mapels.kelas_id')
                ->whereColumn('siswa_kelas.tahun_ajaran', 'pengampu_mapels.tahun_ajaran')
                ->whereColumn('siswa_kelas.semester', 'pengampu_mapels.semester'))
        )), "Jadwal siswa id:{$id}.");
    }

    private function milikPengampu(Request $request, string $kolom, $id, string $pesan, bool $riwayat = false)
    {
        $request->validate(self::FILTER_PERIODE);
        $q = $riwayat ? JadwalPelajaran::withTrashed() : JadwalPelajaran::query();

        return $this->jadwal($request, $q->whereHas('pengampuMapel',
            fn ($pm) => $this->saring($request, ($riwayat ? $pm->withTrashed() : $pm)->where($kolom, $id))), $pesan, $riwayat);
    }

    private function jadwal(Request $request, Builder $q, string $pesan, bool $riwayat = false)
    {
        $jam  = self::jamPada($this->tanggal($request));
        $rows = $q->with(['jamMulai', 'jamSelesai', 'pengampuMapel' => fn ($pm) => $riwayat ? $pm->withTrashed() : $pm])
            ->get()
            // Menurut NOMOR jam, bukan id-nya: jam yang dihapus lalu dibuat ulang ber-id lebih besar.
            ->sortBy(fn ($j) => [array_search($j->hari, self::HARI, true), $j->jamMulai?->ke, $j->id]);

        return $this->response($pesan, 200, $rows->values()->map(fn ($r) => $this->baris($r, $jam)));
    }

    private static function jamPada(string $tanggal): array
    {
        return JamPelajaran::peta(PeriodeKhusus::untukTanggal($tanggal)?->id);
    }

    /** @param ?array $jam set jam yang berlaku (lihat JamPelajaran::peta); bawaannya hari ini */
    protected function baris(mixed $r, ?array $jam = null): array
    {
        $pm = $r->pengampuMapel;
        // `pukul` hilang bila slotnya ditiadakan pada periode itu (mis. Ramadan hanya sampai ke-6);
        // keMulai/keSelesai tetap menjadi identitas slotnya.
        $jam   ??= self::jamPada(now()->toDateString());
        $mulai   = JamPelajaran::slot($jam, $r->hari, $r->jamMulai?->ke);
        $selesai = JamPelajaran::slot($jam, $r->hari, $r->jamSelesai?->ke);

        return array_filter([
            'idJadwal'        => $r->id,
            'pengampuMapelId' => $r->pengampu_mapel_id,
            'guruId'          => $pm?->guru_id,
            'mapelId'         => $pm?->mapel_id,
            'kelasId'         => $pm?->kelas_id,
            'tahunAjaran'     => $pm?->tahun_ajaran,
            'semester'        => $pm?->semester,
            'hari'            => $r->hari,
            'jamMulaiId'      => $r->jam_mulai_id,
            'jamSelesaiId'    => $r->jam_selesai_id,
            'keMulai'         => $r->jamMulai?->ke,
            'keSelesai'       => $r->jamSelesai?->ke,
            'pukul'           => $mulai && $selesai ? "{$mulai->jam_mulai} - {$selesai->jam_selesai}" : null,
            'ruangan'         => $r->ruangan,
            'catatan'         => $r->catatan,
            'deletedAt'       => $r->deleted_at?->toDateTimeString(),
        ], fn ($v) => $v !== null);
    }
}
