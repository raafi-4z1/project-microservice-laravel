<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\Request;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;

/**
 * Pastikan request datang dari Gateway: tanda tangan HMAC v2.
 *
 * Yang ditandatangani (WAJIB identik dengan ConsumeMicroserviceService di Gateway):
 *   "{X-Timestamp}\n{X-Nonce}\n{METHOD asli}\n{path}\n{sha256(isi kanonik)}"
 *   isi kanonik: GET/DELETE = http_build_query(query); JSON = body mentah;
 *                multipart = JSON {field: nilai (di-trim), berkas: sha256 per berkas}.
 *
 * Dulu hanya "{timestamp}{body}": method & path tak ikut (tanda tangan GET tanpa parameter
 * sah juga untuk DELETE tanpa parameter di service yang sama), multipart ditandatangani
 * kosong (isi & berkas bebas diganti), dan tanda tangan bisa dipakai ulang 5 menit.
 * Kini jendela 120 dtk + nonce sekali pakai.
 */
class AuthenticateAccessMiddleware
{
    use ApiResponser, DetectsConcurrencyErrors;

    /** Selisih jam maksimal Gateway <-> service (detik). Satu mesin; longgar untuk NTP. */
    private const JENDELA = 120;

    /** Nonce disimpan > 2x jendela supaya tak bisa dipakai ulang selama tanda tangannya sah. */
    private const TTL_NONCE = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $timestamp = $request->header('X-Timestamp');
        $nonce     = $request->header('X-Nonce');
        $signature = $request->header('X-Signature');

        // Pesan ini dipakai security-tests.ps1 sebagai penanda "mendarat di service internal".
        if (!$timestamp || abs(time() - (int) $timestamp) > self::JENDELA) {
            return $this->response("Request expired.", Response::HTTP_UNAUTHORIZED);
        }

        // Gateway selalu memakai method asli; override `_method`/header di sini hanya mungkin
        // dari pihak lain — dan akan merutekan ke aksi yang tidak ditandatangani.
        if (!is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/', $nonce)
            || $request->getMethod() !== $request->getRealMethod()) {
            return $this->response("Anda tidak memiliki akses.", Response::HTTP_UNAUTHORIZED);
        }

        $payload = implode("\n", [
            $timestamp,
            $nonce,
            $request->getRealMethod(),
            trim(rawurldecode($request->getPathInfo()), '/'),
            hash('sha256', $this->isiKanonik($request)),
        ]);

        $secrets = array_map('trim', explode(',', config('services.accepted_secrets', '')));
        $valid = false;
        foreach ($secrets as $secret) {
            if (!empty($secret) && hash_equals(hash_hmac('sha256', $payload, $secret), (string) $signature)) {
                $valid = true;
                break;
            }
        }

        if (!$valid) {
            return $this->response("Anda tidak memiliki akses.", Response::HTTP_UNAUTHORIZED);
        }

        // Sekali pakai — dicek SESUDAH tanda tangan valid, jadi pihak tanpa secret tak bisa
        // mengisi tabel cache dengan nonce sampah.
        if (!$this->catatNonce($nonce)) {
            Log::warning('Tanda tangan dipakai ulang (replay) ditolak', ['path' => $request->path(), 'method' => $request->getRealMethod()]);
            return $this->response("Anda tidak memiliki akses.", Response::HTTP_UNAUTHORIZED);
        }

        $ipList = array_filter(array_map('trim', explode(',', $request->headers->get('X-Forwarded-For', ''))));
        Log::info('Authenticated request', [
            'client_ip'  => $ipList[0] ?? $request->ip(),
            'gateway_ip' => end($ipList) ?: $request->ip(),
            'path'       => $request->path(),
            'method'     => $request->method(),
        ]);

        return $next($request);
    }

    /**
     * Isi request dalam bentuk kanonik — dihitung dari input SETELAH TrimStrings &
     * ConvertEmptyStringsToNull, jadi multipart memakai nilai di-trim dan null = "".
     * Gateway menormalkan inputnya dengan middleware yang sama, sehingga hasilnya cocok.
     */
    private function isiKanonik(Request $request): string
    {
        // Aturan SAMA dengan Gateway: POST/PATCH membawa body, method lain membawa query.
        if (!in_array($request->getRealMethod(), ['POST', 'PATCH'], true)) {
            return http_build_query($request->query->all());
        }

        if (!str_contains((string) $request->header('Content-Type', ''), 'multipart/form-data')) {
            return $request->getContent();
        }

        $field = [];
        foreach ($request->request->all() as $k => $v) {
            $field[$k] = is_scalar($v) || $v === null ? trim((string) $v) : json_encode($v);
        }
        $berkas = [];
        foreach ($request->files->all() as $k => $f) {
            $berkas[$k] = $f instanceof \Symfony\Component\HttpFoundation\File\UploadedFile && $f->isValid()
                ? hash_file('sha256', $f->getRealPath() ?: $f->getPathname())
                : '';
        }
        ksort($field);
        ksort($berkas);

        return json_encode(['field' => $field, 'berkas' => $berkas], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** true = nonce baru (dicatat); false = sudah pernah dipakai. Diulang bila kena deadlock. */
    private function catatNonce(string $nonce): bool
    {
        for ($ke = 1; ; $ke++) {
            try {
                $baru = Cache::add('hmac-nonce:' . $nonce, 1, self::TTL_NONCE);
                break;
            } catch (\Throwable $e) {
                if ($ke >= 3 || !$this->causedByConcurrencyError($e)) {
                    throw $e;
                }
                usleep(random_int(2, 10) * 1000 * $ke);
            }
        }

        // Baris nonce kedaluwarsa tak dihapus otomatis oleh store database: sapu sesekali.
        // Gagal (mis. kalah deadlock) tak apa — undian berikutnya mengulang.
        if (random_int(1, 50) === 1) {
            try {
                $prefix = Cache::getStore()->getPrefix();
                DB::table(config('cache.stores.database.table', 'cache'))
                    ->where('key', 'like', $prefix . 'hmac-nonce:%')
                    ->where('expiration', '<', time())
                    ->delete();
            } catch (\Throwable) {
            }
        }

        return $baru;
    }
}
