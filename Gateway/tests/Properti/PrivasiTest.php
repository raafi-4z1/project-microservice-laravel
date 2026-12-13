<?php

namespace Tests\Properti;

use App\Http\Controllers\Akademik\PeringkatAngkatanController;
use App\Models\AuditLog;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Data pribadi, rahasia, dan isi galat tak pernah sampai ke yang tak berhak. */
class PrivasiTest extends TestCase
{
    /** Field yang boleh dilihat SEMUA warga sekolah; ditulis ulang di sini supaya pelonggaran di kode ketahuan. */
    private const PUBLIK = [
        'guru'     => ['idGuru', 'namaLengkap', 'nip', 'jabatan', 'statusKepegawaian', 'pendidikanTerakhir', 'foto'],
        'siswa'    => ['idSiswa', 'namaLengkap', 'jenisKelamin', 'status', 'foto'],
        'karyawan' => ['idKaryawan', 'namaLengkap', 'nip', 'jabatan', 'isAdminSekolah', 'statusKepegawaian', 'foto'],
    ];

    /**
     * Baris service berisi field apa pun (termasuk yang belum dikenal Gateway). Yang tak berhak hanya
     * menerima field publik; email hanya di baris miliknya sendiri; dan kolom pribadi tak bisa dicari.
     */
    public function test_direktori_hanya_membuka_field_publik(): void
    {
        $field = ['nik', 'nisn', 'email', 'alamat', 'telephone', 'namaIbu', 'tanggalLahir', 'kartuUid', 'kolomBaruTahunDepan', 'foto', 'jabatan', 'nip', 'status'];
        $this->untukSemua(120, fn (Acak $a) => [$a->pilih(array_keys(self::PUBLIK)), $a->pilih(['SuperAdmin', 'Admin', 'TU', 'Guru', 'Siswa', 'Karyawan']), $a->daftar(0, 10, fn ($a) => $a->pilih($field)), $a->int(0, 2)], function (array $m) use ($field) {
            [$modul, $role, $isi, $milik] = $m;
            $u = $this->masuk($this->akun($role === 'TU' ? 'Karyawan' : $role, ['admin' => $role === 'TU']));
            $kunciId = self::kunci($modul);
            $baris = [];
            foreach ([1, 2, 3] as $n) {
                $baris[] = [$kunciId => $n, 'namaLengkap' => "N{$n}", 'email' => $n === $milik ? strtoupper($u->email) : "lain{$n}@contoh.id"] + array_fill_keys($isi, "isi{$n}");
            }
            $this->jawab = fn ($l, $method, $path, $q) => $path === 'all' ? [200, ['data' => $baris]] : ($path === '' ? [200, $baris[$q[$kunciId] - 1]] : null);
            $this->dikirim = [];
            [$s, $d] = $this->api('GET', "{$modul}/all", ['search' => 'x', 'search_publik' => '0', 'rahasia' => 1]);
            if ($s === 403) {
                return;
            }
            $penuh = in_array($role, ['SuperAdmin', 'Admin', 'TU'], true) || ($role === 'Guru' && $modul === 'siswa');
            $kirim = $this->dikirim[0]['isi'];
            $this->assertArrayNotHasKey('rahasia', $kirim);
            $this->assertSame($penuh ? null : '1', $kirim['search_publik'] ?? null, 'kolom pribadi bisa dicari oleh yang tak berhak');

            foreach ($d['data'] as $i => $b) {
                $boleh = [...self::PUBLIK[$modul], ...($i + 1 === $milik && $modul !== 'siswa' ? ['email'] : [])];
                $penuh ? $this->assertSame($baris[$i], $b) : $this->assertSame([], array_diff(array_keys($b), $boleh), "{$role} melihat terlalu banyak di {$modul}");
                [, $satu] = $this->api('GET', $modul, [$kunciId => $i + 1]);
                // Detail miliknya sendiri tak disaring: yang dilindungi data orang lain.
                $penuh || $i + 1 === $milik
                    ? $this->assertSame($baris[$i], $satu)
                    : $this->assertSame([], array_diff(array_keys($satu), self::PUBLIK[$modul]));
            }
        });
    }

    private static function kunci(string $modul): string
    {
        return 'id' . ucfirst($modul);
    }

    /** foto=1: URL-nya menunjuk Gateway dan berubah bersama fotonya; tanpa berkas = null, tak pernah URL mati. */
    public function test_url_foto_mengikuti_versinya(): void
    {
        $this->masuk($this->akun('Admin'));
        foreach (array_keys(self::PUBLIK) as $modul) {
            $this->jawab = fn ($l, $m, $path) => $path === 'all' ? [200, ['data' => [[self::kunci($modul) => 1, 'versiFoto' => 'ab12'], [self::kunci($modul) => 2, 'versiFoto' => null]]]] : null;
            [, $d] = $this->api('GET', "{$modul}/all", ['foto' => 1]);
            $this->assertSame(["/api/{$modul}/foto/1?v=ab12", null], array_column($d['data'], 'foto'));
            $this->assertArrayNotHasKey('versiFoto', $d['data'][0]);
        }
    }

    /** Pesan exception (SQL, host, hash password) tak pernah sampai ke klien; yang keluar hanya kode rujukan. */
    public function test_galat_tak_membocorkan_isinya(): void
    {
        $this->untukSemua(60, fn (Acak $a) => [$a->pilih(["SQLSTATE[23000] insert into users values ('\$2y\$12\$abc')", 'http://siswaservice.test refused', 'C:\\laragon\\x.php']), $a->int(0, 2)], function (array $m) {
            [$pesan, $di] = $m;
            $this->masuk($this->akun('SuperAdmin'));
            $this->jawab = fn () => new \RuntimeException($pesan);
            $r = [fn () => $this->getJson('/api/guru/all'), fn () => $this->postJson('/api/class', []), fn () => $this->getJson('/api/akademik/siswa/belum-terdaftar')][$di]();
            $this->assertSame(500, $r->status());
            $this->assertStringNotContainsString(substr($pesan, 0, 12), stripslashes($r->getContent()));
            $this->assertMatchesRegularExpression('/kode [0-9A-F]{8}/', $r->json('resMsg'));
            $this->assertSame([], $r->json('data'));
        });
        foreach ([[404, '/api/tak-ada', 'get'], [405, '/api/login', 'get']] as [$kode, $url, $m]) {
            $r = $this->{"{$m}Json"}($url);
            $this->assertSame([$kode, 'fail'], [$r->json('resCode'), $r->json('resStatus')]);
        }
    }

    /** Audit tak pernah memuat password atau berkas, di rute tulis mana pun. */
    public function test_audit_tak_memuat_rahasia(): void
    {
        $rahasia = 'SangatRahasia123';
        $isi = ['name' => 'A', 'namaLengkap' => 'A', 'email' => 'a@contoh.id', 'password' => $rahasia, 'confirm_password' => $rahasia, 'new_password' => $rahasia, 'current_password' => 'Rahasia123',
            'role' => 'Guru', 'pin' => '918273', 'foto' => 'BERKAS-FOTO', 'kelas_id' => 1, 'siswa_id' => 1, 'guru_id' => 1, 'mapel_id' => 1, 'subjek_tipe' => 'guru', 'subjek_id' => 1, 'idGuru' => 1, 'idSiswa' => 1, 'idKaryawan' => 1];
        $jumlah = 0;
        foreach (Route::getRoutes() as $r) {
            if (!str_starts_with($r->uri(), 'api/') || $r->methods()[0] === 'GET' || str_contains($r->uri(), 'logout') || str_contains($r->uri(), 'refresh')) {
                continue;
            }
            $this->sekali(function () use ($r, $isi, $rahasia, &$jumlah) {
                $this->masuk($this->akun(str_contains($r->uri(), 'tandai') || str_contains($r->uri(), 'pin/atur') ? 'Guru' : 'SuperAdmin'));
                $sasaran = $this->akun('Guru');
                $this->json($r->methods()[0], '/' . preg_replace('/\{\w+\}/', (string) $sasaran->id, $r->uri()), $isi);
                foreach (AuditLog::all() as $log) {
                    $jumlah++;
                    $teks = json_encode($log->toArray());
                    foreach ([$rahasia, 'Rahasia123', '918273', 'BERKAS-FOTO'] as $x) {
                        $this->assertStringNotContainsString($x, $teks, $r->uri());
                    }
                    $this->assertNotNull($log->performed_by, "{$r->uri()}: audit tanpa pelaku");
                }
            });
        }
        $this->assertGreaterThan(25, $jumlah, 'rute tulis seharusnya meninggalkan jejak audit');
    }

    /** Yang ditolak service tak diaudit seolah-olah terjadi. */
    public function test_yang_gagal_tak_diaudit(): void
    {
        $this->jawab = fn ($l, $m) => $m === 'GET' ? null : [422, []];
        foreach (Route::getRoutes() as $r) {
            if (!str_starts_with($r->uri(), 'api/akademik/') || $r->methods()[0] === 'GET') {
                continue;
            }
            $this->sekali(function () use ($r) {
                $this->masuk($this->akun(str_contains($r->uri(), 'tandai') ? 'Guru' : 'SuperAdmin'));
                $s = $this->json($r->methods()[0], '/' . preg_replace('/\{\w+\}/', '1', $r->uri()), ['kelas_id' => 1])->status();
                $this->assertSame(422, $s, $r->uri());
                $this->assertSame(0, AuditLog::count(), $r->uri());
            });
        }
    }

    /** Sel CSV tak pernah dijalankan Excel sebagai rumus, angka tetap angka, dan teks lain tak berubah. */
    public function test_csv_tak_bisa_memuat_rumus(): void
    {
        $huruf = ['=', '+', '-', '@', "\t", "\r", "\n", ' ', 'A', '1', '.', '"', ';', "'", 'é'];
        $this->untukSemua(20000, fn (Acak $a) => implode('', $a->daftar(0, 5, fn ($a) => $a->pilih($huruf))), function (string $v) {
            $aman = PeringkatAngkatanController::amankanSel($v);
            if (!is_numeric($aman) && strlen($aman) > 1) {
                $this->assertDoesNotMatchRegularExpression('/\A[=+\-@\t\r]/', $aman, json_encode($v));
            }
            $this->assertContains($aman, [$v, "'{$v}"]);
        });
        $this->assertSame(-5.5, PeringkatAngkatanController::amankanSel(-5.5));
    }

    /** Ekspor = layar: siswa, urutan, dan angkanya sama, dan yang non-aktif tak ikut menggeser peringkat. */
    public function test_peringkat_angkatan_di_layar_sama_dengan_ekspor(): void
    {
        $this->untukSemua(25, fn (Acak $a) => $a->daftar(0, 8, fn ($a) => [$a->int(7000, 7004), $a->pilih(['Aktif', 'Aktif', 'Lulus'])]), function (array $siswa) {
            $this->masuk($this->akun('Admin'));
            $this->jawab = fn ($l, $m, $path, $isi) => match ($path) {
                'nilai/angkatan/rekap' => [200, ['siswa' => array_map(fn ($i, $s) => ['siswaId' => $i + 1, 'kelasId' => 1, 'rataRata' => $s[0] / 100, 'jumlahMapel' => 2, 'belumDinilai' => 0], array_keys($siswa), $siswa)]],
                'by-ids' => [200, array_map(fn ($id) => ['idSiswa' => $id, 'namaLengkap' => '=S' . (9 - $id), 'nisn' => "00{$id}", 'status' => $siswa[$id - 1][1]], $isi['ids'])],
                default => null,
            };
            [$s, $d] = $this->api('GET', 'akademik/nilai/ranking/angkatan', ['tingkat' => 1]);
            $this->assertSame(200, $s);
            $aktif = array_filter($siswa, fn ($x) => $x[1] === 'Aktif');
            $this->assertCount(count($aktif), $d['ranking']);
            foreach ($d['ranking'] as $i => $r) {
                $sen = (int) round($r['rataRata'] * 100);
                $this->assertSame(1 + count(array_filter($aktif, fn ($x) => $x[0] > $sen)), $r['peringkat']);
                if ($i && $r['rataRata'] === $d['ranking'][$i - 1]['rataRata']) {
                    $this->assertLessThanOrEqual(0, strcasecmp($d['ranking'][$i - 1]['namaLengkap'], $r['namaLengkap']), 'seri diurutkan menurut nama');
                }
            }
            $csv = $this->get('/api/akademik/nilai/ranking/angkatan/export?tingkat=1')->assertOk()->getContent();
            $baris = array_slice(array_map(fn ($b) => str_getcsv($b, ';', '"', ''), array_filter(explode("\n", $csv))), 8);
            $this->assertSame(array_map(fn ($r) => [(string) $r['peringkat'], $r['nisn'], "'{$r['namaLengkap']}", (string) $r['rataRata']], $d['ranking']), array_map(fn ($b) => [$b[0], $b[1], $b[2], $b[4]], $baris));
        });
    }
}
