<?php

namespace App\Http\Middleware;

use Bersama\Amplop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun yang HANYA Petugas Acara: 403 di mana pun selain agenda dan profil sendiri.
 *
 * Daftar yang BOLEH, bukan yang dilarang: banyak rute baca sengaja tanpa check.role, dan rute baru
 * tanpa gate otomatis tertutup baginya. Pengelola yang merangkap panitia tak menyempit haknya.
 */
class BatasiPetugasAcara
{
    private const PENUH = ['api/akademik/acara', 'api/akademik/acara/*', 'api/user', 'api/logout', 'api/logout-all', 'api/refresh', 'api/password'];

    /** Untuk memilih tanggal ia harus MELIHAT periode yang memblokir acaranya, tapi tak boleh menggesernya. */
    private const BACA = ['api/akademik/periode', 'api/akademik/periode/aktif', 'api/akademik/semester/aktif'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user?->isPetugasAcara() || $user->isPengelola()
            || $request->is(...self::PENUH) || ($request->isMethodSafe() && $request->is(...self::BACA))) {
            return $next($request);
        }

        return Amplop::buat('Akun Petugas Acara hanya dapat mengelola agenda sekolah.', 403);
    }
}
