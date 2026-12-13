<?php

namespace Tests\Properti;

use App\Models\PinWindow;
use App\Models\Terminal;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Absensi dari terminal: siapa yang boleh memindai, dari mana, dan jendela PIN sekali pakai. */
class TerminalTest extends TestCase
{
    private const LAT = -7.5;
    private const LNG = 110.8;

    /** @return array<string,string> header terminal */
    private function terminal(array $isi = []): array
    {
        [$token, $hash] = Terminal::generateToken();
        $t = Terminal::create($isi + ['nama' => 'T', 'lokasi' => 'gerbang', 'mode' => 'demo', 'is_aktif' => true, 'token_hash' => $hash, 'lat' => self::LAT, 'lng' => self::LNG, 'radius_m' => 150]);

        return ['X-Terminal-Id' => (string) $t->id, 'X-Terminal-Token' => $token];
    }

    private static function disini(array $isi): array
    {
        return $isi + ['lat' => self::LAT, 'lng' => self::LNG];
    }

    /** Scan: hanya kartu aktif yang dikenali, dicatat atas nama pemiliknya, dan namanya ikut ke layar terminal. */
    public function test_scan_kartu(): void
    {
        $kasus = ['SIS-A', 'gur-b', 'KAR-C', 'XXX-D', '', '   ', ['x'], null, 'SIS-', 123];
        $this->untukSemua(150, fn (Acak $a) => [$a->int(0, 9), $a->pilih(['aktif', 'hilang', 'blokir', 'tak-dikenal']), $a->int(1, 9)], function (array $m) use ($kasus) {
            [$k, $status, $id] = $m;
            $uid  = $kasus[$k];
            $tipe = ['SIS-' => 'siswa', 'GUR-' => 'guru', 'KAR-' => 'karyawan'][is_string($uid) ? strtoupper(substr(trim($uid), 0, 4)) : ''] ?? null;
            $h    = $this->terminal();
            $this->jawab = fn ($l, $method, $path) => $path === 'lookup-kartu' ? ($status === 'tak-dikenal' ? [404, []] : [200, ['kartuStatus' => $status] + self::orang($id)]) : ($l === 'akademik' ? [201, ['status' => 'hadir']] : null);
            $this->dikirim = [];
            [$s, $d] = $this->api('POST', 'absensi/scan', self::disini(['kartu_uid' => $uid]), $h);
            $harap = !is_string($uid) || trim($uid) === '' ? 422 : (!$tipe || $status === 'tak-dikenal' ? 404 : ($status === 'aktif' ? 201 : 403));
            $this->assertSame($harap, $s, json_encode($uid));
            $catat = array_values(array_filter($this->dikirim, fn ($x) => $x['layanan'] === 'akademik'));
            $this->assertCount($harap === 201 ? 1 : 0, $catat);
            if ($harap === 201) {
                $this->assertSame(['nama' => "Orang {$id}", 'namaLengkap' => "Orang {$id}", 'status' => 'hadir'], $d);
                $this->assertSame((int) $h['X-Terminal-Id'], $catat[0]['isi']['terminal_id']);
                $this->assertSame($tipe === 'siswa' ? ['scan-siswa', $id] : ['scan-pegawai', $id], [substr($catat[0]['path'], 8), $catat[0]['isi']['siswa_id'] ?? $catat[0]['isi']['subjek_id']]);
                $tipe === 'siswa' || $this->assertSame($tipe, $catat[0]['isi']['subjek_tipe']);
            }
        });
    }

    /** Tanpa terminal sah, dinonaktifkan, token salah, atau di luar area: ditolak sebelum menyentuh service. */
    public function test_hanya_terminal_sah_di_area_sekolah(): void
    {
        $this->untukSemua(200, fn (Acak $a) => [$a->pilih(['sah', 'sah', 'token', 'id', 'kosong', 'nonaktif']), $a->int(0, 3000), $a->int(0, 359)], function (array $m) {
            [$cara, $jarak, $arah] = $m;
            $h = $this->terminal(['is_aktif' => $cara !== 'nonaktif']);
            $h = match ($cara) {
                'token' => ['X-Terminal-Token' => 'term_salah'] + $h, 'id' => ['X-Terminal-Id' => '999999'] + $h, 'kosong' => [], default => $h,
            };
            // Titik sejauh $jarak/10 meter dari sekolah (rumus tujuan di bola, ditulis lepas dari kode aplikasi).
            $d = $jarak / 10 / 6371000;
            [$p, $l, $t] = [deg2rad(self::LAT), deg2rad(self::LNG), deg2rad($arah)];
            $lat = asin(sin($p) * cos($d) + cos($p) * sin($d) * cos($t));
            $lng = $l + atan2(sin($t) * sin($d) * cos($p), cos($d) - sin($p) * sin($lat));
            $this->dikirim = [];
            [$s] = $this->api('POST', 'absensi/scan', ['kartu_uid' => 'SIS-A', 'lat' => rad2deg($lat), 'lng' => rad2deg($lng)], $h);
            if ($cara !== 'sah') {
                $this->assertSame(401, $s);
            } elseif (abs($jarak / 10 - 150) > 0.5) {
                $this->assertSame($jarak / 10 <= 150 ? 200 : 403, $s, ($jarak / 10) . ' m');
            }
            $s === 200 || $this->assertSame([], $this->dikirim);
        });
        $this->untukSemua(40, fn (Acak $a) => [$a->sampah(), $a->sampah()], function (array $m) {
            $this->assertSame(403, $this->api('POST', 'absensi/scan', ['kartu_uid' => 'SIS-A', 'lat' => $m[0], 'lng' => $m[1]], $this->terminal())[0]);
        });
    }

    /** Mode produksi: cocok dengan CIDR <=> bit awalannya sama (acuan: perbandingan teks biner). */
    public function test_daftar_ip_terminal(): void
    {
        $ip = fn (Acak $a) => $a->pilih([192, 10]) . '.168.' . $a->int(0, 3) . '.' . $a->pilih([0, 1, 127, 128, 255]);
        $biner = fn (string $ip) => implode('', array_map(fn ($o) => sprintf('%08b', $o), explode('.', $ip)));
        $this->untukSemua(3000, fn (Acak $a) => [$ip($a), $ip($a), $a->int(0, 33), $a->int(0, 1)], function (array $m) use ($biner) {
            [$klien, $jaringan, $bit, $pakaiCidr] = $m;
            $t = new Terminal(['ip_allowlist' => ' 172.16.0.9 , ' . $jaringan . ($pakaiCidr ? "/{$bit}" : '')]);
            $harap = $pakaiCidr ? $bit <= 32 && substr($biner($klien), 0, $bit) === substr($biner($jaringan), 0, $bit) : $klien === $jaringan;
            $this->assertSame($harap, $t->ipAllowed($klien));
        });
        foreach ([null, '', 'bukan-ip', '::1'] as $x) {
            $this->assertFalse((new Terminal(['ip_allowlist' => '192.168.0.0/16']))->ipAllowed($x));
        }
        $this->assertFalse((new Terminal)->ipAllowed('192.168.0.1'));
    }

    /**
     * Jendela PIN: satu jendela = paling banyak satu absensi yang tercatat, hanya untuk pegawai yang
     * dibukakan, hanya selama berlaku. Bila pencatatannya gagal, jendelanya terbuka lagi.
     */
    public function test_jendela_pin_sekali_pakai(): void
    {
        $this->untukSemua(60, fn (Acak $a) => $a->daftar(1, 8, fn ($a) => [$a->pilih(['buka', 'buka', 'absen', 'absen', 'absen-gagal', 'absen-mati', 'pin-salah', 'lewat-waktu']), $a->int(1, 2), $a->pilih(['guru', 'karyawan'])]), function (array $langkah) {
            $h = $this->terminal();
            $admin = $this->akun('Admin');
            $terbuka = [];
            foreach ($langkah as [$aksi, $id, $tipe]) {
                if ($id < 1) {
                    return;
                }
                $kunci = "{$tipe}{$id}";
                if ($aksi === 'buka') {
                    $this->masuk($admin);
                    $this->assertSame(201, $this->api('POST', 'absensi/pin/buka', ['subjek_tipe' => $tipe, 'subjek_id' => $id])[0]);
                    $terbuka[$kunci] = ($terbuka[$kunci] ?? 0) + 1;
                    continue;
                }
                if ($aksi === 'lewat-waktu') {
                    PinWindow::query()->update(['berlaku_sampai' => now()->subMinute()]);
                    $terbuka = [];
                    continue;
                }
                $this->jawab = fn ($l, $m, $path) => match (true) {
                    $path === 'pin/verify' => $aksi === 'pin-salah' ? [401, []] : [200, self::orang($id)],
                    $path === 'absensi/scan-pegawai' => ['absen-gagal' => [409, []], 'absen-mati' => new \RuntimeException('mati')][$aksi] ?? [201, ['status' => 'hadir']],
                    default => null,
                };
                $this->dikirim = [];
                $s = $this->postJson('/api/absensi/pin/absen', self::disini(['subjek_tipe' => $tipe, 'nip' => '19', 'pin' => '1234']), $h)->status();
                $ada = ($terbuka[$kunci] ?? 0) > 0;
                $this->assertSame($aksi === 'pin-salah' ? 401 : (!$ada ? 403 : ['absen' => 201, 'absen-gagal' => 409, 'absen-mati' => 500][$aksi]), $s);
                if ($aksi === 'absen' && $ada) {
                    $terbuka[$kunci]--;
                }
                $this->assertCount($ada && $aksi !== 'pin-salah' ? 1 : 0, array_filter($this->dikirim, fn ($x) => $x['path'] === 'absensi/scan-pegawai'));
                foreach (['guru1', 'guru2', 'karyawan1', 'karyawan2'] as $k) {
                    $this->assertSame($terbuka[$k] ?? 0, PinWindow::aktif()->untuk(substr($k, 0, -1), (int) substr($k, -1))->count(), $k);
                }
            }
        });
    }

    /** Dua ketukan bersamaan: yang satu memakai jendelanya tepat setelah yang lain membacanya. Dulu dua-duanya tercatat. */
    public function test_jendela_pin_direbut_di_antara_baca_dan_pakai(): void
    {
        $this->sekali(function () {
            $h = $this->terminal();
            $jendela = PinWindow::create(['subjek_tipe' => 'guru', 'subjek_id' => 1, 'dibuka_oleh' => $this->akun('Admin')->id, 'dibuka_at' => now(), 'berlaku_sampai' => now()->addMinutes(5)]);
            $sudah = false;
            DB::listen(function ($q) use (&$sudah, $jendela) {
                if (!$sudah && str_starts_with($q->sql, 'select * from `pin_windows`')) {
                    $sudah = true;
                    DB::table('pin_windows')->where('id', $jendela->id)->update(['terpakai_at' => now()]);
                }
            });
            [$s] = $this->api('POST', 'absensi/pin/absen', self::disini(['subjek_tipe' => 'guru', 'nip' => '19', 'pin' => '1234']), $h);
            $this->assertTrue($sudah);
            $this->assertSame(403, $s);
            $this->assertSame([], array_filter($this->dikirim, fn ($x) => $x['layanan'] === 'akademik'));
            $this->assertNotNull($jendela->fresh()->terpakai_at, 'jendela yang dipakai orang lain tak boleh dibuka lagi');
        });
    }

    /** Membuka jendela: pegawainya persis yang diminta (dulu subjek_id [5] = pegawai #1), durasinya 1-60 atau ditolak. */
    public function test_membuka_jendela_pin(): void
    {
        $this->untukSemua(200, fn (Acak $a) => ['subjek_id' => $a->mungkin(50) ? $a->int(1, 9) : $a->sampah(), 'durasi_menit' => $a->pilih([null, 1, 60, 61, 0, -5, 999, [5], 'abc', 30]), 'bawaan' => $a->pilih([null, 15, 0, 'x'])], function (array $m) {
            $this->masuk($this->akun('Admin'));
            $this->jawab = fn ($l, $method, $path, $isi) => $path === 'pengaturan-absensi/efektif' ? [200, ['pengaturan' => ['durasiPinWindowMenit' => $m['bawaan']]]] : null;
            [$s, $d] = $this->api('POST', 'absensi/pin/buka', ['subjek_tipe' => 'guru', 'subjek_id' => $m['subjek_id'], 'durasi_menit' => $m['durasi_menit']]);
            $idSah = is_int($m['subjek_id']) || (is_string($m['subjek_id']) && ctype_digit(trim($m['subjek_id'])));
            $idSah = $idSah && (int) $m['subjek_id'] >= 1 && filter_var($m['subjek_id'], FILTER_VALIDATE_INT) !== false;
            $durasiSah = $m['durasi_menit'] === null || (is_int($m['durasi_menit']) && $m['durasi_menit'] >= 1 && $m['durasi_menit'] <= 60);
            $this->assertSame($idSah && $durasiSah ? 201 : 422, $s, json_encode($m));
            if ($s === 201) {
                $w = PinWindow::find($d['idPinWindow']);
                $this->assertSame((int) $m['subjek_id'], (int) $w->subjek_id);
                $this->assertSame($m['durasi_menit'] ?? ((int) $m['bawaan'] ?: 10), $d['durasiMenit']);
                $this->assertEqualsWithDelta($d['durasiMenit'] * 60, $w->dibuka_at->diffInSeconds($w->berlaku_sampai), 1);
            }
        });
    }
}
