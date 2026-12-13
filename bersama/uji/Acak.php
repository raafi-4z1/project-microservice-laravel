<?php

namespace Bersama\Uji;

/** Pembangkit nilai acak ber-seed: kasus yang gagal selalu bisa diulang dengan seed yang sama. */
final class Acak
{
    private \Random\Randomizer $r;

    public function __construct(public readonly int $seed)
    {
        $this->r = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
    }

    public function int(int $min, int $maks): int
    {
        return $this->r->getInt($min, $maks);
    }

    public function pilih(array $pilihan): mixed
    {
        return $pilihan[array_keys($pilihan)[$this->int(0, count($pilihan) - 1)]];
    }

    /** true dengan peluang $persen. */
    public function mungkin(int $persen): bool
    {
        return $this->int(1, 100) <= $persen;
    }

    /** @return list<mixed> */
    public function daftar(int $min, int $maks, callable $isi): array
    {
        $n = $this->int($min, $maks);

        return $n === 0 ? [] : array_map(fn () => $isi($this), range(1, $n));
    }

    /** Angka dua desimal pada [$min, $maks], condong ke nilai batas (di sanalah bug bersembunyi). */
    public function desimal(float $min, float $maks): float
    {
        return $this->mungkin(25)
            ? $this->pilih([$min, $maks])
            : $this->int((int) round($min * 100), (int) round($maks * 100)) / 100;
    }

    public function tanggal(string $dari, string $sampai): string
    {
        $a = strtotime("{$dari} 12:00:00 UTC");
        $hari = intdiv(strtotime("{$sampai} 12:00:00 UTC") - $a, 86400);

        return gmdate('Y-m-d', $a + 86400 * $this->int(0, $hari));
    }

    /** Masukan rusak yang harus dijawab 4xx, tak pernah 5xx. */
    public function sampah(): mixed
    {
        return $this->pilih([
            null, '', ' ', '0', '-1', 'abc', '1 OR 1=1', "'", '99999999999999999999', 1.5, 1e30, true, false, 0, -1, PHP_INT_MAX,
            [], ['x'], ['a' => ['b' => 1]], [[]], "\u{1F600}", "a\0b", str_repeat('x', 3000),
            '2026-02-30', '31-12-2026', 'besok', 'tomorrow', '0000-00-00', '9999-12-31', '10000-01-01', '2024/2025', '24:00', '25:61', '07:30',
        ]);
    }
}
