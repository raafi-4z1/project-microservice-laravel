<?php

namespace App\Http\Controllers;

use App\Models\SiswaKelas;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Http\Request;

class SiswaKelasController extends Penugasan
{
    protected const MODEL = SiswaKelas::class;

    protected const PETA = ['id' => 'idSiswaKelas', 'siswa_id' => 'siswaId', 'kelas_id' => 'kelasId'];

    protected const SEBUTAN = 'pembagian kelas';

    public function assign(Request $request)
    {
        $d = $request->validate([
            'siswa_id' => 'required|integer|min:1',
            'kelas_id' => 'required|integer|min:1',
            ...$this->wajibPeriode(),
            'limit_siswa' => 'required|integer|min:1',
        ], self::PESAN_PERIODE);

        return $this->tetapkan(
            ['siswa_id' => $d['siswa_id'], 'tahun_ajaran' => $d['tahun_ajaran'], 'semester' => $d['semester']],
            ['kelas_id' => $d['kelas_id']],
            "Siswa sudah terdaftar di kelas lain pada semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']}.",
            'Siswa berhasil ditambahkan ke kelas.',
            fn () => $this->pastikanMuat($d['kelas_id'], $d['tahun_ajaran'], $d['semester'], $d['limit_siswa'], 'Kelas'),
        );
    }

    // Pindah kelas dalam semester yang sama — record di-update, tidak di-hapus
    public function pindahKelas(Request $request, $id)
    {
        $this->milik($id);
        $d = $request->validate(['kelas_id' => 'required|integer|min:1', 'limit_siswa' => 'required|integer|min:1']);

        return Kunci::pegang('penugasan', function () use ($d, $id) {
            $record = $this->milik($id);
            if ((int) $d['kelas_id'] === (int) $record->kelas_id) {
                throw new Tolak('Siswa sudah berada di kelas yang sama.', 409);
            }
            $this->pastikanMuat($d['kelas_id'], $record->tahun_ajaran, $record->semester, $d['limit_siswa'], 'Kelas tujuan');
            $record->update(['kelas_id' => $d['kelas_id']]);

            return $this->response("Siswa berhasil dipindah ke kelas id:{$d['kelas_id']}.", 200, $this->baris($record->fresh()));
        });
    }

    private function pastikanMuat($kelasId, string $ta, $semester, $limit, string $sebutan): void
    {
        if (SiswaKelas::where(['kelas_id' => $kelasId, 'tahun_ajaran' => $ta, 'semester' => $semester])->count() >= $limit) {
            throw new Tolak("{$sebutan} sudah penuh. Kapasitas maksimal: {$limit} siswa.", 409);
        }
    }

    public function removeSiswa($id)
    {
        $this->milik($id)->delete();

        return $this->response('Siswa berhasil dikeluarkan dari kelas.', 202);
    }

    public function getSiswaByKelas(Request $request, $kelasId)
    {
        return $this->daftar($request, SiswaKelas::where('kelas_id', $kelasId), "Daftar siswa di kelas id:{$kelasId}.");
    }

    public function getKelasBySiswa(Request $request, $siswaId)
    {
        return $this->daftar($request, SiswaKelas::where('siswa_id', $siswaId), "Riwayat kelas siswa id:{$siswaId}.");
    }

    public function getRiwayatSiswa(Request $request, $siswaId)
    {
        return $this->riwayat($request, SiswaKelas::where('siswa_id', $siswaId), "Riwayat lengkap kelas siswa id:{$siswaId}.");
    }

    public function getRiwayatKelas(Request $request, $kelasId)
    {
        return $this->riwayat($request, SiswaKelas::where('kelas_id', $kelasId), "Riwayat lengkap siswa di kelas id:{$kelasId}.");
    }

    // Semua siswa_id yang sudah punya kelas pada semester itu (Gateway mencari selisihnya dengan daftar siswa).
    public function getSiswaTerdaftar(Request $request)
    {
        $d = $request->validate($this->wajibPeriode(), self::PESAN_PERIODE);

        return $this->response(
            "Siswa terdaftar semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']}.",
            200,
            SiswaKelas::where($d)->pluck('siswa_id')
        );
    }
}
