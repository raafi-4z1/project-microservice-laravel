<?php

namespace App;

use Bersama\Amplop;
use Bersama\AplikasiService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Galat Gateway -> amplop JSON. `resMsg` ditampilkan app apa adanya, jadi selalu Bahasa Indonesia. */
final class Galat
{
    private const PESAN = [
        400 => 'Permintaan tidak valid.',
        403 => 'Anda tidak berhak mengakses fitur ini.',
        404 => 'Data atau alamat tidak ditemukan.',
        405 => 'Metode permintaan tidak diizinkan untuk alamat ini.',
        409 => 'Permintaan bentrok dengan data yang ada.',
        415 => 'Format isi permintaan tidak didukung.',
        503 => 'Server sedang dalam pemeliharaan. Coba lagi nanti.',
    ];

    public static function respons(Throwable $e, Request $request): ?JsonResponse
    {
        return match (true) {
            $e instanceof HttpResponseException => null,   // membawa respons jadinya sendiri
            $e instanceof ValidationException, $e instanceof UniqueConstraintViolationException => AplikasiService::galat($e),
            $e instanceof AuthenticationException => self::belumLogin($e),
            $e instanceof ThrottleRequestsException => self::terlaluSering($e, $request),
            $e instanceof HttpExceptionInterface => self::http($e),
            default => Amplop::buat($e->getMessage(), 500),
        };
    }

    /** Frasanya dipakai security-tests.ps1 sebagai tanda "ditolak Gateway", bukan oleh service internal. */
    private static function belumLogin(AuthenticationException $e): JsonResponse
    {
        $r = Amplop::buat('Sesi tidak valid atau sudah berakhir. Silakan masuk lagi.', 401, $e->getMessage());

        return $r->setData(array_replace($r->getData(true), ['resPhrase' => 'Unauthenticated']));
    }

    /** Header dari exception ikut diteruskan: tanpa Retry-After klien langsung mencoba lagi dan memperpanjang pengunciannya. */
    private static function terlaluSering(ThrottleRequestsException $e, Request $request): JsonResponse
    {
        $tunggu = (int) ($e->getHeaders()['Retry-After'] ?? 60);
        $apa    = $request->is('api/login', 'api/refresh', 'api/password', 'oauth/token') ? 'percobaan' : 'permintaan';

        return Amplop::buat("Terlalu banyak {$apa}. Coba lagi dalam {$tunggu} detik.", 429, ['retryAfter' => $tunggu], $e->getHeaders());
    }

    private static function http(HttpExceptionInterface $e): JsonResponse
    {
        $kode = $e->getStatusCode();
        if ($kode >= 500 && $kode !== 503) {
            return Amplop::buat(Amplop::rahasiakan($e->getMessage()), $kode);
        }

        return Amplop::buat($e instanceof PostTooLargeException
            ? 'Ukuran permintaan melebihi batas server (maks ' . strtoupper(ini_get('post_max_size')) . 'B).'
            : self::PESAN[$kode] ?? "Permintaan tidak dapat diproses (kode {$kode}).", $kode, $e->getMessage());
    }
}
