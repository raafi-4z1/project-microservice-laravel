<?php

namespace Bersama\Uji;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Database MySQL khusus uji (`uji_*`), dibuat sendiri bila belum ada. MySQL sungguhan, bukan
 * sqlite: yang diuji justru enum, indeks unik, FIELD()/DATEDIFF(), dan penguncian baris.
 */
trait DbUji
{
    private static bool $dbSiap = false;

    protected function siapkanDbUji(): void
    {
        $nama = (string) config('database.connections.mysql.database');

        // PENJAGA: config ter-cache membuat env phpunit.xml diabaikan dan koneksi menunjuk database ASLI,
        // yang lalu dikosongkan migrate:fresh. APP_CONFIG_CACHE di phpunit.xml mencegahnya; ini lapis kedua.
        if (config('database.default') !== 'mysql' || !str_starts_with($nama, 'uji_') || $this->app->configurationIsCached()) {
            throw new \RuntimeException("Uji dibatalkan: database '{$nama}' bukan database uji, atau config ter-cache (jalankan config:clear).");
        }

        if (!self::$dbSiap) {
            config(['database.connections.mysql.database' => null]);
            DB::purge('mysql');
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$nama}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            config(['database.connections.mysql.database' => $nama]);
            DB::purge('mysql');
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$dbSiap = true;
        }
    }

    protected function isolasi(): callable
    {
        DB::beginTransaction();

        return static function () {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        };
    }
}
