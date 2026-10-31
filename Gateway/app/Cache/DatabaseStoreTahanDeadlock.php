<?php

namespace App\Cache;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\DetectsConcurrencyErrors;
use Throwable;

/**
 * DatabaseStore yang mengulang operasinya bila MySQL melaporkan deadlock /
 * serialization failure (SQLSTATE 40001, errno 1213).
 *
 * Pemakai cache Gateway satu-satunya adalah rate limiter. App memuat beberapa
 * request PARALEL untuk satu layar; di awal jendela 1 menit, request-request itu
 * serentak menghapus baris hitungan yang kedaluwarsa lalu `insert ignore` baris
 * baru, dan InnoDB memutus salah satunya sebagai korban deadlock -> 500 acak
 * (temuan app 2026-10-31; direproduksi: 66 dari 160 request paralel).
 *
 * Kenapa bukan CACHE_STORE=file: di Windows, berkas cache yang sedang di-unlink
 * proses lain menolak fopen() dengan "Permission denied" -> tetap 500 (39/160).
 * Kenapa bukan array/APCu: tidak berbagi state antar proses php-cgi, sehingga
 * rate limit praktis mati.
 *
 * Korban deadlock sudah di-rollback InnoDB, jadi mengulang operasi yang sama aman.
 * Hitungan tetap atomik (increment memakai transaksi + lockForUpdate).
 */
class DatabaseStoreTahanDeadlock extends DatabaseStore
{
    use DetectsConcurrencyErrors;

    private const MAKS_PERCOBAAN = 5;

    private function ulangi(callable $operasi)
    {
        for ($ke = 1; ; $ke++) {
            try {
                return $operasi();
            } catch (Throwable $e) {
                // Di dalam transaksi luar, InnoDB sudah membatalkan SELURUH transaksi itu —
                // mengulang hanya operasi cache-nya akan menyesatkan. Biarkan naik.
                if ($ke >= self::MAKS_PERCOBAAN
                    || $this->getConnection()->transactionLevel() > 0
                    || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
                // Jeda acak & bertambah supaya request yang bertabrakan tidak bertabrakan lagi.
                usleep(random_int(2, 10) * 1000 * $ke);
            }
        }
    }

    public function many(array $keys)
    {
        return $this->ulangi(fn () => parent::many($keys));
    }

    public function put($key, $value, $seconds)
    {
        return $this->ulangi(fn () => parent::put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds)
    {
        return $this->ulangi(fn () => parent::putMany($values, $seconds));
    }

    public function add($key, $value, $seconds)
    {
        return $this->ulangi(fn () => parent::add($key, $value, $seconds));
    }

    public function increment($key, $value = 1)
    {
        return $this->ulangi(fn () => parent::increment($key, $value));
    }

    public function decrement($key, $value = 1)
    {
        return $this->ulangi(fn () => parent::decrement($key, $value));
    }

    public function forget($key)
    {
        return $this->ulangi(fn () => parent::forget($key));
    }
}
