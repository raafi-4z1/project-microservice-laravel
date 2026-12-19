<?php

namespace Tests\Properti;

use App\Models\AbsensiKeluar;
use App\Models\Nilai;
use Bersama\Uji\Acak;
use Carbon\Carbon;
use Tests\TestCase;

/** Header X-Guru-Id / X-Siswa-Id dari Gateway menentukan apa yang boleh dibaca & ditulis. */
class OtorisasiTest extends TestCase
{
    private const P1 = ['tahun_ajaran' => self::TA, 'semester' => 1];

    private const P2 = ['tahun_ajaran' => self::TA, 'semester' => 2];

    /** Dua kelas, dua semester, tiap (kelas, semester) punya siswa + satu nilai per mapel; wali & pengampu acak. */
    private function sekolah(array $m): void
    {
        $this->api('POST', 'semester/aktif', ['tanggal_mulai' => '2031-07-01'] + self::P1);
        foreach ([self::P1, self::P2] as $s => $p) {
            foreach ([1, 2] as $kelas) {
                [, $sk] = $this->api('POST', 'kelas/assign', ['siswa_id' => $kelas, 'kelas_id' => $kelas, 'limit_siswa' => 9] + $p);
                $i = $s * 2 + $kelas - 1;
                if ($m['wali'][$i] ?? 0) {
                    $this->api('POST', 'wali', ['guru_id' => $m['wali'][$i], 'kelas_id' => $kelas] + $p);
                }
                foreach ([1, 2] as $mapel) {
                    [, $pm] = $this->api('POST', 'pengampu', ['guru_id' => $m['ampu'][$i * 2 + $mapel - 1] ?? 1, 'mapel_id' => $mapel, 'kelas_id' => $kelas] + $p);
                    $this->api('POST', 'nilai', ['siswa_kelas_id' => $sk['idSiswaKelas'], 'pengampu_mapel_id' => $pm['idPengampuMapel'], 'nilai_uts' => 70]);
                }
            }
        }
    }

    /**
     * Data SEKELAS yang diterima guru selalu dari (kelas, semester) tempat ia WALI — termasuk saat
     * filter semester tidak dikirim.
     */
    public function test_guru_hanya_melihat_kelas_dan_semester_yang_ia_wali(): void
    {
        $this->untukSemua(30, fn (Acak $a) => [
            'wali' => $a->daftar(4, 4, fn ($a) => $a->int(0, 3)), 'ampu' => $a->daftar(8, 8, fn ($a) => $a->int(1, 3)),
            'filter' => $a->int(0, 4),
        ], function (array $m) {
            $m['filter'] = [[], self::P1, self::P2, ['semester' => 2], ['tahun_ajaran' => self::TA]][$m['filter']];
            $this->sekolah($m);
            $semuaNilai = Nilai::with('pengampuMapel')->get();
            foreach ([1, 2, 3] as $guru) {
                foreach ([1, 2] as $kelas) {
                    $waliDi = fn ($semester) => ($m['wali'][($semester - 1) * 2 + $kelas - 1] ?? 0) === $guru;
                    $acuan = isset($m['filter']['semester'], $m['filter']['tahun_ajaran']) ? $m['filter']['semester'] : 1;   // tak lengkap -> semester aktif
                    [$s, $d] = $this->api('GET', "nilai/kelas/{$kelas}", $m['filter'], ['X-Guru-Id' => $guru]);
                    $this->assertSame($waliDi($acuan) ? 200 : 403, $s);
                    foreach ($s === 200 ? $d : [] as $n) {
                        $this->assertTrue($waliDi($n['semester']), "guru {$guru} membaca nilai kelas {$kelas} semester {$n['semester']} padahal bukan walinya");
                    }
                    foreach (['nilai/raport/kelas/', 'nilai/ranking/kelas/', 'absensi/rekap/harian/kelas/'] as $url) {
                        [$s] = $this->api('GET', $url . $kelas, self::P2, ['X-Guru-Id' => $guru]);
                        $this->assertSame($waliDi(2) ? 200 : 403, $s, $url);
                    }
                }
                foreach ($semuaNilai as $n) {
                    $milik = (int) $n->pengampuMapel->guru_id === $guru;
                    $this->assertSame($milik ? 200 : 403, $this->api('GET', "nilai/pengampu/{$n->pengampu_mapel_id}", [], ['X-Guru-Id' => $guru])[0]);
                    $this->assertSame($milik ? 200 : 403, $this->api('PATCH', "nilai/{$n->id}", ['nilai_uts' => 71], ['X-Guru-Id' => $guru])[0]);
                    if (!$milik) {
                        $this->assertSame(403, $this->api('DELETE', "nilai/{$n->id}", [], ['X-Guru-Id' => $guru])[0]);
                    }
                }
            }
        });
    }

    /** Izin keluar: guru bisa menyetujui <=> ia wali kelas siswa itu di semester aktif, dan hanya itu yang ia lihat. */
    public function test_izin_keluar_hanya_oleh_wali_siswanya(): void
    {
        $this->untukSemua(25, fn (Acak $a) => ['wali' => $a->daftar(4, 4, fn ($a) => $a->int(0, 2)), 'ampu' => [], 'urut' => $a->daftar(1, 6, fn ($a) => [$a->int(0, 2), $a->int(1, 3)])], function (array $m) {
            $this->sekolah($m);
            $tercatat = [];
            foreach ($m['urut'] as [$guru, $siswa]) {
                $wali = $m['wali'][$siswa - 1] ?? 0;   // siswa n ada di kelas n; siswa 3 tak berkelas
                [$s] = $this->api('POST', 'absensi/keluar', ['siswa_id' => $siswa, 'jenis' => 'lomba', 'jam_keluar' => '2031-09-01 10:00'], ['X-User-Id' => 9] + ($guru ? ['X-Guru-Id' => $guru] : []));
                $boleh = !$guru || ($siswa < 3 && $wali === $guru);
                $this->assertSame($boleh ? 201 : 403, $s);
                $boleh && $tercatat[] = $siswa;
            }
            foreach ([0, 1, 2] as $guru) {
                [, $d] = $this->api('GET', 'absensi/keluar', ['tanggal' => '2031-09-01'], $guru ? ['X-Guru-Id' => $guru] : []);
                $harap = array_values(array_filter($tercatat, fn ($s) => !$guru || ($s < 3 && ($m['wali'][$s - 1] ?? 0) === $guru)));
                $dapat = array_column($d, 'siswaId');
                sort($harap);
                sort($dapat);
                $this->assertSame($harap, $dapat);
            }
        });
    }

    /**
     * Batal izin keluar: Admin boleh membatalkan izin siapa pun, guru hanya izin yang ia setujui sendiri;
     * izin bertanggal lampau tak bisa dibatalkan; yang sudah batal 404. Izin batal hilang dari daftar
     * tapi barisnya tetap ada (soft delete).
     */
    public function test_izin_keluar_dibatalkan_hanya_oleh_admin_atau_penyetujunya_selama_belum_lewat(): void
    {
        $this->untukSemua(40, fn (Acak $a) => [
            'wali'  => $a->daftar(4, 4, fn ($a) => $a->int(0, 2)), 'ampu' => [],
            'izin'  => $a->daftar(1, 4, fn ($a) => [$a->int(0, 1), $a->int(0, 2), $a->int(0, 1)]),   // [siswa-1, hari ke- (0 = kemarin), oleh wali?]
            'batal' => $a->daftar(1, 8, fn ($a) => [$a->int(0, 3), $a->int(0, 2)]),                 // [izin ke-, pelaku: 0 admin, n guru n]
        ], function (array $m) {
            $this->sekolah($m);
            Carbon::setTestNow(Carbon::parse('2031-09-02 08:00', 'Asia/Jakarta'));
            try {
                $izin = [];
                foreach ($m['izin'] as [$s, $h, $olehWali]) {
                    $wali   = $m['wali'][$s];   // siswa s+1 di kelas s+1, semester aktif P1
                    $header = $olehWali && $wali ? ['X-User-Id' => 10 + $wali, 'X-Guru-Id' => $wali] : ['X-User-Id' => 100];
                    $tgl    = '2031-09-0' . ($h + 1);
                    [$st, $d] = $this->api('POST', 'absensi/keluar', ['siswa_id' => $s + 1, 'jenis' => 'lomba', 'jam_keluar' => "{$tgl} 10:00"], $header);
                    $this->assertSame(201, $st);
                    $izin[] = ['id' => $d['idKeluar'], 'tgl' => $tgl, 'penyetuju' => $header['X-User-Id'], 'batal' => false];
                }
                foreach ($m['batal'] as [$k, $p]) {
                    $z = &$izin[$k % count($izin)];
                    $harap = match (true) {
                        $z['batal']                        => 404,
                        $p && $z['penyetuju'] !== 10 + $p  => 403,
                        $z['tgl'] < '2031-09-02'           => 409,
                        default                            => 202,
                    };
                    [$st] = $this->api('DELETE', "absensi/keluar/{$z['id']}", [], $p ? ['X-User-Id' => 10 + $p, 'X-Guru-Id' => $p] : ['X-User-Id' => 101]);
                    $this->assertSame($harap, $st, json_encode([$z, $p]));
                    $z['batal'] = $z['batal'] || $st === 202;
                    unset($z);
                }
                foreach (['2031-09-01', '2031-09-02', '2031-09-03'] as $tgl) {
                    $harap = array_column(array_filter($izin, fn ($z) => $z['tgl'] === $tgl && !$z['batal']), 'id');
                    $dapat = array_column($this->api('GET', 'absensi/keluar', ['tanggal' => $tgl])[1], 'idKeluar');
                    sort($harap);
                    sort($dapat);
                    $this->assertSame($harap, $dapat, $tgl);
                }
                $this->assertSame(count($izin), AbsensiKeluar::withTrashed()->count(), 'izin batal tetap tersimpan');
                $this->assertSame(count(array_filter(array_column($izin, 'batal'))), AbsensiKeluar::onlyTrashed()->count());
            } finally {
                Carbon::setTestNow();
            }
        });
    }

    /** Siswa yang pindah/dikeluarkan hilang dari daftar kelas lama, tapi nilainya tetap di raportnya sendiri. */
    public function test_siswa_pindah_membawa_nilainya_dan_hilang_dari_kelas_lama(): void
    {
        $this->untukSemua(25, fn (Acak $a) => $a->daftar(1, 5, fn ($a) => $a->pilih(['tetap', 'pindah', 'keluar'])), function (array $nasib) {
            [, $pm] = $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1] + self::P1);
            $tinggal = [];
            foreach ($nasib as $i => $n) {
                [, $sk] = $this->api('POST', 'kelas/assign', ['siswa_id' => $i + 1, 'kelas_id' => 1, 'limit_siswa' => 9] + self::P1);
                $this->api('POST', 'nilai', ['siswa_kelas_id' => $sk['idSiswaKelas'], 'pengampu_mapel_id' => $pm['idPengampuMapel'], 'nilai_harian' => 80, 'nilai_uts' => 80, 'nilai_uas' => 80]);
                match ($n) {
                    'pindah' => $this->api('PATCH', "kelas/assign/{$sk['idSiswaKelas']}", ['kelas_id' => 2, 'limit_siswa' => 9]),
                    'keluar' => $this->api('DELETE', "kelas/assign/{$sk['idSiswaKelas']}"),
                    default  => $tinggal[] = $i + 1,
                };
            }
            foreach (["nilai/pengampu/{$pm['idPengampuMapel']}" => null, 'nilai/kelas/1' => null, 'nilai/raport/kelas/1' => 'siswa', 'nilai/ranking/kelas/1' => 'ranking'] as $url => $kunci) {
                [, $d] = $this->api('GET', $url, self::P1);
                $dapat = array_column($kunci ? $d[$kunci] : $d, 'siswaId');
                sort($dapat);
                $this->assertSame($tinggal, $dapat, $url);
            }
            foreach ($nasib as $i => $n) {
                $this->assertCount($n === 'keluar' ? 0 : 1, $this->api('GET', 'nilai/raport/siswa/' . ($i + 1), self::P1)[1]['nilai']);
            }
            // Pengampu bernilai tak bisa dihapus, dan kalau ditolak tak ada yang berubah.
            $this->assertSame(409, $this->api('DELETE', "pengampu/{$pm['idPengampuMapel']}")[0]);
            $this->assertCount(count($nasib), Nilai::whereHas('pengampuMapel')->get());
        });
    }
}
