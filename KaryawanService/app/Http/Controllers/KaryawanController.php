<?php

namespace App\Http\Controllers;

use App\Models\Karyawan;
use Bersama\KontrolerOrang;

class KaryawanController extends KontrolerOrang
{
    protected const MODEL        = Karyawan::class;
    protected const SEBUTAN      = 'Karyawan';
    protected const ID           = 'idKaryawan';
    protected const PESAN_DAFTAR = 'List Data Karyawan.';
    protected const DAFTAR       = ['id', 'nama_lengkap', 'nip', 'email', 'jabatan', 'is_admin_sekolah', 'status_kepegawaian', 'kartu_status'];
    protected const CARI         = ['nama_lengkap', 'nip', 'jabatan'];
    protected const AWALAN_KARTU = 'KAR-';
    protected const FOTO_WAJIB   = 'sometimes';

    protected const ISIAN = [
        'nip'               => 'required|string|max:20|unik',
        'namaLengkap'       => 'required|string|max:75',
        'jabatan'           => 'required|string|max:50',
        'isAdminSekolah'    => 'boolean',   // siapa yang boleh mengirimnya disaring Gateway
        'statusKepegawaian' => 'nullable|string|max:35',
        'jenisKelamin'      => 'nullable|in:Laki-Laki,Perempuan',
        'noTelp'            => 'nullable|digits_between:1,15',
        'alamat'            => 'nullable|string|max:1000',
    ];
}
