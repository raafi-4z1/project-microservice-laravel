<?php

namespace App\Traits;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

trait ConsumeMicroserviceService
{
    /**
     * Send request to any service
     * @param $method
     * @param $requestUrl
     * @param $formParams
     * @return $contentType
     */
    public function performRequest($method, $requestUrl, $formParams = [], array $extraHeaders = [])
    {
        $method = strtoupper($method);
        $timestamp = time();
        // Sekali pakai: service menolak nonce yang sudah pernah dilihatnya (anti-replay).
        $nonce = bin2hex(random_bytes(16));

        // `_method` dari klien jangan ikut: di service ia mengubah method rute (override
        // Laravel) sehingga request bisa mendarat di aksi lain dari yang ditandatangani.
        unset($formParams['_method']);

        $hasFile = collect($formParams)->contains(fn($v) =>
            $v instanceof \Illuminate\Http\UploadedFile || is_resource($v)
        );

        // Tanda tangan HMAC v2 — WAJIB identik dengan AuthenticateAccessMiddleware di service:
        //   "{timestamp}\n{nonce}\n{METHOD}\n{path}\n{sha256(isi kanonik)}"
        // Isi kanonik: POST/PATCH JSON = body mentah (dikirim sebagai `body`, bukan opsi `json`,
        // supaya byte yang ditandatangani = byte yang diterima); multipart = field + hash tiap
        // berkas (dulu "" -> isi & foto bebas diganti); method lain = http_build_query(query).
        // Dulu method & path tak ikut: tanda tangan GET tanpa parameter sah juga untuk DELETE.
        $extraHeadersKirim = $extraHeaders;
        if (in_array($method, ['POST', 'PATCH'])) {
            if ($hasFile) {
                $isiKanonik = $this->kanonMultipart($formParams);
                $options['multipart'] = $this->buildMultipart($formParams);
            } else {
                $isiKanonik = json_encode($formParams);
                if ($isiKanonik === false) {
                    throw new \RuntimeException('Payload ke service tidak bisa di-encode JSON: ' . json_last_error_msg());
                }
                $options['body'] = $isiKanonik;
                $extraHeadersKirim['Content-Type'] = 'application/json';
            }
        } else {
            $isiKanonik = http_build_query($formParams);
            $options['query'] = $formParams;
        }

        $path = trim('api/' . explode('?', $requestUrl, 2)[0], '/');
        $signature = hash_hmac('sha256', implode("\n", [
            $timestamp, $nonce, $method, $path, hash('sha256', $isiKanonik),
        ]), $this->secret);

        // Nilai header int (X-Timestamp, X-Guru-Id, X-User-Id dari pemanggil) deprecated
        // sejak Guzzle 7.11 dan ditolak di 8.0 — dijadikan string di satu tempat ini.
        $options['headers'] = array_map(
            fn ($v) => is_int($v) ? (string) $v : $v,
            array_merge([
                'X-Timestamp'     => $timestamp,
                'X-Nonce'         => $nonce,
                'X-Signature'     => $signature,
                'X-Forwarded-For' => request()->ip(),
            ], $extraHeadersKirim)
        );
        $options['timeout']         = 30;
        $options['connect_timeout'] = 5;
        
        $client = new Client(['base_uri'  =>  rtrim($this->baseUri, '/')]);
        try {
            $response = $client->request($method, '/api/'.$requestUrl, $options);
        }
        catch (RequestException $e) {
            // Kalau ada response (4xx/5xx), ambil response dari exception
            $response = $e->hasResponse() ? $e->getResponse() : throw $e;
        }
		
		// $response = json_decode($response->getBody()->getContents(), true);
        // return response($response, $response['resCode'] ?? Response::HTTP_INTERNAL_SERVER_ERROR);
        $serviceContentType = $response->getHeaderLine('Content-Type')
                              ?: 'application/octet-stream';

        return response(
            $response->getBody()->getContents(),
            $response->getStatusCode()
        )->header('Content-Type', $serviceContentType);
    }

    /**
     * Isi multipart dalam bentuk kanonik: nilai field persis seperti yang dikirim
     * buildMultipart() (bool -> "1"/"0", null -> ""), di-trim karena TrimStrings di service
     * men-trim input sebelum tanda tangan diperiksa; berkas diwakili sha256 isinya.
     * WAJIB sama dengan AuthenticateAccessMiddleware::isiKanonik() di service.
     */
    protected function kanonMultipart(array $params): string
    {
        $field = [];
        $berkas = [];
        foreach ($params as $name => $value) {
            if ($value instanceof \Illuminate\Http\UploadedFile) {
                $berkas[$name] = hash_file('sha256', $value->getRealPath() ?: $value->getPathname());
            } elseif (is_resource($value)) {
                $meta = stream_get_meta_data($value);
                if (!($meta['seekable'] ?? false)) {
                    throw new \RuntimeException("Berkas '{$name}' (stream) tidak bisa di-hash untuk tanda tangan.");
                }
                $ctx = hash_init('sha256');
                hash_update_stream($ctx, $value);
                rewind($value);
                $berkas[$name] = hash_final($ctx);
            } elseif (is_bool($value)) {
                $field[$name] = $value ? '1' : '0';
            } else {
                $field[$name] = trim((string) $value);
            }
        }
        ksort($field);
        ksort($berkas);

        return json_encode(['field' => $field, 'berkas' => $berkas], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function buildMultipart(array $params): array
    {
        $multipart = [];

        foreach ($params as $name => $value) {
            if ($value instanceof \Illuminate\Http\UploadedFile) {
                $path = $value->getRealPath() ?: $value->getPathname();
                $multipart[] = [
                    'name'     => $name,
                    'contents' => fopen($path, 'r'),
                    'filename' => $value->getClientOriginalName(),
                    'headers'  => ['Content-Type' => $value->getMimeType()],
                ];
            } elseif (is_resource($value)) {
                $multipart[] = ['name' => $name, 'contents' => $value];
            } elseif (is_bool($value)) {
                // (string) false = "" -> ditolak aturan `boolean` di service. Jalur JSON
                // mengirim false apa adanya; multipart tak bertipe, jadi pakai "1"/"0".
                // Tanpa ini POST /karyawan + foto (isAdminSekolah=false) selalu 422.
                $multipart[] = ['name' => $name, 'contents' => $value ? '1' : '0'];
            } else {
                $multipart[] = ['name' => $name, 'contents' => (string) $value];
            }
        }

        return $multipart;
    }
}
