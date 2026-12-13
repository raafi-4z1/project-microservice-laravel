<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PeriodeKhusus extends Model
{
    use SoftDeletes;

    protected $table = 'periode_khusus';

    protected $fillable = ['nama', 'tahun_ajaran', 'semester', 'jenis', 'berlaku_dari', 'berlaku_sampai', 'kbm_normal', 'keterangan'];

    protected $casts = ['semester' => 'integer', 'berlaku_dari' => 'date', 'berlaku_sampai' => 'date', 'kbm_normal' => 'boolean'];

    /** Periode yang berlaku pada tanggal itu. Bertumpuk (libur sehari di tengah Ramadan) -> rentang TERPENDEK menang. */
    public static function untukTanggal(string $tanggal): ?self
    {
        return static::where('berlaku_dari', '<=', $tanggal)
            ->where('berlaku_sampai', '>=', $tanggal)
            ->orderByRaw('DATEDIFF(berlaku_sampai, berlaku_dari)')
            ->orderByDesc('id')
            ->first();
    }

    /** Ringkasan untuk respons lain yang menyebut periode ini. */
    public function ringkas(): array
    {
        return [
            'idPeriode' => $this->id, 'nama' => $this->nama, 'jenis' => $this->jenis,
            'berlakuDari' => $this->berlaku_dari->toDateString(), 'berlakuSampai' => $this->berlaku_sampai->toDateString(),
        ];
    }
}
