<?php

namespace App\Http\Middleware;

use Bersama\Amplop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tolak berkas unggahan yang gagal SEBELUM autentikasi berjalan, jadi wajib middleware global.
 *
 * Passport mengubah request menjadi PSR-7 dan membuka setiap berkas lewat getRealPath(). Berkas yang
 * ditolak PHP (mis. melewati upload_max_filesize) tak punya path, sehingga fopen("") meledak jadi 500
 * padahal kesalahannya di sisi klien.
 */
class TolakUploadGagal
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach (Arr::dot($request->allFiles()) as $field => $berkas) {
            $pesan = match (true) {
                in_array($berkas->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    => "Ukuran berkas {$field} melebihi batas unggah server (maks " . round(UploadedFile::getMaxFilesize() / 1048576, 1) . ' MB).',
                $berkas->getError() === UPLOAD_ERR_PARTIAL => "Berkas {$field} hanya terunggah sebagian. Coba unggah ulang.",
                default => null,
            };
            if ($pesan) {
                return Amplop::buat($pesan, 422, [$field => [$pesan]]);
            }
            // Sisanya kesalahan server; realpath gagal bila upload_tmp_dir tak bisa di-list (C:\Windows\Temp).
            if (!$berkas->isValid() || $berkas->getRealPath() === false) {
                return Amplop::buat("Upload {$field} gagal di server: " . ($berkas->isValid() ? 'realpath gagal, periksa upload_tmp_dir di php.ini.' : $berkas->getErrorMessage()), 500);
            }
        }

        return $next($request);
    }
}
