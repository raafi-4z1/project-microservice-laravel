<?php

namespace Tests\Properti;

use App\Models\RuangKelas;
use Bersama\Uji\Acak;
use Bersama\Uji\KasusRekaman;

class KelasTest extends KasusRekaman
{
    protected const AWALAN = 'class/';
    protected const ID     = 'idKelas';
    protected const NAMA   = 'namaKelas';

    protected function sah(int $n): array
    {
        return ['noKelas' => $n, 'tingkat' => '1', 'jurusan' => 'MIPA', 'limitSiswa' => 30];
    }

    /**
     * Dulu dua kelas bisa bernama sama (dan PATCH jurusan diam-diam mengganti nomornya). Yang dijaga untuk
     * urutan apa pun: nama = tingkat + jurusan + nomor, dan tak ada dua kelas AKTIF bernama sama.
     */
    public function test_nama_kelas_selalu_sesuai_isinya_dan_unik(): void
    {
        $bagian = fn (Acak $a) => [$a->int(1, 3), $a->int(0, 2), $a->pilih(['mipa', 'IPS'])];
        $this->untukSemua(40, fn (Acak $a) => $a->daftar(1, 10, fn ($a) => [$a->pilih(['buat', 'buat', 'ubah', 'hapus']), $a->int(0, 4), $bagian($a)]), function (array $langkah) {
            $kelas = [];
            foreach ($langkah as [$aksi, $ke, [$tingkat, $nomor, $jurusan]]) {
                if (!in_array($tingkat, [1, 2, 3], true)) {
                    return;
                }
                $nama = fn (array $k) => ['X', 'XI', 'XII'][$k[0] - 1] . ' ' . strtoupper($k[2]) . ' ' . $k[1];
                $id   = array_keys($kelas)[$ke] ?? null;
                $baru = $aksi === 'buat' ? [$tingkat, $nomor + 1, $jurusan] : null;
                if ($aksi === 'ubah' && $id) {   // nomor 0 = tak dikirim: nomor lama harus bertahan
                    $baru = [$tingkat, $nomor ?: $kelas[$id][1], $jurusan];
                }
                if ($baru) {
                    $dipakai = in_array($nama($baru), array_map($nama, array_diff_key($kelas, $aksi === 'ubah' ? [$id => 1] : [])), true);
                    [$s, $d] = $aksi === 'buat'
                        ? $this->api('POST', '', ['noKelas' => $baru[1], 'tingkat' => (string) $baru[0], 'jurusan' => $baru[2], 'limitSiswa' => 30])
                        : $this->api('POST', 'update', ['idKelas' => $id, 'tingkat' => (string) $baru[0], 'jurusan' => $baru[2]] + ($nomor ? ['noKelas' => $nomor] : []));
                    $this->assertSame($dipakai ? 409 : ($aksi === 'buat' ? 201 : 202), $s, $nama($baru));
                    if (!$dipakai) {
                        $kelas[$d['idKelas'] ?? $id] = $baru;
                    }
                } elseif ($aksi === 'hapus' && $id) {
                    $this->assertSame(202, $this->api('DELETE', (string) $id)[0]);
                    unset($kelas[$id]);
                }
                $this->assertSame(array_map($nama, $kelas), RuangKelas::orderBy('id')->pluck('nama_kelas', 'id')->all());
            }
        });
    }

    /** Dulu limitSiswa "61.99" lolos validasi lalu ditolak MySQL (500). */
    public function test_batas_siswa_selalu_bulat_1_sampai_62(): void
    {
        $this->untukSemua(40, fn (Acak $a) => $a->pilih([$a->int(-2, 65), 61.99, '30.5', '1e1', 'abc', null, [], true]), function ($batas) {
            [$s, $d] = $this->api('POST', '', ['limitSiswa' => $batas] + $this->sah(1));
            $sah = !is_bool($batas) && filter_var($batas, FILTER_VALIDATE_INT) !== false && (int) $batas >= 1 && (int) $batas <= 62;
            $this->assertSame($sah ? 201 : 422, $s, json_encode($batas));
            $sah && $this->assertSame((int) $batas, (int) RuangKelas::find($d['idKelas'])->limit_siswa);
        });
    }

    /** Saringan tingkat & jurusan = himpunan bagian yang tepat (dipakai laporan se-angkatan). */
    public function test_saringan_tingkat_dan_jurusan(): void
    {
        $this->untukSemua(10, fn (Acak $a) => $a->daftar(0, 8, fn ($a) => [$a->int(1, 3), $a->pilih(['MIPA', 'IPS'])]), function (array $kelas) {
            foreach ($kelas as $i => [$t, $j]) {
                if ($t < 1) {
                    return;
                }
                $this->api('POST', '', ['noKelas' => $i + 1, 'tingkat' => (string) $t, 'jurusan' => $j, 'limitSiswa' => 30]);
            }
            foreach ([1, 2, 3] as $t) {
                foreach (['mipa', 'IPS'] as $j) {
                    $harap = count(array_filter($kelas, fn ($k) => $k === [$t, strtoupper($j)]));
                    $this->assertSame($harap, $this->api('GET', 'all', ['tingkat' => $t, 'jurusan' => $j])[1]['total']);
                }
            }
        });
    }

    public function test_dua_admin_membuat_kelas_yang_sama_bersamaan(): void
    {
        try {
            $hasil = $this->serentak(array_fill(0, 6, ['POST', '/api/class', $this->sah(7)]));
            $this->assertEqualsCanonicalizing([201, 409, 409, 409, 409, 409], array_column($hasil, 0));
        } finally {
            $this->kosongkan();
        }
    }
}
