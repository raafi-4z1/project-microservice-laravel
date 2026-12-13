<?php

namespace Bersama;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * "Periksa lalu tulis" tanpa balapan. Aturan seperti kapasitas kelas atau jadwal tak bentrok tidak
 * bisa dijaga indeks unik: dua request bersamaan sama-sama lolos pemeriksaan lalu sama-sama menulis.
 */
final class Kunci
{
    private const MENUNGGU_TERLALU_LAMA = 1205;

    /**
     * Jalankan $fn dalam satu transaksi, bergiliran dengan semua pemegang $nama lainnya di database ini.
     *
     * Kuncinya sebuah BARIS, jadi lepas bersama transaksinya, juga bila prosesnya mati di tengah jalan.
     * GET_LOCK milik koneksi, dan koneksinya dipakai ulang (lihat Penyambung): request yang kehabisan
     * waktu akan meninggalkan kuncinya dan semua orang mendapat 409.
     */
    public static function pegang(string $nama, callable $fn): mixed
    {
        return DB::transaction(function () use ($nama, $fn) {
            // Harus perintah PERTAMA: snapshot transaksi baru dibuat oleh SELECT pertama sesudahnya,
            // sehingga sudah melihat hasil pemegang sebelumnya.
            try {
                DB::statement('INSERT INTO cache_locks (`key`, owner, expiration) VALUES (?, ?, 2147483647) ON DUPLICATE KEY UPDATE expiration = expiration', ["kunci:{$nama}", '']);
            } catch (QueryException $e) {
                throw ($e->errorInfo[1] ?? null) === self::MENUNGGU_TERLALU_LAMA ? new Tolak('Data sedang diubah pengguna lain. Coba lagi sebentar.', 409) : $e;
            }

            return $fn();
        }, 5);
    }
}
