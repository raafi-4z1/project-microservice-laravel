<?php

namespace App\Http\Controllers\Master;

use Illuminate\Http\Request;

class KaryawanController extends OrangController
{
    protected const LAYANAN    = 'karyawan';
    protected const SUMBER     = 'karyawan';
    protected const ID         = 'idKaryawan';
    protected const ROLE       = 'Karyawan';
    // isAdminSekolah ikut: warga sekolah perlu tahu siapa yang mengurus TU.
    protected const PUBLIK     = ['idKaryawan', 'namaLengkap', 'nip', 'jabatan', 'isAdminSekolah', 'statusKepegawaian', 'foto'];
    protected const CATAT_BUAT = ['namaLengkap', 'email', 'nip', 'jabatan'];
    protected const CATAT_UBAH = ['namaLengkap', 'jabatan', 'alamat'];

    /**
     * Penanda Administrator Sekolah hanya boleh diberikan SuperAdmin/Admin: kalau pemegangnya
     * sendiri boleh, ia bisa mencetak "admin" baru sesuka hati.
     */
    private function bolehSetPenanda(Request $request): bool
    {
        return in_array($request->user()->role, ['SuperAdmin', 'Admin'], true);
    }

    protected function adminSekolah(Request $request): bool
    {
        return $this->bolehSetPenanda($request) && $request->boolean('isAdminSekolah');
    }

    protected function isiBuat(Request $request): array
    {
        return ['isAdminSekolah' => $this->adminSekolah($request)] + $request->all();
    }

    /** Pemanggil yang tak berhak: field-nya dibuang, nilai lama bertahan. */
    protected function isiUbah(Request $request): array
    {
        return $this->mengubahPenanda($request)
            ? ['isAdminSekolah' => $request->boolean('isAdminSekolah')] + $request->all()
            : $request->except('isAdminSekolah');
    }

    private function mengubahPenanda(Request $request): bool
    {
        return $request->has('isAdminSekolah') && $this->bolehSetPenanda($request);
    }

    /** Samakan penanda di akun; middleware otorisasi membacanya dari sana. */
    protected function sesudahUbah(Request $request, array $data): void
    {
        if ($this->mengubahPenanda($request)) {
            $this->akun->setAdminSekolah($data['email'], $request->boolean('isAdminSekolah'));
        }
    }

    protected function catatanHak(Request $request, bool $baru): array
    {
        return $baru || $this->mengubahPenanda($request) ? ['isAdminSekolah' => $this->adminSekolah($request) ? 'true' : 'false'] : [];
    }
}
