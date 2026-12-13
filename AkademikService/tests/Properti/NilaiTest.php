<?php

namespace Tests\Properti;

use App\Models\Nilai;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NilaiTest extends TestCase
{
    /** [bobotHarian, bobotUts, bobotUas] berjumlah 100. */
    private static function bobot(Acak $a): array
    {
        $h = $a->int(1, 98);
        $t = $a->int(1, 99 - $h);

        return [$h, $t, 100 - $h - $t];
    }

    /** Rumus float = aritmetika bulat eksak (setengah ke atas), dan hasilnya di antara komponennya. */
    public function test_rumus_nilai_akhir_eksak_dan_terbatas(): void
    {
        $this->untukSemua(20000, fn (Acak $a) => [[$a->int(0, 10000), $a->int(0, 10000), $a->int(0, 10000)], self::bobot($a)], function (array $m) {
            [$n, $b] = $m;
            if (count($n) !== 3 || count($b) !== 3 || array_sum($b) !== 100) {
                return;   // hasil penyusutan yang bukan masukan sah
            }
            $akhir = Nilai::hitungAkhir($n[0] / 100, $n[1] / 100, $n[2] / 100, ...$b);
            $eksak = intdiv($n[0] * $b[0] + $n[1] * $b[1] + $n[2] * $b[2] + 50, 100) / 100.0;
            $this->assertSame($eksak, $akhir);
            $this->assertTrue($akhir >= min($n) / 100 && $akhir <= max($n) / 100, "{$akhir} di luar rentang komponennya");
        });
    }

    /**
     * Satu kelas, siswa & mapel acak, komponen acak termasuk 0 dan kosong. Yang dijaga:
     * raport = ranking = rata-rata semua nilai akhir yang ADA (0 itu nilai, bukan kosong),
     * seri = peringkat sama, dan nilai tersimpan = rumus, juga sesudah bobot diubah.
     */
    public function test_raport_ranking_dan_bobot_selalu_sepakat(): void
    {
        $komponen = fn (Acak $a) => $a->mungkin(12) ? null : $a->pilih([0, 0, 50, 75.5, 100, $a->desimal(0, 100)]);
        $this->untukSemua(40, fn (Acak $a) => [
            'nilai' => $a->daftar(1, 5, fn ($a) => $a->daftar(1, 3, fn ($a) => [$komponen($a), $komponen($a), $komponen($a)])),
            'bobot' => self::bobot($a),
        ], function (array $m) {
            $ctx = ['tahun_ajaran' => self::TA, 'semester' => 1];
            $pm = [];
            foreach ($m['nilai'] as $s => $mapel) {
                [, $sk] = $this->api('POST', 'kelas/assign', ['siswa_id' => $s + 1, 'kelas_id' => 1, 'limit_siswa' => 50] + $ctx);
                foreach ($mapel as $i => $n) {
                    if (count($n) !== 3) {
                        return;
                    }
                    $pm[$i] ??= $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => $i + 1, 'kelas_id' => 1] + $ctx)[1]['idPengampuMapel'];
                    [$st] = $this->api('POST', 'nilai', ['siswa_kelas_id' => $sk['idSiswaKelas'], 'pengampu_mapel_id' => $pm[$i], 'nilai_harian_1' => $n[0], 'nilai_uts' => $n[1], 'nilai_uas' => $n[2]]);
                    $this->assertSame(201, $st);
                }
            }
            $this->periksaKelas([40, 30, 30], $ctx);

            [$b1, $b2, $b3] = array_pad($m['bobot'], 3, 0);
            [$st, $d] = $this->api('POST', 'pengaturan-nilai', ['bobot_harian' => $b1, 'bobot_uts' => $b2, 'bobot_uas' => $b3] + $ctx);
            if ($st === 201) {
                $this->periksaKelas([$b1, $b2, $b3], $ctx);
                // Idempoten: menyimpan bobot yang sama tak mengubah satu nilai pun.
                [, $d] = $this->api('PATCH', "pengaturan-nilai/{$d['idPengaturan']}", ['bobot_harian' => $b1, 'bobot_uts' => $b2, 'bobot_uas' => $b3]);
                $this->assertSame(0, $d['nilaiDihitungUlang']);
            }
        });
    }

    /** Acuan eksak yang sengaja ditulis lain dari kode aplikasi: pecahan bulat, setengah ke atas. */
    private static function rata(array $nilai): ?float
    {
        $sen = array_map(fn ($v) => (int) round($v * 100), array_filter($nilai, fn ($v) => $v !== null));
        if (!$sen) {
            return null;
        }
        [$utuh, $sisa] = [intdiv(array_sum($sen), count($sen)), array_sum($sen) % count($sen)];

        return ($utuh + (2 * $sisa >= count($sen) ? 1 : 0)) / 100;
    }

    private function periksaKelas(array $bobot, array $ctx): void
    {
        $harap = [];
        foreach (Nilai::with('siswaKelas')->get() as $n) {
            $this->assertSame(Nilai::hitungAkhir($n->nilai_harian, $n->nilai_uts, $n->nilai_uas, ...$bobot), $n->nilai_akhir, "nilai {$n->id} tidak memakai bobot yang berlaku");
            if ($n->nilai_akhir !== null) {
                $harap[$n->siswaKelas->siswa_id][] = $n->nilai_akhir;
            }
        }
        $harap = array_map(self::rata(...), $harap);

        [, $kelas] = $this->api('GET', 'nilai/raport/kelas/1', $ctx);
        foreach ($kelas['siswa'] as $s) {
            $this->assertEquals($harap[$s['siswaId']] ?? null, $s['rataRata'], "raport kelas: siswa {$s['siswaId']}");
            [, $satu] = $this->api('GET', "nilai/raport/siswa/{$s['siswaId']}", $ctx);
            $this->assertSame($s['rataRata'], $satu['rataRata'], "raport siswa beda dengan raport kelas: siswa {$s['siswaId']}");
        }

        [, $r] = $this->api('GET', 'nilai/ranking/kelas/1', $ctx);
        $this->assertEquals($harap, array_column($r['ranking'], 'rataRata', 'siswaId'), 'ranking beda dengan raport');
        foreach ($r['ranking'] as $b) {
            $lebihTinggi = count(array_filter($harap, fn ($v) => $v > $b['rataRata']));
            $this->assertSame($lebihTinggi + 1, $b['peringkat'], "siswa {$b['siswaId']} (rata {$b['rataRata']}): seri harus peringkat sama");
            [, $saya] = $this->api('GET', 'nilai/ranking/kelas/1', $ctx, ['X-Siswa-Id' => $b['siswaId']]);
            $this->assertSame($b['peringkat'], $saya['peringkat'], 'peringkat yang dilihat siswa beda dengan yang dilihat guru');
        }
    }

    /** PATCH parsial: hanya slot yang dikirim yang berubah; turunan selalu dihitung dari isi akhirnya. */
    public function test_patch_nilai_hanya_mengubah_yang_dikirim(): void
    {
        $field = ['nilai_harian_1', 'nilai_harian_2', 'nilai_harian_3', 'nilai_harian_4', 'nilai_harian_5', 'nilai_uts', 'nilai_uas'];
        $isi = fn (Acak $a) => $a->mungkin(25) ? null : $a->desimal(0, 100);
        $this->untukSemua(60, fn (Acak $a) => $a->daftar(1, 6, fn ($a) => [$a->pilih($field), $isi($a)]), function (array $patch) use ($field) {
            $ctx = ['tahun_ajaran' => self::TA, 'semester' => 1];
            [, $sk] = $this->api('POST', 'kelas/assign', ['siswa_id' => 1, 'kelas_id' => 1, 'limit_siswa' => 5] + $ctx);
            [, $pm] = $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1] + $ctx);
            [, $n] = $this->api('POST', 'nilai', ['siswa_kelas_id' => $sk['idSiswaKelas'], 'pengampu_mapel_id' => $pm['idPengampuMapel'], 'nilai_uts' => 60]);
            $model = array_fill_keys($field, null);
            $model['nilai_uts'] = 60.0;
            foreach ($patch as [$f, $v]) {
                $this->assertSame(200, $this->api('PATCH', "nilai/{$n['idNilai']}", [$f => $v])[0]);
                $model[$f] = $v;
                $b = Nilai::find($n['idNilai']);
                $this->assertEquals($model, $b->only($field));
                $rata = self::rata(array_slice($model, 0, 5));
                $this->assertEquals($rata, $b->nilai_harian);
                $this->assertEquals(Nilai::hitungAkhir($rata, $model['nilai_uts'], $model['nilai_uas'], 40, 30, 30), $b->nilai_akhir);
            }
        });
    }
}
