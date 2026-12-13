<?php

namespace App\Traits;

use App\Models\PengampuMapel;
use App\Models\SemesterAktif;
use App\Models\WaliKelas;
use Bersama\Tolak;
use Illuminate\Http\Request;

/**
 * Otorisasi baca untuk role Guru. Gateway HANYA mengirim X-Guru-Id bila yang login seorang Guru;
 * header kosong = admin/karyawan/internal -> tidak dibatasi.
 *
 * Data SEKELAS untuk semua mapel (raport, ranking, daftar nilai, rekap harian) hanya untuk WALI
 * kelas itu; pengampu cukup melihat mapelnya sendiri. Absensi per pelajaran tidak lewat sini.
 */
trait OtorisasiGuru
{
    protected function guruId(Request $request): ?int
    {
        return (int) $request->header('X-Guru-Id') ?: null;
    }

    /** @return array{?string,?string} [tahun_ajaran, semester] dari query, kalau tidak lengkap: semester aktif */
    protected function periode(Request $request): array
    {
        if ($request->filled('tahun_ajaran') && $request->filled('semester')) {
            return [$request->input('tahun_ajaran'), (string) $request->input('semester')];
        }
        $aktif = SemesterAktif::aktif();

        return [$aktif?->tahun_ajaran, $aktif?->semester];
    }

    protected function pastikanWali(Request $request, int $kelasId): void
    {
        if (!$guruId = $this->guruId($request)) {
            return;
        }
        [$ta, $sem] = $this->periode($request);
        if ($ta === null) {
            throw new Tolak('Belum ada semester aktif untuk memverifikasi akses guru.');
        }
        if (!WaliKelas::where(['guru_id' => $guruId, 'kelas_id' => $kelasId, 'tahun_ajaran' => $ta, 'semester' => $sem])->exists()) {
            throw new Tolak('Data sekelas hanya dapat dibuka oleh wali kelas. Untuk mata pelajaran yang Anda ampu, buka nilainya lewat mata pelajaran tersebut.', 403);
        }
        // Yang dibaca harus semester yang barusan diotorisasi: tanpa ini wali semester ini bisa
        // membuka nilai kelasnya dari semester saat ia BUKAN walinya, cukup dengan tak mengirim filter.
        $request->merge(['tahun_ajaran' => $ta, 'semester' => $sem]);
    }

    protected function pastikanPengampu(Request $request, $pengampuId): void
    {
        if (!$guruId = $this->guruId($request)) {
            return;
        }
        $pengampu = PengampuMapel::find($pengampuId) ?? throw new Tolak("Pengampu id:{$pengampuId} tidak ditemukan.", 404);
        if ((int) $pengampu->guru_id !== $guruId) {
            throw new Tolak('Anda bukan pengampu mata pelajaran ini.', 403);
        }
    }
}
