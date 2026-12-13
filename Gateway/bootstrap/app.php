<?php

use App\Galat;
use App\Http\Middleware\AuthenticateTerminal;
use App\Http\Middleware\BatasiPetugasAcara;
use App\Http\Middleware\CatatRequest;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\ForcePasswordChange;
use App\Http\Middleware\TolakUploadGagal;
use App\Providers\AppServiceProvider;
use Bersama\Penyedia;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;

$app = Application::configure(dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . '/../routes/api.php',
        health: '/up',
        // Didaftarkan sendiri (Passport::ignoreRoutes) supaya throttle-nya seketat /api/login.
        then: fn () => Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])->name('passport.token')->middleware('throttle:5,1'),
    )
    ->withMiddleware(function (Middleware $m): void {
        // Ketiganya bergantung pada user, jadi dipasang di rute SESUDAH auth:api. Sebagai middleware
        // global ia berjalan sebelum autentikasi, user-nya null, dan pembatasannya diam-diam mati.
        $m->alias([
            'check.role'    => CheckRole::class,
            'force.pwd'     => ForcePasswordChange::class,
            'batasi.acara'  => BatasiPetugasAcara::class,
            'auth.terminal' => AuthenticateTerminal::class,
        ]);
        // Global: TolakUploadGagal harus jalan SEBELUM auth:api (lihat kelasnya).
        $m->append([CatatRequest::class, TolakUploadGagal::class]);
        // Sejak Laravel 11 grup `api` tak memuat throttle sendiri: tanpa baris ini
        // RateLimiter::for('api') terdefinisi tapi tak pernah dipakai.
        $m->throttleApi();
        // Tak ada halaman login: yang belum login menerima 401 JSON.
        $m->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(fn (Exceptions $e) => $e->render(Galat::respons(...)))
    ->withProviders([AppServiceProvider::class, Penyedia::class])
    ->create();
$app->useLangPath(dirname(__DIR__, 2) . '/bersama/lang');

return $app;
