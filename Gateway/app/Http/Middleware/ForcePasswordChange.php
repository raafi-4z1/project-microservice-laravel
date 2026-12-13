<?php

namespace App\Http\Middleware;

use Bersama\Amplop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Akun berpassword awal hanya boleh melihat profil, mengganti password, dan keluar. */
class ForcePasswordChange
{
    private const BOLEH = ['api/password', 'api/user', 'api/logout', 'api/logout-all'];

    public function handle(Request $request, Closure $next): Response
    {
        return $request->user()?->must_change_password && !in_array($request->path(), self::BOLEH, true)
            ? Amplop::buat('Anda wajib mengganti password sebelum dapat mengakses fitur lain.', 403, ['mustChangePassword' => true])
            : $next($request);
    }
}
