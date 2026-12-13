<?php

namespace Bersama\Uji;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;

/** Guru, siswa, karyawan: identitas unik, pemulihan, foto, kartu, dan PIN. */
abstract class KasusOrang extends KasusRekaman
{
    protected const NAMA = 'namaLengkap';

    /** @var class-string<\Bersama\Orang> */
    protected const MODEL = \Bersama\Orang::class;

    /** Kolom nomor induk yang unik di JSON. */
    protected const NOMOR = 'nip';
    protected const AWALAN_KARTU = '';

    /** Kolom pribadi yang tak boleh bisa dicari lewat search_publik. */
    protected const PRIBADI = 'email';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    protected function simpan(array $isi): array
    {
        return $this->formulir('', $isi);
    }

    protected static function foto(int $lebar = 360, int $tinggi = 480): UploadedFile
    {
        return UploadedFile::fake()->image('foto.png', $lebar, $tinggi);
    }

    private function tabel(): string
    {
        return (new (static::MODEL))->getTable();
    }

    /**
     * Daftar/ubah/hapus dalam urutan apa pun, dibandingkan dengan model sederhana di memori. Yang dijaga:
     * email & nomor induk tak pernah dobel (422, bukan 500), mendaftarkan lagi email yang dihapus
     * memulihkan BARIS yang sama, email tak bisa diubah, dan setiap foto di disk punya pemilik.
     */
    public function test_identitas_foto_dan_pemulihan_untuk_urutan_operasi_apa_pun(): void
    {
        $this->untukSemua(18, fn (Acak $a) => $a->daftar(1, 9, fn ($a) => [$a->pilih(['daftar', 'daftar', 'ubah', 'hapus']), $a->int(1, 3), $a->int(1, 3), $a->int(0, 1)]), function (array $langkah) {
            Storage::fake('private');
            $orang = [];   // email ke-n => [id, nomor ke-, aktif]
            foreach ($langkah as [$aksi, $e, $n, $foto]) {
                if ($e < 1 || $n < 1) {
                    return;
                }
                $kini    = $orang[$e] ?? null;
                $bentrok = array_filter($orang, fn ($o, $k) => $k !== $e && $o['nomor'] === $n, ARRAY_FILTER_USE_BOTH) !== [];
                $isi     = ['email' => "orang{$e}@contoh.id"] + $this->sah($n);
                unset($isi['foto']);
                if ($aksi === 'daftar') {
                    [$s, $d] = $this->formulir('', $isi + ['foto' => self::foto()]);
                    if (($kini['aktif'] ?? false) || $bentrok) {
                        $this->assertSame(422, $s);
                        continue;
                    }
                    $this->assertSame(201, $s);
                    $this->assertSame($kini !== null, $d['dipulihkan']);
                    $kini && $this->assertSame($kini['id'], $d[static::ID], 'pemulihan harus memakai id lama supaya riwayatnya tertaut');
                    $orang[$e] = ['id' => $d[static::ID], 'nomor' => $n, 'aktif' => true];
                } elseif ($kini && $aksi === 'hapus') {
                    $this->assertSame($kini['aktif'] ? 202 : 404, $this->api('DELETE', (string) $kini['id'])[0]);
                    $orang[$e]['aktif'] = false;
                } elseif ($kini && $aksi === 'ubah') {
                    [$s] = $this->formulir('update', [static::ID => $kini['id'], 'email' => 'lain@contoh.id'] + $isi + ($foto ? ['foto' => self::foto(400, 500)] : []));
                    $this->assertSame($bentrok ? 422 : ($kini['aktif'] ? 202 : 404), $s);
                    if ($s === 202) {
                        $orang[$e]['nomor'] = $n;
                    }
                }
                $this->periksaKeadaan($orang);
            }
        });
    }

    private function periksaKeadaan(array $orang): void
    {
        $baris = DB::table($this->tabel())->get();
        $this->assertCount(count($orang), $baris);
        foreach ($orang as $e => $o) {
            $b = $baris->firstWhere('id', $o['id']);
            $this->assertSame("orang{$e}@contoh.id", $b->email);
            $this->assertSame($o['aktif'], $b->deleted_at === null);
            $this->assertSame($o['aktif'] ? 200 : 404, $this->api('GET', 'lookup', ['email' => $b->email])[0]);
        }
        $this->fotoPunyaPemilik();
    }

    /** Berkas di disk = path di database: tak ada foto yatim, tak ada baris yang menunjuk berkas hilang. */
    private function fotoPunyaPemilik(): void
    {
        $diDb   = DB::table($this->tabel())->whereNotNull('foto')->pluck('foto')->sort()->values()->all();
        $diDisk = collect(Storage::disk('private')->allFiles())->sort()->values()->all();
        $this->assertSame($diDb, $diDisk);
    }

    /** Dulu foto lama dihapus SEBELUM database berubah: satu galat saja dan fotonya hilang selamanya. */
    public function test_database_gagal_tak_meninggalkan_foto_yatim_atau_hilang(): void
    {
        $this->sekali(function () {
            $id    = $this->formulir('', ['foto' => self::foto()] + $this->sah(1))[1][static::ID];
            $gagal = true;
            (static::MODEL)::saving(function () use (&$gagal) {
                $gagal && throw new \RuntimeException('database mati');
            });
            $this->post('/api/' . static::AWALAN . 'update', [static::ID => $id, 'foto' => self::foto(400, 500)], ['Accept' => 'application/json'])->assertStatus(500)->assertDontSee('database mati');
            $this->fotoPunyaPemilik();
            $this->post('/api/' . static::AWALAN, ['foto' => self::foto()] + $this->sah(2), ['Accept' => 'application/json'])->assertStatus(500);
            $this->fotoPunyaPemilik();
            $gagal = false;
            $this->assertSame(202, $this->formulir('update', [static::ID => $id, 'foto' => self::foto(400, 500)])[0]);
            $this->fotoPunyaPemilik();
        });
    }

    /** Foto apa pun yang diterima tersimpan 360x480; di luar batas dimensi ditolak sebelum di-decode. */
    public function test_foto_selalu_berukuran_tetap_atau_ditolak(): void
    {
        $this->untukSemua(10, fn (Acak $a) => [$a->pilih([359, 360, 500, 1200]), $a->pilih([479, 480, 700, 1500]), $a->int(1, 900)], function (array $m) {
            [$l, $t, $n] = $m;
            if ($l < 1 || $t < 1) {
                return;
            }
            [$s, $d] = $this->formulir('', ['foto' => self::foto($l, $t)] + $this->sah($n + 1));
            $this->assertSame($l >= 360 && $t >= 480 ? 201 : 422, $s, "{$l}x{$t}");
            if ($s === 201) {
                $r = $this->get('/api/' . static::AWALAN . "foto/{$d[static::ID]}")->assertOk();
                $this->assertSame('image/webp', $r->headers->get('Content-Type'));
                $this->assertStringContainsString('private', $r->headers->get('Cache-Control'));
                $gambar = ImageManager::gd()->read($r->getContent());
                $this->assertSame([360, 480], [$gambar->width(), $gambar->height()]);
            }
        });
    }

    /** foto=1: versinya ada tepat bila berkasnya ada, dan berubah setiap foto diganti (klien menyimpan gambar menurut URL). */
    public function test_versi_foto_ada_tepat_bila_berkasnya_ada_dan_berubah_saat_diganti(): void
    {
        $this->sekali(function () {
            $id = $this->formulir('', ['foto' => self::foto()] + $this->sah(1))[1][static::ID];
            $versi = fn () => $this->api('GET', 'all', ['foto' => 1])[1]['data'][0]['versiFoto'];
            $lama = $versi();
            $this->assertNotEmpty($lama);
            $this->assertSame($lama, $versi());
            $this->formulir('update', [static::ID => $id, 'foto' => self::foto(400, 500)]);
            $this->assertNotSame($lama, $versi());
            Storage::disk('private')->delete(Storage::disk('private')->allFiles());
            $this->assertNull($versi());
            $this->assertNull($this->api('GET', '', [static::ID => $id])[1]['foto'], 'berkas hilang = null, bukan 500');
            $this->assertSame(404, $this->api('GET', "foto/{$id}")[0]);
            $this->assertSame(422, $this->api('GET', 'all', ['foto' => 1, 'per_page' => 26])[0]);
        });
    }

    /**
     * Dulu kolom pribadi dibuang dari respons tapi tetap BISA DICARI: ada/tidaknya hasil memulihkan
     * NISN atau email huruf demi huruf.
     */
    public function test_pencarian_publik_tak_membocorkan_kolom_pribadi(): void
    {
        $this->untukSemua(15, fn (Acak $a) => [$a->int(1, 9), $a->int(0, 8), $a->int(3, 12)], function (array $m) {
            [$n, $awal, $panjang] = $m;
            $isi = $this->sah($n + 1);
            $this->buat($n + 1);
            $potong = substr((string) $isi[static::PRIBADI], $awal, $panjang);
            if ($potong === '' || collect($isi)->except([static::PRIBADI, 'foto'])->contains(fn ($v) => str_contains(strtolower((string) $v), strtolower($potong)))) {
                return;
            }
            $this->assertSame(1, $this->api('GET', 'all', ['search' => $potong])[1]['total']);
            $this->assertSame(0, $this->api('GET', 'all', ['search' => $potong, 'search_publik' => 1])[1]['total'], "\"{$potong}\" terbaca lewat pencarian publik");
        });
    }

    /** Kartu: hanya UID terakhir yang dikenali; kartu yang diblokir tetap dikenali tapi berstatus tak aktif. */
    public function test_hanya_kartu_terakhir_yang_dikenali(): void
    {
        $this->untukSemua(12, fn (Acak $a) => $a->daftar(1, 6, fn ($a) => $a->pilih(['terbitkan', 'terbitkan', 'hilang', 'blokir'])), function (array $langkah) {
            $id = $this->buat(1);
            [$uid, $status, $mati] = [null, null, []];
            foreach ($langkah as $aksi) {
                if ($aksi === 'terbitkan') {
                    [$s, $d] = $this->api('POST', 'kartu/terbitkan', [static::ID => $id]);
                    $this->assertSame(200, $s);
                    $this->assertStringStartsWith(static::AWALAN_KARTU, $d['kartuUid']);
                    $uid && $mati[] = $uid;
                    [$uid, $status] = [$d['kartuUid'], 'aktif'];
                } else {
                    $this->assertSame($uid ? 200 : 422, $this->api('POST', 'kartu/blokir', [static::ID => $id, 'status' => $aksi])[0]);
                    $status = $uid ? $aksi : null;
                }
                if ($uid) {
                    $this->assertSame($status, $this->api('GET', 'lookup-kartu', ['uid' => $uid])[1]['kartuStatus']);
                }
                foreach ($mati as $lama) {
                    $this->assertSame(404, $this->api('GET', 'lookup-kartu', ['uid' => $lama])[0]);
                }
            }
        });
    }

    /** Dua pendaftaran bersamaan untuk email/nomor yang sama: tepat satu yang jadi, sisanya 4xx (dulu 500). */
    public function test_pendaftaran_bersamaan_hanya_satu_yang_jadi(): void
    {
        try {
            $hasil = $this->serentak(array_fill(0, 6, ['POST', '/api/' . rtrim(static::AWALAN, '/'), ['foto' => 'BERKAS'] + $this->sah(1)]));
            $kode = array_count_values(array_column($hasil, 0));
            $this->assertSame(1, $kode[201] ?? 0, json_encode($kode));
            $this->assertSame(1, DB::table($this->tabel())->count());
        } finally {
            $this->kosongkan();
        }
    }

    /** PIN & path berkas tak pernah keluar lewat endpoint mana pun. */
    public function test_rahasia_tak_pernah_keluar(): void
    {
        $this->sekali(function () {
            $id = $this->formulir('', ['foto' => self::foto()] + $this->sah(1))[1][static::ID];
            if (DB::getSchemaBuilder()->hasColumn($this->tabel(), 'pin_hash')) {
                DB::table($this->tabel())->update(['pin_hash' => 'RAHASIA-PIN']);
            }
            foreach ([['GET', '', [static::ID => $id]], ['GET', 'all', ['foto' => 1]], ['GET', 'nama', []], ['GET', 'lookup', ['email' => $this->sah(1)['email']]], ['POST', 'update', [static::ID => $id, 'alamat' => 'Baru']], ['POST', 'kartu/terbitkan', [static::ID => $id]]] as $p) {
                $isi = json_encode($this->api(...$p)[1], JSON_UNESCAPED_SLASHES);
                $this->assertStringNotContainsString('RAHASIA-PIN', $isi);
                $this->assertStringNotContainsString('profiles/', $isi);
            }
        });
    }

    /** PIN pegawai: diterima tepat bila 4-6 digit, dan hanya PIN terakhir yang cocok. */
    protected function periksaPin(): void
    {
        $this->untukSemua(12, fn (Acak $a) => $a->daftar(1, 4, fn ($a) => $a->pilih(['1234', '123456', '0000', '123', '1234567', '12a4', "1234\n", '', '١٢٣٤'])), function (array $daftar) {
            $nip = $this->sah(1)['nip'];
            $id  = $this->buat(1);
            $kini = null;
            $this->assertSame(422, $this->api('POST', 'pin/verify', ['nip' => $nip, 'pin' => '1234'])[0], 'PIN belum diatur');
            foreach ($daftar as $pin) {
                // TrimStrings memangkas spasi & baris baru sebelum controller melihatnya.
                $sah = preg_match('/\A[0-9]{4,6}\z/', trim($pin)) === 1;
                $this->assertSame($sah ? 200 : 422, $this->api('POST', 'pin/set', [static::ID => $id, 'pin' => $pin])[0], json_encode($pin));
                $kini = $sah ? trim($pin) : $kini;
                foreach (['1234', '123456', '0000', '9999'] as $coba) {
                    $this->assertSame($kini === null ? 422 : ($coba === $kini ? 200 : 401), $this->api('POST', 'pin/verify', ['nip' => $nip, 'pin' => $coba])[0]);
                }
            }
        });
    }
}
