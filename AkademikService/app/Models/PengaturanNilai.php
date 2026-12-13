<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PengaturanNilai extends Model
{
    protected $table = 'pengaturan_nilai';

    protected $fillable = ['tahun_ajaran', 'semester', 'bobot_harian', 'bobot_uts', 'bobot_uas'];

    protected $casts = ['semester' => 'integer', 'bobot_harian' => 'integer', 'bobot_uts' => 'integer', 'bobot_uas' => 'integer'];

    /** @return array{int,int,int} bobot [harian, uts, uas] semester itu; belum diatur = 40/30/30 */
    public static function bobot(string $tahunAjaran, $semester): array
    {
        $p = static::where('tahun_ajaran', $tahunAjaran)->where('semester', $semester)->first();

        return $p ? [$p->bobot_harian, $p->bobot_uts, $p->bobot_uas] : [40, 30, 30];
    }
}
