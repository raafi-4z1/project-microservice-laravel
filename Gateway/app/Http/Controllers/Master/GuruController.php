<?php

namespace App\Http\Controllers\Master;

class GuruController extends OrangController
{
    protected const LAYANAN    = 'guru';
    protected const SUMBER     = 'guru';
    protected const ID         = 'idGuru';
    protected const ROLE       = 'Guru';
    protected const PUBLIK     = ['idGuru', 'namaLengkap', 'nip', 'jabatan', 'statusKepegawaian', 'pendidikanTerakhir', 'foto'];
    protected const CATAT_BUAT = ['namaLengkap', 'email', 'nip', 'jabatan'];
    protected const CATAT_UBAH = ['namaLengkap', 'jabatan', 'alamat'];
}
