<?php

namespace App\Http\Controllers\Master;

use App\Models\User;
use Bersama\Tolak;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SiswaController extends OrangController
{
    protected const LAYANAN       = 'siswa';
    protected const SUMBER        = 'siswa';
    protected const ID            = 'idSiswa';
    protected const ROLE          = 'Siswa';
    protected const PUBLIK        = ['idSiswa', 'namaLengkap', 'jenisKelamin', 'status', 'foto'];
    protected const MILIK_SENDIRI = [];
    protected const CATAT_BUAT    = ['namaLengkap', 'email', 'nisn'];
    protected const CATAT_UBAH    = ['namaLengkap', 'status', 'statusDate', 'alamat'];

    /** Guru ikut: perlu menghubungi orang tua. */
    protected function bolehPribadi(User $u): bool
    {
        return $u->bolehLihatPiiSiswa();
    }

    /** GET /siswa/saya — profil diri sendiri; idSiswa dari email token, bukan dari input klien. */
    public function saya(Request $request): Response
    {
        $saya = $this->layanan()->data('lookup', ['email' => $request->user()->email])
            ?? throw new Tolak('Profil siswa tidak ditemukan untuk akun ini.', 404);

        return $this->layanan()->kirim('GET', '', ['idSiswa' => $saya['idSiswa']]);
    }
}
