<?php

namespace App\Http\Controllers;

use App\Models\RuangKelas;
use Bersama\KontrolerRekaman;
use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RuangKelasController extends KontrolerRekaman
{
    protected const MODEL        = RuangKelas::class;
    protected const SEBUTAN      = 'Ruang kelas';
    protected const ID           = 'idKelas';
    protected const KOLOM_NAMA   = 'nama_kelas';
    protected const PESAN_DAFTAR = 'List Ruang Kelas.';
    protected const DAFTAR       = ['id', 'nama_kelas', 'tingkat', 'jurusan', 'limit_siswa'];
    protected const CARI         = ['nama_kelas', 'jurusan'];
    protected const PETA         = ['nama_kelas' => 'namaKelas', 'limit_siswa' => 'limitSiswa'];

    private const ROMBEL = [1 => 'X', 2 => 'XI', 3 => 'XII'];

    private const PESAN = ['jurusan.in' => 'Jurusan harus MIPA atau IPS.', 'tingkat.in' => 'Tingkatan harus 1, 2, atau 3.'];

    /** tingkat/jurusan: laporan se-angkatan & dropdown tak perlu menarik seluruh kelas. */
    protected function aturanDaftar(): array
    {
        return ['tingkat' => 'sometimes|in:1,2,3', 'jurusan' => 'sometimes|string|max:20'];
    }

    protected function saring(Builder $query, Request $request): void
    {
        $query->when($request->filled('tingkat'), fn ($q) => $q->where('tingkat', $request->tingkat))
            ->when($request->filled('jurusan'), fn ($q) => $q->where('jurusan', strtoupper($request->jurusan)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalkan($request);
        $request->validate([
            'noKelas'    => 'required|integer|min:1|max:99',
            'tingkat'    => 'required|in:1,2,3',
            'jurusan'    => 'required|in:MIPA,IPS',
            'limitSiswa' => 'required|integer|min:1|max:62',
        ], self::PESAN);

        $kelas = $this->simpan(new RuangKelas, [
            'nama_kelas'  => $this->namaKelas($request->tingkat, $request->jurusan, (int) $request->noKelas),
            'tingkat'     => $request->tingkat,
            'jurusan'     => $request->jurusan,
            'limit_siswa' => $request->limitSiswa,
        ]);

        return $this->response('Ruang kelas berhasil disimpan.', 201, $this->namai($kelas->toArray()));
    }

    public function update(Request $request): JsonResponse
    {
        $this->normalkan($request);
        $request->validate([
            'idKelas'    => 'required|integer',
            'namaKelas'  => 'sometimes|string|max:25',
            'noKelas'    => 'sometimes|integer|min:1|max:99',
            'tingkat'    => 'sometimes|in:1,2,3',
            'jurusan'    => 'sometimes|in:MIPA,IPS',
            'limitSiswa' => 'sometimes|integer|min:1|max:62',
        ], self::PESAN);

        $kelas = RuangKelas::withTrashed()->find($request->idKelas) ?? throw new Tolak("Ruang kelas dengan id:{$request->idKelas} tidak ditemukan.", 404);
        if ($kelas->trashed()) {
            throw new Tolak('Data sudah dihapus.', 404);
        }

        $isi = array_filter(['tingkat' => $request->tingkat, 'jurusan' => $request->jurusan, 'limit_siswa' => $request->limitSiswa, 'nama_kelas' => $request->namaKelas], filled(...));
        if (!isset($isi['nama_kelas']) && $request->anyFilled(['tingkat', 'jurusan', 'noKelas'])) {
            $isi['nama_kelas'] = $this->namaKelas(
                $isi['tingkat'] ?? $kelas->tingkat,
                $isi['jurusan'] ?? $kelas->jurusan,
                $request->filled('noKelas') ? (int) $request->noKelas : Str::afterLast($kelas->nama_kelas, ' '),
            );
        }
        if (!$isi) {
            throw new Tolak('Tidak ada data yang diperbarui.', 400);
        }
        $this->simpan($kelas, $isi);

        return $this->response("Ruang kelas dengan id:{$kelas->id} berhasil diupdate.", 202, $this->namai($kelas->fresh()->toArray()));
    }

    /**
     * Nama tersusun dari tingkat + jurusan + nomor, jadi nama unik = kombinasi unik. Hanya kelas
     * AKTIF yang dihitung: nama kelas yang sudah dihapus boleh dipakai lagi (karena itu bukan indeks unik).
     */
    private function simpan(RuangKelas $kelas, array $isi): RuangKelas
    {
        return Kunci::pegang('kelas-nama', function () use ($kelas, $isi) {
            $nama = $isi['nama_kelas'] ?? null;
            if ($nama !== null && RuangKelas::where('nama_kelas', $nama)->whereKeyNot($kelas->id)->exists()) {
                throw new Tolak("Kelas {$nama} sudah ada.", 409);
            }
            $kelas->fill($isi)->save();

            return $kelas;
        });
    }

    private function namaKelas($tingkat, string $jurusan, int|string $nomor): string
    {
        $nama = self::ROMBEL[(int) $tingkat] . " {$jurusan} {$nomor}";
        // Nama buatan sendiri tanpa spasi ikut utuh sebagai "nomor" dan bisa melebihi lebar kolom.
        return mb_strlen($nama) <= 25 ? $nama : throw new Tolak("Nama kelas \"{$nama}\" melebihi 25 karakter. Kirim noKelas atau namaKelas.", 422);
    }

    /** Hanya string: null/array dibiarkan supaya ditolak validasi (422). */
    private function normalkan(Request $request): void
    {
        if (is_string($request->jurusan)) {
            $request->merge(['jurusan' => strtoupper($request->jurusan)]);
        }
    }
}
