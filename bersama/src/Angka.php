<?php

namespace Bersama;

/**
 * Nilai rapor dihitung dalam PERSERATUSAN BULAT, dibulatkan setengah ke atas. Dengan float,
 * 14,11/71,35/40,58 berbobot 9/49/42 (tepatnya 53,275) menjadi 53,27 alih-alih 53,28.
 */
final class Angka
{
    public static function keSen(float $nilai): int
    {
        return (int) round($nilai * 100);
    }

    /** Rata-rata nilai yang ADA; null = tidak ada nilai (0 tetap nilai). */
    public static function rata(iterable $nilai): ?float
    {
        $jumlah = $n = 0;
        foreach ($nilai as $v) {
            if ($v !== null) {
                $jumlah += self::keSen((float) $v);
                $n++;
            }
        }

        return $n ? intdiv(2 * $jumlah + $n, 2 * $n) / 100 : null;
    }

    /** Σ nilai×bobot / 100, bobot berjumlah 100; null bila ada komponen kosong. */
    public static function berbobot(array $nilai, array $bobot): ?float
    {
        $jumlah = 0;
        foreach ($nilai as $i => $v) {
            if ($v === null) {
                return null;
            }
            $jumlah += self::keSen((float) $v) * $bobot[$i];
        }

        return intdiv($jumlah + 50, 100) / 100;
    }

    /**
     * Peringkat kompetisi (1, 2, 2, 4): nilai sama -> peringkat sama. Masukan sudah urut menurun.
     *
     * @return list<int>
     */
    public static function peringkat(array $nilai): array
    {
        $hasil = [];
        foreach (array_values($nilai) as $i => $v) {
            $hasil[] = $i > 0 && self::keSen((float) $v) === self::keSen((float) $sebelum) ? $hasil[$i - 1] : $i + 1;
            $sebelum = $v;
        }

        return $hasil;
    }
}
