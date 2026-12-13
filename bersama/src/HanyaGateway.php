<?php

namespace Bersama;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** Service hanya melayani request bertanda tangan Gateway (lihat Tanda), sekali pakai. */
class HanyaGateway
{
    use DetectsConcurrencyErrors;

    /** Selisih jam maksimal Gateway <-> service (detik). Satu mesin; longgar untuk NTP. */
    private const JENDELA = 120;

    /** Nonce disimpan > 2x jendela supaya tak bisa dipakai ulang selama tanda tangannya sah. */
    private const TTL_NONCE = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $waktu  = (string) $request->header('X-Timestamp');
        $nonce  = (string) $request->header('X-Nonce');
        $method = $request->getRealMethod();

        // Pesan ini dipakai security-tests.ps1 sebagai penanda "mendarat di service internal".
        if (!ctype_digit($waktu) || abs(time() - (int) $waktu) > self::JENDELA) {
            return Amplop::buat('Request expired.', 401);
        }

        // Gateway selalu memakai method asli; override `_method`/header hanya mungkin dari pihak
        // lain — dan akan merutekan ke aksi yang tidak ditandatangani.
        if (!preg_match('/\A[a-f0-9]{32}\z/', $nonce) || $request->getMethod() !== $method || !$this->sah($request, $waktu, $nonce, $method)) {
            return Amplop::buat('Anda tidak memiliki akses.', 401);
        }

        // Dicek SESUDAH tanda tangan valid: pihak tanpa secret tak bisa mengisi tabel dengan nonce sampah.
        if (!$this->nonceBaru($nonce)) {
            Log::warning('Tanda tangan dipakai ulang (replay) ditolak', ['path' => $request->path(), 'method' => $method]);

            return Amplop::buat('Anda tidak memiliki akses.', 401);
        }

        Log::info('Authenticated request', ['client_ip' => $request->headers->get('X-Forwarded-For', $request->ip()), 'path' => $request->path(), 'method' => $method]);

        return $next($request);
    }

    private function sah(Request $request, string $waktu, string $nonce, string $method): bool
    {
        // Aturan SAMA dengan Gateway: POST/PATCH membawa body, method lain membawa query.
        $isi = match (true) {
            !in_array($method, ['POST', 'PATCH'], true) => (string) $request->server->get('QUERY_STRING'),
            str_contains((string) $request->header('Content-Type'), 'multipart/form-data') => Tanda::kanonMultipart($request->request->all(), $request->files->all()),
            default => $request->getContent(),
        };
        // Boleh beberapa secret (dipisah koma) selama masa rotasi.
        foreach (array_filter(array_map('trim', explode(',', config('services.accepted_secrets') ?? ''))) as $secret) {
            if (hash_equals(Tanda::buat($secret, $waktu, $nonce, $method, rawurldecode($request->getPathInfo()), $isi), (string) $request->header('X-Signature'))) {
                return true;
            }
        }

        return false;
    }

    /** true = nonce baru (dicatat); false = sudah pernah dipakai. Diulang bila kena deadlock. */
    private function nonceBaru(string $nonce): bool
    {
        for ($ke = 1; ; $ke++) {
            try {
                $baru = Cache::add("hmac-nonce:{$nonce}", 1, self::TTL_NONCE);
                break;
            } catch (\Throwable $e) {
                if ($ke >= 3 || !$this->causedByConcurrencyError($e)) {
                    throw $e;
                }
                usleep(random_int(2, 10) * 1000 * $ke);
            }
        }

        // Store database tak menghapus baris kedaluwarsa sendiri: sapu sesekali. Gagal (mis. kalah
        // deadlock) tak apa — undian berikutnya mengulang.
        if (random_int(1, 50) === 1 && config('cache.default') === 'database') {
            try {
                DB::table(config('cache.stores.database.table'))
                    ->where('key', 'like', Cache::getStore()->getPrefix() . 'hmac-nonce:%')
                    ->where('expiration', '<', time())
                    ->delete();
            } catch (\Throwable) {
            }
        }

        return $baru;
    }
}
