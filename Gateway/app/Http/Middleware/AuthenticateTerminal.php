<?php

namespace App\Http\Middleware;

use App\Models\Terminal;
use Bersama\Amplop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Absensi hanya dari terminal terdaftar: id + token di header, lalu IP-nya di jaringan sekolah
 * (mode produksi) atau koordinatnya di area sekolah (mode demo).
 */
class AuthenticateTerminal
{
    public function handle(Request $request, Closure $next): Response
    {
        [$id, $token] = [$request->header('X-Terminal-Id'), $request->header('X-Terminal-Token')];
        if (!$id || !$token) {
            return Amplop::buat('Terminal tidak terautentikasi.', 401);
        }
        $terminal = Terminal::find($id);
        if (!$terminal?->is_aktif || !$terminal->verifyToken($token)) {
            return Amplop::buat('Terminal tidak dikenali atau nonaktif.', 401);
        }
        if ($terminal->mode === 'produksi') {
            if (!$terminal->ipAllowed($request->ip())) {
                return Amplop::buat('Absen hanya bisa dari jaringan sekolah.', 403);
            }
        } else {
            [$lat, $lng] = array_map(fn ($k) => is_numeric($request->input($k)) ? (float) $request->input($k) : null, ['lat', 'lng']);
            if (!$terminal->withinGeofence($lat, $lng)) {
                return Amplop::buat('Berada di luar area sekolah.', 403, ['lokasiDitolak' => true]);
            }
        }
        $request->attributes->set('terminal', $terminal);

        return $next($request);
    }
}
