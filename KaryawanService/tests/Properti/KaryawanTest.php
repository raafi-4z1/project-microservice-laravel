<?php

namespace Tests\Properti;

use App\Models\Karyawan;
use Bersama\Uji\Acak;
use Bersama\Uji\KasusOrang;

class KaryawanTest extends KasusOrang
{
    protected const AWALAN       = 'karyawan/';
    protected const ID           = 'idKaryawan';
    protected const MODEL        = Karyawan::class;
    protected const AWALAN_KARTU = 'KAR-';

    protected function sah(int $n): array
    {
        return ['nip' => "K-{$n}", 'namaLengkap' => "Karyawan Ke {$n}", 'email' => "pribadi{$n}x@contoh.id", 'jabatan' => 'Staf'];
    }

    public function test_pin(): void
    {
        $this->periksaPin();
    }

    /** Penanda Administrator Sekolah: "false" benar-benar MENCABUT, tak dikirim = tak berubah, dan selalu boolean di JSON. */
    public function test_penanda_admin_sekolah_bisa_diberi_dan_dicabut(): void
    {
        $this->untukSemua(15, fn (Acak $a) => $a->daftar(1, 6, fn ($a) => $a->pilih([true, false, '1', '0', 1, 0, null])), function (array $kirim) {
            $id = $this->buat(1);
            $kini = false;
            foreach ($kirim as $v) {
                [$s] = $this->formulir('update', ['idKaryawan' => $id, 'jabatan' => 'Staf'] + ($v === null ? [] : ['isAdminSekolah' => $v]));
                $this->assertSame(202, $s);
                $kini = $v === null ? $kini : (bool) (int) $v;
                $this->assertSame($kini, $this->api('GET', '', ['idKaryawan' => $id])[1]['isAdminSekolah']);
                $this->assertSame($kini, $this->api('GET', 'all')[1]['data'][0]['isAdminSekolah']);
            }
        });
    }
}
