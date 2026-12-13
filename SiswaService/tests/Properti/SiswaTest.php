<?php

namespace Tests\Properti;

use App\Models\Siswa;
use Bersama\Uji\Acak;
use Bersama\Uji\KasusOrang;

class SiswaTest extends KasusOrang
{
    protected const AWALAN       = 'siswa/';
    protected const ID           = 'idSiswa';
    protected const MODEL        = Siswa::class;
    protected const NOMOR        = 'nisn';
    protected const PRIBADI      = 'nisn';
    protected const AWALAN_KARTU = 'SIS-';

    protected function sah(int $n): array
    {
        return [
            'nisn' => "00{$n}5678{$n}", 'namaLengkap' => "Siswa Ke {$n}", 'email' => "siswa{$n}x@contoh.id", 'telephone' => '0812', 'jenisKelamin' => 'Laki-Laki',
            'tempatLahir' => 'Solo', 'tanggalLahir' => '2010-01-02', 'tanggalMasuk' => '2025-07-01', 'alamat' => 'Jl. Melati', 'namaIbu' => 'Ibu', 'foto' => self::foto(),
        ];
    }

    /** by-ids (dipakai roster & peringkat): tepat siswa aktif yang diminta, dengan statusnya. Yang dipulihkan kembali berstatus Aktif. */
    public function test_by_ids_dan_status_saat_dipulihkan(): void
    {
        $this->untukSemua(10, fn (Acak $a) => $a->daftar(1, 5, fn ($a) => $a->pilih(['Aktif', 'Lulus', 'Pindah', 'hapus', 'pulih'])), function (array $nasib) {
            $harap = [];
            foreach ($nasib as $i => $n) {
                $id = $this->buat($i + 1);
                if (in_array($n, ['hapus', 'pulih'], true)) {
                    $this->api('POST', 'update', ['idSiswa' => $id, 'status' => 'Pindah', 'statusDate' => '2026-01-01']);
                    $this->api('DELETE', (string) $id);
                    if ($n === 'hapus') {
                        continue;
                    }
                    $this->assertSame($id, $this->buat($i + 1));
                    $this->assertNull(Siswa::find($id)->status_date);
                } else {
                    $this->api('POST', 'update', ['idSiswa' => $id, 'status' => $n]);
                }
                $harap[$id] = $n === 'pulih' ? 'Aktif' : $n;
            }
            [$s, $d] = $this->api('POST', 'by-ids', ['ids' => [...array_keys($harap), 999999]]);
            $this->assertSame(200, $s);
            $dapat = array_column($d, 'status', 'idSiswa');
            ksort($dapat);
            $this->assertSame($harap, $dapat);
        });
        $this->assertSame(422, $this->api('POST', 'by-ids', ['ids' => range(1, 1001)])[0]);
    }
}
