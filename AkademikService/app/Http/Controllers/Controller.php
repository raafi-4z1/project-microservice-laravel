<?php

namespace App\Http\Controllers;

use Bersama\Halaman;
use Bersama\Kontroler;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller extends Kontroler
{
    protected const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    /** Parameter tanggal polos: "besok" atau "31-12-2026" dulu sampai ke SQL -> 500 atau hasil kosong. */
    protected const ATURAN_TANGGAL = 'nullable|date_format:Y-m-d';

    protected static function hari(CarbonInterface $d): string
    {
        return self::HARI[$d->dayOfWeek];
    }

    /** ?tanggal= yang sudah divalidasi; bawaannya hari ini (WIB). */
    protected function tanggal(Request $request, array $aturan = []): string
    {
        $request->validate(['tanggal' => self::ATURAN_TANGGAL] + $aturan);

        return $request->input('tanggal') ?? now()->toDateString();
    }

    /** Saring $q dengan ?tahun_ajaran=, ?semester=, dan $kolom lain yang dikirim klien. */
    protected function saring(Request $request, $q, array $kolom = []): mixed
    {
        foreach (['tahun_ajaran', 'semester', ...$kolom] as $k) {
            if ($request->filled($k)) {
                $q->where($k, $request->input($k));
            }
        }

        return $q;
    }

    /** Balas daftar yang bisa disaring per semester; $saring = aturan filter tambahan. */
    protected function daftar(Request $request, Builder $q, string $pesan, array $saring = []): JsonResponse
    {
        $request->validate($saring + self::FILTER_PERIODE, self::PESAN_PERIODE);

        return $this->response($pesan, 200, $this->saring($request, $q, array_keys($saring))->get()->map($this->baris(...)));
    }

    /**
     * Riwayat lintas semester, TERMASUK yang sudah dibatalkan, terbaru dulu (diurutkan di sini karena
     * klien yang berpaginasi hanya memegang satu halaman). Tanpa page/per_page: array datar.
     */
    protected function riwayat(Request $request, Builder $q, string $pesan, array $saring = []): JsonResponse
    {
        $request->validate($saring + self::FILTER_PERIODE + Halaman::ATURAN, self::PESAN_PERIODE);
        $q = $this->saring($request, $q->withTrashed(), array_keys($saring))
            ->orderByDesc('tahun_ajaran')->orderByDesc('semester')->orderByDesc('id');

        return $this->response($pesan, 200, $request->filled('page') || $request->filled('per_page')
            ? Halaman::bungkus($q->paginate((int) $request->input('per_page', 25)), $this->baris(...))
            : $q->get()->map($this->baris(...)));
    }

    /** Satu baris (model atau array) ke bentuk JSON-nya. */
    abstract protected function baris(mixed $r): array;
}
