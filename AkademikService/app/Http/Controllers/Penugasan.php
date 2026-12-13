<?php

namespace App\Http\Controllers;

use Bersama\Kunci;
use Bersama\Tolak;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;

/** Penugasan per semester (siswa -> kelas, guru -> mapel di kelas, guru -> wali kelas). Dihapus = soft delete. */
abstract class Penugasan extends Controller
{
    /** @var class-string<Model> */
    protected const MODEL = Model::class;

    protected const PETA = [];

    protected const SEBUTAN = '';

    protected function baris(mixed $r): array
    {
        return self::petakan(is_array($r) ? $r : $r->toArray(), static::PETA + [
            'tahun_ajaran' => 'tahunAjaran', 'semester' => 'semester', 'deleted_at' => 'deletedAt',
        ]);
    }

    protected function milik(int|string $id): Model
    {
        return $this->cari(static::MODEL, $id, 'Data ' . static::SEBUTAN . " dengan id:{$id} tidak ditemukan.");
    }

    /**
     * Penugasan yang pernah dibatalkan DIHIDUPKAN LAGI: indeks uniknya ikut menghitung baris terhapus.
     *
     * @param callable(): void $periksa  syarat lain (mis. kapasitas), dijalankan sesudah cek ganda
     */
    protected function tetapkan(array $kunci, array $isi, string $sudahAda, string $berhasil, ?callable $periksa = null): JsonResponse
    {
        return Kunci::pegang('penugasan', function () use ($kunci, $isi, $sudahAda, $berhasil, $periksa) {
            $lama = (static::MODEL)::withTrashed()->where($kunci)->first();
            if ($lama && !$lama->trashed()) {
                throw new Tolak($sudahAda, 409);
            }
            $periksa && $periksa();
            $lama?->forceFill(['deleted_at' => null] + $isi)->save();

            return $this->response($berhasil, 201, $this->baris($lama?->fresh() ?? (static::MODEL)::create($kunci + $isi)));
        });
    }
}
