<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JadwalPelajaran extends Model
{
    use SoftDeletes;

    protected $table = 'jadwal_pelajaran';

    protected $fillable = ['pengampu_mapel_id', 'hari', 'jam_mulai_id', 'jam_selesai_id', 'ruangan', 'catatan'];

    public function pengampuMapel()
    {
        return $this->belongsTo(PengampuMapel::class);
    }

    // withTrashed: jadwal yang sudah dihapus (riwayat) boleh menunjuk jam yang kemudian ikut dihapus.
    // Jadwal aktif tak pernah begitu: jam yang dipakai jadwal aktif tidak bisa dihapus.
    public function jamMulai()
    {
        return $this->belongsTo(JamPelajaran::class, 'jam_mulai_id')->withTrashed();
    }

    public function jamSelesai()
    {
        return $this->belongsTo(JamPelajaran::class, 'jam_selesai_id')->withTrashed();
    }

    /**
     * Apakah pemilik ($kolom = kelas_id | guru_id) sudah punya jadwal lain yang beririsan dengan
     * ke-$mulai s.d. ke-$selesai pada hari & semester penugasan $p? Kedua ujungnya INKLUSIF:
     * ke-1 s.d. ke-1 = satu jam pelajaran.
     */
    public static function bentrok(string $kolom, int|string $pemilik, PengampuMapel $p, string $hari, int $mulai, int $selesai, ?int $kecuali = null): bool
    {
        return static::query()
            ->join('pengampu_mapels as pm', 'pengampu_mapel_id', '=', 'pm.id')
            ->join('jam_pelajaran as jm', 'jam_mulai_id', '=', 'jm.id')
            ->join('jam_pelajaran as js', 'jam_selesai_id', '=', 'js.id')
            ->whereNull('pm.deleted_at')
            ->where(["pm.{$kolom}" => $pemilik, 'pm.tahun_ajaran' => $p->tahun_ajaran, 'pm.semester' => $p->semester, 'jadwal_pelajaran.hari' => $hari])
            ->where('jm.ke', '<=', $selesai)
            ->where('js.ke', '>=', $mulai)
            ->when($kecuali, fn ($q) => $q->where('jadwal_pelajaran.id', '!=', $kecuali))
            ->exists();
    }
}
