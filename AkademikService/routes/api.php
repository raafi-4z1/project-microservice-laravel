<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SiswaKelasController;
use App\Http\Controllers\PengampuMapelController;
use App\Http\Controllers\SemesterAktifController;
use App\Http\Controllers\JamPelajaranController;
use App\Http\Controllers\JadwalPelajaranController;
use App\Http\Controllers\NilaiController;
use App\Http\Controllers\PengaturanNilaiController;
use App\Http\Controllers\AbsensiController;
use App\Http\Controllers\WaliKelasController;
use App\Http\Controllers\AcaraController;
use App\Http\Controllers\PeriodeKhususController;
use App\Http\Controllers\PengaturanAbsensiController;

Route::prefix('akademik')->group(function () {

    // Pembagian Kelas
    Route::post('kelas/assign', [SiswaKelasController::class, 'assign']);
    Route::patch('kelas/assign/{id}', [SiswaKelasController::class, 'pindahKelas']);
    Route::delete('kelas/assign/{id}', [SiswaKelasController::class, 'removeSiswa']);
    Route::get('kelas/{kelas_id}/siswa', [SiswaKelasController::class, 'getSiswaByKelas']);
    Route::get('siswa-kelas/terdaftar', [SiswaKelasController::class, 'getSiswaTerdaftar']);
    Route::get('siswa/{siswa_id}/kelas', [SiswaKelasController::class, 'getKelasBySiswa']);
    // Riwayat lengkap (termasuk data yang sudah diubah/dibatalkan)
    Route::get('kelas/{kelas_id}/siswa/riwayat', [SiswaKelasController::class, 'getRiwayatKelas']);
    Route::get('siswa/{siswa_id}/kelas/riwayat', [SiswaKelasController::class, 'getRiwayatSiswa']);

    // Pengaturan Absensi (ambang terlambat dll) — default semester + override per periode
    Route::get('pengaturan-absensi/efektif', [PengaturanAbsensiController::class, 'efektif']);
    Route::get('pengaturan-absensi',         [PengaturanAbsensiController::class, 'index']);
    Route::post('pengaturan-absensi',        [PengaturanAbsensiController::class, 'store']);
    Route::patch('pengaturan-absensi/{id}',  [PengaturanAbsensiController::class, 'update']);
    Route::delete('pengaturan-absensi/{id}', [PengaturanAbsensiController::class, 'destroy']);

    // Periode Khusus (Ramadan / ujian / libur / kegiatan khusus)
    Route::get('periode/aktif', [PeriodeKhususController::class, 'aktif']);
    Route::get('periode',       [PeriodeKhususController::class, 'index']);
    Route::post('periode',      [PeriodeKhususController::class, 'store']);
    Route::patch('periode/{id}',  [PeriodeKhususController::class, 'update']);
    Route::delete('periode/{id}', [PeriodeKhususController::class, 'destroy']);

    // Acara / agenda sekolah untuk kalender bulanan. TERPISAH dari `periode`:
    // periode mengubah aturan KBM, acara hanya agenda yang ditampilkan.
    Route::get('acara',           [AcaraController::class, 'index']);
    Route::post('acara',          [AcaraController::class, 'store']);
    Route::patch('acara/{id}',    [AcaraController::class, 'update']);
    Route::delete('acara/{id}',   [AcaraController::class, 'destroy']);

    // Wali Kelas
    Route::post('wali', [WaliKelasController::class, 'assign']);
    Route::patch('wali/{id}', [WaliKelasController::class, 'gantiWali']);
    Route::delete('wali/{id}', [WaliKelasController::class, 'remove']);
    Route::get('kelas/{kelas_id}/wali', [WaliKelasController::class, 'getByKelas']);
    Route::get('guru/{guru_id}/wali', [WaliKelasController::class, 'getByGuru']);

    // Pengampu Mapel
    Route::post('pengampu', [PengampuMapelController::class, 'assign']);
    Route::patch('pengampu/{id}', [PengampuMapelController::class, 'gantiGuru']);
    Route::delete('pengampu/{id}', [PengampuMapelController::class, 'removeGuru']);
    Route::get('kelas/{kelas_id}/pengampu', [PengampuMapelController::class, 'getByKelas']);
    Route::get('guru/{guru_id}/mapel', [PengampuMapelController::class, 'getMapelByGuru']);
    Route::get('mapel/{mapel_id}/guru', [PengampuMapelController::class, 'getGuruByMapel']);
    // Riwayat lengkap (termasuk data yang sudah diubah/dibatalkan)
    Route::get('guru/{guru_id}/mapel/riwayat', [PengampuMapelController::class, 'getRiwayatGuru']);
    Route::get('mapel/{mapel_id}/guru/riwayat', [PengampuMapelController::class, 'getRiwayatMapel']);

    // Semester Aktif — acuan tahun ajaran untuk seluruh sistem
    Route::get('semester/aktif', [SemesterAktifController::class, 'getAktif']);
    Route::post('semester/aktif', [SemesterAktifController::class, 'setAktif']);
    Route::get('semester/riwayat', [SemesterAktifController::class, 'getRiwayat']);

    // Jam Pelajaran (master slot waktu)
    Route::get('jam', [JamPelajaranController::class, 'index']);
    Route::post('jam', [JamPelajaranController::class, 'store']);
    Route::patch('jam/{id}', [JamPelajaranController::class, 'update']);
    Route::delete('jam/{id}', [JamPelajaranController::class, 'destroy']);

    // Jadwal Pelajaran
    Route::post('jadwal', [JadwalPelajaranController::class, 'store']);
    Route::patch('jadwal/{id}', [JadwalPelajaranController::class, 'update']);
    Route::delete('jadwal/{id}', [JadwalPelajaranController::class, 'destroy']);
    Route::get('jadwal/pengampu/{pengampu_id}', [JadwalPelajaranController::class, 'getByPengampu']);
    Route::get('jadwal/kelas/{kelas_id}', [JadwalPelajaranController::class, 'getByKelas']);
    Route::get('jadwal/guru/{guru_id}', [JadwalPelajaranController::class, 'getByGuru']);
    Route::get('jadwal/siswa/{siswa_id}', [JadwalPelajaranController::class, 'getBySiswa']);
    // Riwayat lengkap (termasuk jadwal yang sudah dihapus)
    Route::get('jadwal/pengampu/{pengampu_id}/riwayat', [JadwalPelajaranController::class, 'getRiwayatByPengampu']);
    Route::get('jadwal/kelas/{kelas_id}/riwayat', [JadwalPelajaranController::class, 'getRiwayatByKelas']);
    Route::get('jadwal/guru/{guru_id}/riwayat', [JadwalPelajaranController::class, 'getRiwayatByGuru']);

    // Pengaturan Bobot Nilai (dikonfigurasi per semester)
    Route::get('pengaturan-nilai', [PengaturanNilaiController::class, 'index']);
    Route::post('pengaturan-nilai', [PengaturanNilaiController::class, 'store']);
    Route::patch('pengaturan-nilai/{id}', [PengaturanNilaiController::class, 'update']);

    // Nilai & Raport
    Route::post('nilai', [NilaiController::class, 'store']);
    Route::patch('nilai/{id}', [NilaiController::class, 'update']);
    Route::delete('nilai/{id}', [NilaiController::class, 'destroy']);
    Route::get('nilai/pengampu/{pengampu_id}', [NilaiController::class, 'getByPengampu']);
    Route::get('nilai/kelas/{kelas_id}',       [NilaiController::class, 'getByKelas']);
    Route::get('nilai/siswa/{siswa_id}',        [NilaiController::class, 'getBySiswa']);
    Route::get('nilai/raport/siswa/{siswa_id}', [NilaiController::class, 'getRaportSiswa']);
    Route::get('nilai/raport/kelas/{kelas_id}', [NilaiController::class, 'getRaportKelas']);
    Route::get('nilai/ranking/kelas/{kelas_id}',[NilaiController::class, 'getRankingKelas']);
    // Data mentah laporan se-angkatan (peringkat dihitung Gateway, lihat controller)
    Route::get('nilai/angkatan/rekap',          [NilaiController::class, 'rekapAngkatan']);

    // Absensi — pencatatan scan masuk (dipanggil Gateway setelah resolve kartu/terminal)
    Route::post('absensi/scan-siswa',   [AbsensiController::class, 'scanSiswa']);
    Route::post('absensi/scan-pegawai', [AbsensiController::class, 'scanPegawai']);

    // Absensi per pelajaran — guru menandai siswa saat jam pelajarannya
    Route::get('absensi/pelajaran/sekarang',          [AbsensiController::class, 'pelajaranSekarang']);
    Route::get('absensi/pelajaran/{jadwal_id}/siswa', [AbsensiController::class, 'daftarSiswaJadwal']);
    Route::post('absensi/pelajaran/tandai',           [AbsensiController::class, 'tandaiPelajaran']);

    // Absensi keluar (pulang awal / izin keluar) — disetujui wali kelas / admin
    Route::post('absensi/keluar', [AbsensiController::class, 'catatKeluar']);
    Route::get('absensi/keluar',  [AbsensiController::class, 'daftarKeluar']);
    Route::delete('absensi/keluar/{id}', [AbsensiController::class, 'batalKeluar']);

    // Rekap absensi
    Route::get('absensi/rekap/harian/kelas/{kelas_id}',   [AbsensiController::class, 'rekapHarianKelas']);
    Route::get('absensi/rekap/harian/siswa/{siswa_id}',   [AbsensiController::class, 'rekapHarianSiswa']);
    Route::get('absensi/rekap/pelajaran/siswa/{siswa_id}',[AbsensiController::class, 'rekapPelajaranSiswa']);
    Route::get('absensi/rekap/pegawai/{subjek_tipe}/{subjek_id}', [AbsensiController::class, 'rekapPegawai']);
});
