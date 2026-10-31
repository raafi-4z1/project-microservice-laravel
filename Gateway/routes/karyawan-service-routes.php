<?php

use App\Http\Controllers\Master\KaryawanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'force.pwd', 'batasi.acara'])->prefix(config('gateway.karyawan_prefix'))->group(function(){
    // Sama dengan detail: Siswa 403 (modul Karyawan tak ada di menu siswa). Dulu
    // keduanya tanpa check.role, sehingga Siswa menerima email/NIP/status kartu
    // seluruh pegawai padahal detailnya 403 (temuan app 2026-10-31).
    Route::get('all', [KaryawanController::class, 'index'])->middleware('check.role:SuperAdmin,Admin,Guru,Karyawan');
    Route::get('nama', [KaryawanController::class, 'nama'])->middleware('check.role:SuperAdmin,Admin,Guru,Karyawan');
    Route::get('foto/{id}', [KaryawanController::class, 'foto'])->middleware('check.role:SuperAdmin,Admin,Guru,Karyawan');
    // Detail berisi data pribadi (alamat, no_telp). Siswa diblokir (modul
    // Karyawan memang tidak ada di menu siswa); Guru dan karyawan biasa
    // menerima versi tersaring — field publik saja, lihat KaryawanController::show.
    Route::get('/', [KaryawanController::class, 'show'])->middleware('check.role:SuperAdmin,Admin,Guru,Karyawan');
    Route::post('/', [KaryawanController::class, 'store'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::post('update', [KaryawanController::class, 'update'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    // Kartu absensi — SuperAdmin/Admin/Administrator Sekolah
    Route::post('kartu/terbitkan', [KaryawanController::class, 'terbitkanKartu'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::post('kartu/blokir', [KaryawanController::class, 'blokirKartu'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('/{id}', [KaryawanController::class, 'destroy'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
});
