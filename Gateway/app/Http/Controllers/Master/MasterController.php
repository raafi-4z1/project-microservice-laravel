<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Services\Layanan;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Data induk milik satu service: diteruskan apa adanya, yang mengubah data dicatat di audit. */
abstract class MasterController extends Controller
{
    /** Nama service (= awalan rutenya), sumber di audit log, dan kunci id di JSON. */
    protected const LAYANAN = '';
    protected const SUMBER = '';
    protected const ID = '';

    /** Parameter daftar yang diteruskan. Selain ini dibuang: klien tak bisa menitipkan flag internal. */
    protected const SARING = ['page', 'per_page', 'search'];

    protected const CATAT_BUAT = [];
    protected const CATAT_UBAH = [];

    public function index(Request $request): Response
    {
        return $this->layanan()->kirim('GET', 'all', $request->only(static::SARING));
    }

    public function show(Request $request): Response
    {
        return $this->layanan()->kirim('GET', '', $request->only([static::ID]));
    }

    /** id + nama saja (tanpa PII), termasuk yang sudah dihapus: cache id -> nama di klien. */
    public function nama(Request $request): Response
    {
        return $this->layanan()->kirim('GET', 'nama', $request->only(['ids']));
    }

    public function store(Request $request): Response
    {
        return $this->bilaBerhasil($this->layanan()->kirim('POST', '', $request->all()), fn ($data) => $this->auditBuat($request, $data));
    }

    public function update(Request $request): Response
    {
        return $this->bilaBerhasil($this->layanan()->kirim('POST', 'update', $request->all()), fn () => $this->auditUbah($request));
    }

    public function destroy(Request $request, $id): Response
    {
        return $this->bilaBerhasil($this->layanan()->kirim('DELETE', $id), fn () => $this->audit('deleted', static::SUMBER, $id));
    }

    protected function layanan(): Layanan
    {
        return Layanan::dari(static::LAYANAN);
    }

    protected function auditBuat(Request $request, array $data, array $tambahan = []): void
    {
        $rincian = array_combine(static::CATAT_BUAT, array_map(fn ($k) => $data[$k] ?? $request->input($k), static::CATAT_BUAT));
        $this->audit('created', static::SUMBER, $data[static::ID] ?? null, $rincian + $tambahan);
    }

    protected function auditUbah(Request $request, array $tambahan = []): void
    {
        $this->audit('updated', static::SUMBER, $request->input(static::ID), array_filter($request->only(static::CATAT_UBAH)) + $tambahan);
    }
}
