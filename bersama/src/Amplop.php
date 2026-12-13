<?php

namespace Bersama;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** Amplop respons {resCode, resPhrase, resStatus, resMsg, data} — satu bentuk untuk Gateway & semua service. */
final class Amplop
{
    /** Frasa yang sudah menjadi kontrak klien; kode lain memakai frasa HTTP baku. */
    private const FRASA = [200 => 'Ok', 422 => 'Unprocessible Entity'];

    public static function buat(mixed $msg, int $code = 200, mixed $data = [], array $header = []): JsonResponse
    {
        return response()->json([
            'resCode'   => $code,
            'resPhrase' => self::FRASA[$code] ?? Response::$statusTexts[$code] ?? '',
            'resStatus' => $code >= 200 && $code < 300 ? 'success' : 'fail',
            'resMsg'    => $code === 500 ? self::rahasiakan((string) $msg) : $msg,
            'data'      => $data,
        ], $code, $header);
    }

    /**
     * Pesan exception mentah pernah sampai ke klien: SQL utuh, host + port, bahkan hash password
     * dari INSERT yang gagal. Detailnya ke log; klien hanya menerima kode rujukan.
     */
    public static function rahasiakan(string $detail): string
    {
        $ref = strtoupper(bin2hex(random_bytes(4)));
        Log::error("[{$ref}] {$detail}");

        return "Terjadi kesalahan di server. Sertakan kode {$ref} saat melaporkannya.";
    }
}
