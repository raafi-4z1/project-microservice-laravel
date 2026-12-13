<?php

namespace Bersama;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;

/** Foto profil: divalidasi, dipotong 360x480, disimpan webp di disk privat. */
final class Foto
{
    /**
     * max_width/max_height menutup decompression bomb: `max:2048` membatasi ukuran BERKAS. PNG polos
     * 20000x20000 hanya ratusan KB tapi butuh 1,6 GB saat di-decode. `dimensions` hanya membaca header.
     */
    public static function aturan(string $wajib, string $mimes): array
    {
        return [$wajib, 'file', 'image', "mimes:{$mimes}", 'max:2048', 'bail', 'dimensions:min_width=360,min_height=480,max_width=6000,max_height=6000'];
    }

    public static function simpan(UploadedFile $berkas): string
    {
        // autoOrientation dimatikan: kalau aktif, read() memutar gambar RESOLUSI PENUH (6000x6000
        // ~568 MB, lewat memory_limit). Potong dulu — sisi ditukar bila EXIF 5-8 — baru putar hasilnya.
        $gambar   = ImageManager::gd(autoOrientation: false)->read($berkas->getPathname());
        $tertukar = in_array($gambar->exif('IFD0.Orientation'), [5, 6, 7, 8], true);
        $webp     = $gambar->coverDown($tertukar ? 480 : 360, $tertukar ? 360 : 480)->orient()->toWebp(85);

        $path = 'profiles/' . now()->format('Y-m-d') . '_' . Str::random(24) . '.webp';
        Storage::disk('private')->put($path, (string) $webp);

        return $path;
    }

    public static function hapus(?string $path): void
    {
        if ($path) {
            Storage::disk('private')->delete($path);
        }
    }
}
