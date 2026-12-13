<?php

namespace Bersama\Uji;

use Bersama\Halaman;

/** Sifat yang dijanjikan setiap service data induk (kelas, mapel, guru, siswa, karyawan). */
abstract class KasusRekaman extends KasusService
{
    use Fuzz, Serentak;

    /** Kunci JSON id dan nama. */
    protected const ID = '';
    protected const NAMA = '';

    /** Isian sah ke-$n; berbeda untuk $n berbeda di semua kolom unik. */
    abstract protected function sah(int $n): array;

    protected function buat(int $n): int
    {
        [$s, $d, $pesan] = $this->simpan($this->sah($n));
        $this->assertSame(201, $s, (string) $pesan);

        return $d[static::ID];
    }

    protected function simpan(array $isi): array
    {
        return $this->api('POST', '', $isi);
    }

    /** Dulu daftar tanpa ORDER BY (baris bisa dobel/hilang antarhalaman) dan per_page tanpa batas. */
    public function test_halaman_memuat_setiap_baris_aktif_tepat_sekali(): void
    {
        $this->untukSemua(12, fn (Acak $a) => ['hapus' => $a->daftar(0, 14, fn ($a) => $a->int(0, 1)), 'per' => $a->pilih([1, 2, 3, 5, 200])], function (array $m) {
            $aktif = [];
            foreach ($m['hapus'] as $n => $hapus) {
                $id = $this->buat($n + 1);
                $hapus ? $this->assertSame(202, $this->api('DELETE', (string) $id)[0]) : $aktif[] = $id;
            }
            if ($m['per'] < 1) {
                return;
            }
            $dapat = [];
            for ($hal = 1; ; $hal++) {
                [$s, $d] = $this->api('GET', 'all', ['page' => $hal, 'per_page' => $m['per']]);
                $this->assertSame(200, $s);
                $this->assertSame(count($aktif), $d['total']);
                array_push($dapat, ...array_column($d['data'], static::ID));
                $this->assertStringNotContainsString('http', json_encode($d['links']), 'alamat service internal bocor');
                if ($hal >= $d['last_page']) {
                    break;
                }
            }
            $this->assertSame($aktif, $dapat);
        });
        foreach ([0, -1, Halaman::MAKS + 1, 100000, 'abc'] as $per) {
            $this->assertSame(422, $this->api('GET', 'all', ['per_page' => $per])[0], "per_page={$per}");
        }
        $this->assertSame(422, $this->api('GET', 'all', ['page' => PHP_INT_MAX])[0]);   // dulu OFFSET meluap -> 500
    }

    /** Dulu riwayat menampilkan "#12" untuk yang sudah dihapus, dan satu salah ketik di ids menarik seluruh tabel. */
    public function test_nama_memuat_yang_dihapus_dan_hanya_yang_diminta(): void
    {
        $this->untukSemua(12, fn (Acak $a) => ['hapus' => $a->daftar(1, 5, fn ($a) => $a->int(0, 1)), 'minta' => $a->daftar(1, 6, fn ($a) => $a->pilih([0, 1, 2, 3, 4, 'abc', '', -1, 999999]))], function (array $m) {
            $ids = [];
            foreach ($m['hapus'] as $n => $hapus) {
                $ids[$n] = $this->buat($n + 1);
                $hapus && $this->api('DELETE', (string) $ids[$n]);
            }
            $minta = array_map(fn ($x) => is_int($x) && isset($ids[$x]) ? $ids[$x] : $x, $m['minta']);
            $kosong = implode(',', $minta) === '';   // ids= tanpa isi ditolak, bukan dianggap "semua"
            [$s, $d] = $this->api('GET', 'nama', ['ids' => implode(',', $minta)]);
            $this->assertSame($kosong ? 422 : 200, $s);
            if ($kosong) {
                return;
            }
            $dapat = array_column($d, static::ID);
            sort($dapat);
            $this->assertSame(array_values(array_intersect($ids, $minta)), $dapat);
            foreach ($d as $b) {
                $this->assertSame([static::ID, static::NAMA], array_keys($b), '/nama tak boleh memuat data lain');
            }
        });
    }

    /** Yang dihapus 404 di mana pun; yang tak pernah ada ditolak, tak pernah dianggap berhasil. */
    public function test_yang_dihapus_tak_bisa_dibaca_diubah_atau_dihapus_lagi(): void
    {
        $this->untukSemua(8, fn (Acak $a) => $a->int(1, 5), function (int $n) {
            $id = $this->buat($n + 1);
            $this->assertSame(200, $this->api('GET', '', [static::ID => $id])[0]);
            $this->assertSame(202, $this->api('DELETE', (string) $id)[0]);
            foreach ([['GET', '', [static::ID => $id]], ['DELETE', (string) $id, []], ['POST', 'update', [static::ID => $id, static::NAMA => 'Baru']]] as $p) {
                $this->assertSame(404, $this->api(...$p)[0], json_encode($p));
            }
            foreach ([['GET', '', [static::ID => $id + 50]], ['DELETE', (string) ($id + 50), []], ['POST', 'update', [static::ID => $id + 50, static::NAMA => 'Baru']]] as $p) {
                $this->assertContains($this->api(...$p)[0], [404, 422], json_encode($p));
            }
        });
    }

    public function test_tak_ada_masukan_yang_menghasilkan_5xx(): void
    {
        $sah = $this->sah(1);
        $this->fuzz(
            [...array_keys($sah), static::ID, 'page', 'per_page', 'search', 'ids', 'uid', 'pin', 'nip', 'email', 'status', 'foto', 'search_publik', 'tingkat', 'jurusan', 'namaKelas'],
            fn (string $f, Acak $a) => $sah[$f] ?? match ($f) {
                static::ID, 'page' => $a->int(1, 2), 'per_page' => 5, 'ids' => '1,2', 'pin' => '1234', 'search' => 'a', 'uid' => 'GUR-X',
                'nip' => '1', 'email' => 'a@contoh.id', 'status' => 'hilang', 'foto' => 1, 'search_publik' => 0, default => 'teks',
            },
            25,
            fn () => [],
            function () {
                $this->buat(2);
                $this->api('DELETE', (string) $this->buat(3));
            },
            6,
        );
    }
}
