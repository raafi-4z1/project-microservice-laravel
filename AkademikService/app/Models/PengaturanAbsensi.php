<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ambang absensi per semester: periode_id null = bawaan semester, terisi = menimpa selama periode itu
 * (mis. Ramadan). Keunikannya dijaga controller: unique MySQL menganggap NULL saling berbeda.
 */
class PengaturanAbsensi extends Model
{
    protected $table = 'pengaturan_absensi';

    /** Kolom => nilai bawaan sistem bila semester itu belum diatur. */
    public const BAWAAN = [
        'jam_masuk_sekolah'       => '07:00:00',
        'batas_terlambat_siswa'   => '07:20:00',
        'jam_masuk_pegawai'       => '07:00:00',
        'batas_terlambat_pegawai' => '07:20:00',
        'durasi_pin_window_menit' => 10,
    ];

    protected $fillable = [
        'tahun_ajaran', 'semester', 'periode_id', 'jam_masuk_sekolah', 'batas_terlambat_siswa',
        'jam_masuk_pegawai', 'batas_terlambat_pegawai', 'durasi_pin_window_menit',
    ];

    protected $casts = ['semester' => 'integer', 'periode_id' => 'integer', 'durasi_pin_window_menit' => 'integer'];

    public function periode()
    {
        return $this->belongsTo(PeriodeKhusus::class, 'periode_id');
    }

    /** Baris milik periode itu bila ada, kalau tidak bawaan semesternya. */
    public static function efektif(string $tahunAjaran, $semester, ?int $periodeId): ?self
    {
        return static::where('tahun_ajaran', $tahunAjaran)->where('semester', $semester)
            ->where(fn ($q) => $q->whereNull('periode_id')->when($periodeId, fn ($q) => $q->orWhere('periode_id', $periodeId)))
            ->orderByDesc('periode_id')   // NULL terakhir
            ->first();
    }
}
