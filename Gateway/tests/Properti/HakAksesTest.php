<?php

namespace Tests\Properti;

use App\Http\Controllers\Akademik\AkademikController;
use App\Models\AuditLog;
use App\Models\User;
use Bersama\Uji\Acak;
use Bersama\Uji\Fuzz;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * Hak akses diperiksa atas SEMUA rute yang terdaftar, bukan daftar yang ditulis di sini: rute baru
 * yang lupa diberi gate langsung gagal.
 */
class HakAksesTest extends TestCase
{
    use Fuzz;

    private const PUBLIK = ['POST login', 'POST absensi/scan', 'POST absensi/pin/absen'];

    private const SESI = ['GET user', 'POST logout', 'POST logout-all', 'POST refresh', 'POST password'];

    /** @return list<array{0:string,1:string,2:string}> [method, uri, alamat contoh] */
    private function rute(): array
    {
        $hasil = [];
        foreach (Route::getRoutes() as $r) {
            if (str_starts_with($r->uri(), 'api/')) {
                $uri = substr($r->uri(), 4);
                $hasil[] = [$r->methods()[0], $uri, preg_replace(['/\{subjek_tipe\}/', '/\{\w+\}/'], ['guru', '1'], $uri)];
            }
        }
        $this->assertGreaterThan(130, count($hasil));

        return $hasil;
    }

    /** Status tiap rute untuk satu akun; null = tanpa login. Efeknya digulung balik. */
    private function coba(?array $akun): array
    {
        $hasil = [];
        foreach ($this->rute() as [$m, $uri, $url]) {
            $buka = $this->isolasi();
            $akun ? $this->masuk($this->akun(...$akun)) : $this->app['auth']->forgetGuards();
            // logout/refresh butuh token sungguhan; hak aksesnya cukup terlihat dari bukan-403.
            $r = $this->json($m, "/api/{$url}", []);
            $hasil["{$m} {$uri}"] = in_array("{$m} {$uri}", self::SESI, true) && $r->status() === 500 ? 200 : $r->status();
            $buka();
        }

        return $hasil;
    }

    public function test_tanpa_login_semua_ditolak_kecuali_login_dan_terminal(): void
    {
        foreach ($this->coba(null) as $rute => $s) {
            if (in_array($rute, self::PUBLIK, true)) {
                continue;
            }
            $this->assertSame(401, $s, $rute);
        }
        $this->assertSame([], $this->dikirim, 'service internal tak boleh tersentuh tanpa login');
    }

    /** Akun berpassword awal: hanya profil, ganti password, keluar. */
    public function test_wajib_ganti_password_menutup_semuanya(): void
    {
        foreach (['SuperAdmin', 'Siswa'] as $role) {
            foreach ($this->coba([$role, ['ganti' => true]]) as $rute => $s) {
                $boleh = in_array($rute, [...self::PUBLIK, ...array_diff(self::SESI, ['POST refresh'])], true);
                $boleh ? $this->assertNotSame(403, $s, $rute) : $this->assertSame(403, $s, $rute);
            }
        }
    }

    /** Akun yang HANYA Petugas Acara: agenda, rujukan tanggal, dan profil sendiri. Yang lain 403, termasuk rute baca tanpa gate. */
    public function test_petugas_acara_terkurung_di_agenda(): void
    {
        $boleh = [...self::PUBLIK, ...self::SESI, 'GET akademik/acara', 'POST akademik/acara', 'PATCH akademik/acara/{id}', 'DELETE akademik/acara/{id}',
            'GET akademik/periode', 'GET akademik/periode/aktif', 'GET akademik/semester/aktif'];
        foreach (['Guru', 'Siswa', 'Karyawan'] as $role) {
            foreach ($this->coba([$role, ['petugas' => true]]) as $rute => $s) {
                in_array($rute, $boleh, true) ? $this->assertNotSame(403, $s, "{$role} {$rute}") : $this->assertSame(403, $s, "{$role} {$rute}");
            }
        }
        // Pengelola yang merangkap panitia tak menyempit haknya.
        foreach ([['Admin', []], ['Karyawan', ['admin' => true]]] as [$role, $p]) {
            $this->assertSame($this->terlarang([$role, $p]), $this->terlarang([$role, $p + ['petugas' => true]]), $role);
        }
    }

    private function terlarang(array $akun): array
    {
        return array_keys(array_filter($this->coba($akun), fn ($s) => $s === 403));
    }

    /**
     * Susunan hak: SuperAdmin >= Admin >= Administrator Sekolah, kecuali rute milik-sendiri; dan yang bukan
     * pengelola tak pernah bisa menulis di luar miliknya.
     */
    public function test_susunan_hak_antar_role(): void
    {
        $pribadi = ['GET siswa/saya', 'GET akademik/nilai/saya', 'GET akademik/raport/saya', 'GET akademik/nilai/ranking/saya', 'GET akademik/absensi/rekap/harian/saya',
            'GET akademik/absensi/rekap/pelajaran/saya', 'GET akademik/absensi/pelajaran/sekarang', 'POST akademik/absensi/pelajaran/tandai', 'POST absensi/pin/atur'];
        $super = $this->terlarang(['SuperAdmin']);
        $admin = $this->terlarang(['Admin']);
        $tu    = $this->terlarang(['Karyawan', ['admin' => true]]);
        $this->assertEqualsCanonicalizing($pribadi, $super, 'SuperAdmin hanya tertutup dari rute milik-sendiri role lain');
        $this->assertSame($super, $admin);
        // Yang tertutup bagi Adm. Sekolah tapi terbuka bagi Admin: persis ini, dan tak lebih.
        $this->assertEqualsCanonicalizing([
            'GET users/terhapus', 'POST users/{id}/restore', 'POST akademik/nilai', 'PATCH akademik/nilai/{id}', 'DELETE akademik/nilai/{id}',
            'GET akademik/absensi/pelajaran/{jadwal_id}/siswa', 'GET akademik/absensi/keluar', 'POST akademik/absensi/keluar', 'DELETE akademik/absensi/keluar/{id}',
        ], array_values(array_diff($tu, $admin)));

        $tulisSendiri = [
            'Siswa'    => [],
            'Karyawan' => ['POST absensi/pin/atur'],
            'Guru'     => ['POST absensi/pin/atur', 'POST akademik/nilai', 'PATCH akademik/nilai/{id}', 'DELETE akademik/nilai/{id}', 'POST akademik/absensi/pelajaran/tandai', 'POST akademik/absensi/keluar',
                'DELETE akademik/absensi/keluar/{id}'],
        ];
        foreach ($tulisSendiri as $role => $boleh) {
            $terbuka = array_keys(array_filter($this->coba([$role]), fn ($s, $r) => $s !== 403 && !str_starts_with($r, 'GET '), ARRAY_FILTER_USE_BOTH));
            $this->assertEqualsCanonicalizing([...self::PUBLIK, ...array_diff(self::SESI, ['GET user']), ...$boleh], $terbuka, $role);
        }
        // Karyawan biasa (satpam, kebersihan) tak melihat data siswa sama sekali.
        foreach ($this->coba(['Karyawan']) as $rute => $s) {
            if (preg_match('#nilai|raport|siswa|rekap/(harian|pelajaran)|absensi/(keluar|pelajaran)#', $rute)) {
                $this->assertSame(403, $s, $rute);
            }
        }
    }

    /** Setiap rute yang digerakkan tabel punya entri, setiap entri punya rute. Dulu satu salah ketik = 500 hanya di rute itu. */
    public function test_tabel_baca_dan_tulis_lengkap(): void
    {
        $rute = ['baca' => [], 'tulis' => []];
        foreach (Route::getRoutes() as $r) {
            $aksi = $r->getActionMethod();
            if (is_a($r->getControllerClass() ?? '', AkademikController::class, true) && in_array($aksi, ['baca', 'tulis', 'jadwalSiswa', 'milikSiswa', 'tempatkan'], true)) {
                $uri = substr($r->uri(), strlen('api/akademik/'));
                match ($aksi) {
                    'tulis', 'tempatkan' => $rute['tulis'][] = str_replace('/{id}', '', $uri),
                    'milikSiswa'         => $rute['baca'][] = str_replace('/saya', '/siswa/{siswa_id}', $uri),
                    default              => $rute['baca'][] = $uri,
                };
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(AkademikController::BACA), array_values(array_unique($rute['baca'])));
        $this->assertEqualsCanonicalizing(array_keys(AkademikController::TULIS), array_values(array_unique($rute['tulis'])));
    }

    /**
     * Klien tak bisa menitipkan apa pun ke service: query di luar daftar dibuang, dan X-Guru-Id /
     * X-Siswa-Id / X-User-Id kiriman klien tak pernah diteruskan. Guru selalu dibatasi ke id miliknya.
     */
    public function test_query_dan_identitas_titipan_dibuang(): void
    {
        $kunci = ['tahun_ajaran', 'semester', 'tanggal', 'page', 'per_page', 'guru_id', 'limit_siswa', 'search_publik', '_method', 'x', 'hari'];
        $baca = array_keys(AkademikController::BACA);
        $this->jawab = fn ($l, $m, $path, $isi) => $path === 'lookup' ? [200, self::orang(77)] : null;
        $this->untukSemua(200, fn (Acak $a) => [$a->int(0, count($baca) - 1), $a->pilih(['SuperAdmin', 'Guru']), $a->daftar(0, 6, fn ($a) => $a->pilih($kunci))], function (array $m) use ($baca) {
            $uri = $baca[$m[0]];
            [$boleh, , $batasi] = AkademikController::BACA[$uri] + [[], [], false];
            $this->masuk($this->akun($m[1]));
            $this->dikirim = [];
            $url = preg_replace(['/\{subjek_tipe\}/', '/\{\w+\}/'], ['guru', '5'], $uri);
            [$s] = $this->api('GET', "akademik/{$url}", array_fill_keys($m[2], '1'), ['X-Guru-Id' => '5', 'X-Siswa-Id' => '5', 'X-User-Id' => '5']);
            if ($s === 403) {
                return;
            }
            $utama = array_values(array_filter($this->dikirim, fn ($d) => $d['layanan'] === 'akademik'))[0];
            $this->assertSame([], array_diff(array_keys($utama['isi']), $boleh), $uri);
            $this->assertEqualsCanonicalizing(array_intersect(array_unique($m[2]), $boleh), array_keys($utama['isi']));
            $this->assertSame($m[1] === 'Guru' && $batasi ? '77' : null, $utama['header']['X-Guru-Id'] ?? null, $uri);
            $this->assertArrayNotHasKey('X-Siswa-Id', $utama['header']);
            $this->assertArrayNotHasKey('X-User-Id', $utama['header']);
        });
    }

    /**
     * Batal izin keluar: service mencocokkan penyetuju lewat X-User-Id, jadi identitas itu selalu dari token
     * (bukan titipan klien); guru juga membawa id gurunya. Audit hanya bila service benar-benar membatalkan.
     */
    public function test_batal_izin_keluar_membawa_identitas_dari_token(): void
    {
        // Indeks, bukan nilainya: penyusut mengecilkan angka ke 0, dan id 0 / status 0 bukan kasus yang sah.
        $this->untukSemua(40, fn (Acak $a) => [$a->pilih(['SuperAdmin', 'Admin', 'Guru']), $a->int(0, 98), $a->int(0, 3)], function (array $m) {
            [$role, $id, $kode] = [$m[0], $m[1] + 1, [202, 403, 404, 409][$m[2]]];
            $this->jawab = fn ($l, $metode, $path) => match (true) {
                $path === 'lookup'                                    => [200, self::orang(77)],
                $metode === 'DELETE' && $path === "absensi/keluar/{$id}" => [$kode, []],
                default                                               => null,
            };
            $u = $this->masuk($this->akun($role));
            $this->dikirim = [];
            [$s] = $this->api('DELETE', "akademik/absensi/keluar/{$id}", [], ['X-Guru-Id' => '5', 'X-User-Id' => '5']);
            $this->assertSame($kode, $s);
            $kirim = array_values(array_filter($this->dikirim, fn ($d) => $d['method'] === 'DELETE'));
            $this->assertCount(1, $kirim);
            $this->assertSame([(string) $u->id, $role === 'Guru' ? '77' : null], [$kirim[0]['header']['X-User-Id'] ?? null, $kirim[0]['header']['X-Guru-Id'] ?? null]);
            $log = AuditLog::all();
            $this->assertSame($kode === 202 ? [['deleted', 'absensi_keluar', (string) $id, $u->email]] : [], $log->map(fn ($l) => [$l->action, $l->resource, $l->resource_id, $l->performed_by])->all());
        });
    }

    /** Rute /saya: subjeknya selalu dari token, apa pun yang dikirim klien; Siswa tak bisa membuka jadwal siswa lain. */
    public function test_rute_saya_selalu_tentang_pemilik_token(): void
    {
        $this->untukSemua(40, fn (Acak $a) => [$a->int(1, 5), $a->int(1, 5), $a->pilih(['nilai', 'raport', 'absensi/rekap/harian', 'absensi/rekap/pelajaran'])], function (array $m) {
            [$id, $lain, $sumber] = $m;
            $siswa = $this->masuk($this->akun('Siswa'));
            $this->jawab = fn ($l, $method, $path, $isi) => $path === 'lookup' ? ($isi['email'] === $siswa->email ? [200, self::orang($id)] : [404, []]) : null;
            $this->dikirim = [];
            $this->api('GET', "akademik/{$sumber}/saya", ['siswa_id' => $lain, 'idSiswa' => $lain]);
            $this->assertStringEndsWith("siswa/{$id}", end($this->dikirim)['path']);

            $this->api('GET', 'akademik/nilai/ranking/saya', ['siswa_id' => $lain]);
            $this->assertSame((string) $id, end($this->dikirim)['header']['X-Siswa-Id']);

            $this->assertSame($id === $lain ? 200 : 403, $this->api('GET', "akademik/jadwal/siswa/{$lain}")[0]);
        });
    }

    public function test_tak_ada_masukan_yang_menghasilkan_5xx(): void
    {
        $field = ['name', 'email', 'password', 'confirm_password', 'current_password', 'new_password', 'role', 'isPetugasAcara', 'isAdminSekolah', 'device_name', 'page', 'per_page', 'search', 'foto',
            'idGuru', 'idSiswa', 'idKaryawan', 'idKelas', 'namaLengkap', 'kartu_uid', 'subjek_tipe', 'subjek_id', 'durasi_menit', 'nip', 'pin', 'data', 'ids', 'status', 'v',
            'kelas_id', 'siswa_id', 'guru_id', 'mapel_id', 'tahun_ajaran', 'semester', 'tingkat', 'jurusan', 'detail', 'format', 'tanggal', 'jadwal_id', 'limit_siswa', '_method'];
        // Service menolak sesekali, dan selalu bila nama/email bukan teks atau id bukan angka; daftar internal tak pernah ditolak
        // karena isinya disusun Gateway sendiri (bila toh gagal, itu memang galat server).
        $this->jawab = fn ($l, $m, $path, $isi) => match (true) {
            in_array($path, ['all', 'nama', 'by-ids', 'siswa-kelas/terdaftar', 'nilai/angkatan/rekap'], true) => null,
            $m === 'POST' && $path === '' && !(is_string($isi['namaLengkap'] ?? null) && is_string($isi['email'] ?? null)) => [422, []],
            $m === 'POST' && $path !== '' && !is_string($isi['namaLengkap'] ?? ''),
            $m === 'POST' && $path !== '' && array_filter(array_intersect_key($isi, array_flip(['idGuru', 'idSiswa', 'idKaryawan', 'idKelas'])), fn ($v) => filter_var($v, FILTER_VALIDATE_INT) === false) => [422, []],
            default => [[404, []], [422, []], [409, []]][crc32($path . json_encode($isi, JSON_PARTIAL_OUTPUT_ON_ERROR)) % 30] ?? null,
        };
        $this->fuzz(
            $field,
            fn (string $f, Acak $a) => match ($f) {
                'email' => $a->pilih(['baru@contoh.id', 'lama@contoh.id']), 'password', 'confirm_password', 'new_password' => 'Rahasia123', 'role' => 'Guru',
                'isPetugasAcara', 'isAdminSekolah', 'foto', 'detail' => $a->int(0, 1), 'subjek_tipe' => 'guru', 'kartu_uid' => 'SIS-ABC', 'pin' => '1234',
                'tahun_ajaran' => '2031/2032', 'namaLengkap' => 'Budi', 'semester', 'tingkat' => 1, 'format' => $a->pilih(['csv', 'pdf']), 'tanggal' => '2031-09-01', 'ids' => '1,2', '_method' => 'POST', 'search' => 'a',
                default => $a->int(1, 3),
            },
            12,
            fn () => ['Accept' => 'application/json'],
            function () {
                $u = $this->akun('SuperAdmin');
                $this->akun('Guru', [], 'lama@contoh.id')->delete();
                app(ClientRepository::class)->createPersonalAccessGrantClient('uji', 'users');
                $this->masuk($u);
            },
            140,
        );
    }
}
