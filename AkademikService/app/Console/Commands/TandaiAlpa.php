<?php

namespace App\Console\Commands;

use App\Models\AbsensiHarian;
use App\Models\PeriodeKhusus;
use App\Models\SemesterAktif;
use App\Models\SiswaKelas;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Tandai siswa tanpa catatan absensi harian sebagai `alpa`; dijadwalkan tiap sore sesudah jam pulang.
 * Akhir pekan & periode `libur` dilewati. Catatan yang sudah ada tak pernah disentuh, jadi aman diulang.
 */
class TandaiAlpa extends Command
{
    protected $signature = 'absensi:tandai-alpa
        {--tanggal= : Tanggal YYYY-MM-DD (default: hari ini WIB)}
        {--dry-run : Tampilkan saja, jangan simpan}';

    protected $description = 'Tandai siswa tanpa catatan absensi sebagai alpa (metode=turunan)';

    public function handle(): int
    {
        try {
            $hari = Carbon::parse($this->option('tanggal') ?: 'now');
        } catch (\Exception) {
            $this->error("Tanggal tidak valid: {$this->option('tanggal')}");

            return self::FAILURE;
        }
        $tanggal = $hari->toDateString();
        $periode = PeriodeKhusus::untukTanggal($tanggal);
        if ($hari->isWeekend() || $periode?->jenis === 'libur') {
            $this->info("{$tanggal}: " . ($hari->isWeekend() ? 'akhir pekan' : "libur ({$periode->nama})") . ' — dilewati.');

            return self::SUCCESS;
        }
        if (!$semester = SemesterAktif::aktif()) {
            $this->error('Belum ada semester aktif yang ditetapkan.');

            return self::FAILURE;
        }

        $terdaftar = SiswaKelas::where(['tahun_ajaran' => $semester->tahun_ajaran, 'semester' => $semester->semester])->pluck('siswa_id');
        $belum     = $terdaftar->diff(AbsensiHarian::where('tanggal', $tanggal)->pluck('siswa_id'))->values();
        $this->info("{$tanggal} (" . ($periode ? "{$periode->nama} [{$periode->jenis}]" : 'normal') . "): terdaftar {$terdaftar->count()}, akan alpa {$belum->count()}");
        if ($this->option('dry-run')) {
            $this->comment('dry-run — tidak ada yang disimpan.');

            return self::SUCCESS;
        }

        // insertOrIgnore: siswa yang scan di sela-sela ini tetap memegang catatannya sendiri.
        foreach ($belum->chunk(500) as $potong) {
            AbsensiHarian::insertOrIgnore($potong->map(fn ($id) => [
                'siswa_id' => $id, 'tanggal' => $tanggal, 'tahun_ajaran' => $semester->tahun_ajaran, 'semester' => $semester->semester,
                'status' => 'alpa', 'metode' => 'turunan', 'keterangan' => 'Ditandai otomatis (tidak ada catatan absensi)',
                'created_at' => now(), 'updated_at' => now(),
            ])->all());
        }
        $this->info("Selesai — {$belum->count()} siswa ditandai alpa.");

        return self::SUCCESS;
    }
}
