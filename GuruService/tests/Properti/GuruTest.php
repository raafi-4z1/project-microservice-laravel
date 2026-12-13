<?php

namespace Tests\Properti;

use App\Models\Guru;
use Bersama\Uji\KasusOrang;

class GuruTest extends KasusOrang
{
    protected const AWALAN       = 'guru/';
    protected const ID           = 'idGuru';
    protected const MODEL        = Guru::class;
    protected const AWALAN_KARTU = 'GUR-';

    protected function sah(int $n): array
    {
        return [
            'nik' => "3201{$n}", 'nip' => "1980{$n}", 'namaLengkap' => "Orang Ke {$n}", 'email' => "pribadi{$n}x@contoh.id", 'telephone' => '0812', 'jenisKelamin' => 'Perempuan',
            'tempatLahir' => 'Solo', 'tanggalLahir' => '1990-01-02', 'alamat' => 'Jl. Mawar', 'statusKepegawaian' => 'PNS', 'tanggalMasuk' => '2020-07-01',
            'jabatan' => 'Guru', 'pendidikanTerakhir' => 'S1', 'jurusan' => 'Fisika', 'universitas' => 'UNS', 'tahunLulus' => '2012', 'foto' => self::foto(),
        ];
    }

    public function test_pin(): void
    {
        $this->periksaPin();
    }
}
