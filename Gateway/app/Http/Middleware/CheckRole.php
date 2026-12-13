<?php

namespace App\Http\Middleware;

use Bersama\Amplop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * check.role:SuperAdmin,Admin,AdminSekolah — lolos bila role cocok ATAU penandanya menyala.
 *
 * AdminSekolah (staf TU) dan PetugasAcara bukan nilai users.role: pemiliknya tetap berrole Karyawan/Guru
 * supaya absensi dan hak bacanya tak berubah. Middleware ini hanya MEMBERI hak, tak pernah mencabut;
 * yang mengurung Petugas Acara adalah BatasiPetugasAcara.
 */
class CheckRole
{
    public const PENGELOLA  = 'check.role:SuperAdmin,Admin,AdminSekolah';
    public const ADMIN      = 'check.role:SuperAdmin,Admin';
    /** Nilai, raport, dan absensi siswa adalah data akademik: karyawan biasa (satpam, kebersihan) tak ikut. */
    public const STAF_NILAI = 'check.role:SuperAdmin,Admin,AdminSekolah,Guru';
    public const PENILAI    = 'check.role:SuperAdmin,Admin,Guru';
    public const DATA_SISWA = 'check.role:SuperAdmin,Admin,AdminSekolah,Guru,Siswa';
    public const PEGAWAI    = 'check.role:SuperAdmin,Admin,Guru,Karyawan';
    public const SISWA      = 'check.role:Siswa';

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user  = $request->user();
        $lolos = $user && (in_array($user->role, $roles, true)
            || (in_array('AdminSekolah', $roles, true) && $user->isAdminSekolah())
            || (in_array('PetugasAcara', $roles, true) && $user->isPetugasAcara()));

        // Hindari frasa "memiliki akses": security-tests.ps1 memakainya sebagai tanda mendarat di service internal.
        return $lolos ? $next($request) : Amplop::buat('Anda tidak berhak mengakses fitur ini.', 403);
    }
}
