<?php

namespace Bersama\Uji;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;

/** Masukan serusak apa pun dijawab 2xx/4xx, tak pernah 5xx — di SEMUA rute aplikasi, termasuk yang baru ditambahkan. */
trait Fuzz
{
    /**
     * @param list<string>                $field   nama field yang dikenal aplikasi
     * @param callable(string,Acak):mixed $wajar   nilai SAH per field, supaya kebanyakan permintaan lolos validasi dan menyentuh SQL
     * @param callable(Acak):array        $header
     * @param callable():mixed            $siapkan isi database sebelum tiap permintaan (digulung balik sesudahnya)
     */
    protected function fuzz(array $field, callable $wajar, int $kali, callable $header, callable $siapkan, int $ruteMinimal): void
    {
        $rute = [];
        foreach (Route::getRoutes() as $r) {
            if (str_starts_with($r->uri() . '/', 'api/' . static::AWALAN)) {
                $rute[] = [$r->methods()[0], substr($r->uri(), strlen('api/' . static::AWALAN)) ?: ''];
            }
        }
        $this->assertGreaterThanOrEqual($ruteMinimal, count($rute));

        $seed  = (int) (getenv('PROPERTI_SEED') ?: random_int(1, 2 ** 31 - 1));
        $a     = new Acak($seed);
        $kali  = max(1, (int) round($kali * (float) (getenv('PROPERTI_KALI') ?: 1)));
        $galat = [];
        foreach ($rute as [$m, $uri]) {
            for ($i = 0; $i < $kali; $i++) {
                $isi = [];
                foreach ($field as $f) {
                    if ($a->mungkin(92)) {
                        $isi[$f] = $wajar($f, $a);
                    }
                }
                foreach ($a->daftar(0, 3, fn ($a) => $a->pilih($field)) as $f) {
                    $isi[$f] = $a->sampah();
                }
                $url  = preg_replace_callback('/\{(\w+)\}/', fn ($x) => $x[1] === 'subjek_tipe' ? 'guru' : $a->pilih(['1', '2', '999', '0', 'abc']), $uri);
                $h    = $header($a);
                $buka = $this->isolasi();
                try {
                    $siapkan();
                    $this->api($m, $url, $isi, $h);
                } catch (AssertionFailedError $e) {
                    $galat["{$m} {$uri}"] ??= $this->biang($m, $url, $isi, $h) . ' :: ' . substr($e->getMessage(), -600);
                } finally {
                    $buka();
                }
            }
        }
        $this->assertSame([], $galat, "PROPERTI_SEED={$seed}");
    }

    /** Perkecil: buang field satu per satu selama masih 5xx. */
    private function biang(string $m, string $url, array $isi, array $header): string
    {
        foreach (array_keys($isi) as $f) {
            $coba = array_diff_key($isi, [$f => 1]);
            try {
                $this->api($m, $url, $coba, $header);
            } catch (AssertionFailedError) {
                $isi = $coba;
            }
        }

        return $url . ' ' . json_encode(array_map(fn ($v) => is_string($v) && strlen($v) > 60 ? substr($v, 0, 10) . '…' : $v, $isi), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
