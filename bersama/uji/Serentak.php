<?php

namespace Bersama\Uji;

use Illuminate\Support\Facades\DB;

/** Kirim beberapa request pada saat yang SAMA, masing-masing di proses PHP sendiri dengan koneksi sendiri. */
trait Serentak
{
    /**
     * @param list<array{0:string,1:string,2?:array,3?:array}> $permintaan [method, url, isi, header]
     * @return list<array{0:int,1:mixed}> [status, data] menurut urutan $permintaan
     */
    protected function serentak(array $permintaan): array
    {
        $mulai  = microtime(true) + 1.2;   // semua proses selesai booting dulu, lalu berangkat bersama
        $proses = array_map(function ($p) use ($mulai) {
            $h = proc_open([PHP_BINARY, __DIR__ . '/kirim.php', base_path(), (string) $mulai, json_encode($p)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipa);

            return [$h, $pipa];
        }, $permintaan);

        return array_map(function ($p) {
            [$keluar, $galat] = [stream_get_contents($p[1][1]), stream_get_contents($p[1][2])];
            proc_close($p[0]);
            $hasil = json_decode($keluar, true);
            $this->assertIsArray($hasil, "proses uji gagal: {$keluar} {$galat}");
            $this->assertLessThan(500, $hasil[0], json_encode($hasil[1]));

            return $hasil;
        }, $proses);
    }

    /** Proses lain tak melihat transaksi uji, jadi datanya nyata dan harus dihapus sendiri. */
    protected function kosongkan(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $t) {
            $t = current((array) $t);
            if ($t !== 'migrations') {
                DB::table($t)->delete();
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
