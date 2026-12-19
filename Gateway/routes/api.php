<?php

use App\Http\Controllers\Absensi\AbsensiController;
use App\Http\Controllers\Akademik\AkademikController;
use App\Http\Controllers\Akademik\PeringkatAngkatanController;
use App\Http\Controllers\KartuController;
use App\Http\Controllers\Master\ClassController;
use App\Http\Controllers\Master\GuruController;
use App\Http\Controllers\Master\KaryawanController;
use App\Http\Controllers\Master\MapelController;
use App\Http\Controllers\Master\SiswaController;
use App\Http\Controllers\Oauth\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserManagementController;
use App\Http\Middleware\CheckRole;
use Illuminate\Support\Facades\Route;

// Siapa boleh apa ditentukan DI SINI; controller hanya menambah batas yang bergantung pada datanya.
// Rute tanpa check.role = info sekolah untuk semua akun yang login (kecuali akun yang hanya Petugas Acara).
// Kelompok role-nya (CheckRole::PENGELOLA, dst.) didefinisikan di middleware-nya.
// Id di path hanya angka: `kelas/abc/siswa` -> 404, bukan diteruskan ke service.
foreach (['id', 'kelas_id', 'siswa_id', 'guru_id', 'mapel_id', 'pengampu_id', 'jadwal_id', 'subjek_id'] as $param) {
    Route::pattern($param, '[0-9]+');
}
Route::pattern('subjek_tipe', 'guru|karyawan');

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// Dari terminal absensi terdaftar (header X-Terminal-Id + X-Terminal-Token), bukan user login.
Route::middleware('auth.terminal')->controller(AbsensiController::class)->group(function () {
    Route::post('absensi/scan', 'scan');
    Route::post('absensi/pin/absen', 'absenPin');
});

Route::middleware(['auth:api', 'force.pwd', 'batasi.acara'])->group(function () {

    // ─── Sesi & akun ────────────────────────────────────────────────────────────
    Route::get('user', [UserController::class, 'index']);
    Route::controller(AuthController::class)->group(function () {
        Route::post('logout', 'logout');
        Route::post('logout-all', 'logoutAll');
        Route::post('refresh', 'refresh')->middleware('throttle:5,1');
        // Throttle: pemegang token curian tak boleh menebak current_password.
        Route::post('password', 'changePassword')->middleware('throttle:5,1');
        Route::post('register', 'register')->middleware(CheckRole::PENGELOLA);
    });
    Route::controller(UserManagementController::class)->prefix('users')->group(function () {
        Route::middleware(CheckRole::PENGELOLA)->group(function () {
            Route::get('/', 'index');
            Route::get('{id}', 'show');
            Route::delete('{id}', 'destroy');
            Route::post('{id}/password', 'resetPassword');
        });
        // Tanpa AdminSekolah: menghidupkan lagi akun yang disingkirkan seserius membuatnya dari nol.
        Route::middleware(CheckRole::ADMIN)->group(function () {
            Route::get('terhapus', 'terhapus');
            Route::post('{id}/restore', 'restore');
        });
    });

    // ─── Data induk: modul => [controller, siapa yang boleh membaca, punya kartu & foto?] ───────────
    foreach ([
        'class'    => [ClassController::class, null, false],
        'mapel'    => [MapelController::class, null, false],
        'guru'     => [GuruController::class, null, true],
        'siswa'    => [SiswaController::class, CheckRole::DATA_SISWA, true],
        // Siswa tak punya menu Karyawan; daftarnya memuat data pribadi pegawai.
        'karyawan' => [KaryawanController::class, CheckRole::PEGAWAI, true],
    ] as $modul => [$controller, $pembaca, $orang]) {
        Route::prefix($modul)->controller($controller)->group(function () use ($pembaca, $orang) {
            Route::middleware($pembaca ?? [])->group(function () use ($orang) {
                Route::get('all', 'index');
                Route::get('nama', 'nama');
                Route::get('/', 'show');
                if ($orang) {
                    Route::get('foto/{id}', 'foto');
                }
            });
            Route::middleware(CheckRole::PENGELOLA)->group(function () use ($orang) {
                Route::post('/', 'store');
                Route::post('update', 'update');
                Route::delete('{id}', 'destroy');
                if ($orang) {
                    Route::post('kartu/terbitkan', 'terbitkanKartu');
                    Route::post('kartu/blokir', 'blokirKartu');
                }
            });
        });
    }
    Route::get('siswa/saya', [SiswaController::class, 'saya'])->middleware(CheckRole::SISWA);
    Route::get('kartu/qr', [KartuController::class, 'qr'])->middleware(CheckRole::PENGELOLA);
    Route::post('absensi/pin/buka', [AbsensiController::class, 'bukaPinWindow'])->middleware(CheckRole::PENGELOLA);
    Route::post('absensi/pin/atur', [AbsensiController::class, 'aturPin'])->middleware('check.role:Guru,Karyawan');

    // ─── Akademik: `baca` & `tulis` digerakkan tabel di AkademikController ──────────────────────────
    Route::prefix('akademik')->controller(AkademikController::class)->group(function () {
        $baca = function (string ...$daftar) {
            foreach ($daftar as $uri) {
                Route::get($uri, 'baca');
            }
        };

        // Semua akun yang login
        $baca(
            'semester/aktif', 'semester/riwayat', 'jam', 'periode', 'periode/aktif', 'acara', 'pengaturan-absensi/efektif',
            'kelas/{kelas_id}/wali', 'guru/{guru_id}/wali', 'kelas/{kelas_id}/pengampu', 'guru/{guru_id}/mapel', 'mapel/{mapel_id}/guru',
            'jadwal/pengampu/{pengampu_id}', 'jadwal/kelas/{kelas_id}', 'jadwal/guru/{guru_id}',
        );

        Route::middleware(CheckRole::PENGELOLA)->group(function () use ($baca) {
            $baca(
                'kelas/{kelas_id}/siswa/riwayat', 'siswa/{siswa_id}/kelas/riwayat', 'guru/{guru_id}/mapel/riwayat', 'mapel/{mapel_id}/guru/riwayat',
                'jadwal/pengampu/{pengampu_id}/riwayat', 'jadwal/kelas/{kelas_id}/riwayat', 'jadwal/guru/{guru_id}/riwayat',
                'pengaturan-absensi', 'pengaturan-nilai', 'absensi/rekap/pegawai/{subjek_tipe}/{subjek_id}',
            );
            Route::get('siswa/belum-terdaftar', 'siswaBelumTerdaftar');
            Route::get('nilai/ranking/angkatan', [PeringkatAngkatanController::class, 'index']);
            Route::get('nilai/ranking/angkatan/export', [PeringkatAngkatanController::class, 'export']);

            Route::post('kelas/assign', 'tempatkan');
            Route::patch('kelas/assign/{id}', 'tempatkan');
            Route::delete('kelas/assign/{id}', 'tulis');
            Route::post('semester/aktif', 'setSemesterAktif');
            Route::post('pengaturan-nilai', 'tulis');
            Route::patch('pengaturan-nilai/{id}', 'tulis');
            foreach (['wali', 'pengampu', 'jam', 'jadwal', 'periode', 'pengaturan-absensi'] as $sumber) {
                Route::post($sumber, 'tulis');
                Route::patch("{$sumber}/{id}", 'tulis');
                Route::delete("{$sumber}/{id}", 'tulis');
            }
        });
        foreach (['acara' => 'check.role:SuperAdmin,Admin,AdminSekolah,PetugasAcara', 'nilai' => CheckRole::PENILAI] as $sumber => $penulis) {
            Route::post($sumber, 'tulis')->middleware($penulis);
            Route::patch("{$sumber}/{id}", 'tulis')->middleware($penulis);
            Route::delete("{$sumber}/{id}", 'tulis')->middleware($penulis);
        }

        // Roster = data siswa: gate-nya sama dengan siswa/all.
        Route::middleware(CheckRole::DATA_SISWA)->group(fn () => $baca('kelas/{kelas_id}/siswa', 'siswa/{siswa_id}/kelas'));
        Route::middleware(CheckRole::STAF_NILAI)->group(fn () => $baca(
            'nilai/pengampu/{pengampu_id}', 'nilai/kelas/{kelas_id}', 'nilai/siswa/{siswa_id}', 'nilai/ranking/kelas/{kelas_id}',
            'raport/siswa/{siswa_id}', 'raport/kelas/{kelas_id}',
            'absensi/rekap/harian/kelas/{kelas_id}', 'absensi/rekap/harian/siswa/{siswa_id}', 'absensi/rekap/pelajaran/siswa/{siswa_id}',
        ));
        Route::middleware(CheckRole::PENILAI)->group(function () use ($baca) {
            $baca('absensi/pelajaran/{jadwal_id}/siswa', 'absensi/keluar');
            Route::post('absensi/keluar', 'catatKeluar');
            Route::delete('absensi/keluar/{id}', 'batalKeluar');
        });
        Route::middleware('check.role:Guru')->group(function () use ($baca) {
            $baca('absensi/pelajaran/sekarang');
            Route::post('absensi/pelajaran/tandai', 'tandaiPelajaran');
        });

        // Milik sendiri: subjeknya dari token, jadi tak bisa dipakai melihat orang lain.
        Route::middleware(CheckRole::SISWA)->group(function () {
            foreach (['nilai', 'raport', 'absensi/rekap/harian', 'absensi/rekap/pelajaran'] as $sumber) {
                Route::get("{$sumber}/saya", 'milikSiswa');
            }
            Route::get('nilai/ranking/saya', 'rankingSaya');
        });
        Route::get('jadwal/siswa/{siswa_id}', 'jadwalSiswa')->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Siswa');
        Route::get('absensi/rekap/pegawai/saya', 'rekapPegawaiSaya')->middleware(CheckRole::PEGAWAI);
    });
});
