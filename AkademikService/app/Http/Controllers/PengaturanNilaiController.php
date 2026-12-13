<?php

namespace App\Http\Controllers;

use App\Models\PengaturanNilai;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PengaturanNilaiController extends Controller
{
    private const BOBOT = ['bobot_harian', 'bobot_uts', 'bobot_uas'];

    public function index(Request $request)
    {
        $request->validate(self::FILTER_PERIODE, self::PESAN_PERIODE);

        return $this->response('Daftar pengaturan nilai.', 200, $this->saring($request, PengaturanNilai::orderBy('tahun_ajaran')->orderBy('semester'))->get()->map($this->baris(...)));
    }

    public function store(Request $request)
    {
        $d = $request->validate($this->wajibPeriode() + array_fill_keys(self::BOBOT, 'required|integer|min:1|max:98'), self::PESAN_PERIODE);
        $this->pastikanSeratus($d);

        return Kunci::pegang('bobot', function () use ($d) {
            if (PengaturanNilai::where(['tahun_ajaran' => $d['tahun_ajaran'], 'semester' => $d['semester']])->exists()) {
                throw new Tolak("Pengaturan nilai untuk semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']} sudah ada. Ubah lewat tombol Edit.", 409);
            }
            $record = PengaturanNilai::create($d);

            return $this->response('Pengaturan nilai berhasil disimpan.', 201, $this->baris($record) + ['nilaiDihitungUlang' => $this->hitungUlang($record)]);
        });
    }

    public function update(Request $request, $id)
    {
        $record = $this->cari(PengaturanNilai::class, $id, "Pengaturan nilai dengan id:{$id} tidak ditemukan.");
        $d = $request->validate(array_fill_keys(self::BOBOT, 'sometimes|integer|min:1|max:98')) + $record->only(self::BOBOT);
        $this->pastikanSeratus($d);

        return Kunci::pegang('bobot', function () use ($record, $d) {
            $record->update($d);

            return $this->response('Pengaturan nilai berhasil diperbarui.', 200, $this->baris($record->fresh()) + ['nilaiDihitungUlang' => $this->hitungUlang($record)]);
        });
    }

    private function pastikanSeratus(array $d): void
    {
        $total = (int) ($d['bobot_harian'] + $d['bobot_uts'] + $d['bobot_uas']);
        if ($total !== 100) {
            throw new Tolak("Total bobot harus 100 (saat ini: {$total}).");
        }
    }

    /**
     * nilai_akhir tersimpan per nilai, jadi bobot baru harus diterapkan ke SEMUA nilai semester itu;
     * kalau tidak, raport & ranking menjadi campuran dua rumus tanpa ada yang tahu. Satu UPDATE
     * beraritmetika DECIMAL (eksak) — hasilnya sama dengan Nilai::hitungAkhir (dijaga NilaiTest).
     *
     * @return int jumlah nilai yang BERUBAH; komponen belum lengkap tetap null
     */
    private function hitungUlang(PengaturanNilai $p): int
    {
        $baru = 'ROUND((n.nilai_harian * ? + n.nilai_uts * ? + n.nilai_uas * ?) / 100, 2)';
        $b    = [$p->bobot_harian, $p->bobot_uts, $p->bobot_uas];

        return DB::update("UPDATE nilai n JOIN pengampu_mapels pm ON pm.id = n.pengampu_mapel_id AND pm.deleted_at IS NULL
            SET n.nilai_akhir = {$baru}, n.updated_at = ?
            WHERE n.deleted_at IS NULL AND pm.tahun_ajaran = ? AND pm.semester = ? AND NOT (n.nilai_akhir <=> {$baru})",
            [...$b, now(), $p->tahun_ajaran, (string) $p->semester, ...$b]);
    }

    protected function baris(mixed $r): array
    {
        return [
            'idPengaturan' => $r->id,
            'tahunAjaran'  => $r->tahun_ajaran,
            'semester'     => $r->semester,
            'bobotHarian'  => $r->bobot_harian,
            'bobotUts'     => $r->bobot_uts,
            'bobotUas'     => $r->bobot_uas,
        ];
    }
}
