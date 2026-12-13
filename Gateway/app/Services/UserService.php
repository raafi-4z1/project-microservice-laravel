<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Akun login: dibuat, dipulihkan, dan dihapus bersama record guru/siswa/karyawan-nya. */
class UserService
{
    /** Tanpa huruf/angka yang mirip (0/O, 1/l/I): password awal dibacakan atau diketik ulang dari kertas. */
    private const ALFABET = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';

    /** Password awal acak (~57 bit), selalu memuat huruf DAN angka. */
    public static function buatPasswordAwal(int $panjang = 10): string
    {
        do {
            $p = '';
            for ($i = 0; $i < $panjang; $i++) {
                $p .= self::ALFABET[random_int(0, strlen(self::ALFABET) - 1)];
            }
        } while (!preg_match('/[A-Za-z]/', $p) || !preg_match('/[0-9]/', $p));

        return $p;
    }

    /** Hanya akun AKTIF yang menghalangi; email milik akun terhapus dipulihkan (lihat simpan()). */
    public function emailDipakaiAktif(string $email): bool
    {
        return User::where('email', $email)->exists();
    }

    /**
     * Akun untuk record guru/siswa/karyawan baru. Password awalnya acak dan hanya dikembalikan sekali:
     * dulu password awal = email, jadi siapa pun yang tahu emailnya bisa login lebih dulu.
     *
     * @return array{0:User,1:bool,2:string} [akun, dipulihkan?, password awal polos]
     */
    public function create(string $nama, string $email, string $role, bool $adminSekolah = false): array
    {
        $password = self::buatPasswordAwal();
        return [...$this->simpan($email, [
            'name'                 => $nama,
            'role'                 => $role,
            'password'             => $password,
            'must_change_password' => true,
            'is_admin_sekolah'     => $adminSekolah && $role === 'Karyawan',
        ]), $password];
    }

    /**
     * Buat akun, atau pulihkan BARIS yang sama bila emailnya dipegang akun terhapus (indeks unik email
     * mencakup baris itu): tautannya ke record domain tetap utuh.
     *
     * Setiap penanda hak disebut eksplisit, yang tak disebut pemanggil dimatikan: akun lama tak boleh
     * hidup kembali dengan hak, kewajiban, atau sesi pemilik sebelumnya.
     *
     * @return array{0:User,1:bool} [akun, dipulihkan?]
     */
    public function simpan(string $email, array $isi): array
    {
        $isi += ['must_change_password' => false, 'is_admin_sekolah' => false, 'is_petugas_acara' => false];

        // Mengunci email yang belum ada membuat dua pendaftaran bersamaan deadlock: diulang.
        return DB::transaction(function () use ($email, $isi) {
            $lama = User::onlyTrashed()->where('email', $email)->lockForUpdate()->first();
            if (!$lama) {
                return [User::create(['email' => $email] + $isi), false];
            }
            $lama->fill($isi)->restore();
            $lama->cabutSesi();

            return [$lama, true];
        }, 5);
    }

    public function update(string $email, string $nama): void
    {
        User::where('email', $email)->first()?->update(['name' => $nama]);
    }

    /** Saat penandanya dicabut, sesi aktifnya ikut dicabut. */
    public function setAdminSekolah(string $email, bool $aktif): void
    {
        $user = User::where('email', $email)->where('role', 'Karyawan')->first();
        $tadinya = $user?->isAdminSekolah();
        $user?->update(['is_admin_sekolah' => $aktif]);
        if ($tadinya && !$aktif) {
            $user->cabutSesi();
        }
    }

    public function delete(string $email): void
    {
        $user = User::where('email', $email)->first();
        $user?->cabutSesi();
        $user?->delete();
    }
}
