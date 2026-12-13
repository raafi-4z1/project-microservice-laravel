<?php

namespace App\Http\Controllers;

use App\Models\Nilai;
use App\Models\PengampuMapel;
use App\Models\PengaturanNilai;
use App\Models\SiswaKelas;
use App\Traits\OtorisasiGuru;
use Bersama\Angka;
use Bersama\Tolak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NilaiController extends Controller
{
    use OtorisasiGuru;

    private const RELASI = ['siswaKelas', 'pengampuMapel'];

    private const ANGKA = 'nullable|numeric|min:0|max:100';

    /** `nilai_harian` tunggal = alias slot 1 untuk klien lama; tanpa ini nilainya hilang diam-diam. */
    private function komponen(Request $request, array $aturan = []): array
    {
        $d = $request->validate($aturan + array_fill_keys([...Nilai::SLOT, 'nilai_harian', 'nilai_uts', 'nilai_uas'], self::ANGKA));
        if (array_key_exists('nilai_harian', $d) && !isset($d['nilai_harian_1'])) {
            $d['nilai_harian_1'] = $d['nilai_harian'];
        }
        $d = array_intersect_key($d, array_flip(Nilai::KOMPONEN));

        // Dibulatkan di sini, bukan oleh kolom desimalnya: turunannya harus dihitung dari yang tersimpan.
        return array_map(fn ($v) => $v === null ? null : round((float) $v, 2), $d);
    }

    public function store(Request $request)
    {
        $isi = $this->komponen($request, ['siswa_kelas_id' => 'required|integer|min:1', 'pengampu_mapel_id' => 'required|integer|min:1']);
        $sk  = $this->cari(SiswaKelas::class, $request->siswa_kelas_id, "Data siswa kelas dengan id:{$request->siswa_kelas_id} tidak ditemukan.");
        $pm  = $this->cari(PengampuMapel::class, $request->pengampu_mapel_id, "Data pengampu mapel dengan id:{$request->pengampu_mapel_id} tidak ditemukan.");
        $sama = ['kelas_id', 'tahun_ajaran', 'semester'];
        if ($sk->only($sama) != $pm->only($sama)) {
            throw new Tolak('Siswa dan pengampu mapel tidak berada di kelas/semester yang sama.');
        }
        $this->pastikanMapelnya($request, $pm, 'menginput');

        // Slot yang sudah ada (juga yang terhapus) ditimpa seluruhnya. Dua "Simpan" bersamaan: yang
        // kalah ditolak indeks unik, lalu updateOrCreate membaca ulang barisnya dan menimpanya.
        $data = (new Nilai)->isi($isi + array_fill_keys(Nilai::KOMPONEN, null), PengaturanNilai::bobot($pm->tahun_ajaran, $pm->semester))->getAttributes();
        $record = Nilai::withTrashed()->updateOrCreate(['siswa_kelas_id' => $sk->id, 'pengampu_mapel_id' => $pm->id], $data);
        if ($record->trashed()) {
            $record->restore();
        }

        return $this->response('Nilai berhasil disimpan.', 201, $this->baris($record->load(self::RELASI)));
    }

    // PATCH parsial: hanya yang DIKIRIM yang berubah; kirim null untuk mengosongkan satu ulangan.
    public function update(Request $request, $id)
    {
        $record = $this->milik($id);
        $this->pastikanMapelnya($request, $record->pengampuMapel, 'mengubah');
        $isi = $this->komponen($request) ?: throw new Tolak('Tidak ada field yang diubah.');
        $pm  = $record->pengampuMapel ?? throw new Tolak('Mata pelajaran untuk nilai ini sudah dihapus.', 409);
        $record->isi($isi, PengaturanNilai::bobot($pm->tahun_ajaran, $pm->semester))->save();

        return $this->response('Nilai berhasil diperbarui.', 200, $this->baris($record->load(self::RELASI)));
    }

    public function destroy(Request $request, $id)
    {
        $record = $this->milik($id);
        $this->pastikanMapelnya($request, $record->pengampuMapel, 'menghapus');
        $record->delete();

        return $this->response('Nilai berhasil dihapus.', 202);
    }

    private function milik($id): Nilai
    {
        return $this->cari(Nilai::class, $id, "Nilai dengan id:{$id} tidak ditemukan.");
    }

    private function pastikanMapelnya(Request $request, ?PengampuMapel $pm, string $aksi): void
    {
        $guruId = $this->guruId($request);
        if ($guruId && (int) $pm?->guru_id !== $guruId) {
            throw new Tolak("Anda hanya dapat {$aksi} nilai untuk mapel yang Anda ampu.", 403);
        }
    }

    /**
     * Hanya anggota AKTIF kelas itu: pindah kelas memindahkan baris siswa_kelas yang sama sedang
     * nilainya tetap menunjuk pengampu kelas lama. Nilainya tidak hilang — ada di nilai & raport siswanya.
     */
    private function nilaiAnggota($kelasId): Builder
    {
        return Nilai::whereHas('siswaKelas', fn ($q) => $q->where('kelas_id', $kelasId));
    }

    private function balas(Builder $q, string $pesan)
    {
        return $this->response($pesan, 200, $q->with(self::RELASI)->get()->map($this->baris(...)));
    }

    public function getByPengampu(Request $request, $pengampuId)
    {
        $this->pastikanPengampu($request, $pengampuId);
        $kelasId = PengampuMapel::whereKey($pengampuId)->value('kelas_id');

        return $this->balas($this->nilaiAnggota($kelasId)->where('pengampu_mapel_id', $pengampuId)->orderBy('siswa_kelas_id'), "Nilai pengampu id:{$pengampuId}.");
    }

    public function getByKelas(Request $request, $kelasId)
    {
        $request->validate(self::FILTER_PERIODE);
        $this->pastikanWali($request, (int) $kelasId);

        return $this->balas($this->nilaiAnggota($kelasId)
            ->whereHas('pengampuMapel', fn ($q) => $this->saring($request, $q->where('kelas_id', $kelasId)))
            ->orderBy('siswa_kelas_id')->orderBy('pengampu_mapel_id'), "Nilai kelas id:{$kelasId}.");
    }

    public function getBySiswa(Request $request, $siswaId)
    {
        $request->validate(self::FILTER_PERIODE);

        return $this->balas($this->nilaiSiswa($request, $siswaId), "Nilai siswa id:{$siswaId}.");
    }

    /** Tanpa nilai yatim (pengampunya sudah dihapus): tak punya mapel dan akan menyeret rata-rata. */
    private function nilaiSiswa(Request $request, $siswaId): Builder
    {
        return Nilai::whereHas('siswaKelas', fn ($q) => $this->saring($request, $q->where('siswa_id', $siswaId)))
            ->whereHas('pengampuMapel')->orderBy('pengampu_mapel_id');
    }

    /** [tahun_ajaran, semester] wajib untuk raport & peringkat. */
    private function periodeRaport(Request $request, array $aturan = []): array
    {
        $d = $request->validate($aturan + $this->wajibPeriode(), self::PESAN_PERIODE);

        return ['tahunAjaran' => $d['tahun_ajaran'], 'semester' => (int) $d['semester']];
    }

    private function bobot(array $periode): array
    {
        return array_combine(['bobotHarian', 'bobotUts', 'bobotUas'], PengaturanNilai::bobot($periode['tahunAjaran'], $periode['semester']));
    }

    /** @return array{nilai:Collection,rataRata:?float} isi raport satu siswa */
    private function raport(Collection $nilai, bool $sendiri): array
    {
        return [
            'nilai' => $nilai->map(fn (Nilai $n) => ($sendiri ? ['idNilai' => $n->id, 'guruId' => $n->pengampuMapel->guru_id] : []) + [
                'pengampuMapelId' => $n->pengampu_mapel_id,
                'mapelId'         => $n->pengampuMapel->mapel_id,
                'nilaiHarian'     => $n->nilai_harian,
                'ulanganHarian'   => $n->ulanganHarian(),
                'nilaiUts'        => $n->nilai_uts,
                'nilaiUas'        => $n->nilai_uas,
                'nilaiAkhir'      => $n->nilai_akhir,
            ])->values(),
            'rataRata' => Angka::rata($nilai->pluck('nilai_akhir')),
        ];
    }

    public function getRaportSiswa(Request $request, $siswaId)
    {
        $periode = $this->periodeRaport($request);

        return $this->response("Raport siswa id:{$siswaId}.", 200, ['siswaId' => (int) $siswaId] + $periode + ['bobot' => $this->bobot($periode)]
            + $this->raport($this->nilaiSiswa($request, $siswaId)->with('pengampuMapel')->get(), true));
    }

    public function getRaportKelas(Request $request, $kelasId)
    {
        $periode = $this->periodeRaport($request);
        $this->pastikanWali($request, (int) $kelasId);

        $anggota = $this->saring($request, SiswaKelas::where('kelas_id', $kelasId))->get();
        $nilai   = Nilai::with('pengampuMapel')->whereHas('pengampuMapel')->whereIn('siswa_kelas_id', $anggota->modelKeys())
            ->orderBy('pengampu_mapel_id')->get()->groupBy('siswa_kelas_id');

        return $this->response("Raport kelas id:{$kelasId}.", 200, ['kelasId' => (int) $kelasId] + $periode + [
            'bobot' => $this->bobot($periode),
            'siswa' => $anggota->map(fn ($sk) => ['siswaId' => $sk->siswa_id, 'siswaKelasId' => $sk->id] + $this->raport($nilai[$sk->id] ?? collect(), false)),
        ]);
    }

    /** Peringkat kompetisi (seri = peringkat sama). X-Siswa-Id: hanya posisi siswa itu, bukan daftar lengkap. */
    public function getRankingKelas(Request $request, $kelasId)
    {
        $periode = $this->periodeRaport($request);
        $this->pastikanWali($request, (int) $kelasId);

        $urut = DB::table('nilai as n')
            ->join('siswa_kelas as sk', 'n.siswa_kelas_id', '=', 'sk.id')
            ->join('pengampu_mapels as pm', 'n.pengampu_mapel_id', '=', 'pm.id')
            ->whereNull(['n.deleted_at', 'sk.deleted_at', 'pm.deleted_at'])
            ->whereNotNull('n.nilai_akhir')
            // sk.kelas_id: siswa yang sudah pindah tak ikut diperingkat di kelas lamanya.
            ->where(['pm.kelas_id' => $kelasId, 'sk.kelas_id' => $kelasId, 'pm.tahun_ajaran' => $periode['tahunAjaran'], 'pm.semester' => (string) $periode['semester']])
            ->groupBy('sk.siswa_id')
            ->selectRaw('sk.siswa_id, ROUND(AVG(n.nilai_akhir), 2) as rata')
            ->orderByDesc('rata')->orderBy('sk.siswa_id')
            ->get();
        $peringkat = Angka::peringkat($urut->pluck('rata')->all());
        $data = ['kelasId' => (int) $kelasId] + $periode + ['totalSiswa' => $urut->count()];

        if ($siswaId = (int) $request->header('X-Siswa-Id')) {
            $i = $urut->search(fn ($r) => (int) $r->siswa_id === $siswaId);
            $data += $i === false ? ['peringkat' => null, 'rataRata' => null] : ['peringkat' => $peringkat[$i], 'rataRata' => (float) $urut[$i]->rata];
        } else {
            $data['ranking'] = $urut->map(fn ($r, $i) => ['peringkat' => $peringkat[$i], 'siswaId' => $r->siswa_id, 'rataRata' => (float) $r->rata]);
        }

        return $this->response("Peringkat kelas id:{$kelasId}.", 200, $data);
    }

    /**
     * Data MENTAH per siswa untuk laporan se-angkatan; peringkatnya dihitung Gateway karena seri
     * diurutkan menurut nama (milik SiswaService). Mapel yang BELUM dinilai dihitung 0: penyebutnya
     * jumlah mapel di kelas itu, bukan jumlah nilai.
     */
    public function rekapAngkatan(Request $request)
    {
        $periode  = $this->periodeRaport($request, ['kelas_ids' => 'required|string', 'detail' => 'sometimes|in:0,1']);
        $kelasIds = array_values(array_filter(array_map('intval', explode(',', $request->kelas_ids)))) ?: throw new Tolak('kelas_ids tidak berisi id yang valid.');
        $detail   = $request->boolean('detail');

        $mapel   = $this->saring($request, PengampuMapel::whereIn('kelas_id', $kelasIds))->get(['id', 'kelas_id', 'mapel_id'])->groupBy('kelas_id');
        $anggota = $this->saring($request, SiswaKelas::whereIn('kelas_id', $kelasIds))->get(['id', 'siswa_id', 'kelas_id']);
        $nilai   = [];
        foreach (Nilai::whereIn('siswa_kelas_id', $anggota->modelKeys())->toBase()->get(['siswa_kelas_id', 'pengampu_mapel_id', 'nilai_akhir']) as $n) {
            $nilai[$n->siswa_kelas_id][$n->pengampu_mapel_id] = $n->nilai_akhir;
        }

        return $this->response('Rekap nilai se-angkatan.', 200, $periode + [
            'kelasIds' => $kelasIds,
            'siswa'    => $anggota->map(function ($sk) use ($mapel, $nilai, $detail) {
                $perMapel = collect($mapel[$sk->kelas_id] ?? [])->map(fn ($pm) => [
                    'pengampuMapelId' => $pm->id,
                    'mapelId'         => $pm->mapel_id,
                    'nilaiAkhir'      => (float) ($nilai[$sk->id][$pm->id] ?? 0),
                    'dinilai'         => isset($nilai[$sk->id][$pm->id]),
                ])->values();

                return [
                    'siswaId'      => (int) $sk->siswa_id,
                    'kelasId'      => (int) $sk->kelas_id,
                    'siswaKelasId' => (int) $sk->id,
                    'jumlahMapel'  => $perMapel->count(),
                    'belumDinilai' => $perMapel->where('dinilai', false)->count(),
                    'rataRata'     => Angka::rata($perMapel->pluck('nilaiAkhir')) ?? 0.0,
                ] + ($detail ? ['nilai' => $perMapel] : []);
            }),
        ]);
    }

    protected function baris(mixed $r): array
    {
        $ulangan = $r->ulanganHarian();
        $pm      = $r->pengampuMapel;

        return array_filter([
            'idNilai'         => $r->id,
            'siswaKelasId'    => $r->siswa_kelas_id,
            'siswaId'         => $r->siswaKelas?->siswa_id,
            'pengampuMapelId' => $r->pengampu_mapel_id,
            'guruId'          => $pm?->guru_id,
            'mapelId'         => $pm?->mapel_id,
            'kelasId'         => $pm?->kelas_id,
            'tahunAjaran'     => $pm?->tahun_ajaran,
            'semester'        => $pm ? (int) $pm->semester : null,
            'nilaiHarian'     => $r->nilai_harian,   // rata-rata ulangan yang terisi
            'ulanganHarian'   => $ulangan,
            'jumlahUlangan'   => count(array_filter($ulangan, fn ($v) => $v !== null)),
            'nilaiUts'        => $r->nilai_uts,
            'nilaiUas'        => $r->nilai_uas,
            'nilaiAkhir'      => $r->nilai_akhir,
            'deletedAt'       => $r->deleted_at?->toDateTimeString(),
        ], fn ($v) => $v !== null);
    }
}
