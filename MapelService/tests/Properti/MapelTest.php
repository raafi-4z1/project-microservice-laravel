<?php

namespace Tests\Properti;

use App\Models\Mapel;
use Bersama\Uji\Acak;
use Bersama\Uji\KasusRekaman;

class MapelTest extends KasusRekaman
{
    protected const AWALAN = 'mapel/';
    protected const ID     = 'idPelajaran';
    protected const NAMA   = 'namaPelajaran';

    protected function sah(int $n): array
    {
        return ['kode' => "MP{$n}", 'namaPelajaran' => "Pelajaran {$n}", 'keterangan' => 'ket'];
    }

    /**
     * Kode unik sesudah dinormalkan ("mtk " = "MTK"), termasuk terhadap mapel yang sudah dihapus: indeks
     * database mencakupnya, dan dulu bentrokannya berujung 500.
     */
    public function test_kode_unik_sesudah_dinormalkan(): void
    {
        $this->untukSemua(40, fn (Acak $a) => $a->daftar(1, 8, fn ($a) => [$a->pilih(['buat', 'buat', 'ubah', 'hapus']), $a->int(0, 3), $a->pilih(['mtk', 'MTK', ' Mtk ', 'bin', 'BIN ', 'fis'])]), function (array $langkah) {
            $kode = [];
            $hapus = [];
            foreach ($langkah as [$aksi, $ke, $k]) {
                $bersih = strtoupper(trim($k));
                $id = array_keys($kode)[$ke] ?? null;
                if ($aksi === 'buat') {
                    [$s, $d] = $this->api('POST', '', ['kode' => $k, 'namaPelajaran' => 'X']);
                    $this->assertSame(in_array($bersih, $kode, true) ? 422 : 201, $s);
                    $s === 201 && $kode[$d['idPelajaran']] = $bersih;
                } elseif ($id && $aksi === 'ubah') {
                    [$s] = $this->api('POST', 'update', ['idPelajaran' => $id, 'kode' => $k]);
                    $this->assertSame(in_array($bersih, array_diff_key($kode, [$id => 1]), true) ? 422 : (isset($hapus[$id]) ? 404 : 202), $s);
                    $s === 202 && $kode[$id] = $bersih;
                } elseif ($id) {
                    $this->assertSame(isset($hapus[$id]) ? 404 : 202, $this->api('DELETE', (string) $id)[0]);
                    $hapus[$id] = true;
                }
                $this->assertSame($kode, Mapel::withTrashed()->orderBy('id')->pluck('kode', 'id')->all());
            }
        });
    }

    public function test_dua_admin_membuat_kode_yang_sama_bersamaan(): void
    {
        try {
            $hasil = $this->serentak(array_fill(0, 6, ['POST', '/api/mapel', $this->sah(7)]));
            $this->assertSame(1, array_count_values(array_column($hasil, 0))[201] ?? 0, json_encode($hasil));
        } finally {
            $this->kosongkan();
        }
    }
}
