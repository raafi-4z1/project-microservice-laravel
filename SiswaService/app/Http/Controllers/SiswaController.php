<?php

namespace App\Http\Controllers;

use App\Models\Siswa;
use Bersama\KontrolerOrang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiswaController extends KontrolerOrang
{
    protected const MODEL        = Siswa::class;
    protected const SEBUTAN      = 'Siswa';
    protected const ID           = 'idSiswa';
    protected const PESAN_DAFTAR = 'List Data Siswa.';
    protected const DAFTAR       = ['id', 'nama_lengkap', 'nisn', 'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir', 'tanggal_masuk', 'status'];
    protected const CARI         = ['nama_lengkap'];
    protected const CARI_PRIBADI = 'nisn';
    protected const AWALAN_KARTU = 'SIS-';
    protected const FOTO_MIMES   = 'jpeg,png,jpg';
    protected const SAAT_PULIH   = ['status' => 'Aktif', 'status_date' => null];   // kembali bersekolah = aktif, seperti siswa baru

    protected const ISIAN = [
        'nisn'          => 'required|digits_between:1,16|unik',
        'namaLengkap'   => 'required|string|max:75',
        'telephone'     => 'required|digits_between:1,15',
        'jenisKelamin'  => 'required|in:Laki-Laki,Perempuan',
        'tempatLahir'   => 'required|string|max:75',
        'tanggalLahir'  => 'required|date_format:Y-m-d',
        'agama'         => 'nullable|in:Islam,Budha,Kristen Protestan,Katolik,Hindu',   // = enum di migrasi
        'tanggalMasuk'  => 'required|date_format:Y-m-d',
        'alamat'        => 'required|string|max:1000',
        'namaAyah'      => 'nullable|string|max:75',
        'namaIbu'       => 'required|string|max:75',
        'pekerjaanAyah' => 'nullable|string|max:75',
        'pekerjaanIbu'  => 'nullable|string|max:75',
        'noTelpAyah'    => 'nullable|digits_between:1,15',
        'noTelpIbu'     => 'nullable|digits_between:1,15',
        'namaWali'      => 'nullable|string|max:75',
        'hubunganWali'  => 'nullable|string|max:75',
        'noTelpWali'    => 'nullable|digits_between:1,15',
    ];

    protected const ISIAN_UBAH = [
        'status'     => 'in:Aktif,Lulus,Berhenti,Pindah',
        'statusDate' => 'date_format:Y-m-d',
    ];

    /** Nama sekumpulan siswa untuk melengkapi respons akademik/absensi; `status` untuk menyaring yang non-aktif. */
    public function byIds(Request $request): JsonResponse
    {
        $request->validate(['ids' => 'required|array|min:1|max:1000', 'ids.*' => 'integer|min:1'], ['ids.max' => 'Maksimal 1000 id per permintaan.']);

        return $this->response('Nama siswa (batch).', 200, Siswa::toBase()->whereIn('id', $request->ids)->whereNull('deleted_at')
            ->get(['id as idSiswa', 'nama_lengkap as namaLengkap', 'nisn', 'status']));
    }
}
