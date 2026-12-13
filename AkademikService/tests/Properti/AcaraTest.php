<?php

namespace Tests\Properti;

use App\Models\Acara;
use App\Models\PeriodeKhusus;
use Bersama\Uji\Acak;
use Tests\TestCase;

class AcaraTest extends TestCase
{
    /** Urutan buat/ubah apa pun (PATCH parsial!) tak pernah menyimpan acara yang mustahil. */
    public function test_acara_tersimpan_selalu_masuk_akal(): void
    {
        $isi = function (Acak $a, bool $utuh) {
            $d = [
                'judul' => 'x', 'kategori' => 'rapat',
                'tanggal_mulai' => sprintf('2031-03-%02d', $a->int(1, 12)), 'tanggal_selesai' => sprintf('2031-03-%02d', $a->int(1, 12)),
                'seharian' => $a->mungkin(40), 'jam_mulai' => $a->pilih([null, '07:00', '09:00', '13:00']), 'jam_selesai' => $a->pilih([null, '08:00', '09:00', '14:00']),
            ];

            return $utuh ? $d : array_filter($d, fn () => $a->mungkin(35), ARRAY_FILTER_USE_KEY);
        };
        $this->untukSemua(80, fn (Acak $a) => $a->daftar(1, 8, fn ($a) => [$a->int(0, 2), $buat = $a->mungkin(40), $isi($a, $buat)]), function (array $langkah) {
            $this->api('POST', 'periode', ['nama' => 'UTS', 'jenis' => 'ujian', 'berlaku_dari' => '2031-03-05', 'berlaku_sampai' => '2031-03-06', 'tahun_ajaran' => self::TA, 'semester' => 1]);
            $id = [];
            foreach ($langkah as [$i, $buat, $d]) {
                [$s, $r] = $buat || !$id ? $this->api('POST', 'acara', $d) : $this->api('PATCH', 'acara/' . $id[$i % count($id)], $d);
                $s === 201 && $id[] = $r['idAcara'];
                foreach (Acara::all() as $a) {
                    $this->assertTrue($a->tanggal_selesai >= $a->tanggal_mulai, 'selesai sebelum mulai');
                    $this->assertSame($a->seharian, $a->jam_mulai === null && $a->jam_selesai === null, 'seharian <=> tanpa jam');
                    $this->assertTrue($a->seharian || $a->jam_selesai > $a->jam_mulai, "jam {$a->jam_mulai} - {$a->jam_selesai}");
                    $this->assertFalse($a->tanggal_mulai->toDateString() <= '2031-03-06' && $a->tanggal_selesai->toDateString() >= '2031-03-05', 'acara di atas pekan ujian');
                }
            }
        });
    }

    /** GET /acara?dari&sampai = persis acara yang BERSINGGUNGAN dengan rentang itu. */
    public function test_kalender_memuat_persis_acara_yang_bersinggungan(): void
    {
        $this->untukSemua(40, fn (Acak $a) => [$a->daftar(0, 8, fn ($a) => [$a->int(1, 28), $a->int(0, 20)]), $a->int(1, 28), $a->int(0, 10)], function (array $m) {
            $hari = fn (int $n) => date('Y-m-d', strtotime("2031-01-31 +{$n} days"));
            [$acara, $dari, $lama] = $m;
            $harap = [];
            foreach ($acara as [$mulai, $n]) {
                [, $d] = $this->api('POST', 'acara', ['judul' => 'x', 'kategori' => 'rapat', 'tanggal_mulai' => $hari($mulai), 'tanggal_selesai' => $hari($mulai + $n)]);
                if (array_intersect(range($mulai, $mulai + $n), range($dari, $dari + $lama))) {
                    $harap[] = $d['idAcara'];
                }
            }
            $dapat = array_column($this->api('GET', 'acara', ['dari' => $hari($dari), 'sampai' => $hari($dari + $lama)])[1], 'idAcara');
            sort($dapat);
            $this->assertSame($harap, $dapat);
        });
    }
}
