<?php

namespace App\Http\Controllers;

use App\Models\JadwalPelajaran;
use App\Models\JamPelajaran;
use App\Models\PeriodeKhusus;
use Bersama\Kunci;
use Bersama\Tolak;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Jam pelajaran = slot (`ke`) -> jam dinding; lihat JamPelajaran untuk aturan periode & hari. */
class JamPelajaranController extends Controller
{
    private const ATURAN_HARI = 'nullable|in:Senin,Selasa,Rabu,Kamis,Jumat,Sabtu';

    /** ?tanggal= [&hari=] -> set yang EFEKTIF hari itu; ?periode_id= / ?hari= -> saringan mentah. */
    public function index(Request $request)
    {
        $tanggal = $this->tanggal($request, ['hari' => 'nullable|string', 'periode_id' => 'nullable|integer']);

        if ($request->filled('tanggal')) {
            $periode = PeriodeKhusus::untukTanggal($tanggal);
            $hari    = $request->input('hari') ?? self::hari(Carbon::parse($tanggal));
            $peta    = JamPelajaran::peta($periode?->id);

            return $this->response("Jam efektif {$tanggal} ({$hari}).", 200, [
                'tanggal' => $tanggal,
                'hari'    => $hari,
                'periode' => $periode ? array_slice($periode->ringkas(), 0, 3) : null,
                'jam'     => collect(array_keys($peta))->map(fn ($ke) => JamPelajaran::slot($peta, $hari, $ke))->filter()->map($this->baris(...))->values(),
            ]);
        }

        // `periode_id` dikirim kosong = set normal saja; tidak dikirim = semua set.
        $q = JamPelajaran::orderBy('periode_id')->orderBy('ke');
        if ($request->has('periode_id')) {
            $q->where('periode_id', $request->input('periode_id'));
        }
        if ($request->filled('hari')) {
            $q->where('hari', $request->input('hari'));
        }

        return $this->response('Daftar jam pelajaran.', 200, $q->get()->map($this->baris(...)));
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'ke'          => 'required|integer|min:1|max:10',
            'jam_mulai'   => 'required|date_format:H:i',
            'jam_selesai' => ['required', 'date_format:H:i', 'after:jam_mulai'],
            'periode_id'  => 'nullable|integer|exists:periode_khusus,id,deleted_at,NULL',
            'hari'        => self::ATURAN_HARI,
        ], ['jam_selesai.after' => 'Jam selesai harus setelah jam mulai.', 'periode_id.exists' => 'Periode khusus tidak ditemukan.']);

        return Kunci::pegang('jadwal', function () use ($d) {
            $this->pastikanBelumAda($d['periode_id'] ?? null, $d['hari'] ?? null, $d['ke']);
            $r = JamPelajaran::create($d);

            return $this->response("Jam ke-{$r->ke} berhasil ditambahkan ({$this->labelSet($r->periode_id, $r->hari)}).", 201, $this->baris($r));
        });
    }

    public function update(Request $request, $id)
    {
        $this->milik($id);
        $d = $request->validate([
            'ke'          => 'sometimes|integer|min:1|max:10',
            'jam_mulai'   => 'sometimes|date_format:H:i',
            'jam_selesai' => 'sometimes|date_format:H:i',
            'hari'        => 'sometimes|' . self::ATURAN_HARI,
        ]);

        return Kunci::pegang('jadwal', function () use ($d, $id) {
            $r    = $this->milik($id);
            $baru = $d + $r->only(['ke', 'hari', 'jam_mulai', 'jam_selesai']);
            if (substr($baru['jam_selesai'], 0, 5) <= substr($baru['jam_mulai'], 0, 5)) {
                throw new Tolak('Jam selesai harus setelah jam mulai.');
            }
            if ((int) $baru['ke'] !== $r->ke || $baru['hari'] !== $r->hari) {
                $this->pastikanBelumAda($r->periode_id, $baru['hari'], $baru['ke'], $r->id);
            }
            // Jadwal menunjuk BARIS jam ini, jadi mengubah nomornya memindahkan semua jadwalnya
            // diam-diam: jam mulai bisa melewati jam selesai, atau menimpa jadwal lain.
            if ((int) $baru['ke'] !== $r->ke && $this->dipakai(JadwalPelajaran::query(), $r->id)) {
                throw new Tolak("Jam ke-{$r->ke} masih digunakan oleh jadwal, nomornya tidak bisa diubah. Pindahkan jadwalnya dulu.", 409);
            }
            if (!$d) {
                throw new Tolak('Tidak ada field yang diubah.');
            }
            $r->update($d);

            return $this->response("Jam ke-{$r->ke} berhasil diperbarui.", 200, $this->baris($r->fresh()));
        });
    }

    /** Soft delete. Hanya jadwal AKTIF yang menahan: jadwal terhapus (riwayat) tetap menemukan jamnya. */
    public function destroy($id)
    {
        return Kunci::pegang('jadwal', function () use ($id) {
            $r = $this->milik($id);
            if ($this->dipakai(JadwalPelajaran::query(), $id)) {
                throw new Tolak("Jam ke-{$r->ke} masih digunakan oleh jadwal. Hapus jadwal terkait terlebih dahulu.", 409);
            }
            $r->delete();

            return $this->response("Jam ke-{$r->ke} berhasil dihapus.", 202);
        });
    }

    private function milik($id): JamPelajaran
    {
        return $this->cari(JamPelajaran::class, $id, "Jam pelajaran dengan id:{$id} tidak ditemukan.");
    }

    private function dipakai($jadwal, $id): bool
    {
        return $jadwal->where(fn ($q) => $q->where('jam_mulai_id', $id)->orWhere('jam_selesai_id', $id))->exists();
    }

    private function pastikanBelumAda($periodeId, ?string $hari, $ke, ?int $kecuali = null): void
    {
        // where(kolom, null) = IS NULL
        if (JamPelajaran::where('ke', $ke)->where('periode_id', $periodeId)->where('hari', $hari)->when($kecuali, fn ($q) => $q->whereKeyNot($kecuali))->exists()) {
            throw new Tolak("Jam ke-{$ke} sudah terdaftar untuk {$this->labelSet($periodeId, $hari)}.", 409);
        }
    }

    private function labelSet($periodeId, ?string $hari): string
    {
        return ($periodeId === null ? 'set normal' : "periode id:{$periodeId}") . ', ' . ($hari ?? 'semua hari');
    }

    protected function baris(mixed $r): array
    {
        return ['idJam' => $r->id, 'periodeId' => $r->periode_id, 'hari' => $r->hari, 'ke' => $r->ke, 'jamMulai' => $r->jam_mulai, 'jamSelesai' => $r->jam_selesai];
    }
}
