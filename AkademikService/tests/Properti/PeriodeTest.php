<?php

namespace Tests\Properti;

use App\Models\SemesterAktif;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Semester aktif, pembagian kelas, periode khusus, dan resolusi jam efektif. */
class PeriodeTest extends TestCase
{
    public function test_selalu_tepat_satu_semester_aktif_dan_riwayat_tak_dobel(): void
    {
        $this->untukSemua(40, fn (Acak $a) => $a->daftar(1, 10, fn ($a) => [
            $a->int(0, 2), $a->int(1, 2), $a->tanggal('2031-01-01', '2031-12-31'), $a->pilih([null, 'kosong', $a->tanggal('2031-01-01', '2032-06-30')]),
        ]), function (array $langkah) {
            $model = [];
            foreach ($langkah as [$ta, $sem, $mulai, $selesai]) {
                $k = [2030 + $ta . '/' . 2031 + $ta, $sem];
                $isi = ['tahun_ajaran' => $k[0], 'semester' => $sem, 'tanggal_mulai' => $mulai] + ($selesai ? ['tanggal_selesai' => $selesai === 'kosong' ? null : $selesai] : []);
                [$s] = $this->api('POST', 'semester/aktif', $isi);
                $kunci = implode('#', $k);
                $akhir = $selesai === null ? ($model[$kunci] ?? null) : ($selesai === 'kosong' ? null : $selesai);
                $sah = $akhir === null || $akhir > $mulai;
                $this->assertSame($sah ? (array_key_exists($kunci, $model) ? 200 : 201) : 422, $s);
                if ($sah) {
                    $model[$kunci] = $akhir;
                    $aktif = SemesterAktif::where('is_aktif', true)->get();
                    $this->assertCount(1, $aktif);
                    $this->assertSame($kunci, "{$aktif[0]->tahun_ajaran}#{$aktif[0]->semester}");
                    $this->assertSame($akhir, $aktif[0]->tanggal_selesai?->toDateString());
                }
                $this->assertSame(count($model), SemesterAktif::count());
            }
        });
    }

    /** Siswa di tepat satu kelas per semester, dan kelas tak pernah melebihi kapasitas. */
    public function test_pembagian_kelas_menjaga_kapasitas_dan_keunikan(): void
    {
        $this->untukSemua(60, fn (Acak $a) => $a->daftar(1, 15, fn ($a) => [$a->pilih(['masuk', 'masuk', 'pindah', 'keluar']), $a->int(1, 4), $a->int(1, 3)]), function (array $langkah) {
            $model = $id = [];
            foreach ($langkah as [$aksi, $siswa, $kelas]) {
                $penuh = count(array_keys($model, $kelas, true)) >= 2;
                if ($aksi === 'masuk') {
                    [$s, $d] = $this->api('POST', 'kelas/assign', ['siswa_id' => $siswa, 'kelas_id' => $kelas, 'tahun_ajaran' => self::TA, 'semester' => 1, 'limit_siswa' => 2]);
                    $this->assertSame(isset($model[$siswa]) || $penuh ? 409 : 201, $s);
                    if ($s === 201) {
                        [$model[$siswa], $id[$siswa]] = [$kelas, $d['idSiswaKelas']];
                    }
                } elseif (isset($id[$siswa])) {
                    [$s] = $aksi === 'pindah'
                        ? $this->api('PATCH', "kelas/assign/{$id[$siswa]}", ['kelas_id' => $kelas, 'limit_siswa' => 2])
                        : $this->api('DELETE', "kelas/assign/{$id[$siswa]}");
                    if (!isset($model[$siswa])) {
                        $this->assertSame(404, $s);
                    } elseif ($aksi === 'keluar') {
                        $this->assertSame(202, $s);
                        unset($model[$siswa]);
                    } else {
                        $this->assertSame($model[$siswa] === $kelas || $penuh ? 409 : 200, $s);
                        $model[$siswa] = $s === 200 ? $kelas : $model[$siswa];
                    }
                }
                $nyata = DB::table('siswa_kelas')->whereNull('deleted_at')->pluck('kelas_id', 'siswa_id')->all();
                $this->assertEquals($model, $nyata);
            }
        });
    }

    /** Periode yang berlaku = rentang terpendek yang memuat tanggal itu; seri -> yang terbaru dibuat. */
    public function test_periode_aktif_adalah_rentang_terpendek(): void
    {
        $this->untukSemua(60, fn (Acak $a) => [
            $a->daftar(0, 6, fn ($a) => [$a->int(1, 28), $a->int(0, 10)]), $a->int(1, 28),
        ], function (array $m) {
            [$periode, $hari] = $m;
            $harap = null;
            foreach ($periode as [$mulai, $lama]) {
                [$s, $d] = $this->api('POST', 'periode', ['nama' => 'p', 'tahun_ajaran' => self::TA, 'semester' => 1, 'jenis' => 'khusus',
                    'berlaku_dari' => sprintf('2031-03-%02d', $mulai), 'berlaku_sampai' => sprintf('2031-03-%02d', min(31, $mulai + $lama))]);
                $this->assertSame(201, $s);
                $panjang = min(31, $mulai + $lama) - $mulai;
                if ($mulai <= $hari && $hari <= min(31, $mulai + $lama) && ($harap === null || $panjang <= $harap[0])) {
                    $harap = [$panjang, $d['idPeriode']];
                }
            }
            [, $d] = $this->api('GET', 'periode/aktif', ['tanggal' => sprintf('2031-03-%02d', $hari)]);
            $this->assertSame($harap[1] ?? null, $d['idPeriode'] ?? null);
        });
    }

    /**
     * Jam yang TAMPIL di jadwal (dibaca per jadwal) = set jam efektif (GET /jam?tanggal=) untuk
     * tanggal yang sama, untuk semua campuran set normal/periode dan baris per-hari.
     */
    public function test_pukul_di_jadwal_sama_dengan_set_jam_efektif(): void
    {
        $this->untukSemua(40, fn (Acak $a) => $a->daftar(1, 10, fn ($a) => [$a->int(1, 4), $a->mungkin(40), $a->pilih([null, 'Senin', 'Jumat']), $a->int(0, 59)]), function (array $baris) {
            $ctx = ['tahun_ajaran' => self::TA, 'semester' => 1];
            [, $per] = $this->api('POST', 'periode', ['nama' => 'R', 'jenis' => 'ramadan', 'berlaku_dari' => '2031-10-01', 'berlaku_sampai' => '2031-10-31'] + $ctx);
            [, $pm] = $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1] + $ctx);
            foreach ($baris as [$ke, $milikPeriode, $hari, $menit]) {
                [$s, $d] = $this->api('POST', 'jam', ['ke' => $ke, 'jam_mulai' => sprintf('%02d:%02d', 6 + $ke, $menit), 'jam_selesai' => sprintf('%02d:%02d', 7 + $ke, $menit), 'hari' => $hari, 'periode_id' => $milikPeriode ? $per['idPeriode'] : null]);
                if ($s === 201 && !$milikPeriode) {
                    foreach (['Senin', 'Jumat'] as $h) {
                        $this->api('POST', 'jadwal', ['pengampu_mapel_id' => $pm['idPengampuMapel'], 'hari' => $h, 'jam_mulai_id' => $d['idJam'], 'jam_selesai_id' => $d['idJam']]);
                    }
                }
            }
            foreach (['Senin' => ['2031-09-01', '2031-10-06'], 'Jumat' => ['2031-09-05', '2031-10-10']] as $hari => $tanggal) {
                foreach ($tanggal as $t) {
                    $efektif = array_column($this->api('GET', 'jam', ['tanggal' => $t])[1]['jam'], null, 'ke');
                    foreach (['jadwal/kelas/1', 'jadwal/guru/1', "jadwal/pengampu/{$pm['idPengampuMapel']}"] as $url) {
                        foreach ($this->api('GET', $url, ['tanggal' => $t])[1] as $j) {
                            if ($j['hari'] === $hari) {
                                $e = $efektif[$j['keMulai']] ?? null;
                                $this->assertSame($e ? "{$e['jamMulai']} - {$e['jamSelesai']}" : null, $j['pukul'] ?? null, "{$url} {$t} ke-{$j['keMulai']}");
                            }
                        }
                    }
                }
            }
        });
    }

    /** Menggabung semua halaman riwayat = riwayat tanpa paginasi, urutan sama, tanpa dobel/hilang. */
    public function test_paginasi_riwayat_lengkap_dan_tanpa_dobel(): void
    {
        $this->untukSemua(25, fn (Acak $a) => [$a->int(0, 12), $a->int(1, 5)], function (array $m) {
            [$n, $per] = $m;
            for ($i = 0; $i < $n; $i++) {
                $this->api('POST', 'kelas/assign', ['siswa_id' => 1, 'kelas_id' => $i % 3 + 1, 'tahun_ajaran' => (2030 + intdiv($i, 2)) . '/' . (2031 + intdiv($i, 2)), 'semester' => $i % 2 + 1, 'limit_siswa' => 9]);
            }
            [, $utuh] = $this->api('GET', 'siswa/1/kelas/riwayat');
            $gabung = [];
            for ($p = 1; $p <= max(1, (int) ceil($n / $per)); $p++) {
                [, $d] = $this->api('GET', 'siswa/1/kelas/riwayat', ['page' => $p, 'per_page' => $per]);
                $this->assertSame($n, $d['total']);
                $gabung = [...$gabung, ...$d['data']];
            }
            $this->assertSame($utuh, $gabung);
            $this->assertCount($n, $utuh);
        });
    }
}
