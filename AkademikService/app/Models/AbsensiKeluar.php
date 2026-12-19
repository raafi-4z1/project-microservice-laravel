<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Izin keluar (pulang awal, lomba, ...). Soft delete = izin yang dibatalkan. */
class AbsensiKeluar extends Model
{
    use SoftDeletes;

    protected $table = 'absensi_keluar';

    protected $fillable = [
        'siswa_id', 'tanggal', 'jam_keluar', 'jenis',
        'keterangan', 'disetujui_oleh', 'terminal_id',
    ];

    protected $casts = [
        'tanggal'    => 'date',
        'jam_keluar' => 'datetime',
    ];
}
