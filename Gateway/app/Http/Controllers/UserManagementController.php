<?php

namespace App\Http\Controllers;

use App\Models\User;
use Bersama\Halaman;
use Bersama\Tolak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class UserManagementController extends Controller
{
    /** Role yang boleh dikelola Admin dan Administrator Sekolah. */
    private const BOLEH_DIKELOLA = ['Guru', 'Siswa', 'Karyawan'];

    // Kolom penanda WAJIB ikut: accessor-nya membaca atribut model, dan kolom yang tak dimuat
    // terbaca "false" — daftar akan menyatakan tidak ada Administrator Sekolah padahal ada.
    private const KOLOM = ['id', 'name', 'email', 'role', 'is_admin_sekolah', 'is_petugas_acara', 'must_change_password', 'created_at'];

    public function index(Request $request): Response
    {
        return $this->response('Data users.', 200, $this->daftar($request, User::select(self::KOLOM)->orderBy('id')));
    }

    /** Akun yang di-soft-delete, terbaru di atas, untuk layar "Pulihkan Akun". */
    public function terhapus(Request $request): Response
    {
        $halaman = $this->daftar($request, User::onlyTrashed()->orderByDesc('deleted_at')->orderByDesc('id'));

        return $this->response('Daftar akun terhapus.', 200, $halaman->through(fn (User $u) => $this->ringkas($u, true) + ['deletedAt' => $u->deleted_at->toISOString()]));
    }

    private function daftar(Request $request, Builder $query)
    {
        $request->validate(Halaman::ATURAN + ['role' => 'sometimes|string|max:30', 'search' => 'sometimes|string|max:100']);

        return $query
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->role))
            ->when($request->filled('search'), fn ($q) => $q->whereAny(['name', 'email'], 'like', "%{$request->search}%"))
            ->paginate((int) $request->input('per_page', 10))
            ->withQueryString();   // tanpa ini tautan halaman kehilangan filternya
    }

    public function show($id): Response
    {
        return $this->response('Data user.', 200, $this->akun(User::select(self::KOLOM), $id));
    }

    public function destroy($id): Response
    {
        $target = $this->akun(User::query(), $id);
        if ($target->id === auth()->id()) {
            throw new Tolak('Tidak dapat menghapus akun sendiri.', 403);
        }
        if ($target->role === 'SuperAdmin') {
            throw new Tolak('Akun SuperAdmin tidak dapat dihapus melalui API.', 403);
        }
        $this->batasi($target, 'menghapus');

        $target->cabutSesi();
        $target->delete();
        $this->audit('deleted', 'user', $target->email, $this->ringkas($target));

        return $this->response('Akun user berhasil dihapus.', 202, $this->ringkas($target));
    }

    public function resetPassword(Request $request, $id): Response
    {
        $target = $this->akun(User::query(), $id);
        if ($target->id === auth()->id()) {
            throw new Tolak('Untuk mengubah password sendiri, gunakan menu Ganti Password.', 403);
        }
        if ($target->role === 'SuperAdmin') {
            throw new Tolak('Password SuperAdmin tidak dapat direset melalui API.', 403);
        }
        // Reset password = jalan pintas mengambil alih akun, jadi batasnya seketat penghapusan.
        $this->batasi($target, 'mereset password');
        $request->validate(['new_password' => ['required', Password::min(8)->letters()->numbers()], 'confirm_password' => 'required|same:new_password']);

        // Password pilihan admin diketahui admin: pemiliknya wajib menggantinya saat login pertama.
        $target->update(['password' => $request->new_password, 'must_change_password' => true]);
        $target->cabutSesi();
        $this->audit('updated', 'user', $target->email, ['field' => 'password', 'target' => $target->email, 'targetRole' => $target->role]);

        return $this->response('Password user berhasil direset. User harus login ulang.', 200, $this->ringkas($target));
    }

    /**
     * Aktifkan ulang akun APA ADANYA: nama, role, dan password lama tak disentuh; password hanya
     * berubah bila dikirim. Beda dengan `register` email yang sama, yang menimpa ketiganya.
     *
     * Penjaganya sama dengan hapus + reset password: tanpa itu Admin bisa menghidupkan akun Admin
     * yang disingkirkan SuperAdmin, dengan password pilihannya sendiri.
     */
    public function restore(Request $request, $id): Response
    {
        $target = $this->akun(User::withTrashed(), $id);
        if ($target->role === 'SuperAdmin' && $request->user()->role !== 'SuperAdmin') {
            throw new Tolak('Akun SuperAdmin hanya dapat dipulihkan oleh SuperAdmin.', 403);
        }
        $this->batasi($target, 'memulihkan');
        if (!$target->trashed()) {
            throw new Tolak("Akun {$target->email} masih aktif — tidak ada yang perlu dipulihkan.", 409, ['id' => $target->id, 'email' => $target->email, 'role' => $target->role]);
        }
        $ganti = $request->filled('password');
        if ($ganti) {
            $request->validate(['password' => [Password::min(8)->letters()->numbers()]]);
            $target->fill(['password' => $request->password, 'must_change_password' => true]);
        }
        $target->restore();
        // Token terbitan sebelum penghapusan tak boleh hidup lagi bersama akunnya.
        $target->cabutSesi();
        // Jangan menamai kunci audit *password*: nilainya akan dibuang penyaring audit().
        $this->audit('restored', 'user', $target->email, $this->ringkas($target) + ['kredensialDiganti' => $ganti, 'tokenDicabut' => true, 'via' => 'users/{id}/restore']);

        $data = $this->ringkas($target, true) + ['passwordDiubah' => $ganti, 'tokenDicabut' => true, 'wajibGantiPassword' => $ganti];
        // Hanya tabel users yang disentuh. Bila akun dulu dihapus lewat modulnya, record domainnya
        // masih terhapus dan endpoint layan-diri membalas 404 — bukan bug izin.
        if (in_array($target->role, self::BOLEH_DIKELOLA, true)) {
            $modul = strtolower($target->role);
            $data['catatan'] = 'Hanya akun login yang dipulihkan, bukan record domainnya. '
                . "Bila akun ini dulu dihapus lewat DELETE /{$modul}/{id}, JANGAN pakai endpoint ini: "
                . "panggil POST /{$modul} dengan email yang sama selagi akunnya masih terhapus — "
                . 'satu panggilan itu memulihkan record domain DAN akunnya sekaligus, dengan id lama. '
                . "Kalau terlanjur dipulihkan di sini, hapus lagi akunnya (DELETE /users/{$target->id}) "
                . "lalu jalankan POST /{$modul}; selama akunnya aktif, POST /{$modul} ditolak 422 "
                . 'karena emailnya dianggap milik akun yang masih hidup.';
        }

        return $this->response($ganti
            ? 'Akun dipulihkan apa adanya; password diganti sesuai permintaan. Sesi lama dicabut — user harus login ulang.'
            : 'Akun dipulihkan apa adanya — nama, role, dan password lama tidak diubah. Sesi lama dicabut — user harus login ulang.', 200, $data);
    }

    private function akun(Builder $query, $id): User
    {
        return $query->find($id) ?? throw new Tolak('User tidak ditemukan.', 404);
    }

    /**
     * Admin dan Administrator Sekolah hanya boleh menyentuh akun Guru/Siswa/Karyawan. Administrator
     * Sekolah berrole Karyawan, jadi sesamanya harus disebut tersendiri supaya tak saling menyingkirkan.
     */
    private function batasi(User $target, string $aksi): void
    {
        $saya = auth()->user();
        if ($saya->role === 'SuperAdmin') {
            return;
        }
        $sebutan = $saya->isAdminSekolah() ? 'Administrator Sekolah' : 'Admin';
        if (!in_array($target->role, self::BOLEH_DIKELOLA, true)) {
            throw new Tolak("{$sebutan} hanya dapat {$aksi} akun dengan role: " . implode(', ', self::BOLEH_DIKELOLA) . '.', 403);
        }
        if ($saya->isAdminSekolah() && $target->isAdminSekolah()) {
            throw new Tolak("Administrator Sekolah tidak dapat {$aksi} akun sesama Administrator Sekolah.", 403);
        }
    }

    private function ringkas(User $u, bool $lengkap = false): array
    {
        $inti = ['name' => $u->name, 'email' => $u->email, 'role' => $u->role];

        return $lengkap ? ['id' => $u->id] + $inti + ['isAdminSekolah' => $u->isAdminSekolah(), 'isPetugasAcara' => $u->isPetugasAcara()] : $inti;
    }
}
