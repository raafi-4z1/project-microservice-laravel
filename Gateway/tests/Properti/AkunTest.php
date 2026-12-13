<?php

namespace Tests\Properti;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\UserService;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/** Siklus hidup akun: daftar, login, hapus, pulihkan, reset — dibandingkan dengan model sederhana di memori. */
class AkunTest extends TestCase
{
    private const DIKELOLA = ['Guru', 'Siswa', 'Karyawan'];

    private function tokenHidup(int $id): int
    {
        return DB::table('oauth_access_tokens')->where('user_id', $id)->where('revoked', false)->count();
    }

    /**
     * Pelaku acak melakukan operasi acak atas tiga email. Sesudah SETIAP langkah, baris di database harus
     * persis seperti modelnya: role, penanda, password, kewajiban ganti password, dan jumlah sesi hidup.
     * Menutup sekaligus: penanda Adm. Sekolah yang terbawa saat email didaftarkan ulang, token yang hidup
     * lagi bersama akun yang dipulihkan, Admin menghidupkan akun Admin, dan password awal = email.
     */
    public function test_akun_untuk_urutan_operasi_apa_pun(): void
    {
        $langkah = fn (Acak $a) => [
            $a->pilih(['register', 'register', 'karyawan', 'hapus', 'hapus-karyawan', 'pulih', 'reset', 'login', 'login']), $a->int(1, 3),
            $a->pilih(['SuperAdmin', 'SuperAdmin', 'Admin', 'TU']), $a->pilih(['Admin', 'Guru', 'Siswa', 'Karyawan']), $a->int(0, 1),
        ];
        $this->untukSemua(60, fn (Acak $a) => $a->daftar(1, 14, $langkah), function (array $daftar) {
            app(ClientRepository::class)->createPersonalAccessGrantClient('uji', 'users');
            $this->jawab = fn ($l, $m, $path, $isi) => $l === 'karyawan' && $m === 'GET' && $path === '' ? [200, ['idKaryawan' => $isi['idKaryawan'], 'email' => "orang{$isi['idKaryawan']}@contoh.id"]] : null;
            $model = [];
            foreach ($daftar as $ke => [$aksi, $n, $siapa, $role, $ya]) {
                if ($n < 1) {
                    return;
                }
                $pelaku = $this->masuk($this->akun($siapa === 'TU' ? 'Karyawan' : $siapa, ['admin' => $siapa === 'TU']));
                $email  = "orang{$n}@contoh.id";
                $kini   = $model[$n] ?? null;
                $atas   = in_array($siapa, ['SuperAdmin', 'Admin'], true);
                // Admin & Adm. Sekolah hanya menyentuh Guru/Siswa/Karyawan; Adm. Sekolah tak menyentuh sesamanya.
                $kuasa  = $siapa === 'SuperAdmin' || ($kini && in_array($kini['role'], self::DIKELOLA, true) && !($siapa === 'TU' && $kini['admin']));
                $baru   = "Password{$ke}x";

                if ($aksi === 'register') {
                    [$s, $d] = $this->api('POST', 'register', ['name' => 'N', 'email' => $email, 'password' => $baru, 'confirm_password' => $baru, 'role' => $role, 'isPetugasAcara' => (bool) $ya]);
                    $tolak = ($kini['aktif'] ?? false) || ($role === 'Admin' && $siapa !== 'SuperAdmin');
                    $this->assertSame($tolak ? 422 : 201, $s);
                    if (!$tolak) {
                        $this->assertSame($kini !== null, $d['dipulihkan']);
                        $model[$n] = ['id' => $kini['id'] ?? User::where('email', $email)->value('id'), 'role' => $role, 'admin' => false, 'petugas' => $atas && $ya, 'ganti' => false, 'password' => $baru, 'aktif' => true, 'sesi' => 0];
                    }
                } elseif ($aksi === 'karyawan') {
                    $r = $this->postJson('/api/karyawan', ['namaLengkap' => 'K', 'email' => $email, 'isAdminSekolah' => (bool) $ya]);
                    $this->assertSame(($kini['aktif'] ?? false) ? 422 : 201, $r->status());
                    if ($r->status() === 201) {
                        $awal = $r->json('data.passwordAwal');
                        $this->assertSame('no-store, private', $r->headers->get('Cache-Control'));
                        $this->assertStringNotContainsString($awal, json_encode(AuditLog::all()));
                        $model[$n] = ['id' => $kini['id'] ?? User::where('email', $email)->value('id'), 'role' => 'Karyawan', 'admin' => $atas && $ya, 'petugas' => false, 'ganti' => true, 'password' => $awal, 'aktif' => true, 'sesi' => 0];
                    }
                } elseif ($aksi === 'login') {
                    [$s, $d] = $this->login(['email' => $email, 'password' => $kini['password'] ?? 'Salah123', 'device_name' => $ya ? 'hp' : 'web']);
                    $this->assertSame(($kini['aktif'] ?? false) ? 200 : 400, $s);
                    if ($s === 200) {
                        $this->assertSame([$kini['admin'], $kini['petugas'], $kini['ganti']], [$d['isAdminSekolah'], $d['isPetugasAcara'], $d['mustChangePassword']]);
                        $perangkat = DB::table('oauth_access_tokens')->where('user_id', $kini['id'])->where('revoked', false)->pluck('name')->countBy();
                        $this->assertSame(1, $perangkat[$ya ? 'hp' : 'web'], 'satu sesi per perangkat');
                        $model[$n]['sesi'] = $perangkat->sum();
                    }
                } elseif (!$kini) {
                    continue;
                } elseif ($aksi === 'hapus') {
                    [$s] = $this->api('DELETE', "users/{$kini['id']}");
                    $this->assertSame(!$kini['aktif'] ? 404 : ($kuasa ? 202 : 403), $s);
                    if ($s === 202) {
                        $model[$n] = ['aktif' => false, 'sesi' => 0] + $kini;
                    }
                } elseif ($aksi === 'hapus-karyawan') {
                    if ($ya) {   // service menolak: akun beserta sesinya harus tetap utuh
                        $lama = $this->jawab;
                        $this->jawab = fn ($l, $m, ...$x) => $m === 'DELETE' ? [409, []] : $lama($l, $m, ...$x);
                    }
                    [$s] = $this->api('DELETE', "karyawan/{$n}");
                    $this->jawab = $ya ? $lama : $this->jawab;
                    $boleh = !$kini['aktif'] || !(($siapa === 'Admin' && $kini['role'] === 'Admin') || ($siapa === 'TU' && $kini['admin']));
                    $this->assertSame(!$boleh ? 403 : ($ya ? 409 : 202), $s);
                    if ($s === 202) {
                        $model[$n] = ['aktif' => false, 'sesi' => 0] + $kini;
                    }
                } elseif ($aksi === 'pulih') {
                    [$s, $d] = $this->api('POST', "users/{$kini['id']}/restore", $ya ? ['password' => $baru] : []);
                    $this->assertSame(!$atas || !$kuasa ? 403 : ($kini['aktif'] ? 409 : 200), $s);
                    if ($s === 200) {
                        $model[$n] = ['aktif' => true, 'sesi' => 0] + ($ya ? ['password' => $baru, 'ganti' => true] : []) + $kini;
                        $this->assertArrayHasKey('catatan', $d + ($kini['role'] === 'Admin' ? ['catatan' => 1] : []));
                    }
                } elseif ($aksi === 'reset') {
                    [$s] = $this->api('POST', "users/{$kini['id']}/password", ['new_password' => $baru, 'confirm_password' => $baru]);
                    $this->assertSame(!$kini['aktif'] ? 404 : ($kuasa ? 200 : 403), $s);
                    if ($s === 200) {
                        $model[$n] = ['password' => $baru, 'ganti' => true, 'sesi' => 0] + $kini;
                    }
                }

                foreach ($model as $k => $m) {
                    $u = User::withTrashed()->where('email', "orang{$k}@contoh.id")->sole();
                    $this->assertSame(
                        [$m['id'], $m['role'], $m['admin'], (bool) $m['petugas'], $m['ganti'], $m['aktif'], $m['sesi']],
                        [$u->id, $u->role, $u->isAdminSekolah(), $u->isPetugasAcara(), $u->must_change_password, !$u->trashed(), $this->tokenHidup($u->id)],
                        "sesudah langkah {$ke} ({$aksi} oleh {$siapa})",
                    );
                    $this->assertTrue(Hash::check($m['password'], $u->password), "password orang {$k} sesudah {$aksi}");
                }
                $this->assertNotNull($pelaku->fresh(), 'pelaku tak boleh ikut berubah');
            }
        });
    }

    /** Bila akun gagal dibuat, record yang terlanjur tersimpan di service dibatalkan: tak ada orang tanpa akun. */
    public function test_record_dibatalkan_bila_akun_gagal_dibuat(): void
    {
        foreach (['guru', 'siswa', 'karyawan'] as $modul) {
            $this->sekali(function () use ($modul) {
                $this->masuk($this->akun('Admin'));
                User::creating(fn () => throw new \RuntimeException('database mati'));
                $this->dikirim = [];
                $this->postJson("/api/{$modul}", ['namaLengkap' => 'A', 'email' => 'a@contoh.id'])->assertStatus(500);
                $this->assertSame(['POST', 'DELETE'], array_column($this->dikirim, 'method'));
                $this->assertSame('1', end($this->dikirim)['path']);
                User::flushEventListeners();
            });
        }
    }

    /** Akun yang dihapus bersama record-nya tak bisa tertinggal hidup, dan sebaliknya. */
    public function test_service_mati_saat_menghapus_tak_menghapus_akunnya(): void
    {
        $u = $this->akun('Guru', [], 'orang1@contoh.id');
        $this->sekali(function () use ($u) {
            $this->masuk($this->akun('Admin'));
            $this->jawab = fn ($l, $m) => $m === 'DELETE' ? new \RuntimeException('mati') : null;
            $this->deleteJson('/api/guru/1')->assertStatus(500);
            $this->assertNotNull($u->fresh());
        });
        $u->forceDelete();
    }

    /** Password awal: 10 huruf/angka tanpa yang mirip, selalu huruf DAN angka, tak pernah berulang. */
    public function test_password_awal_acak_dan_memenuhi_aturan(): void
    {
        $semua = [];
        for ($i = 0; $i < 20000; $i++) {
            $p = UserService::buatPasswordAwal();
            $this->assertMatchesRegularExpression('/\A(?=.*[A-Za-z])(?=.*[0-9])[^0O1lI\W_]{10}\z/', $p);
            $semua[$p] = true;
        }
        $this->assertCount(20000, $semua);
    }

    /** Login dengan masukan apa pun: 200 hanya untuk pasangan yang benar, selain itu 400 — dulu array = 500. */
    public function test_login_dengan_masukan_apa_pun(): void
    {
        $this->untukSemua(300, fn (Acak $a) => ['email' => $a->sampah(), 'password' => $a->sampah(), 'device_name' => $a->sampah()], function (array $isi) {
            $this->assertSame(400, $this->login($isi)[0]);
        });
        $this->untukSemua(40, fn (Acak $a) => ['device_name' => $a->sampah()], function (array $isi) {
            app(ClientRepository::class)->createPersonalAccessGrantClient('uji', 'users');
            $u = $this->akun('Guru');
            $this->assertSame(200, $this->login($isi + ['email' => $u->email, 'password' => 'Rahasia123'])[0]);
            $this->assertSame(400, $this->login($isi + ['email' => $u->email, 'password' => 'rahasia123'])[0]);
        });
    }

    /** Pengguna mengganti passwordnya sendiri: butuh password lama, wajib beda, dan melepas kewajiban ganti. */
    public function test_ganti_password_sendiri(): void
    {
        $pw = ['Rahasia123', 'Baru12345', 'pendek1', 'tanpaangka', '12345678'];
        $this->untukSemua(60, fn (Acak $a) => [$a->int(0, 4), $a->int(0, 4), $a->int(0, 4)], function (array $m) use ($pw) {
            [$lama, $baru, $ulang] = array_map(fn ($i) => $pw[$i], $m);
            $u = $this->masuk($this->akun('Siswa', ['ganti' => true]));
            [$s] = $this->api('POST', 'password', ['current_password' => $lama, 'new_password' => $baru, 'confirm_password' => $ulang]);
            $sah = $lama === 'Rahasia123' && $baru === 'Baru12345' && $ulang === $baru;
            $this->assertSame($sah ? 200 : 422, $s);
            $u->refresh();
            $this->assertTrue(Hash::check($sah ? $baru : 'Rahasia123', $u->password));
            $this->assertSame(!$sah, $u->must_change_password);
        });
    }
}
