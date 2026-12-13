<?php

namespace App\Http\Controllers;

use App\Models\WaliKelas;
use Bersama\Tolak;
use Illuminate\Http\Request;

class WaliKelasController extends Penugasan
{
    protected const MODEL = WaliKelas::class;

    protected const PETA = ['id' => 'idWaliKelas', 'guru_id' => 'guruId', 'kelas_id' => 'kelasId'];

    protected const SEBUTAN = 'wali kelas';

    public function assign(Request $request)
    {
        $d = $request->validate([
            'guru_id' => 'required|integer|min:1', 'kelas_id' => 'required|integer|min:1', ...$this->wajibPeriode(),
        ], self::PESAN_PERIODE);

        return $this->tetapkan(
            array_diff_key($d, ['guru_id' => 0]),
            ['guru_id' => $d['guru_id']],
            "Kelas ini sudah memiliki wali pada semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']}. Gunakan ganti wali.",
            'Wali kelas berhasil ditetapkan.',
        );
    }

    public function gantiWali(Request $request, $id)
    {
        $record = $this->milik($id);
        $d = $request->validate(['guru_id' => 'required|integer|min:1']);
        if ((int) $d['guru_id'] === (int) $record->guru_id) {
            throw new Tolak('Guru wali sudah sama, tidak ada perubahan.', 409);
        }
        $record->update($d);

        return $this->response('Wali kelas berhasil diganti.', 200, $this->baris($record->fresh()));
    }

    public function remove($id)
    {
        $this->milik($id)->delete();

        return $this->response('Penugasan wali kelas berhasil dihapus.', 202);
    }

    public function getByKelas(Request $request, $kelasId)
    {
        return $this->daftar($request, WaliKelas::where('kelas_id', $kelasId)->orderByDesc('created_at'), "Wali kelas id:{$kelasId}.");
    }

    public function getByGuru(Request $request, $guruId)
    {
        return $this->daftar($request, WaliKelas::where('guru_id', $guruId), "Kelas yang diwali guru id:{$guruId}.");
    }
}
