<?php

namespace App\Http\Controllers;

use App\Models\Acara;
use App\Models\PeriodeKhusus;
use Bersama\Tolak;
use Illuminate\Http\Request;

/** Agenda sekolah di kalender. TERPISAH dari periode khusus: acara tidak mengubah aturan KBM. */
class AcaraController extends Controller
{
    /**
     * Periode yang TIDAK boleh ditimpa acara. Hanya `ujian`: Ramadan berlangsung sebulan dan justru
     * penuh agenda; `libur` wajar berbarengan dengan acara (libur kemerdekaan + upacara).
     */
    private const PERIODE_DILINDUNGI = ['ujian'];

    public function index(Request $request)
    {
        $d = $request->validate([
            'dari'     => 'required|date_format:Y-m-d',
            'sampai'   => ['required', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'kategori' => 'sometimes|in:' . implode(',', Acara::KATEGORI),
        ], ['sampai.after_or_equal' => 'Parameter sampai harus >= dari.']);
        $q = Acara::bersinggungan($d['dari'], $d['sampai'])->orderBy('tanggal_mulai')->orderBy('jam_mulai')->orderBy('id');
        if (isset($d['kategori'])) {
            $q->where('kategori', $d['kategori']);
        }

        return $this->response('Daftar acara.', 200, $q->get()->map($this->baris(...)));
    }

    public function store(Request $request)
    {
        return $this->response('Acara berhasil dibuat.', 201, $this->baris($this->simpan($request, new Acara(['seharian' => true]), 'required')));
    }

    public function update(Request $request, $id)
    {
        return $this->response('Acara berhasil diperbarui.', 200, $this->baris($this->simpan($request, $this->milik($id), 'sometimes')->fresh()));
    }

    public function destroy($id)
    {
        $this->milik($id)->delete();

        return $this->response("Acara dengan id:{$id} berhasil dihapus.", 202, ['idAcara' => (int) $id]);
    }

    private function milik($id): Acara
    {
        return $this->cari(Acara::class, $id, "Acara dengan id:{$id} tidak ditemukan.");
    }

    private function simpan(Request $request, Acara $acara, string $wajib): Acara
    {
        $acara->fill($request->validate([
            'judul'           => "{$wajib}|string|max:150",
            'kategori'        => "{$wajib}|in:" . implode(',', Acara::KATEGORI),
            'tanggal_mulai'   => "{$wajib}|date_format:Y-m-d",
            'tanggal_selesai' => "{$wajib}|date_format:Y-m-d",
            'seharian'        => 'sometimes|boolean',
            'jam_mulai'       => 'nullable|date_format:H:i',
            'jam_selesai'     => 'nullable|date_format:H:i',
            'lokasi'          => 'nullable|string|max:100',
            'keterangan'      => 'nullable|string|max:255',
        ], ['kategori.in' => 'kategori harus salah satu: ' . implode(', ', Acara::KATEGORI) . '.']));

        // Diperiksa pada hasil GABUNGAN (yang dikirim + yang tersimpan): PATCH yang hanya mengirim
        // satu ujung tak boleh melewati ujung lainnya.
        if ($acara->tanggal_selesai->lt($acara->tanggal_mulai)) {
            $this->tolakField('tanggal_selesai', 'tanggal_selesai harus >= tanggal_mulai.');
        }
        if ($acara->seharian) {
            $acara->fill(['jam_mulai' => null, 'jam_selesai' => null]);   // jangan sisakan jam lama
        } elseif (!$acara->jam_mulai || !$acara->jam_selesai) {
            throw new Tolak('jam_mulai dan jam_selesai wajib diisi bila seharian = false.');
        } elseif (substr($acara->jam_selesai, 0, 5) <= substr($acara->jam_mulai, 0, 5)) {
            $this->tolakField('jam_selesai', 'jam_selesai harus setelah jam_mulai.');
        }
        $this->pastikanTakBentrok($acara);
        $acara->save();

        return $acara;
    }

    private function tolakField(string $field, string $pesan): never
    {
        throw new Tolak($pesan, 422, [$field => [$pesan]]);
    }

    private function pastikanTakBentrok(Acara $a): void
    {
        $bentrok = PeriodeKhusus::whereIn('jenis', self::PERIODE_DILINDUNGI)
            ->where('berlaku_dari', '<=', $a->tanggal_selesai->toDateString())
            ->where('berlaku_sampai', '>=', $a->tanggal_mulai->toDateString())
            ->orderBy('berlaku_dari')->get()->map->ringkas();
        if ($p = $bentrok->first()) {
            throw new Tolak("Acara bentrok dengan {$p['nama']} ({$p['berlakuDari']} s/d {$p['berlakuSampai']}). Pilih tanggal lain.", 422, ['bentrok' => $bentrok]);
        }
    }

    protected function baris(mixed $a): array
    {
        return [
            'idAcara'        => $a->id,
            'judul'          => $a->judul,
            'kategori'       => $a->kategori,
            'tanggalMulai'   => $a->tanggal_mulai->toDateString(),
            'tanggalSelesai' => $a->tanggal_selesai->toDateString(),
            'seharian'       => $a->seharian,
            'jamMulai'       => $a->jam_mulai ? substr($a->jam_mulai, 0, 5) : null,
            'jamSelesai'     => $a->jam_selesai ? substr($a->jam_selesai, 0, 5) : null,
            'lokasi'         => $a->lokasi,
            'keterangan'     => $a->keterangan,
        ];
    }
}
