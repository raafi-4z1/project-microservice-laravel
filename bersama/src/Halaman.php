<?php

namespace Bersama;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Amplop paginasi yang sama untuk semua daftar: kunci Laravel tanpa URL absolut + `links` berisi query. */
final class Halaman
{
    /** Batas atas per_page seragam: tanpa batas, `per_page=100000` memaksa query tak terbatas. */
    public const MAKS = 200;

    /** `page` ikut dibatasi: nomor raksasa membuat OFFSET meluap menjadi pecahan dan ditolak MySQL (500). */
    public const ATURAN = [
        'page'     => 'sometimes|integer|min:1|max:1000000',
        'per_page' => 'sometimes|integer|min:1|max:' . self::MAKS,
    ];

    public static function bungkus(LengthAwarePaginator $p, callable $petakan): array
    {
        $p->withQueryString();
        $kini = $p->currentPage();
        $tautan = fn (string $label, int $hal, bool $aktif = false) => [
            'query' => parse_url($p->url($hal), PHP_URL_QUERY), 'label' => $label, 'page' => $hal, 'active' => $aktif,
        ];

        $links = $p->onFirstPage() ? [] : [$tautan('&laquo; Previous', $kini - 1)];
        for ($hal = max(1, $kini - 2); $hal <= min($p->lastPage(), $kini + 2); $hal++) {
            $links[] = $tautan((string) $hal, $hal, $hal === $kini);
        }
        if ($p->hasMorePages()) {
            $links[] = $tautan('Next &raquo;', $kini + 1);
        }

        $isi = $p->toArray();
        // URL absolut menunjuk host service internal, bukan Gateway — klien tak bisa memanggilnya.
        unset($isi['first_page_url'], $isi['last_page_url'], $isi['next_page_url'], $isi['prev_page_url'], $isi['path']);

        return ['data' => array_map($petakan, $isi['data']), 'links' => $links] + $isi;
    }
}
