<?php

namespace App\Traits;

use Illuminate\Http\Response;

/**
 * Respons 201 `POST /guru|siswa|karyawan` + password awal akun loginnya.
 *
 * Satu-satunya kesempatan admin melihat password itu: tidak disimpan polos dan tidak
 * bisa diambil lagi (lupa -> admin Reset Password). `no-store` supaya tidak tertinggal
 * di cache perantara/klien. Jangan ikut ke audit log atau log mana pun.
 */
trait SertakanPasswordAwal
{
    private function denganPasswordAwal(array $decode, string $passwordAwal)
    {
        $data = is_array($decode['data'] ?? null) ? $decode['data'] : [];
        $data['passwordAwal'] = $passwordAwal;

        return $this->response($decode['resMsg'] ?? 'Data berhasil disimpan.', Response::HTTP_CREATED, $data)
            ->header('Cache-Control', 'no-store');
    }
}
