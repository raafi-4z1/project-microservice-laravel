<?php

namespace App\Models;

use Bersama\Angka;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Nilai extends Model
{
    use SoftDeletes;

    protected $table = 'nilai';

    /** Ulangan harian per semester; kosong = null. */
    public const SLOT = ['nilai_harian_1', 'nilai_harian_2', 'nilai_harian_3', 'nilai_harian_4', 'nilai_harian_5'];

    /** Yang diinput guru; `nilai_harian` (rata-rata slot) dan `nilai_akhir` adalah TURUNAN. */
    public const KOMPONEN = [...self::SLOT, 'nilai_uts', 'nilai_uas'];

    protected $fillable = ['siswa_kelas_id', 'pengampu_mapel_id', ...self::KOMPONEN, 'nilai_harian', 'nilai_akhir'];

    protected function casts(): array
    {
        return array_fill_keys([...self::KOMPONEN, 'nilai_harian', 'nilai_akhir'], 'float');
    }

    /** Isi komponen lalu hitung turunannya, supaya yang tersimpan selalu = rumus atas isinya sendiri. */
    public function isi(array $komponen, array $bobot): static
    {
        $this->fill($komponen);
        $this->nilai_harian = Angka::rata($this->ulanganHarian());   // slot kosong diabaikan, bukan dihitung 0
        $this->nilai_akhir  = self::hitungAkhir($this->nilai_harian, $this->nilai_uts, $this->nilai_uas, ...$bobot);

        return $this;
    }

    /** @return list<?float> nilai tiap slot, urut 1..5 */
    public function ulanganHarian(): array
    {
        return array_map(fn ($f) => $this->{$f}, self::SLOT);
    }

    /** Komponen kosong -> null. Rumus yang sama dalam SQL ada di PengaturanNilaiController (dijaga NilaiTest). */
    public static function hitungAkhir(?float $harian, ?float $uts, ?float $uas, int $bobotHarian, int $bobotUts, int $bobotUas): ?float
    {
        return Angka::berbobot([$harian, $uts, $uas], [$bobotHarian, $bobotUts, $bobotUas]);
    }

    public function siswaKelas()
    {
        return $this->belongsTo(SiswaKelas::class);
    }

    public function pengampuMapel()
    {
        return $this->belongsTo(PengampuMapel::class);
    }
}
