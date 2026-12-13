<?php

namespace Tests\Properti;

use App\Services\Layanan;
use Bersama\Tanda;
use Bersama\Uji\Acak;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Klien ke service: tanda tangannya sesuai dengan yang benar-benar dikirim, dan daftar panjang tak pernah terpotong diam-diam. */
class LayananTest extends TestCase
{
    /**
     * Tanda tangan dihitung ulang dari BYTE yang terkirim, dengan cara service membacanya. Nilai berisi
     * spasi, &, =, %, aksara non-ASCII, boolean, dan isian bersarang dulu membuat keduanya berselisih (401).
     */
    public function test_tanda_tangan_sesuai_dengan_yang_terkirim(): void
    {
        file_put_contents($tmp = tempnam(sys_get_temp_dir(), 'uji'), "\x89PNG\r\n--batas\r\n");
        $nilai = fn (Acak $a) => $a->pilih(['a', 'a b+c&d=é"%', ' tepi ', '', 0, 1, true, false, null, 2.5, "baris\r\nbaru", '日本', ['x', 'y z'], ['k' => ['n' => false]]]);
        $this->untukSemua(300, fn (Acak $a) => [$a->pilih(['GET', 'POST', 'PATCH', 'DELETE']), $a->daftar(0, 5, fn ($a) => [$a->pilih(['p', 'q r', 'é', '_method', 'foto2']), $nilai($a)]), $a->int(0, 1)], function (array $m) use ($tmp) {
            [$method, $daftar, $berkas] = $m;
            $isi = [];
            foreach ($daftar as $d) {
                if (count($d) !== 2) {
                    return;
                }
                $isi[$d[0]] = $d[1];
            }
            $berkas = $berkas && $method === 'POST';
            $this->dikirim = [];
            Layanan::dari('guru')->kirim($method, 'a/b', $isi + ($berkas ? ['foto' => new UploadedFile($tmp, 'é "x".png', null, null, true)] : []));
            $r = $this->dikirim[0]['asli'];
            $h = fn ($n) => $r->getHeaderLine($n);

            if ($berkas) {
                [$f, $b] = $this->bacaMultipart($r);
                $this->assertArrayHasKey('foto', $b);
                $this->assertArrayNotHasKey('_method', $f, '_method mengganti rute di service');
                $bytes = Tanda::kanonMultipart($f, $b);
            } else {
                $bytes = in_array($method, ['POST', 'PATCH'], true) ? (string) $r->getBody() : $r->getUri()->getQuery();
                $this->assertStringNotContainsString('_method', $bytes);
            }
            $this->assertSame(Tanda::buat('rahasia-guru', $h('X-Timestamp'), $h('X-Nonce'), $method, 'api/guru/a/b', $bytes), $h('X-Signature'));
        });
        unlink($tmp);
    }

    /** Baca multipart seperti PHP: nama bersarang menjadi array, nilai dipangkas belakangan oleh kanonMultipart. */
    private function bacaMultipart($r): array
    {
        preg_match('/boundary="?([^";]+)/', $r->getHeaderLine('Content-Type'), $x);
        [$pasang, $berkas] = [[], []];
        foreach (array_slice(explode("--{$x[1]}", (string) $r->getBody()), 1, -1) as $bagian) {
            [$kepala, $isi] = explode("\r\n\r\n", substr($bagian, 2, -2), 2);
            preg_match('/name="([^"]*)"/', $kepala, $n);
            if (str_contains($kepala, 'filename=')) {
                file_put_contents($t = tempnam(sys_get_temp_dir(), 'uji'), $isi);
                $berkas[$n[1]] = new UploadedFile($t, 'f', null, null, true);
            } else {
                $pasang[] = urlencode($n[1]) . '=' . urlencode($isi);
            }
        }
        // parse_str mengganti spasi di nama dengan _, sama dengan $_POST.
        parse_str(implode('&', $pasang), $field);

        return [array_combine(array_map(fn ($k) => $k === 'q_r' ? 'q r' : $k, array_keys($field)), $field), $berkas];
    }

    public function test_nonce_tak_pernah_berulang(): void
    {
        for ($i = 0; $i < 500; $i++) {
            Layanan::dari('guru')->kirim('GET', 'all');
        }
        $this->assertCount(500, array_unique(array_map(fn ($d) => $d['header']['X-Nonce'], $this->dikirim)));
    }

    /** semua(): setiap baris tepat sekali dan berurutan, berapa pun jumlahnya; satu halaman gagal = null, bukan data kurang. */
    public function test_semua_halaman_diambil_lengkap_atau_tidak_sama_sekali(): void
    {
        $this->untukSemua(60, fn (Acak $a) => [$a->pilih([0, 1, 199, 200, 201, 1000, $a->int(0, 5000)]), $a->int(0, 30)], function (array $m) {
            [$n, $rusak] = $m;
            $akhir = max(1, (int) ceil($n / 200));
            $this->jawab = fn ($l, $method, $path, $q) => (int) $q['page'] === $rusak ? [500, []] : [200, [
                'data' => array_map(fn ($i) => ['id' => $i], $n ? array_slice(range(1, $n), ($q['page'] - 1) * $q['per_page'], $q['per_page']) : []), 'last_page' => $akhir,
            ]];
            $hasil = Layanan::dari('siswa')->semua('all');
            $rusak >= 1 && $rusak <= $akhir ? $this->assertNull($hasil) : $this->assertSame($n ? range(1, $n) : [], array_column($hasil, 'id'));
        });
    }

    /**
     * Nama disisipkan di ketiga bentuk respons (datar, berpaginasi, objek berisi `siswa`); service nama yang
     * mati tak menggagalkan respons; dan jumlah panggilan tetap per JENIS, bukan per baris.
     */
    public function test_nama_disisipkan_tanpa_menggagalkan_respons(): void
    {
        $this->untukSemua(60, fn (Acak $a) => [$a->daftar(0, 12, fn ($a) => [$a->int(0, 5), $a->int(1, 3), $a->int(1, 3)]), $a->int(0, 1), $a->pilih(['tidak', 'guru', 'mapel', 'class'])], function (array $m) {
            [$daftar, $riwayat, $mati] = $m;
            $baris = array_map(fn ($b) => ['guruId' => $b[0] ?: null, 'mapelId' => $b[1], 'kelasId' => $b[2], 'lain' => 'tetap'], $daftar);
            $this->masuk($this->akun('SuperAdmin'));
            $this->jawab = fn ($l, $method, $path, $isi) => match (true) {
                $l === $mati => new ConnectException('mati', new Request('GET', '/')),
                $path === 'nama' => [200, array_map(self::orang(...), array_filter(explode(',', $isi['ids']), fn ($id) => $id !== '3'))],
                default => [200, $riwayat ? ['data' => $baris, 'total' => count($baris)] : $baris],
            };
            $this->dikirim = [];
            [$s, $d] = $this->api('GET', $riwayat ? 'akademik/guru/1/mapel/riwayat' : 'akademik/guru/1/mapel');
            $this->assertSame(200, $s);
            if ($riwayat) {
                $this->assertSame(count($baris), $d['total']);
                $d = $d['data'];
            }
            $harap = array_map(function ($b) use ($mati) {
                foreach (['guru' => ['guruId', 'namaGuru', 'Orang '], 'mapel' => ['mapelId', 'namaMapel', 'Mapel '], 'class' => ['kelasId', 'namaKelas', 'X MIPA ']] as $l => [$id, $nama, $teks]) {
                    if ($l !== $mati && $b[$id]) {
                        $b[$nama] = $b[$id] === 3 ? null : $teks . $b[$id];   // 3 = id yang tak dikenal service
                    }
                }

                return $b;
            }, $baris);
            $this->assertSame($harap, $d);
            $this->assertLessThanOrEqual(4, count($this->dikirim));
        });
    }
}
