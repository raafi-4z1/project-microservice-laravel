<?php

namespace Bersama;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD data induk (kelas, mapel, guru, siswa, karyawan): daftar, detail, hapus, dan /nama.
 * Turunannya menyebut tabelnya lewat konstanta dan menambah aturan miliknya sendiri.
 */
abstract class KontrolerRekaman extends Kontroler
{
    /** @var class-string<Model> */
    protected const MODEL = Model::class;

    /** Sebutan di pesan, kunci JSON id, dan kolom nama. */
    protected const SEBUTAN = '';
    protected const ID = 'id';
    protected const KOLOM_NAMA = 'nama_lengkap';

    protected const PESAN_DAFTAR = '';

    /** Kolom di daftar, kolom yang dicari, dan kolom database => kunci JSON (yang tak disebut apa adanya). */
    protected const DAFTAR = [];
    protected const CARI = [];
    protected const PETA = [];

    public function index(Request $request): JsonResponse
    {
        $request->validate(Halaman::ATURAN + ['search' => 'sometimes|string|max:100'] + $this->aturanDaftar());
        $query = static::MODEL::select(static::DAFTAR)->orderBy('id');   // tanpa urutan, halaman bisa tumpang tindih
        if ($request->filled('search')) {
            $query->whereAny($this->kolomCari($request), 'like', "%{$request->input('search')}%");
        }
        $this->saring($query, $request);

        $isi = Halaman::bungkus($query->paginate((int) $request->input('per_page', 5)), $this->namai(...));

        return $this->response(static::PESAN_DAFTAR, 200, $this->lengkapi($isi, $request));
    }

    public function show(Request $request): JsonResponse
    {
        $baris = $this->temukan($request->input(static::ID));

        return $this->response(static::SEBUTAN . " dengan id:{$baris->id}.", 200, $this->namai($baris->toArray()));
    }

    public function destroy($id): JsonResponse
    {
        $baris = $this->temukan($id);
        $baris->delete();

        return $this->response(static::SEBUTAN . " dengan id:{$id} berhasil dihapus.", 202, $this->sisaHapus($baris));
    }

    /**
     * GET /{prefix}/nama — id + nama saja, TERMASUK yang sudah dihapus: riwayat hanya menyimpan id,
     * dan justru entitas yang sudah lulus/pindah/dihapus yang dulu tampil sebagai "#<id>".
     * `?ids=1,2,3` menyaring. BUKAN pengganti /all untuk dropdown.
     */
    public function nama(Request $request): JsonResponse
    {
        $request->validate(['ids' => 'sometimes|string|max:4000']);
        $query = static::MODEL::withTrashed()->toBase()->select('id', static::KOLOM_NAMA)->orderBy(static::KOLOM_NAMA);
        if ($request->filled('ids')) {
            // Tanpa angka valid hasilnya kosong, bukan SELURUH tabel: satu salah ketik di klien
            // tak boleh menarik data seluruh sekolah.
            $query->whereIn('id', array_filter(array_map('intval', explode(',', $request->input('ids'))), fn ($id) => $id > 0));
        }
        $kunci = $this->peta()[static::KOLOM_NAMA];

        return $this->response('Daftar nama.', 200, $query->get()->map(fn ($r) => [static::ID => $r->id, $kunci => $r->{static::KOLOM_NAMA}]));
    }

    /** 422 bila id tak pernah ada, 404 bila sudah dihapus. */
    protected function temukan(mixed $id): Model
    {
        validator(
            [static::ID => $id],
            [static::ID => ['bail', 'required', 'integer', Rule::exists(static::MODEL, 'id')]],
            [static::ID . '.exists' => static::SEBUTAN . ' dengan id :input tidak ada di database.'],
        )->validate();

        return static::MODEL::find($id) ?? throw new Tolak('Data sudah dihapus.', 404);
    }

    /** Baris database -> JSON klien. */
    protected function namai(array $baris): array
    {
        $peta  = $this->peta();
        $hasil = [];
        foreach ($baris as $kolom => $nilai) {
            $hasil[$peta[$kolom] ?? $kolom] = $nilai;
        }

        return $hasil;
    }

    protected function peta(): array
    {
        return ['id' => static::ID] + static::PETA;
    }

    protected function aturanDaftar(): array
    {
        return [];
    }

    protected function kolomCari(Request $request): array
    {
        return static::CARI;
    }

    protected function saring(Builder $query, Request $request): void
    {
    }

    protected function lengkapi(array $isi, Request $request): array
    {
        return $isi;
    }

    /** `data` pada respons hapus. */
    protected function sisaHapus(Model $baris): array
    {
        return [];
    }
}
