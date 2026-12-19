<?php

namespace Tests\Properti;

use Bersama\Uji\Acak;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Uji stateful: urutan operasi admin ACAK (tugaskan/ganti/hapus pengampu, tulis jadwal, ubah jam),
 * lalu SETELAH SETIAP langkah semua invariant jadwal diperiksa langsung di database.
 */
class JadwalTest extends TestCase
{
    public function test_tak_ada_urutan_operasi_yang_membuat_jadwal_bentrok(): void
    {
        $this->untukSemua(60, fn (Acak $a) => $a->daftar(3, 25, fn (Acak $a) => [
            $a->pilih(['pengampu', 'pengampu', 'jadwal', 'jadwal', 'jadwal', 'ubahJadwal', 'gantiGuru', 'gantiGuru', 'hapusPengampu', 'hapusJadwal', 'ubahJam', 'hapusJam']),
            $a->int(0, 9), $a->int(0, 2), $a->int(0, 2), $a->int(1, 4),
        ]), function (array $langkah) {
            $jam = $this->buatJam(3);
            $pengampu = $jadwal = [];
            // Mulai dari dua kelas x dua mapel, guru berbeda: ruang kecil supaya tabrakan sering dicoba.
            foreach ([[1, 1, 1], [2, 2, 1], [2, 1, 2], [1, 2, 2]] as [$guru, $kelas, $mapel]) {
                $pengampu[] = $this->api('POST', 'pengampu', ['guru_id' => $guru, 'mapel_id' => $mapel, 'kelas_id' => $kelas, 'tahun_ajaran' => self::TA, 'semester' => 1])[1]['idPengampuMapel'];
            }
            foreach ($langkah as [$aksi, $p, $x, $y, $z]) {
                $idP = $pengampu ? $pengampu[$p % count($pengampu)] : null;
                $idJ = $jadwal ? $jadwal[$p % count($jadwal)] : null;
                $slot = ['hari' => $z > 1 ? 'Senin' : 'Selasa', 'jam_mulai_id' => $jam[$x], 'jam_selesai_id' => $jam[$y]];
                match ($aksi) {
                    'pengampu' => ([$s, $d] = $this->api('POST', 'pengampu', ['guru_id' => $x + 1, 'mapel_id' => $z, 'kelas_id' => $y + 1, 'tahun_ajaran' => self::TA, 'semester' => 1])) && $s === 201
                        && ($pengampu = array_values(array_unique([...$pengampu, $d['idPengampuMapel']]))),
                    'jadwal' => $idP && ([$s, $d] = $this->api('POST', 'jadwal', ['pengampu_mapel_id' => $idP] + $slot)) && $s === 201
                        && ($jadwal = array_values(array_unique([...$jadwal, $d['idJadwal']]))),
                    'ubahJadwal'    => $idJ && $this->api('PATCH', "jadwal/{$idJ}", $slot),
                    'gantiGuru'     => $idP && $this->api('PATCH', "pengampu/{$idP}", ['guru_id' => $x + 1]),
                    'hapusPengampu' => $idP && $this->api('DELETE', "pengampu/{$idP}"),
                    'hapusJadwal'   => $idJ && $this->api('DELETE', "jadwal/{$idJ}"),
                    'ubahJam'       => $this->api('PATCH', "jam/{$jam[$x]}", ['ke' => $z]),
                    'hapusJam'      => $p === 0 && $this->api('DELETE', "jam/{$jam[$x]}"),
                };
                $this->periksaInvariant();
            }
        });
    }

    /** Jam milik periode khusus bukan slot jadwal: periode dihapus -> jam ikut hilang. */
    public function test_jadwal_hanya_merujuk_jam_set_normal_dan_periode_selalu_bisa_dihapus(): void
    {
        $this->untukSemua(10, fn (Acak $a) => $a->int(1, 3), function (int $ke) {
            [, $per] = $this->api('POST', 'periode', ['nama' => 'Ramadan', 'tahun_ajaran' => self::TA, 'semester' => 1, 'jenis' => 'ramadan', 'berlaku_dari' => '2031-10-01', 'berlaku_sampai' => '2031-10-30']);
            [, $jam] = $this->api('POST', 'jam', ['ke' => $ke, 'jam_mulai' => '08:00', 'jam_selesai' => '08:30', 'periode_id' => $per['idPeriode']]);
            [, $png] = $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1, 'tahun_ajaran' => self::TA, 'semester' => 1]);
            [$s] = $this->api('POST', 'jadwal', ['pengampu_mapel_id' => $png['idPengampuMapel'], 'hari' => 'Senin', 'jam_mulai_id' => $jam['idJam'], 'jam_selesai_id' => $jam['idJam']]);
            $this->assertNotSame(201, $s, 'jadwal diterima walau jam-nya milik periode khusus');
            [$s] = $this->api('DELETE', "periode/{$per['idPeriode']}");
            $this->assertSame(202, $s);
        });
    }

    /** @return list<int> id jam ke-1..n */
    private function buatJam(int $n): array
    {
        return array_map(fn (int $ke) => $this->api('POST', 'jam', ['ke' => $ke, 'jam_mulai' => sprintf('%02d:00', 6 + $ke), 'jam_selesai' => sprintf('%02d:45', 6 + $ke)])[1]['idJam'], range(1, $n));
    }

    private function periksaInvariant(): void
    {
        $j = DB::select('SELECT jp.id, jp.hari, pm.guru_id, pm.kelas_id, pm.tahun_ajaran ta, pm.semester sem, jm.ke mulai, js.ke selesai, pm.deleted_at mati
            FROM jadwal_pelajaran jp JOIN pengampu_mapels pm ON pm.id = jp.pengampu_mapel_id
            JOIN jam_pelajaran jm ON jm.id = jp.jam_mulai_id JOIN jam_pelajaran js ON js.id = jp.jam_selesai_id WHERE jp.deleted_at IS NULL');
        foreach ($j as $i => $a) {
            $this->assertNull($a->mati, "jadwal {$a->id} aktif padahal pengampunya terhapus");
            $this->assertLessThanOrEqual($a->selesai, $a->mulai, "jadwal {$a->id}: jam mulai sesudah jam selesai");
            foreach (array_slice($j, $i + 1) as $b) {
                if ([$a->hari, $a->ta, $a->sem] !== [$b->hari, $b->ta, $b->sem] || $a->mulai > $b->selesai || $b->mulai > $a->selesai) {
                    continue;
                }
                $this->assertNotSame($a->guru_id, $b->guru_id, "guru {$a->guru_id} mengajar dua jadwal sekaligus ({$a->id} & {$b->id})");
                $this->assertNotSame($a->kelas_id, $b->kelas_id, "kelas {$a->kelas_id} punya dua pelajaran sekaligus ({$a->id} & {$b->id})");
            }
        }
        $this->assertSame([], DB::select('SELECT ke FROM jam_pelajaran WHERE deleted_at IS NULL GROUP BY periode_id, hari, ke HAVING COUNT(*) > 1'), 'slot jam ganda');
        // Jam dihapus secara soft delete: jadwal aktif tak pernah menunjuk jam terhapus, dan
        // jadwal mana pun (termasuk riwayat) selalu menemukan baris jamnya.
        $this->assertSame([], DB::select('SELECT jp.id FROM jadwal_pelajaran jp JOIN jam_pelajaran j ON j.id IN (jp.jam_mulai_id, jp.jam_selesai_id)
            WHERE jp.deleted_at IS NULL AND j.deleted_at IS NOT NULL'), 'jadwal aktif memakai jam yang sudah dihapus');
        $this->assertSame([], DB::select('SELECT jp.id FROM jadwal_pelajaran jp LEFT JOIN jam_pelajaran jm ON jm.id = jp.jam_mulai_id
            LEFT JOIN jam_pelajaran js ON js.id = jp.jam_selesai_id WHERE jm.id IS NULL OR js.id IS NULL'), 'riwayat jadwal kehilangan baris jamnya');
    }

    /**
     * Temuan app 2026-12-19: jam yang hanya dipakai jadwal TERHAPUS ditolak 409 selamanya, dengan
     * pesan menyuruh menghapus jadwal yang sudah dihapus. Kini terhapus, riwayatnya tetap utuh.
     */
    public function test_jam_bisa_dihapus_sesudah_jadwalnya_dihapus_dan_riwayat_tetap_utuh(): void
    {
        // ke = 1 + angka: penyusutan mengecilkan angka ke 0, dan jam ke-0 tidak sah.
        $this->untukSemua(15, fn (Acak $a) => [$a->int(0, 9), $a->pilih(['Senin', 'Jumat']), $a->int(0, 1)], function (array $m) {
            [$ke, $hari, $aktif] = [$m[0] + 1, $m[1], $m[2]];
            [$s, $jam] = $this->api('POST', 'jam', ['ke' => $ke, 'jam_mulai' => '13:00', 'jam_selesai' => '13:50', 'hari' => $hari]);
            $this->assertSame(201, $s);
            [, $png] = $this->api('POST', 'pengampu', ['guru_id' => 1, 'mapel_id' => 1, 'kelas_id' => 1, 'tahun_ajaran' => self::TA, 'semester' => 1]);
            [$s, $jdw] = $this->api('POST', 'jadwal', ['pengampu_mapel_id' => $png['idPengampuMapel'], 'hari' => $hari, 'jam_mulai_id' => $jam['idJam'], 'jam_selesai_id' => $jam['idJam']]);
            $this->assertSame(201, $s);

            if ($aktif) {
                // Masih dipakai jadwal aktif: tetap ditolak, dan jamnya tidak berubah.
                $this->assertSame(409, $this->api('DELETE', "jam/{$jam['idJam']}")[0]);
                $this->assertNull(DB::table('jam_pelajaran')->where('id', $jam['idJam'])->value('deleted_at'));
                $this->api('DELETE', "jadwal/{$jdw['idJadwal']}");
                $this->api('DELETE', "pengampu/{$png['idPengampuMapel']}");

                return;
            }
            $this->assertSame(202, $this->api('DELETE', "jadwal/{$jdw['idJadwal']}")[0]);
            $this->assertSame(202, $this->api('DELETE', "jam/{$jam['idJam']}")[0]);
            $this->assertSame(404, $this->api('DELETE', "jam/{$jam['idJam']}")[0], 'jam terhapus masih bisa dihapus lagi');
            $this->assertNotContains($jam['idJam'], array_column($this->api('GET', 'jam')[1], 'idJam'), 'jam terhapus masih terdaftar');

            // Riwayat jadwal tetap tahu jam ke-berapa.
            [$s, $riwayat] = $this->api('GET', 'jadwal/kelas/1/riwayat?tahun_ajaran=' . urlencode(self::TA) . '&semester=1');
            $this->assertSame(200, $s);
            $baris = array_values(array_filter($riwayat, fn ($r) => $r['idJadwal'] === $jdw['idJadwal']));
            $this->assertCount(1, $baris, 'jadwal terhapus hilang dari riwayat');
            $this->assertSame([$ke, $ke], [$baris[0]['keMulai'] ?? null, $baris[0]['keSelesai'] ?? null], 'riwayat kehilangan nomor jamnya');

            // Jam terhapus tak bisa dipakai jadwal baru; nomornya bisa dibuat ulang.
            [$s] = $this->api('POST', 'jadwal', ['pengampu_mapel_id' => $png['idPengampuMapel'], 'hari' => $hari, 'jam_mulai_id' => $jam['idJam'], 'jam_selesai_id' => $jam['idJam']]);
            $this->assertSame(404, $s, 'jadwal baru diterima dengan jam yang sudah dihapus');
            [$s, $baru] = $this->api('POST', 'jam', ['ke' => $ke, 'jam_mulai' => '14:00', 'jam_selesai' => '14:50', 'hari' => $hari]);
            $this->assertSame(201, $s, 'nomor jam yang sudah dihapus tak bisa dibuat ulang');
            $this->api('DELETE', "jam/{$baru['idJam']}");
            $this->api('DELETE', "pengampu/{$png['idPengampuMapel']}");
            $this->periksaInvariant();
        });
    }
}
