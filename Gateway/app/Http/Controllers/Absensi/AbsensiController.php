<?php

namespace App\Http\Controllers\Absensi;

use App\Http\Controllers\Controller;
use App\Models\PinWindow;
use App\Services\Layanan;
use Bersama\Tolak;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Absensi dari TERMINAL (auth.terminal, bukan user login) dan PIN untuk pegawai yang lupa kartu.
 * scan/absenPin sengaja tak diaudit: ratusan kali tiap pagi, dan catatan absensinya sudah jadi jejak.
 */
class AbsensiController extends Controller
{
    /** Awalan UID kartu => service pemiliknya. */
    private const KARTU = ['SIS-' => 'siswa', 'GUR-' => 'guru', 'KAR-' => 'karyawan'];

    private const KUNCI_ID = ['siswa' => 'idSiswa', 'guru' => 'idGuru', 'karyawan' => 'idKaryawan'];

    private const DURASI_PIN_MENIT = 10;

    public function scan(Request $request): Response
    {
        $uid = $request->input('kartu_uid');
        $uid = is_string($uid) ? trim($uid) : '';
        if ($uid === '') {
            throw new Tolak('UID kartu wajib diisi.', 422);
        }
        $tipe  = self::KARTU[strtoupper(substr($uid, 0, 4))] ?? null;
        $orang = ($tipe ? Layanan::dari($tipe)->data('lookup-kartu', ['uid' => $uid]) : null) ?? throw new Tolak('Kartu tidak dikenali.', 404);
        if ($orang['kartuStatus'] !== 'aktif') {
            throw new Tolak("Kartu tidak aktif ({$orang['kartuStatus']}).", 403, ['kartuStatus' => $orang['kartuStatus']]);
        }

        return $this->catat($request, $tipe, $orang, ['metode' => 'scan']);
    }

    /** NIP + PIN di terminal, hanya selama admin membuka jendelanya. */
    public function absenPin(Request $request): Response
    {
        $tipe = $request->input('subjek_tipe');
        [$nip, $pin] = array_map(fn ($k) => is_scalar($request->input($k)) ? trim((string) $request->input($k)) : '', ['nip', 'pin']);
        if (!in_array($tipe, ['guru', 'karyawan'], true) || $nip === '' || $pin === '') {
            throw new Tolak('Jenis pegawai (guru/karyawan), NIP, dan PIN wajib diisi.', 422);
        }
        $r = Layanan::dari($tipe)->kirim('POST', 'pin/verify', ['nip' => $nip, 'pin' => $pin]);
        if ($r->getStatusCode() !== 200) {
            throw new Tolak(Layanan::isi($r)['resMsg'] ?? 'Verifikasi PIN gagal.', $r->getStatusCode());
        }
        $orang   = Layanan::isi($r)['data'];
        $jendela = PinWindow::aktif()->untuk($tipe, $orang[self::KUNCI_ID[$tipe]])->latest('berlaku_sampai')->first();
        // Sekali pakai: dua ketukan bersamaan sama-sama melihat jendela terbuka, tapi hanya satu UPDATE yang kena.
        if (!$jendela || !PinWindow::aktif()->whereKey($jendela->id)->update(['terpakai_at' => now()])) {
            throw new Tolak('Tidak ada jendela PIN aktif. Minta admin membuka jendela.', 403);
        }
        $catatan = null;
        try {
            return $catatan = $this->catat($request, $tipe, $orang, ['metode' => 'pin', 'pin_window_id' => $jendela->id]);
        } finally {
            // Absensinya tak tercatat: jendelanya dibuka lagi, pegawai tak perlu menghadap admin dua kali.
            if (!$catatan?->isSuccessful()) {
                PinWindow::whereKey($jendela->id)->update(['terpakai_at' => null]);
            }
        }
    }

    /** Terminal tak punya sesi user maupun cache nama, jadi nama pemilik kartu/PIN ikut dikirim. */
    private function catat(Request $request, string $tipe, array $orang, array $isi): Response
    {
        $id = $orang[self::KUNCI_ID[$tipe]];
        $r  = Layanan::dari('akademik')->kirim('POST', $tipe === 'siswa' ? 'absensi/scan-siswa' : 'absensi/scan-pegawai', $isi + [
            'terminal_id' => $request->attributes->get('terminal')?->id,
        ] + ($tipe === 'siswa' ? ['siswa_id' => $id] : ['subjek_tipe' => $tipe, 'subjek_id' => $id]));
        $balas = Layanan::isi($r);

        return is_array($balas['data'] ?? null)
            ? $this->response($balas['resMsg'], $balas['resCode'], ['nama' => $orang['namaLengkap'], 'namaLengkap' => $orang['namaLengkap']] + $balas['data'])
            : $r;
    }

    /** Pegawai mengatur PIN-nya sendiri; PIN-nya tak ikut dicatat. */
    public function aturPin(Request $request): Response
    {
        $tipe  = $request->user()->role === 'Guru' ? 'guru' : 'karyawan';
        $kunci = self::KUNCI_ID[$tipe];
        $saya  = Layanan::dari($tipe)->data('lookup', ['email' => $request->user()->email]) ?? throw new Tolak('Profil pegawai tidak ditemukan untuk akun ini.', 404);

        return $this->bilaBerhasil(
            Layanan::dari($tipe)->kirim('POST', 'pin/set', [$kunci => $saya[$kunci], 'pin' => $request->input('pin')]),
            fn () => $this->audit('updated', 'pin', $saya[$kunci], ['subjekTipe' => $tipe, 'olehSendiri' => 'true']),
        );
    }

    /** Admin membuka jalur absensi TANPA kartu untuk seorang pegawai. */
    public function bukaPinWindow(Request $request): Response
    {
        $tipe = $request->input('subjek_tipe');
        if (!in_array($tipe, ['guru', 'karyawan'], true)) {
            throw new Tolak('Jenis pegawai (guru/karyawan) dan pegawainya wajib dipilih.', 422);
        }
        // integer ditolak di sini, bukan di-cast: (int) dari array APA PUN = 1, yaitu pegawai #1.
        $request->validate(['subjek_id' => 'required|integer|min:1', 'durasi_menit' => 'nullable|integer|min:1|max:60']);
        $id = (int) $request->input('subjek_id');
        Layanan::dari($tipe)->data('', [self::KUNCI_ID[$tipe] => $id]) ?? throw new Tolak('Pegawai tidak ditemukan.', 404);

        $durasi  = (int) ($request->input('durasi_menit') ?: $this->durasiPin());
        $jendela = PinWindow::create([
            'subjek_tipe'    => $tipe,
            'subjek_id'      => $id,
            'dibuka_oleh'    => $request->user()->id,
            'dibuka_at'      => now(),
            'berlaku_sampai' => now()->addMinutes($durasi),
        ]);
        $sampai = $jendela->berlaku_sampai->toDateTimeString();
        $this->audit('created', 'pin_window', $jendela->id, ['subjekTipe' => $tipe, 'subjekId' => (string) $id, 'durasiMenit' => (string) $durasi, 'berlakuSampai' => $sampai]);

        return $this->response('Jendela PIN dibuka.', 201, ['idPinWindow' => $jendela->id, 'subjekTipe' => $tipe, 'subjekId' => $id, 'berlakuSampai' => $sampai, 'durasiMenit' => $durasi]);
    }

    /** Dari pengaturan absensi yang berlaku hari ini; AkademikService mati tak boleh menghalangi admin. */
    private function durasiPin(): int
    {
        try {
            $durasi = Layanan::dari('akademik')->data('pengaturan-absensi/efektif')['pengaturan']['durasiPinWindowMenit'] ?? null;
        } catch (\Throwable) {
            $durasi = null;
        }

        return max(1, min(60, (int) $durasi ?: self::DURASI_PIN_MENIT));
    }
}
