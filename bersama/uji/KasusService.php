<?php

namespace Bersama\Uji;

use Bersama\HanyaGateway;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;

/** Dasar uji setiap aplikasi: database `uji_*` sendiri dan pemanggil API yang menganggap 5xx selalu pelanggaran. */
abstract class KasusService extends TestCase
{
    use DbUji, Properti {
        DbUji::isolasi insteadof Properti;
    }

    /** Awalan rute sesudah `api/`, mis. `guru/`. */
    protected const AWALAN = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanDbUji();
        // Tanda tangan HMAC punya ujinya sendiri (BersamaTest); di sini yang diuji logika di belakangnya.
        $this->withoutMiddleware(HanyaGateway::class);
    }

    /** @return array{0:int,1:mixed,2:?string} [status, data, pesan] */
    protected function api(string $method, string $url, array $isi = [], array $header = []): array
    {
        $alamat = '/api/' . static::AWALAN . $url;
        $r = $method === 'GET'
            ? $this->getJson($alamat . ($isi ? '?' . http_build_query($isi) : ''), $header)
            : $this->json($method, $alamat, $isi, $header);

        return $this->periksa($r, "{$method} {$url} " . json_encode($isi, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** Seperti api(), tapi multipart (untuk berkas). */
    protected function formulir(string $url, array $isi, array $header = []): array
    {
        return $this->periksa($this->post('/api/' . static::AWALAN . $url, $isi, ['Accept' => 'application/json'] + $header), "POST {$url} (multipart)");
    }

    private function periksa(TestResponse $r, string $apa): array
    {
        $this->assertLessThan(500, $r->status(), "{$apa} -> {$r->status()} " . substr((string) $r->getContent(), 0, 2000));
        $isi = json_decode((string) $r->getContent(), true);

        return [$r->status(), $isi['data'] ?? null, $isi['resMsg'] ?? null];
    }
}
