<?php

namespace Tests\Properti;

use Bersama\Angka;
use Bersama\HanyaGateway;
use Bersama\Tanda;
use Bersama\Uji\Acak;
use Illuminate\Support\Facades\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Kode bersama: tanda tangan Gateway <-> service dan aritmetika nilai. */
class BersamaTest extends TestCase
{
    private static function teks(Acak $a): string
    {
        return $a->pilih(['', 'a', 'b', "\n", '=', ':', '&', 'é', "\xff\xfe", 'f1:a', '0', ' x']) . $a->pilih(['', 'a', '[b]', "\nf1:a="]);
    }

    /**
     * Payload tanda tangan injektif: dua request yang beda di bagian mana pun tak pernah bertanda tangan
     * sama, sekalipun nilainya memuat pemisahnya. (v1 hanya mengikat waktu + isi: rutenya bisa diganti.)
     */
    public function test_tanda_tangan_mengikat_setiap_bagian_request(): void
    {
        $satu = fn (Acak $a) => [(string) $a->int(1, 3), str_repeat($a->pilih(['a', 'b']), 32), $a->pilih(['GET', 'POST', 'PATCH', 'DELETE']), $a->pilih(['api/guru', 'api/guru/1', "api\n/guru", 'api/guru?x']), self::teks($a)];
        $this->untukSemua(20000, fn (Acak $a) => [$satu($a), $satu($a)], function (array $p) {
            if (count($p[0]) !== 5 || count($p[1]) !== 5) {
                return;
            }
            $this->assertSame($p[0] === $p[1], Tanda::buat('r', ...$p[0]) === Tanda::buat('r', ...$p[1]));
            $this->assertNotSame(Tanda::buat('r', ...$p[0]), Tanda::buat('s', ...$p[0]), 'secret lain harus menghasilkan tanda tangan lain');
        });
    }

    /** Bentuk kanonik multipart: sama tepat bila field & berkasnya sama, apa pun urutannya. */
    public function test_kanon_multipart_injektif_dan_tak_peka_urutan(): void
    {
        $berkas = [];
        foreach (['x', 'y'] as $isi) {
            file_put_contents($berkas[$isi] = tempnam(sys_get_temp_dir(), 'uji'), $isi);
        }
        $peta = fn (Acak $a) => $a->daftar(0, 4, fn ($a) => [$a->pilih(['a', 'b', 'a[0]', 'foto', "a\nb", 'f1:a']), $a->pilih([self::teks($a), self::teks($a), 'BERKAS-x', 'BERKAS-y'])]);
        $pisah = function (array $daftar) use ($berkas): array {
            [$f, $b] = [[], []];
            foreach ($daftar as [$nama, $nilai]) {
                unset($f[$nama], $b[$nama]);
                str_starts_with($nilai, 'BERKAS-') ? $b[$nama] = new UploadedFile($berkas[$nilai[7]], 'f', null, null, true) : $f[$nama] = $nilai;
            }

            return [$f, $b];
        };
        $this->untukSemua(5000, fn (Acak $a) => [$peta($a), $peta($a)], function (array $m) use ($pisah) {
            foreach (array_merge(...$m) as $x) {
                if (count($x) !== 2) {
                    return;
                }
            }
            [[$f1, $b1], [$f2, $b2]] = array_map($pisah, $m);
            // Acuan: kumpulan pasangan nama => isi, dengan nilai yang sudah dipangkas seperti di service.
            $acuan = function ($f, $b) {
                $r = array_map(fn ($v) => 'F' . \Illuminate\Support\Str::trim($v), $f) + array_map(fn ($v) => 'B' . $v->getContent(), $b);
                ksort($r);

                return serialize($r);
            };
            $this->assertSame($acuan($f1, $b1) === $acuan($f2, $b2), Tanda::kanonMultipart($f1, $b1) === Tanda::kanonMultipart($f2, $b2));
            $this->assertSame(Tanda::kanonMultipart($f1, $b1), Tanda::kanonMultipart(array_reverse($f1, true), array_reverse($b1, true)));
        });
        array_map('unlink', $berkas);
    }

    /** Boolean false = "0" di form, dan isian bersarang menjadi nama field yang dikenali PHP. */
    public function test_ratakan_bisa_dibaca_kembali_oleh_php(): void
    {
        $nilai = fn (Acak $a) => $a->pilih([true, false, 0, 1, 'teks', '', null, 2.5, 'a&b=c', 'é']);
        $this->untukSemua(2000, fn (Acak $a) => ['a' => $nilai($a), 'b' => $a->daftar(0, 3, $nilai), 'c' => ['d' => $a->daftar(0, 2, $nilai), 'e' => $nilai($a)]], function (array $isi) {
            parse_str(implode('&', array_map(fn ($k, $v) => urlencode($k) . '=' . urlencode($v), array_keys($r = Tanda::ratakan($isi)), $r)), $kembali);
            $harap = function ($v) use (&$harap) {
                return is_array($v) ? array_filter(array_map($harap, $v), fn ($x) => $x !== []) : (is_bool($v) ? ($v ? '1' : '0') : (string) $v);
            };
            $this->assertSame($harap($isi), $kembali);
        });
    }

    /**
     * Service hanya melayani request yang ditandatangani Gateway, tepat sekali. Satu bagian saja
     * diubah (method, alamat, query, isi, nonce, waktu, secret) atau dikirim ulang -> 401.
     */
    public function test_hanya_request_asli_yang_dilayani_dan_sekali_pakai(): void
    {
        $this->withMiddleware(HanyaGateway::class);
        config(['services.accepted_secrets' => 'rahasia-lama, rahasia-baru']);
        $rusak = ['tidak', 'method', 'path', 'isi', 'nonce', 'waktu', 'kedaluwarsa', 'depan', 'secret', 'tanpa', 'nonce-cacat', 'override'];
        $this->untukSemua(400, fn (Acak $a) => ['rusak' => $a->int(0, count($rusak) - 1), 'tulis' => $a->int(0, 1), 'hari' => $a->pilih(['Senin', 'a b+c&d=é"%', '']), 'secret' => $a->int(0, 1)], function (array $m) use ($rusak) {
            Cache::flush();
            $cara   = $rusak[$m['rusak']] ?? 'tidak';
            $method = $m['tulis'] ? 'POST' : 'GET';
            $path   = $m['tulis'] ? 'api/akademik/jam' : 'api/akademik/semester/aktif';
            $isi    = $m['tulis'] ? json_encode(['hari' => $m['hari']]) : http_build_query(['x' => $m['hari']], '', '&', PHP_QUERY_RFC3986);
            $waktu  = (string) (time() + match ($cara) {
                'kedaluwarsa' => -121, 'depan' => 121, default => 0
            });
            $nonce  = $cara === 'nonce-cacat' ? str_repeat('A', 32) : bin2hex(random_bytes(16));
            $tanda  = Tanda::buat($cara === 'secret' ? 'bukan' : ['rahasia-lama', 'rahasia-baru'][$m['secret']], $waktu, $nonce, $method, $path, $isi);

            $header = ['X-Timestamp' => $cara === 'waktu' ? (string) ($waktu - 1) : $waktu, 'X-Nonce' => $cara === 'nonce' ? bin2hex(random_bytes(16)) : $nonce]
                + ($cara === 'tanpa' ? [] : ['X-Signature' => $tanda]) + ($cara === 'override' && $m['tulis'] ? ['X-HTTP-Method-Override' => 'DELETE'] : []);
            $alamat = ($cara === 'path' ? ($m['tulis'] ? 'api/akademik/acara' : 'api/akademik/semester/riwayat') : $path);
            $kirim  = $cara === 'isi' ? ($m['tulis'] ? '{"hari":"Selasa"}' : 'x=lain') : $isi;
            $metode = $cara === 'method' ? ($m['tulis'] ? 'GET' : 'DELETE') : $method;
            $server = $this->transformHeadersToServerVars($header + ['Content-Type' => 'application/json', 'Accept' => 'application/json']);
            $panggil = fn () => $metode === 'POST'
                ? $this->call('POST', "/{$alamat}", [], [], [], $server, $kirim)->status()
                : $this->call($metode, "/{$alamat}?{$kirim}", [], [], [], $server)->status();

            $status = $panggil();
            $sah = $cara === 'tidak' || ($cara === 'override' && !$m['tulis']);
            if ($sah) {
                $this->assertNotSame(401, $status, 'request asli ditolak');
                $this->assertSame(401, $panggil(), 'request yang sama diterima dua kali');
            } elseif ($cara === 'method' || $cara === 'override') {   // rute untuk method itu bisa memang tak ada
                $this->assertContains($status, [401, 405]);
            } else {
                $this->assertSame(401, $status, "lolos padahal dirusak: {$cara}");
            }
        });
    }

    /** Rata-rata: eksak, di antara nilai terkecil & terbesar, tak peka urutan, dan kosong bukan 0. */
    public function test_rata_rata(): void
    {
        $this->assertNull(Angka::rata([]));
        $this->assertNull(Angka::rata([null, null]));
        $this->untukSemua(20000, fn (Acak $a) => $a->daftar(1, 30, fn ($a) => $a->mungkin(10) ? null : $a->int(0, 10000)), function (array $sen) {
            $ada  = array_values(array_filter($sen, fn ($v) => $v !== null));
            $rata = Angka::rata(array_map(fn ($v) => $v === null ? null : $v / 100, $sen));
            if (!$ada) {
                $this->assertNull($rata);

                return;
            }
            $this->assertTrue($rata * 100 >= min($ada) - 1e-6 && $rata * 100 <= max($ada) + 1e-6);
            $this->assertSame($rata, Angka::rata(array_reverse(array_map(fn ($v) => $v / 100, $ada))));
            $selisih = 2 * ((int) round($rata * 100) * count($ada) - array_sum($ada));   // |rata - eksak| <= 1/2 sen, setengah ke atas
            $this->assertTrue($selisih > -count($ada) && $selisih <= count($ada));
        });
    }

    /** Peringkat = 1 + banyaknya nilai yang LEBIH TINGGI; seri berbagi peringkat. */
    public function test_peringkat(): void
    {
        $this->assertSame([], Angka::peringkat([]));
        $this->untukSemua(5000, fn (Acak $a) => $a->daftar(1, 12, fn ($a) => $a->int(0, 6)), function (array $n) {
            rsort($n);
            $harap = array_map(fn ($v) => 1 + count(array_filter($n, fn ($x) => $x > $v)), $n);
            $this->assertSame($harap, Angka::peringkat(array_map(fn ($v) => 70 + $v / 100, $n)));
        });
    }

    /**
     * Koneksi MySQL dipakai ulang antar-permintaan dan antar-aplikasi (Bersama\Penyambung), jadi tak boleh
     * ada kode yang menyimpan keadaan di KONEKSI: kunci bernama atau variabel sesi akan terbawa ke orang lain.
     */
    public function test_tak_ada_keadaan_yang_melekat_pada_koneksi(): void
    {
        $akar = dirname(__DIR__, 3);
        $periksa = 0;
        foreach (glob("{$akar}/*/app", GLOB_ONLYDIR) as $dir) {
            foreach ([$dir, "{$akar}/bersama/src"] as $d) {
                foreach (File::allFiles($d) as $f) {
                    if ($f->getFilename() === 'Penyambung.php') {
                        continue;
                    }
                    // Komentar dibuang dulu: menyebut larangannya bukan pelanggaran.
                    $kode = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all($f->getContents())));
                    $this->assertDoesNotMatchRegularExpression('/GET_LOCK|LOCK\s+TABLES|SET\s+(SESSION|GLOBAL|@)|TEMPORARY\s+TABLE/i', $kode, $f->getPathname());
                    $periksa++;
                }
            }
        }
        $this->assertGreaterThan(60, $periksa);
    }

    /**
     * Setelan yang diandalkan kode di ketujuh aplikasi. Log pernah disetel `single`: berkasnya tumbuh
     * berbulan-bulan padahal dokumentasi menjanjikan dibuang setelah 14 hari.
     */
    public function test_contoh_env_memuat_setelan_yang_diandalkan(): void
    {
        $env = glob(dirname(__DIR__, 3) . '/*/.env.example');
        $this->assertCount(7, $env);
        foreach ($env as $berkas) {
            foreach (['LOG_CHANNEL=stack', 'LOG_STACK=daily', 'APP_LOCALE=id', 'CACHE_STORE=database'] as $baris) {
                $this->assertContains($baris, file($berkas, FILE_IGNORE_NEW_LINES), "{$berkas}: {$baris}");
            }
        }
    }
}
