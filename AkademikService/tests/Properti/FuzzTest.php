<?php

namespace Tests\Properti;

use Bersama\Uji\Acak;
use Bersama\Uji\Fuzz;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FuzzTest extends TestCase
{
    use Fuzz;

    private const FIELD = [
        'siswa_id', 'kelas_id', 'guru_id', 'mapel_id', 'tahun_ajaran', 'semester', 'limit_siswa', 'page', 'per_page', 'tanggal', 'hari', 'ke',
        'jam_mulai', 'jam_selesai', 'periode_id', 'pengampu_mapel_id', 'siswa_kelas_id', 'jam_mulai_id', 'jam_selesai_id', 'ruangan', 'catatan',
        'nilai_harian', 'nilai_harian_1', 'nilai_uts', 'nilai_uas', 'bobot_harian', 'bobot_uts', 'bobot_uas', 'kelas_ids', 'detail',
        'tanggal_mulai', 'tanggal_selesai', 'tanggal_dari', 'tanggal_sampai', 'nama', 'jenis', 'berlaku_dari', 'berlaku_sampai', 'kbm_normal', 'keterangan',
        'judul', 'kategori', 'deskripsi', 'lokasi', 'dari', 'sampai', 'subjek_tipe', 'subjek_id', 'terminal_id', 'metode', 'jadwal_id', 'absensi', 'jam_keluar',
        'disetujui_oleh', 'pin_window_id', 'dicatat_oleh', 'batas_terlambat_siswa', 'jam_masuk_sekolah', 'durasi_pin_window_menit',
    ];

    /** Nilai yang SAH per field, supaya sebagian besar permintaan lolos validasi dan menyentuh SQL. */
    private function wajar(string $f, Acak $a): mixed
    {
        return match (true) {
            $f === 'tahun_ajaran' => self::TA,
            $f === 'semester' => $a->int(1, 2),
            $f === 'hari' => $a->pilih(['Senin', 'Sabtu']),
            $f === 'jenis' => $a->pilih(['libur', 'khusus', 'lomba']),
            $f === 'kategori' => 'rapat',
            $f === 'subjek_tipe' => 'guru',
            $f === 'metode' => 'manual',
            $f === 'kelas_ids' => '1,2',
            $f === 'absensi' => [['siswa_id' => 1, 'status' => 'hadir']],
            str_starts_with($f, 'jam_') && !str_ends_with($f, '_id') && $f !== 'jam_keluar', str_starts_with($f, 'batas') => $a->pilih(['07:00', '08:00', '09:30']),
            str_contains($f, 'tanggal') || str_contains($f, 'berlaku') || in_array($f, ['dari', 'sampai', 'jam_keluar'], true) => $a->pilih(['2031-09-01', '2031-09-08', '2031-10-01']),
            in_array($f, ['nama', 'judul', 'keterangan', 'catatan', 'ruangan', 'deskripsi', 'lokasi'], true) => 'teks',
            str_starts_with($f, 'bobot') => $a->pilih([40, 30]),
            default => $a->int(1, 3),
        };
    }

    public function test_tak_ada_masukan_yang_menghasilkan_5xx(): void
    {
        $this->fuzz(
            self::FIELD,
            $this->wajar(...),
            25,
            fn (Acak $a) => $a->mungkin(30) ? ['X-Guru-Id' => '1', 'X-User-Id' => '1'] : ['X-User-Id' => '1'],
            fn () => DB::table('semester_aktif')->insert(['tahun_ajaran' => self::TA, 'semester' => '1', 'tanggal_mulai' => '2031-07-01', 'is_aktif' => 1]),
            50,
        );
    }
}
