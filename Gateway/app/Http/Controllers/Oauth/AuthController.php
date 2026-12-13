<?php

namespace App\Http\Controllers\Oauth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserService;
use Bersama\Tolak;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    /** Admin dan Administrator Sekolah tak boleh membuat akun setara Admin. */
    private const ROLE = ['Guru', 'Siswa', 'Karyawan'];

    public function register(Request $request, UserService $akun): Response
    {
        $saya = $request->user();
        $role = $saya->role === 'SuperAdmin' ? ['Admin', ...self::ROLE] : self::ROLE;
        $request->validate([
            'name'             => 'required|string|max:255',
            // Hanya akun AKTIF yang menghalangi; email akun terhapus dipulihkan.
            'email'            => ['bail', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'password'         => ['required', Password::min(8)->letters()->numbers()],
            'confirm_password' => 'required|same:password',
            'role'             => ['required', Rule::in($role)],
            'isPetugasAcara'   => 'sometimes|boolean',
        ], ['role.in' => "Role tidak valid. {$saya->role} hanya boleh membuat: " . implode(', ', $role) . '.']);

        // Hanya SuperAdmin/Admin yang boleh memberi penanda: kalau pemegangnya sendiri boleh, ia bisa
        // mencetak akun baru sesuka hati. Penanda Administrator Sekolah tak pernah dari sini.
        $petugas = in_array($saya->role, ['SuperAdmin', 'Admin'], true) && $request->boolean('isPetugasAcara');
        [$user, $pulih] = $akun->simpan($request->email, $request->only(['name', 'password', 'role']) + ['is_petugas_acara' => $petugas]);

        $this->audit($pulih ? 'restored' : 'registered', 'user', $user->email, [
            'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
            'dipulihkan' => $pulih ? 'true' : 'false', 'isPetugasAcara' => $petugas ? 'true' : 'false',
        ]);

        return $this->response($pulih ? 'Akun dengan email ini sebelumnya dihapus dan kini dipulihkan.' : 'Akun berhasil dibuat.', 201, [
            'user' => $user->name, 'email' => $user->email, 'role' => $user->role, 'isPetugasAcara' => $petugas, 'dipulihkan' => $pulih,
        ]);
    }

    public function login(Request $request): Response
    {
        [$email, $password] = [$request->input('email'), $request->input('password')];
        // once(): yang dipakai klien adalah token, bukan sesi web.
        if (!is_string($email) || !is_string($password) || !Auth::guard('web')->once(['email' => $email, 'password' => $password])) {
            throw new Tolak('Email atau kata sandi salah.', 400);
        }
        $user = Auth::guard('web')->user();

        // Satu sesi aktif per perangkat: hanya token perangkat yang sama yang dicabut.
        $perangkat = $request->input('device_name');
        $perangkat = mb_substr(trim(is_string($perangkat) ? $perangkat : ''), 0, 50) ?: 'web';
        $user->cabutSesi($perangkat);
        $token = $user->createToken($perangkat)->accessToken;
        $this->audit('login', 'user', $user->email);

        // Klien menentukan menu dari sini, bukan dari panggilan tambahan.
        return $this->response('Login berhasil.', 200, $this->sesi($user, $token) + [
            'isAdminSekolah'     => $user->isAdminSekolah(),
            'isPetugasAcara'     => $user->isPetugasAcara(),
            'mustChangePassword' => (bool) $user->must_change_password,
        ]);
    }

    public function changePassword(Request $request): Response
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password'     => ['required', 'different:current_password', Password::min(8)->letters()->numbers()],
            'confirm_password' => 'required|same:new_password',
        ]);
        $user = User::find(Auth::id());
        if (!Hash::check($request->current_password, $user->password)) {
            throw new Tolak('Password saat ini tidak sesuai.', 422);
        }
        $user->update(['password' => $request->new_password, 'must_change_password' => false]);
        $this->audit('updated', 'user', $user->email, ['field' => 'password']);

        return $this->response('Password berhasil diubah.');
    }

    /** Tukar token yang masih berlaku dengan yang baru, untuk perangkat yang sama. */
    public function refresh(Request $request): Response
    {
        $user = $request->user();
        $lama = $user->token();
        $lama->revoke();
        $token = $user->createToken($lama->name ?: 'web')->accessToken;
        $this->audit('refreshed', 'user', $user->email);

        return $this->response('Token berhasil diperbarui.', 200, $this->sesi($user, $token));
    }

    public function logout(Request $request): Response
    {
        $request->user()->token()->revoke();

        return $this->response('Berhasil keluar.');
    }

    public function logoutAll(Request $request): Response
    {
        $request->user()->cabutSesi();

        return $this->response('Berhasil keluar dari semua perangkat.');
    }

    private function sesi(User $user, string $token): array
    {
        return ['token' => $token, 'user' => $user->name, 'email' => $user->email, 'role' => $user->role];
    }
}
