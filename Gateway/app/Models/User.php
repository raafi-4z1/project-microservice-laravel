<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, SoftDeletes;

    protected $fillable = ['name', 'email', 'role', 'is_admin_sekolah', 'is_petugas_acara', 'password', 'must_change_password'];

    protected $hidden = ['password', 'remember_token', 'is_admin_sekolah', 'is_petugas_acara'];   // dua terakhir keluar lewat $appends

    protected $appends = ['isAdminSekolah', 'isPetugasAcara'];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'must_change_password' => 'boolean', 'is_admin_sekolah' => 'boolean'];
    }

    public function getIsAdminSekolahAttribute(): bool
    {
        return $this->role === 'Karyawan' && $this->penanda('is_admin_sekolah');
    }

    public function getIsPetugasAcaraAttribute(): bool
    {
        return $this->penanda('is_petugas_acara');
    }

    /**
     * select() parsial tak memuat kolomnya, dan penandanya terbaca false: bukan "data hilang"
     * melainkan "data salah". Untuk otorisasi arahnya aman, tapi dicatat supaya ketahuan.
     */
    private function penanda(string $kolom): bool
    {
        if ($this->exists && !array_key_exists($kolom, $this->attributes)) {
            Log::warning("Penanda {$kolom} dibaca tanpa kolomnya dimuat — tambahkan ke select().", ['user_id' => $this->attributes['id'] ?? null]);
        }

        return (bool) ($this->attributes[$kolom] ?? false);
    }

    /** Administrator Sekolah = karyawan (staf TU) yang diberi hak tulis operasional. */
    public function isAdminSekolah(): bool
    {
        return $this->getIsAdminSekolahAttribute();
    }

    public function isPetugasAcara(): bool
    {
        return $this->getIsPetugasAcaraAttribute();
    }

    /** Boleh membaca data pribadi siapa pun. Karyawan biasa tak termasuk: ia hanya melihat direktori. */
    public function isPengelola(): bool
    {
        return in_array($this->role, ['SuperAdmin', 'Admin'], true) || $this->isAdminSekolah();
    }

    /** Data pribadi SISWA: guru ikut karena perlu menghubungi orang tua. */
    public function bolehLihatPiiSiswa(): bool
    {
        return $this->isPengelola() || $this->role === 'Guru';
    }

    /** Cabut token yang masih hidup: semuanya, atau milik satu perangkat saja. */
    public function cabutSesi(?string $perangkat = null): void
    {
        $this->tokens()->where('revoked', false)->when($perangkat, fn ($q) => $q->where('name', $perangkat))->update(['revoked' => true]);
    }
}
