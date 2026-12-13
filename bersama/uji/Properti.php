<?php

namespace Bersama\Uji;

use PHPUnit\Framework\AssertionFailedError;

/**
 * Property test: "untuk SEMUA masukan, sifat ini berlaku" — bukan satu contoh.
 *
 * Kasus yang gagal disusutkan dulu (elemen dibuang, angka dikecilkan) supaya yang dilaporkan
 * contoh terkecil, lalu dicetak bersama seed. Ulangi persis: PROPERTI_SEED=<seed>.
 * Perbanyak kasus: PROPERTI_KALI=10 (10x jumlah bawaan).
 */
trait Properti
{
    /**
     * @param callable(Acak): mixed $bangkitkan
     * @param callable(mixed): void $sifat  melempar AssertionFailedError bila dilanggar
     */
    protected function untukSemua(int $kasus, callable $bangkitkan, callable $sifat): void
    {
        $seed  = (int) (getenv('PROPERTI_SEED') ?: random_int(1, 2 ** 31 - 1));
        $kasus = max(1, (int) round($kasus * (float) (getenv('PROPERTI_KALI') ?: 1)));
        $acak  = new Acak($seed);

        for ($i = 1; $i <= $kasus; $i++) {
            $masukan = $bangkitkan($acak);
            if ($gagal = $this->langgar($sifat, $masukan)) {
                [$terkecil, $gagal] = $this->susutkan($sifat, $masukan, $gagal);
                $this->fail(sprintf(
                    "Counterexample (kasus %d, PROPERTI_SEED=%d):\n%s\n\n%s",
                    $i, $seed, json_encode($terkecil, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $gagal->getMessage()
                ));
            }
        }
        $this->addToAssertionCount(1);
    }

    /** Satu contoh tetap (bukan masukan acak), dengan isolasi yang sama. */
    protected function sekali(callable $uji): void
    {
        $buka = $this->isolasi();
        try {
            $uji();
        } finally {
            $buka();
        }
    }

    private function langgar(callable $sifat, mixed $masukan): ?\Throwable
    {
        $buka = $this->isolasi();
        try {
            $sifat($masukan);

            return null;
        } catch (AssertionFailedError $e) {
            return $e;
        } finally {
            $buka();
        }
    }

    /** Ditimpa kelas ber-database: bungkus satu kasus dalam transaksi yang digulung balik. */
    protected function isolasi(): callable
    {
        return static fn () => null;
    }

    /** @return array{0:mixed,1:\Throwable} */
    private function susutkan(callable $sifat, mixed $masukan, \Throwable $gagal): array
    {
        $sisa = 400;
        do {
            $maju = false;
            foreach ($this->lebihKecil($masukan) as $calon) {
                if (--$sisa < 0) {
                    break 2;
                }
                try {
                    $g = $this->langgar($sifat, $calon);
                } catch (\Throwable) {
                    continue;   // penyusutan menghasilkan masukan yang bentuknya tak sah
                }
                if ($g) {
                    [$masukan, $gagal, $maju] = [$calon, $g, true];
                    break;
                }
            }
        } while ($maju);

        return [$masukan, $gagal];
    }

    private function lebihKecil(mixed $v): iterable
    {
        if (is_int($v) && $v !== 0) {
            yield from array_unique([0, intdiv($v, 2), $v - ($v <=> 0)]);
        } elseif (is_array($v)) {
            if (array_is_list($v)) {
                for ($potong = intdiv(count($v), 2); $potong >= 1; $potong = intdiv($potong, 2)) {
                    for ($i = 0; $i < count($v); $i += $potong) {
                        yield array_merge(array_slice($v, 0, $i), array_slice($v, $i + $potong));
                    }
                }
            }
            foreach ($v as $k => $isi) {
                foreach ($this->lebihKecil($isi) as $kecil) {
                    yield array_replace($v, [$k => $kecil]);
                }
            }
        }
    }
}
