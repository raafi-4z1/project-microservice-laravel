<?php

namespace Bersama;

use Illuminate\Database\Eloquent\Model;

/** Dasar semua controller. Galat tak terduga tidak ditangkap di sini: perender exception yang membungkusnya. */
abstract class Kontroler
{
    use ApiResponser;

    protected const ATURAN_TA = 'regex:/^\d{4}\/\d{4}$/';

    protected const PESAN_PERIODE = [
        'tahun_ajaran.regex' => 'Format tahun ajaran harus YYYY/YYYY, contoh: 2024/2025.',
        'semester.in'        => 'Semester harus 1 atau 2.',
    ];

    protected const FILTER_PERIODE = ['tahun_ajaran' => ['nullable', self::ATURAN_TA], 'semester' => 'nullable|in:1,2'];

    /** Tahun ajaran + semester WAJIB; "2024/2030" lolos pola tapi bukan tahun ajaran. */
    protected function wajibPeriode(): array
    {
        return [
            'tahun_ajaran' => ['bail', 'required', self::ATURAN_TA, function ($_, $ta, $gagal) {
                [$awal, $akhir] = explode('/', $ta);
                if ((int) $akhir !== (int) $awal + 1) {
                    $gagal('Tahun ajaran harus dua tahun berurutan, contoh: 2024/2025.');
                }
            }],
            'semester' => 'required|in:1,2',
        ];
    }

    /** @param class-string<Model> $model */
    protected function cari(string $model, $id, string $pesan): Model
    {
        return $model::find($id) ?? throw new Tolak($pesan, 404);
    }

    /** Ganti nama kolom database menjadi kunci JSON; kolom di luar $peta dibuang, yang null dilewati. */
    protected static function petakan(array $baris, array $peta): array
    {
        $hasil = [];
        foreach ($peta as $kolom => $kunci) {
            if (isset($baris[$kolom])) {
                $hasil[$kunci] = $baris[$kolom];
            }
        }

        return $hasil;
    }
}
