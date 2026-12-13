<?php

namespace Bersama;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tanda tangan HMAC antara Gateway dan service — SATU kode untuk kedua sisi.
 *
 *   hmac_sha256("{timestamp}\n{nonce}\n{METHOD}\n{path}\n{sha256(isi)}", secret)
 *
 * `isi` = byte yang benar-benar dikirim: query string mentah (GET/DELETE) atau body JSON mentah.
 * Multipart tak bisa dibaca mentah di PHP, jadi diwakili daftar field & berkasnya (kanonMultipart).
 *
 * Payload ini injektif: timestamp, nonce, dan method tak mungkin memuat "\n" dan baris terakhir
 * selalu 64 hex, jadi dua request berbeda tak bisa menghasilkan payload yang sama.
 */
final class Tanda
{
    public static function buat(string $secret, string|int $waktu, string $nonce, string $method, string $path, string $isi): string
    {
        return hash_hmac('sha256', implode("\n", [$waktu, $nonce, $method, trim($path, '/'), hash('sha256', $isi)]), $secret);
    }

    /**
     * Setiap nama didahului panjangnya dan setiap nilai diwakili hash-nya, sehingga tak ada
     * susunan field lain yang menghasilkan teks sama. Dulu memakai json_encode, yang mengembalikan
     * false (= "") untuk byte bukan UTF-8 — tanda tangannya berhenti mengikat isi.
     */
    public static function kanonMultipart(array $field, array $berkas): string
    {
        $baris = [];
        foreach (self::ratakan($field) as $nama => $nilai) {
            // Di-trim: service menghitungnya sesudah TrimStrings & ConvertEmptyStringsToNull.
            $baris[] = 'f' . strlen($nama) . ":{$nama}=" . hash('sha256', Str::trim($nilai));
        }
        foreach (self::ratakan($berkas) as $nama => $f) {
            $baris[] = 'b' . strlen($nama) . ":{$nama}=" . ($f instanceof UploadedFile && $f->isValid() ? hash_file('sha256', $f->getRealPath() ?: $f->getPathname()) : '');
        }
        sort($baris, SORT_STRING);

        return implode("\n", $baris);
    }

    /**
     * Isian bersarang -> nama field form: ['a' => ['b' => true]] -> ['a[b]' => '1'].
     * false = "0", bukan "": form tak bertipe, dan "" ditolak aturan `boolean` di service.
     *
     * @return array<string,string|UploadedFile>
     */
    public static function ratakan(array $isian, ?string $awalan = null): array
    {
        $hasil = [];
        foreach ($isian as $k => $v) {
            $nama = $awalan === null ? (string) $k : "{$awalan}[{$k}]";
            $hasil += match (true) {
                is_array($v)               => self::ratakan($v, $nama),
                $v instanceof UploadedFile => [$nama => $v],
                default                    => [$nama => is_bool($v) ? (string) (int) $v : (string) $v],
            };
        }

        return $hasil;
    }
}
