<?php

use App\Http\Controllers\Akademik\AkademikController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', 'force.pwd', 'batasi.acara'])->prefix(config('gateway.akademik_prefix'))->group(function () {

    // Pembagian Kelas — Write: SuperAdmin, Admin, Administrator Sekolah | Read: pengelola, Guru, Siswa
    Route::post('kelas/assign', [AkademikController::class, 'assignSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('kelas/assign/{id}', [AkademikController::class, 'pindahKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('kelas/assign/{id}', [AkademikController::class, 'removeSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    // Roster & riwayat kelas siswa = data siswa: gate-nya SAMA dengan siswa/all. Dulu
    // terbuka untuk semua role, sehingga karyawan biasa (satpam, kebersihan) bisa
    // membaca nama siswa per kelas yang sengaja ditutup di siswa/all & siswa/nama.
    Route::get('kelas/{kelas_id}/siswa', [AkademikController::class, 'getSiswaByKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru,Siswa');
    Route::get('siswa/belum-terdaftar', [AkademikController::class, 'getSiswaBelumTerdaftar'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('siswa/{siswa_id}/kelas', [AkademikController::class, 'getKelasBySiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru,Siswa');
    // Riwayat: SuperAdmin, Admin, Administrator Sekolah (data sensitif pencatatan sekolah)
    Route::get('kelas/{kelas_id}/siswa/riwayat', [AkademikController::class, 'getRiwayatKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('siswa/{siswa_id}/kelas/riwayat', [AkademikController::class, 'getRiwayatSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Pengaturan Absensi — Write: SuperAdmin, Admin, Administrator Sekolah | Read efektif: semua role
    Route::get('pengaturan-absensi/efektif', [AkademikController::class, 'getPengaturanAbsensiEfektif']);
    Route::get('pengaturan-absensi', [AkademikController::class, 'getPengaturanAbsensi'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::post('pengaturan-absensi', [AkademikController::class, 'storePengaturanAbsensi'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('pengaturan-absensi/{id}', [AkademikController::class, 'updatePengaturanAbsensi'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('pengaturan-absensi/{id}', [AkademikController::class, 'destroyPengaturanAbsensi'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Periode Khusus (Ramadan/ujian/libur/kegiatan) — Write: SuperAdmin, Admin, Administrator Sekolah | Read: semua role
    Route::get('periode/aktif', [AkademikController::class, 'getPeriodeAktif']);
    Route::get('periode', [AkademikController::class, 'getPeriode']);
    Route::post('periode', [AkademikController::class, 'storePeriode'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('periode/{id}', [AkademikController::class, 'updatePeriode'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('periode/{id}', [AkademikController::class, 'destroyPeriode'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Acara / agenda sekolah (kalender bulanan) — Read: SEMUA role (info sekolah
    // tanpa PII) | Write: pengelola + Petugas Acara.
    Route::get('acara', [AkademikController::class, 'getAcara']);
    Route::post('acara', [AkademikController::class, 'storeAcara'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,PetugasAcara');
    Route::patch('acara/{id}', [AkademikController::class, 'updateAcara'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,PetugasAcara');
    Route::delete('acara/{id}', [AkademikController::class, 'destroyAcara'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,PetugasAcara');

    // Wali Kelas — Write: SuperAdmin, Admin, Administrator Sekolah | Read: semua role
    Route::post('wali', [AkademikController::class, 'assignWali'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('wali/{id}', [AkademikController::class, 'gantiWali'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('wali/{id}', [AkademikController::class, 'removeWali'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('kelas/{kelas_id}/wali', [AkademikController::class, 'getWaliByKelas']);
    Route::get('guru/{guru_id}/wali', [AkademikController::class, 'getWaliByGuru']);

    // Pengampu Mapel — Write: SuperAdmin, Admin, Administrator Sekolah | Read: semua role
    Route::post('pengampu', [AkademikController::class, 'assignGuru'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('pengampu/{id}', [AkademikController::class, 'gantiGuru'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('pengampu/{id}', [AkademikController::class, 'removeGuru'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('kelas/{kelas_id}/pengampu', [AkademikController::class, 'getPengampuByKelas']);
    Route::get('guru/{guru_id}/mapel', [AkademikController::class, 'getMapelByGuru']);
    Route::get('mapel/{mapel_id}/guru', [AkademikController::class, 'getGuruByMapel']);
    // Riwayat: SuperAdmin, Admin, Administrator Sekolah (data sensitif pencatatan sekolah)
    Route::get('guru/{guru_id}/mapel/riwayat', [AkademikController::class, 'getRiwayatGuru'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('mapel/{mapel_id}/guru/riwayat', [AkademikController::class, 'getRiwayatMapel'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Semester Aktif — acuan tahun ajaran untuk seluruh sistem
    Route::get('semester/aktif', [AkademikController::class, 'getSemesterAktif']);
    Route::post('semester/aktif', [AkademikController::class, 'setSemesterAktif'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('semester/riwayat', [AkademikController::class, 'getRiwayatSemester']);

    // Jam Pelajaran (master slot waktu) — Write: SuperAdmin, Admin, Administrator Sekolah | Read: semua role
    Route::get('jam', [AkademikController::class, 'getJamPelajaran']);
    Route::post('jam', [AkademikController::class, 'storeJam'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('jam/{id}', [AkademikController::class, 'updateJam'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('jam/{id}', [AkademikController::class, 'destroyJam'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Jadwal Pelajaran — Write: SuperAdmin, Admin, Administrator Sekolah | Read: semua role
    Route::post('jadwal', [AkademikController::class, 'storeJadwal'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('jadwal/{id}', [AkademikController::class, 'updateJadwal'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::delete('jadwal/{id}', [AkademikController::class, 'removeJadwal'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('jadwal/pengampu/{pengampu_id}', [AkademikController::class, 'getJadwalByPengampu']);
    Route::get('jadwal/kelas/{kelas_id}', [AkademikController::class, 'getJadwalByKelas']);
    Route::get('jadwal/guru/{guru_id}', [AkademikController::class, 'getJadwalByGuru']);
    // Pengelola + siswa pemiliknya (dicek di controller). Dulu tanpa check.role: siapa pun
    // yang login bisa membuka jadwal siswa mana pun (keputusan 2026-12-12).
    Route::get('jadwal/siswa/{siswa_id}', [AkademikController::class, 'getJadwalBySiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Siswa');
    // Riwayat: SuperAdmin, Admin, Administrator Sekolah (data historis termasuk yang sudah dihapus)
    Route::get('jadwal/pengampu/{pengampu_id}/riwayat', [AkademikController::class, 'getRiwayatJadwalByPengampu'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('jadwal/kelas/{kelas_id}/riwayat', [AkademikController::class, 'getRiwayatJadwalByKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('jadwal/guru/{guru_id}/riwayat', [AkademikController::class, 'getRiwayatJadwalByGuru'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Pengaturan Bobot Nilai — SuperAdmin, Admin, Administrator Sekolah
    Route::get('pengaturan-nilai', [AkademikController::class, 'getPengaturanNilai'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::post('pengaturan-nilai', [AkademikController::class, 'storePengaturanNilai'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::patch('pengaturan-nilai/{id}', [AkademikController::class, 'updatePengaturanNilai'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Nilai & Raport — Write: Admin, SuperAdmin, Guru | Read: sesuai role
    //
    // Karyawan biasa (satpam, kebersihan, dsb. — isAdminSekolah=false) TIDAK
    // boleh membaca nilai/raport siswa: itu data akademik, bukan info sekolah.
    // Yang berhak: pengelola (SuperAdmin/Admin/Administrator Sekolah) dan guru
    // sesuai lingkupnya (wali kelas untuk data se-kelas, pengampu untuk
    // matkulnya sendiri — dijaga di controller lewat OtorisasiGuru).
    Route::post('nilai', [AkademikController::class, 'storeNilai'])->middleware('check.role:SuperAdmin,Admin,Guru');
    Route::patch('nilai/{id}', [AkademikController::class, 'updateNilai'])->middleware('check.role:SuperAdmin,Admin,Guru');
    Route::delete('nilai/{id}', [AkademikController::class, 'destroyNilai'])->middleware('check.role:SuperAdmin,Admin,Guru');
    Route::get('nilai/pengampu/{pengampu_id}', [AkademikController::class, 'getNilaiByPengampu'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    Route::get('nilai/kelas/{kelas_id}', [AkademikController::class, 'getNilaiByKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    Route::get('nilai/siswa/{siswa_id}', [AkademikController::class, 'getNilaiBySiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    // Siswa: self-only via /nilai/saya
    Route::get('nilai/saya', [AkademikController::class, 'getNilaiSaya'])->middleware('check.role:Siswa');

    // Raport — pengelola + guru (sesuai lingkup); Siswa (diri sendiri via /saya)
    Route::get('raport/saya', [AkademikController::class, 'getRaportSaya'])->middleware('check.role:Siswa');
    Route::get('raport/siswa/{siswa_id}', [AkademikController::class, 'getRaportSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    Route::get('raport/kelas/{kelas_id}', [AkademikController::class, 'getRaportKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');

    // Ranking — Siswa (posisi sendiri via /saya); pengelola + guru wali (full)
    Route::get('nilai/ranking/saya', [AkademikController::class, 'getRankingSaya'])->middleware('check.role:Siswa');
    Route::get('nilai/ranking/kelas/{kelas_id}', [AkademikController::class, 'getRankingKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    // Laporan peringkat se-angkatan (satu tingkat, opsional per jurusan) — Admin saja.
    // Didaftarkan SEBELUM ranking/kelas/{id} tidak perlu: path-nya berbeda segmen.
    // /export HARUS didaftarkan sebelum route induknya tidak perlu (segmen beda),
    // tapi urutan ini tetap dijaga agar mudah dibaca.
    Route::get('nilai/ranking/angkatan/export', [AkademikController::class, 'exportRankingAngkatan'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
    Route::get('nilai/ranking/angkatan', [AkademikController::class, 'getRankingAngkatan'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');

    // Absensi per pelajaran — Guru menandai siswa saat jam pelajarannya
    Route::get('absensi/pelajaran/sekarang', [AkademikController::class, 'getPelajaranSekarang'])->middleware('check.role:Guru');
    Route::post('absensi/pelajaran/tandai', [AkademikController::class, 'tandaiPelajaran'])->middleware('check.role:Guru');
    Route::get('absensi/pelajaran/{jadwal_id}/siswa', [AkademikController::class, 'getDaftarSiswaJadwal'])->middleware('check.role:SuperAdmin,Admin,Guru');

    // Absensi keluar (pulang awal / izin keluar) — disetujui wali kelas / admin
    Route::post('absensi/keluar', [AkademikController::class, 'catatKeluar'])->middleware('check.role:SuperAdmin,Admin,Guru');
    Route::get('absensi/keluar', [AkademikController::class, 'daftarKeluar'])->middleware('check.role:SuperAdmin,Admin,Guru');

    // Rekap absensi — Siswa lihat miliknya via /saya; staf lihat penuh
    Route::get('absensi/rekap/harian/saya', [AkademikController::class, 'rekapHarianSaya'])->middleware('check.role:Siswa');
    Route::get('absensi/rekap/pelajaran/saya', [AkademikController::class, 'rekapPelajaranSaya'])->middleware('check.role:Siswa');
    // Rekap absensi SISWA ikut aturan yang sama dengan nilai/raport: data siswa,
    // jadi karyawan biasa ditutup. Rekap dirinya sendiri tetap terbuka di bawah.
    Route::get('absensi/rekap/harian/kelas/{kelas_id}', [AkademikController::class, 'rekapHarianKelas'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    Route::get('absensi/rekap/harian/siswa/{siswa_id}', [AkademikController::class, 'rekapHarianSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    Route::get('absensi/rekap/pelajaran/siswa/{siswa_id}', [AkademikController::class, 'rekapPelajaranSiswa'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah,Guru');
    // Pegawai (guru/karyawan) melihat rekap absensi DIRINYA sendiri.
    // Subjek diresolve dari email token, jadi tidak bisa dipakai melihat pegawai lain.
    Route::get('absensi/rekap/pegawai/saya', [AkademikController::class, 'rekapPegawaiSaya'])->middleware('check.role:SuperAdmin,Admin,Guru,Karyawan');
    Route::get('absensi/rekap/pegawai/{subjek_tipe}/{subjek_id}', [AkademikController::class, 'rekapPegawai'])->middleware('check.role:SuperAdmin,Admin,AdminSekolah');
});
