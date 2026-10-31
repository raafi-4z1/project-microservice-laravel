<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Carbon\CarbonInterval;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Mencegah Passport mendaftarkan /oauth/token dengan throttle default (60/menit).
        // RouteServiceProvider mendaftarkan ulang rute ini dengan throttle:5,1.
        Passport::ignoreRoutes();

        // Driver cache `database` diganti versi yang mengulang saat deadlock — lihat
        // DatabaseStoreTahanDeadlock. Dipasang di register() lewat extend('cache'):
        // RateLimiter::for() di RouteServiceProvider sudah me-resolve store-nya saat boot.
        $this->app->extend('cache', function ($manager) {
            return $manager->extend('database', function ($app, $config) {
                // $this = CacheManager (closure di-bind oleh CacheManager::extend).
                $store = new \App\Cache\DatabaseStoreTahanDeadlock(
                    $app['db']->connection($config['connection'] ?? null),
                    $config['table'],
                    $this->getPrefix($config),
                    $config['lock_table'] ?? 'cache_locks',
                    $config['lock_lottery'] ?? [2, 100],
                    $config['lock_timeout'] ?? 86400,
                    $this->getSerializableClasses($config),
                );

                return $this->repository(
                    $store->setLockConnection(
                        $app['db']->connection($config['lock_connection'] ?? $config['connection'] ?? null)
                    ),
                    $config
                );
            });
        });
    }

    public function boot(): void
    {
        // Access token: 8 jam (satu hari kerja)
        Passport::tokensExpireIn(CarbonInterval::hours(8));

        // Personal access token (dipakai createToken()): 8 jam
        Passport::personalAccessTokensExpireIn(CarbonInterval::hours(8));

        // Refresh token: 30 hari — user re-login setelah sebulan idle
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
    }
}

