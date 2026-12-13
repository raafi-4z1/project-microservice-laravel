<?php

namespace Bersama;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/** Baris guru/siswa/karyawan. Foto disimpan sebagai path di disk privat, keluar sebagai data URI. */
abstract class Orang extends Model
{
    use SoftDeletes;

    protected $guarded = [];   // controller hanya mengisi kolom dari daftar isiannya

    protected $hidden = ['pin_hash'];

    protected $casts = ['kartu_diterbitkan_at' => 'datetime'];

    /** null bila kolomnya kosong ATAU berkasnya hilang (storage tak ikut git). */
    public function getFotoAttribute(?string $path): ?string
    {
        $disk = Storage::disk('private');

        return $path && $disk->exists($path) ? "data:{$disk->mimeType($path)};base64," . base64_encode($disk->get($path)) : null;
    }

    /** Path asli, melewati accessor di atas. */
    public function pathFoto(): ?string
    {
        return $this->getRawOriginal('foto');
    }
}
