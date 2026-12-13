<?php

namespace App\Http\Controllers;

use App\Models\Guru;
use Bersama\KontrolerOrang;

class GuruController extends KontrolerOrang
{
    protected const MODEL        = Guru::class;
    protected const SEBUTAN      = 'Guru';
    protected const ID           = 'idGuru';
    protected const PESAN_DAFTAR = 'List Data Guru.';
    protected const DAFTAR       = ['id', 'nama_lengkap', 'nip', 'email', 'jabatan', 'status_kepegawaian'];
    protected const CARI         = ['nama_lengkap', 'nip', 'jabatan'];
    protected const AWALAN_KARTU = 'GUR-';
    protected const PETA         = ['nomor_sk_pengangkatan' => 'nomorSKPengangkatan'];

    protected const ISIAN = [
        'nik'                 => 'required|digits_between:1,16|unik',
        'nip'                 => 'required|digits_between:1,20|unik',   // NIP PNS 18 digit
        'namaLengkap'         => 'required|string|max:75',
        'telephone'           => 'required|digits_between:1,15',
        'jenisKelamin'        => 'required|in:Laki-Laki,Perempuan',
        'tempatLahir'         => 'required|string|max:75',
        'tanggalLahir'        => 'required|date_format:Y-m-d',
        'agama'               => 'nullable|in:Islam,Budha,Kristen Protestan,Katolik,Hindu',   // = enum di migrasi
        'statusPernikahan'    => 'nullable|in:Menikah,Lajang,Single',
        'alamat'              => 'required|string|max:1000',
        'statusKepegawaian'   => 'required|string|max:35',
        'nomorSKPengangkatan' => 'nullable|digits_between:1,50',
        'tanggalMasuk'        => 'required|date_format:Y-m-d',
        'jabatan'             => 'required|string|max:25',
        'nomorSertifikasi'    => 'nullable|digits_between:1,35',
        'pendidikanTerakhir'  => 'required|string|max:50',
        'jurusan'             => 'required|string|max:75',
        'universitas'         => 'required|string|max:100',
        'tahunLulus'          => 'required|max:7|regex:/^.+$/u',
        'pelatihan'           => 'nullable|string|max:75',
    ];
}
