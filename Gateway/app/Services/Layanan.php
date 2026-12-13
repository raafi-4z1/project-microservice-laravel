<?php

namespace App\Services;

use Bersama\Tanda;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Klien ke satu service internal. Setiap request ditandatangani dan sekali pakai (lihat Bersama\Tanda).
 *
 * Panggilan sengaja BERURUTAN. Ketujuh aplikasi berbagi satu kumpulan proses php-cgi, dan mod_fcgid
 * tidur 1 detik setiap kali semua prosesnya sibuk: tiga panggilan bersamaan selesai dalam 1.200 ms,
 * berurutan 200 ms. Yang menghemat waktu adalah mengurangi JUMLAH panggilan, bukan menumpuknya.
 */
final class Layanan
{
    /** Batas per_page di service berlaku juga untuk panggilan internal; kalau tidak, batas itu tak berarti. */
    private const PER_HALAMAN = 200;

    /** Penjaga agar paging tak berjalan tanpa henti bila meta paginasinya rusak. */
    private const MAKS_HALAMAN = 100;

    /** `?ids=` dibatasi 4000 karakter dan by-ids 1000 id di service. */
    private const ID_PER_PANGGILAN = 500;

    /** Satu klien untuk semua service: koneksi ke host yang sama dipakai ulang dalam satu request. */
    private static ?Client $http = null;

    private function __construct(private string $nama)
    {
    }

    public static function dari(string $nama): self
    {
        return new self($nama);
    }

    /** Untuk uji: ganti klien HTTP-nya. null = kembali ke bawaan. */
    public static function pakai(?Client $http): void
    {
        self::$http = $http;
    }

    /** Isi `data` dari GET yang berhasil, atau null bila service menolak. */
    public function data(string $path = '', array $query = []): ?array
    {
        $isi = self::isi($this->kirim('GET', $path, $query));

        return ($isi['resCode'] ?? null) === 200 && is_array($isi['data'] ?? null) ? $isi['data'] : null;
    }

    public function kirim(string $method, string $path = '', array $isi = [], array $header = []): Response
    {
        // `_method` dari klien jangan ikut: di service ia mengubah method rute, sehingga request bisa
        // mendarat di aksi lain dari yang ditandatangani.
        unset($isi['_method']);

        $path  = trim("api/{$this->nama}/{$path}", '/');
        $query = '';
        $opsi  = ['http_errors' => false, 'timeout' => 30, 'connect_timeout' => 5];
        if (!in_array($method, ['POST', 'PATCH'], true)) {
            $isiTanda = http_build_query($isi, '', '&', PHP_QUERY_RFC3986);
            $query    = $isiTanda === '' ? '' : "?{$isiTanda}";
        } elseif ($berkas = array_filter($rata = Tanda::ratakan($isi), fn ($v) => $v instanceof UploadedFile)) {
            $isiTanda          = Tanda::kanonMultipart(array_diff_key($rata, $berkas), $berkas);
            $opsi['multipart'] = array_map($this->bagian(...), array_keys($rata), $rata);
        } else {
            $isiTanda = $opsi['body'] = json_encode($isi, JSON_THROW_ON_ERROR);
            $header['Content-Type'] = 'application/json';
        }

        $waktu = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $opsi['headers'] = array_map('strval', $header) + [
            'X-Timestamp'     => $waktu,
            'X-Nonce'         => $nonce,
            'X-Signature'     => Tanda::buat((string) config("services.{$this->nama}.secret"), $waktu, $nonce, $method, $path, $isiTanda),
            'X-Forwarded-For' => (string) request()->ip(),
        ];
        self::$http ??= new Client;

        $r = self::$http->request($method, rtrim((string) config("services.{$this->nama}.base_uri"), '/') . "/{$path}{$query}", $opsi);

        return new Response((string) $r->getBody(), $r->getStatusCode(), ['Content-Type' => $r->getHeaderLine('Content-Type') ?: 'application/octet-stream']);
    }

    /** JSON sebuah respons (dari service maupun dari Gateway sendiri); [] bila bukan JSON. */
    public static function isi(?\Symfony\Component\HttpFoundation\Response $r): array
    {
        $isi = json_decode((string) $r?->getContent(), true);

        return is_array($isi) ? $isi : [];
    }

    /**
     * Seluruh baris dari daftar berpaginasi.
     *
     * @return array|null null bila ada halaman yang gagal
     */
    public function semua(string $path, array $query = []): ?array
    {
        $baris = [];
        for ($hal = 1, $akhir = 1; $hal <= $akhir; $hal++) {
            if (($isi = $this->data($path, $query + ['per_page' => self::PER_HALAMAN, 'page' => $hal])) === null) {
                return null;
            }
            $akhir = (int) ($isi['last_page'] ?? 1);
            if ($akhir > self::MAKS_HALAMAN) {
                // Jangan diam: data yang kurang terlihat seperti "semua sudah terdaftar", bukan galat.
                $hal === 1 && Log::warning('Daftar terpotong di batas halaman.', ['service' => $this->nama, 'path' => $path, 'last_page' => $akhir]);
                $akhir = self::MAKS_HALAMAN;
            }
            array_push($baris, ...$isi['data']);
        }

        return $baris;
    }

    /** Baris {id, nama} menurut id, TERMASUK yang sudah dihapus; null bila service-nya bermasalah atau mati. */
    public function nama(array $ids): ?array
    {
        try {
            return $this->bertahap($ids, fn ($bagian) => $this->data('nama', ['ids' => implode(',', $bagian)]));
        } catch (GuzzleException) {
            return null;
        }
    }

    /** Info siswa AKTIF maupun tidak (bukan yang dihapus) menurut id. */
    public function menurutId(array $ids): ?array
    {
        return $this->bertahap($ids, function ($bagian) {
            $isi = self::isi($this->kirim('POST', 'by-ids', ['ids' => $bagian]));

            return ($isi['resCode'] ?? null) === 200 ? $isi['data'] : null;
        });
    }

    /** @param callable(list<int>):?array $ambil */
    private function bertahap(array $ids, callable $ambil): ?array
    {
        $hasil = [];
        foreach (array_chunk($ids, self::ID_PER_PANGGILAN) as $bagian) {
            if (($baris = $ambil($bagian)) === null) {
                return null;
            }
            array_push($hasil, ...$baris);
        }

        return $hasil;
    }

    private function bagian(string $nama, string|UploadedFile $nilai): array
    {
        return is_string($nilai) ? ['name' => $nama, 'contents' => $nilai] : [
            'name'     => $nama,
            'contents' => fopen($nilai->getRealPath() ?: $nilai->getPathname(), 'r'),
            'filename' => $nilai->getClientOriginalName(),
            'headers'  => ['Content-Type' => $nilai->getMimeType()],
        ];
    }
}
