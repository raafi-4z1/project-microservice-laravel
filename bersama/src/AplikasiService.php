<?php

namespace Bersama;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Kerangka keenam service: rute API di belakang HanyaGateway, config & bahasa bersama, galat ber-amplop. */
final class AplikasiService
{
    public static function buat(string $dir): Application
    {
        $app = Application::configure($dir)
            ->withRouting(api: "{$dir}/routes/api.php", health: '/up')
            ->withMiddleware(fn (Middleware $m) => $m->appendToGroup('api', HanyaGateway::class))
            ->withExceptions(fn (Exceptions $e) => $e->render(self::galat(...)))
            ->withProviders([Penyedia::class])
            ->create();
        $app->useConfigPath(dirname(__DIR__) . '/config');
        $app->useLangPath(dirname(__DIR__) . '/lang');

        return $app;
    }

    /**
     * Tanpa ini galat dirender Laravel apa adanya: bukan amplop yang bisa di-parse klien, dan saat
     * APP_DEBUG=true ikut memuat path berkas serta stack trace (Gateway meneruskan body apa adanya).
     */
    public static function galat(Throwable $e): ?\Illuminate\Http\JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null;   // membawa respons jadinya sendiri
        }
        if ($e instanceof ValidationException) {
            return self::galatValidasi($e);
        }
        // Dua request bersamaan sama-sama lolos cek `unique`; indeks database yang memutuskan.
        if ($e instanceof UniqueConstraintViolationException) {
            return Amplop::buat('Data yang sama baru saja disimpan. Muat ulang lalu coba lagi.', 409);
        }
        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

        return Amplop::buat($status > 500 ? Amplop::rahasiakan($e->getMessage()) : $e->getMessage(), $status);
    }

    public static function galatValidasi(ValidationException $e): \Illuminate\Http\JsonResponse
    {
        return Amplop::buat($e->validator->errors()->first(), 422, $e->errors());
    }
}
