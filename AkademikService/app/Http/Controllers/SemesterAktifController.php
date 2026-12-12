<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\SemesterAktif;
use App\Traits\ApiResponser;

class SemesterAktifController extends Controller
{
    use ApiResponser;

    // Pembanding field lain (after/after_or_equal) hanya bila acuannya string: acuan berupa
    // array membuat Laravel memanggil createFromFormat/strtotime(array) -> TypeError -> 500.
    // Acuannya sendiri tetap ditolak 422 oleh aturan formatnya.
    private function bandingkan(string $acuan, string $aturan)
    {
        return \Illuminate\Validation\Rule::when(is_string(request($acuan)), $aturan);
    }


    // GET — semester yang sedang aktif
    public function getAktif()
    {
        try {
            $semester = SemesterAktif::where('is_aktif', true)->first();

            if (!$semester) {
                return $this->response("Belum ada semester aktif yang ditetapkan.", Response::HTTP_NOT_FOUND);
            }

            return $this->response("Semester aktif.", Response::HTTP_OK, $this->toApiArray($semester->toArray()));
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // POST — tetapkan semester aktif (menutup semester sebelumnya). Semester yang sudah
    // pernah ada DIHIDUPKAN LAGI (200), bukan disisipkan ulang; yang baru -> 201.
    public function setAktif(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'tahun_ajaran'   => ['required', 'regex:/^\d{4}\/\d{4}$/'],
                'semester'       => 'required|in:1,2',
                'tanggal_mulai'  => 'required|date',
                'tanggal_selesai' => ['nullable', 'date', $this->bandingkan('tanggal_mulai', 'after:tanggal_mulai')],
            ], [
                'tahun_ajaran.regex'        => 'Format tahun ajaran harus YYYY/YYYY, contoh: 2024/2025.',
                'semester.in'               => 'Semester harus 1 atau 2.',
                'tanggal_selesai.after'     => 'Tanggal selesai harus setelah tanggal mulai.',
            ]);

            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            // (string): kolomnya enum('1','2') — dibandingkan dengan integer, MySQL memakai
            // NOMOR URUT enum, bukan nilainya.
            $kunci = ['tahun_ajaran' => $request->tahun_ajaran, 'semester' => (string) $request->semester];
            $nilai = ['tanggal_mulai' => $request->tanggal_mulai, 'is_aktif' => true];

            // tanggal_selesai tidak dikirim = pertahankan yang tersimpan (tombol "Aktifkan" di
            // riwayat app tidak mengirimnya); dikirim null = dikosongkan.
            $lama = SemesterAktif::where($kunci)->first();
            if ($request->exists('tanggal_selesai')) {
                $nilai['tanggal_selesai'] = $request->tanggal_selesai;
            } elseif ($lama?->tanggal_selesai
                && !$lama->tanggal_selesai->isAfter(Carbon::parse($request->tanggal_mulai))) {
                // Tanggal selesai lama tak cocok lagi dengan tanggal mulai yang baru.
                return $this->response('Tanggal selesai harus setelah tanggal mulai.', Response::HTTP_UNPROCESSABLE_ENTITY, [
                    'tanggal_selesai' => ['Tanggal selesai harus setelah tanggal mulai.'],
                ]);
            }

            $semester = DB::transaction(function () use ($kunci, $nilai) {
                // Tutup semester lain yang masih aktif
                SemesterAktif::where('is_aktif', true)->update(['is_aktif' => false]);

                // Aman dari request kembar: indeks unik + updateOrCreate membaca ulang barisnya.
                return SemesterAktif::updateOrCreate($kunci, $nilai);
            });

            return $this->response(
                "Semester {$request->semester} tahun ajaran {$request->tahun_ajaran} ditetapkan sebagai aktif.",
                $semester->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK,
                $this->toApiArray($semester->fresh()->toArray())
            );
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // GET — semua riwayat semester yang pernah aktif
    public function getRiwayat()
    {
        try {
            $records = SemesterAktif::orderByDesc('tanggal_mulai')->get()
                ->map(fn($r) => $this->toApiArray($r->toArray()));

            return $this->response("Riwayat semester.", Response::HTTP_OK, $records);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function toApiArray(array $data): array
    {
        return [
            'idSemesterAktif' => $data['id']               ?? null,
            'tahunAjaran'     => $data['tahun_ajaran']      ?? null,
            'semester'        => $data['semester']          ?? null,
            'tanggalMulai'    => $data['tanggal_mulai']     ?? null,
            'tanggalSelesai'  => $data['tanggal_selesai']   ?? null,
            'isAktif'         => (bool) ($data['is_aktif']  ?? false),
        ];
    }
}
