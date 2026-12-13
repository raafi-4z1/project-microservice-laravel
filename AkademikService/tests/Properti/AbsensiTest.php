<?php

namespace Tests\Properti;

use App\Models\AbsensiHarian;
use Bersama\Uji\Acak;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AbsensiTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Urutan scan acak sepanjang beberapa hari + auto-alpa. Dijaga: satu catatan per siswa per
     * hari, catatan pertama tak pernah tertimpa, terlambat <=> lewat batas (WIB), dan rekap
     * kelas = jumlah catatan sebenarnya.
     */
    public function test_absensi_harian_idempoten_dan_rekap_cocok(): void
    {
        $this->untukSemua(50, fn (Acak $a) => [
            'batas' => $a->mungkin(50) ? sprintf('%02d:%02d', $a->int(6, 9), $a->int(0, 59)) : null,
            'langkah' => $a->daftar(1, 15, fn ($a) => [$a->int(0, 4), $a->int(0, 1439), $a->int(1, 3), $a->mungkin(20)]),
        ], function (array $m) {
            $ctx = ['tahun_ajaran' => self::TA, 'semester' => 1];
            $this->api('POST', 'semester/aktif', ['tanggal_mulai' => '2031-07-01'] + $ctx);
            foreach ([1, 2, 3] as $s) {
                $this->api('POST', 'kelas/assign', ['siswa_id' => $s, 'kelas_id' => 1, 'limit_siswa' => 9] + $ctx);
            }
            if ($m['batas']) {
                $this->api('POST', 'pengaturan-absensi', ['batas_terlambat_siswa' => $m['batas']] + $ctx);
            }
            $batas = $m['batas'] ?? '07:20';
            $model = [];
            usort($m['langkah'], fn ($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
            foreach ($m['langkah'] as [$hari, $menit, $siswa, $alpa]) {
                // 2031-09-01 = Senin. Jam dinding WIB, server boleh berzona apa pun.
                $kini = Carbon::parse('2031-09-01', 'Asia/Jakarta')->addDays($hari)->addMinutes($menit);
                Carbon::setTestNow($kini);
                $tgl = $kini->toDateString();
                if ($alpa) {
                    Artisan::call('absensi:tandai-alpa');
                    foreach ([1, 2, 3] as $s) {
                        $model[$tgl][$s] ??= 'alpa';
                    }
                } else {
                    [$st, $d] = $this->api('POST', 'absensi/scan-siswa', ['siswa_id' => $siswa]);
                    $this->assertSame(isset($model[$tgl][$siswa]) ? 200 : 201, $st);
                    $model[$tgl][$siswa] ??= $kini->format('H:i') <= $batas ? 'hadir' : 'terlambat';
                    $this->assertSame([$tgl, $model[$tgl][$siswa]], [$d['tanggal'], $d['status']], "scan {$kini->format('H:i')} batas {$batas}");
                }
            }
            $this->assertSame(array_sum(array_map('count', $model)), AbsensiHarian::count());
            [, $rekap] = $this->api('GET', 'absensi/rekap/harian/kelas/1', ['tanggal_dari' => '2031-09-01', 'tanggal_sampai' => '2031-09-05'] + $ctx);
            foreach ($rekap['siswa'] as $r) {
                $punya = array_count_values(array_filter(array_column($model, $r['siswaId'])));
                foreach (['hadir', 'terlambat', 'alpa'] as $st) {
                    $this->assertSame($punya[$st] ?? 0, $r[$st], "siswa {$r['siswaId']} {$st}");
                }
                $this->assertSame(array_sum($punya), $r['total']);
            }
        });
    }

    /** Libur & akhir pekan: auto-alpa tak menulis apa pun; hari lain menulis semua yang kosong. */
    public function test_auto_alpa_melewati_libur(): void
    {
        $this->untukSemua(20, fn (Acak $a) => [$a->tanggal('2031-09-01', '2031-09-30'), $a->int(1, 30), $a->int(0, 5), $a->pilih(['libur', 'ujian', 'ramadan'])], function (array $m) {
            [$tgl, $mulai, $lama, $jenis] = $m;
            $ctx = ['tahun_ajaran' => self::TA, 'semester' => 1];
            $sampai = min(30, $mulai + $lama);
            $this->api('POST', 'semester/aktif', ['tanggal_mulai' => '2031-07-01'] + $ctx);
            $this->api('POST', 'kelas/assign', ['siswa_id' => 1, 'kelas_id' => 1, 'limit_siswa' => 9] + $ctx);
            $this->api('POST', 'periode', ['nama' => 'x', 'jenis' => $jenis, 'berlaku_dari' => sprintf('2031-09-%02d', $mulai), 'berlaku_sampai' => sprintf('2031-09-%02d', $sampai)] + $ctx);
            $h = (int) substr($tgl, 8);
            $libur = Carbon::parse($tgl)->isWeekend() || ($jenis === 'libur' && $h >= $mulai && $h <= $sampai);
            foreach ([1, 2] as $_) {
                Artisan::call('absensi:tandai-alpa', ['--tanggal' => $tgl]);
                $this->assertSame($libur ? 0 : 1, AbsensiHarian::count());
            }
        });
    }
}
