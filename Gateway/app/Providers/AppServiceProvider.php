<?php

namespace App\Providers;

use App\Cache\DatabaseStoreTahanDeadlock;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();   // /oauth/token didaftarkan di bootstrap/app.php dengan throttle sendiri

        $this->app->extend('cache', fn ($manager) => $manager->extend('database', function ($app, $config) {
            // $this = CacheManager (closure di-bind oleh CacheManager::extend).
            $koneksi = $app['db']->connection($config['connection'] ?? null);
            $store   = new DatabaseStoreTahanDeadlock(
                $koneksi,
                $config['table'],
                $this->getPrefix($config),
                $config['lock_table'] ?? 'cache_locks',
                $config['lock_lottery'] ?? [2, 100],
                $config['lock_timeout'] ?? 86400,
                $this->getSerializableClasses($config),
            );

            return $this->repository($store->setLockConnection($koneksi), $config);
        }));
    }

    public function boot(): void
    {
        Passport::tokensExpireIn(CarbonInterval::hours(8));   // satu hari kerja
        Passport::personalAccessTokensExpireIn(CarbonInterval::hours(8));
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));

        // Guard `api` disebut eksplisit: guard bawaan (`web`) selalu null di sini, dan kuncinya akan
        // jatuh ke IP — satu sekolah di balik satu NAT berbagi satu jatah. Jatahnya longgar: satu
        // layar daftar berfoto = 1 + 25 permintaan. Tanpa user hanya tercapai di rute publik;
        // di rute terproteksi auth:api menolak lebih dulu.
        RateLimiter::for('api', fn (Request $request) => ($user = $request->user('api'))
            ? Limit::perMinute(240)->by("u:{$user->id}")
            : Limit::perMinute(300)->by("ip:{$request->ip()}"));
    }
}
