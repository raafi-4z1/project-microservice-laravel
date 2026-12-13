<?php

namespace Tests\Properti;

use App\Models\AbsensiHarian;
use App\Models\JadwalPelajaran;
use App\Models\JamPelajaran;
use App\Models\Nilai;
use App\Models\PengaturanAbsensi;
use App\Models\PengaturanNilai;
use App\Models\PengampuMapel;
use App\Models\SemesterAktif;
use App\Models\SiswaKelas;
use Bersama\Uji\Serentak;
use Tests\TestCase;

/** Aturan yang sama harus bertahan saat request datang BERSAMAAN (ketuk dua kali, dua admin, dua terminal). */
class BalapanTest extends TestCase
{
    use Serentak;

    private const P = ['tahun_ajaran' => self::TA, 'semester' => 1];

    protected function tearDown(): void
    {
        $this->kosongkan();
        parent::tearDown();
    }

    /** @return array<int,int> jumlah per status */
    private function kirim(string $url, array ...$isi): array
    {
        $status = array_count_values(array_column($this->serentak(array_map(fn ($d) => ['POST', "/api/akademik/{$url}", $d], $isi)), 0));
        ksort($status);

        return $status;
    }

    public function test_kapasitas_kelas_tak_terlampaui_dan_siswa_tak_dobel(): void
    {
        $this->assertSame([201 => 2, 409 => 4], $this->kirim('kelas/assign', ...array_map(fn ($s) => ['siswa_id' => $s, 'kelas_id' => 1, 'limit_siswa' => 2] + self::P, range(1, 6))));
        $this->assertSame(2, SiswaKelas::count());
        $this->assertSame([201 => 1, 409 => 4], $this->kirim('kelas/assign', ...array_map(fn ($k) => ['siswa_id' => 9, 'kelas_id' => $k, 'limit_siswa' => 9] + self::P, range(2, 6))));
    }

    public function test_jadwal_bersamaan_tak_bentrok(): void
    {
        $jam = JamPelajaran::create(['ke' => 1, 'jam_mulai' => '07:00', 'jam_selesai' => '07:45'])->id;
        $pm  = array_map(fn ($mapel) => PengampuMapel::create(['guru_id' => $mapel, 'mapel_id' => $mapel, 'kelas_id' => 1] + self::P)->id, range(1, 5));
        $this->assertSame([201 => 1, 409 => 4], $this->kirim('jadwal', ...array_map(fn ($p) => ['pengampu_mapel_id' => $p, 'hari' => 'Senin', 'jam_mulai_id' => $jam, 'jam_selesai_id' => $jam], $pm)));
        $this->assertSame(1, JadwalPelajaran::count());
    }

    public function test_tepat_satu_semester_aktif(): void
    {
        $this->kirim('semester/aktif', ...array_map(fn ($i) => ['tahun_ajaran' => (2030 + $i % 3) . '/' . (2031 + $i % 3), 'semester' => 1, 'tanggal_mulai' => '2031-07-01'], range(0, 5)));
        $this->assertSame([3, 1], [SemesterAktif::count(), SemesterAktif::where('is_aktif', true)->count()]);
    }

    public function test_scan_dan_nilai_kembar_menjadi_satu_catatan(): void
    {
        SemesterAktif::create(['tanggal_mulai' => '2031-07-01', 'is_aktif' => true] + self::P);
        $this->assertSame([200 => 4, 201 => 1], $this->kirim('absensi/scan-siswa', ...array_fill(0, 5, ['siswa_id' => 1])));
        $this->assertSame([200 => 4, 201 => 1], $this->kirim('absensi/scan-pegawai', ...array_fill(0, 5, ['subjek_tipe' => 'guru', 'subjek_id' => 1])));
        $this->assertSame(1, AbsensiHarian::count());

        $sk = SiswaKelas::create(['siswa_id' => 1, 'kelas_id' => 1] + self::P)->id;
        $pm = PengampuMapel::create(['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1] + self::P)->id;
        $this->assertSame([201 => 5], $this->kirim('nilai', ...array_fill(0, 5, ['siswa_kelas_id' => $sk, 'pengampu_mapel_id' => $pm, 'nilai_uts' => 80])));
        $this->assertSame(1, Nilai::withTrashed()->count());
    }

    /** Keunikan yang tak bisa dijaga indeks MySQL (kolomnya NULL) atau baru diperiksa di controller. */
    public function test_pengaturan_dan_penugasan_kembar_ditolak(): void
    {
        foreach ([
            'jam' => ['ke' => 1, 'jam_mulai' => '07:00', 'jam_selesai' => '07:45'],
            'pengaturan-absensi' => self::P,
            'pengaturan-nilai' => ['bobot_harian' => 40, 'bobot_uts' => 30, 'bobot_uas' => 30] + self::P,
            'pengampu' => ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1] + self::P,
            'wali' => ['guru_id' => 1, 'kelas_id' => 1] + self::P,
        ] as $url => $isi) {
            $this->assertSame([201 => 1, 409 => 3], $this->kirim($url, ...array_fill(0, 4, $isi)), $url);
        }
        $this->assertSame([1, 1, 1], [JamPelajaran::count(), PengaturanAbsensi::count(), PengaturanNilai::count()]);
    }
}
