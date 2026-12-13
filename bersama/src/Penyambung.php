<?php

namespace Bersama;

use Illuminate\Database\Connectors\MySqlConnector;
use PDO;

/**
 * Satu koneksi MySQL per proses PHP, dipakai ulang antar-permintaan. Membuka koneksi TCP baru di
 * Windows memakan 1 ms ATAU 16 ms (satu detak timer), di setiap aplikasi yang dilewati permintaan.
 *
 * DSN-nya tanpa nama database: proses php-cgi yang sama melayani ketujuh aplikasi, dan dengan nama
 * database ia akan memegang tujuh koneksi (50 proses x 7 > max_connections). Database-nya dipilih
 * connect() lewat `use`, setiap permintaan. Koneksi yang sudah mati diganti PDO sendiri, dan transaksi
 * yang tertinggal digulung balik. Yang melekat pada KONEKSI (GET_LOCK, variabel sesi, tabel sementara)
 * tak dibersihkan siapa pun: jangan dipakai.
 */
final class Penyambung extends MySqlConnector
{
    protected function getDsn(array $config)
    {
        return preg_replace('/;dbname=[^;]*/', '', parent::getDsn($config));
    }

    protected function configureConnection(PDO $connection, array $config)
    {
        parent::configureConnection($connection, $config);
        // Bawaan 50 detik melewati batas 30 detik Gateway: pengguna menerima 500, bukan 409.
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 10');
    }

    public function getOptions(array $config)
    {
        // Artisan dan uji berumur satu proses: tak ada yang dipakai ulang.
        return [PDO::ATTR_PERSISTENT => PHP_SAPI !== 'cli'] + parent::getOptions($config);
    }
}
