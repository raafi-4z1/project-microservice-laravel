<?php

namespace App\Http\Controllers;

use App\Models\JadwalPelajaran;
use App\Models\Nilai;
use App\Models\PengampuMapel;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Http\Request;

class PengampuMapelController extends Penugasan
{
    protected const MODEL = PengampuMapel::class;

    protected const PETA = ['id' => 'idPengampuMapel', 'guru_id' => 'guruId', 'mapel_id' => 'mapelId', 'kelas_id' => 'kelasId'];

    protected const SEBUTAN = 'pengampu mapel';

    private const SARING_KELAS = ['kelas_id' => 'nullable|integer|min:1'];

    // Satu mapel di satu kelas hanya punya satu pengampu per semester.
    public function assign(Request $request)
    {
        $d = $request->validate([
            'guru_id' => 'required|integer|min:1', 'mapel_id' => 'required|integer|min:1', 'kelas_id' => 'required|integer|min:1',
            ...$this->wajibPeriode(),
        ], self::PESAN_PERIODE);

        return $this->tetapkan(
            array_diff_key($d, ['guru_id' => 0]),
            ['guru_id' => $d['guru_id']],
            "Mapel ini di kelas yang sama sudah memiliki pengampu pada semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']}.",
            'Guru berhasil ditetapkan sebagai pengampu mapel.',
        );
    }

    // Ganti guru dalam semester yang sama: nilai & jadwalnya tetap menempel di penugasan ini, jadi
    // guru penggantinya harus kosong di semua jam tersebut.
    public function gantiGuru(Request $request, $id)
    {
        $record = $this->milik($id);
        $d = $request->validate(['guru_id' => 'required|integer|min:1']);
        if ((int) $d['guru_id'] === (int) $record->guru_id) {
            throw new Tolak('Guru pengampu sudah sama, tidak ada perubahan.', 409);
        }

        return Kunci::pegang('jadwal', function () use ($record, $d) {
            foreach (JadwalPelajaran::with(['jamMulai', 'jamSelesai'])->where('pengampu_mapel_id', $record->id)->get() as $j) {
                if (JadwalPelajaran::bentrok('guru_id', $d['guru_id'], $record, $j->hari, $j->jamMulai->ke, $j->jamSelesai->ke)) {
                    throw new Tolak("Guru ini sudah mengajar di tempat lain pada hari {$j->hari} jam ke-{$j->jamMulai->ke}. Ubah jadwalnya dulu atau pilih guru lain.", 409);
                }
            }
            $record->update($d);

            return $this->response('Guru pengampu berhasil diganti.', 200, $this->baris($record->fresh()));
        });
    }

    // Jadwalnya ikut di-soft-delete agar tidak tampil sebagai jadwal aktif.
    public function removeGuru($id)
    {
        $record = $this->milik($id);

        return Kunci::pegang('jadwal', function () use ($record) {
            // Tanpa penolakan ini nilainya yatim: raport tanpa mapel.
            if ($n = Nilai::where('pengampu_mapel_id', $record->id)->count()) {
                throw new Tolak("Pengampu ini masih memiliki {$n} nilai siswa. Hapus nilainya dulu, "
                    . 'atau gunakan Ganti Guru bila hanya pengajarnya yang berubah.', 409, ['jumlahNilai' => $n]);
            }
            JadwalPelajaran::where('pengampu_mapel_id', $record->id)->delete();
            $record->delete();

            return $this->response('Penugasan pengampu mapel berhasil dihapus.', 202);
        });
    }

    public function getMapelByGuru(Request $request, $guruId)
    {
        return $this->daftar($request, PengampuMapel::where('guru_id', $guruId), "Daftar mapel yang diampu guru id:{$guruId}.");
    }

    public function getGuruByMapel(Request $request, $mapelId)
    {
        return $this->daftar($request, PengampuMapel::where('mapel_id', $mapelId), "Daftar pengampu mapel id:{$mapelId}.", self::SARING_KELAS);
    }

    public function getByKelas(Request $request, $kelasId)
    {
        return $this->daftar($request, PengampuMapel::where('kelas_id', $kelasId)->orderBy('mapel_id'), "Daftar pengampu kelas id:{$kelasId}.");
    }

    public function getRiwayatGuru(Request $request, $guruId)
    {
        return $this->riwayat($request, PengampuMapel::where('guru_id', $guruId), "Riwayat lengkap pengampu guru id:{$guruId}.");
    }

    public function getRiwayatMapel(Request $request, $mapelId)
    {
        return $this->riwayat($request, PengampuMapel::where('mapel_id', $mapelId), "Riwayat lengkap guru pengampu mapel id:{$mapelId}.", self::SARING_KELAS);
    }
}
