<?php

namespace App\Http\Controllers;

use App\Models\Mapel;
use Bersama\KontrolerRekaman;
use Bersama\Tolak;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MapelController extends KontrolerRekaman
{
    protected const MODEL        = Mapel::class;
    protected const SEBUTAN      = 'Mata Pelajaran';
    protected const ID           = 'idPelajaran';
    protected const KOLOM_NAMA   = 'nama_pelajaran';
    protected const PESAN_DAFTAR = 'Daftar mata pelajaran.';
    protected const DAFTAR       = ['id', 'kode', 'nama_pelajaran', 'keterangan'];
    protected const CARI         = ['kode', 'nama_pelajaran'];
    protected const PETA         = ['nama_pelajaran' => 'namaPelajaran'];

    public function store(Request $request): JsonResponse
    {
        $mapel = Mapel::create($this->isi($request, 'required') + ['keterangan' => null]);

        return $this->response('Mata Pelajaran berhasil disimpan.', 201, $this->namai($mapel->toArray()));
    }

    public function update(Request $request): JsonResponse
    {
        $isi   = $this->isi($request, 'sometimes', ['idPelajaran' => 'required|integer']);
        $mapel = Mapel::withTrashed()->find($request->idPelajaran) ?? throw new Tolak("Mata Pelajaran dengan id:{$request->idPelajaran} tidak ditemukan.", 404);
        if ($mapel->trashed()) {
            throw new Tolak('Data sudah dihapus.', 404);
        }
        if (!$isi) {
            throw new Tolak('Tidak ada data yang diperbarui.', 400);
        }
        $mapel->update($isi);

        return $this->response("Mata Pelajaran dengan id:{$mapel->id} berhasil diupdate.", 202, $this->namai($mapel->fresh()->toArray()));
    }

    /** Batas = lebar kolom; kode unik juga terhadap mapel yang sudah dihapus, karena indeksnya mencakup baris itu. */
    private function isi(Request $request, string $wajib, array $aturan = []): array
    {
        // Dinormalkan SEBELUM validasi supaya cek unik memakai nilai yang disimpan ("mtk " = "MTK").
        if (is_string($request->kode)) {
            $request->merge(['kode' => strtoupper(trim($request->kode))]);
        }
        $request->validate($aturan + [
            'kode'          => ['bail', $wajib, 'string', 'max:50', Rule::unique(Mapel::class, 'kode')->ignore(filter_var($request->idPelajaran, FILTER_VALIDATE_INT) ?: null)],
            'namaPelajaran' => "{$wajib}|string|max:128",
            'keterangan'    => 'sometimes|nullable|string|max:255',
        ]);

        return array_filter(['kode' => $request->kode, 'nama_pelajaran' => $request->namaPelajaran, 'keterangan' => $request->keterangan], filled(...));
    }
}
