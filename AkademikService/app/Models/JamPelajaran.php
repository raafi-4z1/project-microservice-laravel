<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Slot (`ke`) -> jam dinding. Boleh berbeda per periode khusus (Ramadan) dan per hari (Jumat).
 *
 *  - Periode yang punya set jam sendiri MENGGANTIKAN set normal: slot yang tidak ia definisikan
 *    berarti ditiadakan. Periode tanpa set jam memakai set normal.
 *  - Dalam satu set, baris ber-`hari` menang atas baris `hari` null.
 *
 * (periode_id, hari, ke) unik di antara baris yang belum dihapus, dijaga controller: unique MySQL
 * menganggap NULL saling berbeda.
 *
 * Soft delete: jadwal yang sudah dihapus (riwayat) masih menunjuk barisnya.
 */
class JamPelajaran extends Model
{
    use SoftDeletes;

    protected $table = 'jam_pelajaran';

    protected $fillable = ['periode_id', 'hari', 'ke', 'jam_mulai', 'jam_selesai'];

    protected $casts = ['periode_id' => 'integer', 'ke' => 'integer'];

    /** Set jam yang berlaku pada periode itu: [ke][hari | ''] => baris. Cukup satu kali per request. */
    public static function peta(?int $periodeId): array
    {
        $set = $periodeId === null ? null : static::where('periode_id', $periodeId)->orderBy('ke')->get();
        $set = $set?->isNotEmpty() ? $set : static::whereNull('periode_id')->orderBy('ke')->get();
        $peta = [];
        foreach ($set as $jam) {
            $peta[$jam->ke][$jam->hari ?? ''] = $jam;
        }

        return $peta;
    }

    /** Baris yang berlaku untuk slot itu pada hari itu; null = slotnya tidak ada. */
    public static function slot(array $peta, string $hari, ?int $ke): ?self
    {
        return $peta[$ke][$hari] ?? $peta[$ke][''] ?? null;
    }
}
