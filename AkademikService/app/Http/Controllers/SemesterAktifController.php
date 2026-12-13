<?php

namespace App\Http\Controllers;

use App\Models\SemesterAktif;
use Bersama\Kunci;
use Bersama\Tolak;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SemesterAktifController extends Controller
{
    public function getAktif()
    {
        return $this->response('Semester aktif.', 200, $this->baris(
            SemesterAktif::aktif() ?? throw new Tolak('Belum ada semester aktif yang ditetapkan.', 404)
        ));
    }

    // Menutup semester lain. Semester yang sudah pernah ada DIHIDUPKAN LAGI (200), yang baru -> 201.
    public function setAktif(Request $request)
    {
        $pesan = 'Tanggal selesai harus setelah tanggal mulai.';
        $d = $request->validate($this->wajibPeriode() + [
            'tanggal_mulai'   => 'required|date',
            'tanggal_selesai' => ['nullable', 'date', 'after:tanggal_mulai'],
        ], self::PESAN_PERIODE + ['tanggal_selesai.after' => $pesan]);

        return Kunci::pegang('semester', function () use ($d, $pesan) {
            // (string): kolomnya enum('1','2') — dibandingkan dengan integer, MySQL memakai NOMOR URUT enum.
            $semester = SemesterAktif::firstOrNew(['tahun_ajaran' => $d['tahun_ajaran'], 'semester' => (string) $d['semester']]);
            // tanggal_selesai tidak dikirim (tombol "Aktifkan" di riwayat app) = pertahankan; null = kosongkan.
            if (!array_key_exists('tanggal_selesai', $d) && $semester->tanggal_selesai?->lte(Carbon::parse($d['tanggal_mulai']))) {
                throw new Tolak($pesan, 422, ['tanggal_selesai' => [$pesan]]);
            }
            SemesterAktif::where('is_aktif', true)->update(['is_aktif' => false]);
            $semester->fill(array_diff_key($d, ['semester' => 0]) + ['is_aktif' => true])->save();
            // Baris yang tadinya sudah aktif tak dianggap berubah oleh Eloquent, padahal baru saja dimatikan di atas.
            SemesterAktif::whereKey($semester->id)->update(['is_aktif' => true]);

            return $this->response(
                "Semester {$d['semester']} tahun ajaran {$d['tahun_ajaran']} ditetapkan sebagai aktif.",
                $semester->wasRecentlyCreated ? 201 : 200,
                $this->baris($semester->fresh())
            );
        });
    }

    public function getRiwayat()
    {
        return $this->response('Riwayat semester.', 200, SemesterAktif::orderByDesc('tanggal_mulai')->orderByDesc('id')->get()->map($this->baris(...)));
    }

    protected function baris(mixed $r): array
    {
        $d = $r->toArray();

        return [
            'idSemesterAktif' => $d['id'],
            'tahunAjaran'     => $d['tahun_ajaran'],
            'semester'        => $d['semester'],
            'tanggalMulai'    => $d['tanggal_mulai'],
            'tanggalSelesai'  => $d['tanggal_selesai'],
            'isAktif'         => $d['is_aktif'],
        ];
    }
}
