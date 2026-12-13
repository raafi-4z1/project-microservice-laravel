<?php

namespace Tests;

use App\Models\User;
use App\Services\Layanan;
use Bersama\Uji\KasusService;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Passport\Passport;
use Psr\Http\Message\RequestInterface;

/** Gateway dengan keenam service dipalsukan: yang diuji keputusan Gateway, bukan isi service. */
abstract class TestCase extends KasusService
{
    protected const LAYANAN = ['class', 'mapel', 'guru', 'siswa', 'karyawan', 'akademik'];

    /** @var list<array{layanan:string,method:string,path:string,isi:array,header:array,asli:RequestInterface}> */
    protected array $dikirim = [];

    /** @var null|\Closure(string,string,string,array):?array  [status, data] atau null = jawaban wajar */
    protected ?\Closure $jawab = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (self::LAYANAN as $l) {
            config(["services.{$l}" => ['base_uri' => "http://{$l}.uji", 'secret' => "rahasia-{$l}"]]);
        }
        Layanan::pakai(new Client(['handler' => $this->terima(...)]));
    }

    protected function tearDown(): void
    {
        Layanan::pakai(null);
        parent::tearDown();
    }

    private function terima(RequestInterface $r, array $opsi)
    {
        // Panggilan bersamaan membuat mod_fcgid tidur 1 detik (lihat Layanan): semuanya harus berurutan.
        $this->assertTrue($opsi[RequestOptions::SYNCHRONOUS] ?? false, "{$r->getUri()} dikirim bersamaan dengan panggilan lain");
        [$layanan, $path] = explode('/', substr($r->getUri()->getPath(), strlen('/api/')), 2) + [1 => ''];
        $method = $r->getMethod();
        if ($method === 'GET' || $method === 'DELETE') {
            parse_str($r->getUri()->getQuery(), $isi);
        } else {
            $isi = json_decode((string) $r->getBody(), true) ?? [];
        }
        $this->dikirim[] = ['layanan' => $layanan, 'method' => $method, 'path' => $path, 'isi' => $isi, 'header' => array_map(fn ($h) => $h[0], $r->getHeaders()), 'asli' => $r];
        $jawab = ($this->jawab ? ($this->jawab)($layanan, $method, $path, $isi) : null) ?? self::wajar($layanan, $method, $path, $isi);
        if ($jawab instanceof \Throwable) {
            return Create::rejectionFor($jawab);
        }
        [$kode, $data] = $jawab;

        return Create::promiseFor(new Response($kode, ['Content-Type' => 'application/json'], json_encode([
            'resCode' => $kode, 'resPhrase' => '', 'resStatus' => $kode < 300 ? 'success' : 'fail', 'resMsg' => "dari {$layanan}", 'data' => $data,
        ])));
    }

    protected static function orang(int $id = 1): array
    {
        return [
            'idGuru' => $id, 'idSiswa' => $id, 'idKaryawan' => $id, 'idKelas' => $id, 'idPelajaran' => $id, 'namaLengkap' => "Orang {$id}", 'namaKelas' => "X MIPA {$id}",
            'namaPelajaran' => "Mapel {$id}", 'email' => "orang{$id}@contoh.id", 'nisn' => "00{$id}", 'nip' => "19{$id}", 'status' => 'Aktif', 'kartuStatus' => 'aktif', 'limitSiswa' => 30,
        ];
    }

    private static function wajar(string $layanan, string $method, string $path, array $isi): array
    {
        $ids = array_map('intval', is_array($isi['ids'] ?? null) ? $isi['ids'] : explode(',', (string) ($isi['ids'] ?? '1')));

        return match (true) {
            str_ends_with($path, 'all')                           => [200, ['data' => [self::orang()], 'last_page' => 1, 'total' => 1]],
            $path === 'nama', $path === 'by-ids'                  => [200, array_map(self::orang(...), $ids)],
            $path === 'semester/aktif' && $method === 'GET'       => [200, ['tahunAjaran' => '2031/2032', 'semester' => '1']],
            $path === 'siswa-kelas/terdaftar'                     => [200, [1]],
            $path === 'nilai/angkatan/rekap'                      => [200, ['siswa' => [['siswaId' => 1, 'kelasId' => 1, 'rataRata' => 80, 'jumlahMapel' => 1, 'belumDinilai' => 0, 'nilai' => [['mapelId' => 1, 'nilaiAkhir' => 80]]]]]],
            str_starts_with($path, 'siswa/') && str_ends_with($path, 'kelas') => [200, [['siswaId' => 1, 'kelasId' => 1]]],
            $method === 'POST' && $path === ''                    => [201, self::orang()],
            $method === 'POST' && $path === 'update', $method === 'DELETE' => [202, self::orang()],
            default                                               => [200, self::orang()],
        };
    }

    /** @param array{admin?:bool,petugas?:bool,ganti?:bool} $penanda */
    protected function akun(string $role, array $penanda = [], ?string $email = null): User
    {
        return User::create([
            'name' => $role, 'email' => $email ?? strtolower($role) . bin2hex(random_bytes(4)) . '@contoh.id', 'role' => $role, 'password' => 'Rahasia123',
            'is_admin_sekolah' => $penanda['admin'] ?? false, 'is_petugas_acara' => $penanda['petugas'] ?? false, 'must_change_password' => $penanda['ganti'] ?? false,
        ]);
    }

    /** Passport::actingAs mengganti guard bawaan; login sungguhan berjalan dengan guard `web`. */
    protected function login(array $isi): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->api('POST', 'login', $isi);
    }

    protected function masuk(User $u): User
    {
        Passport::actingAs($u, [], 'api');

        return $u;
    }
}
