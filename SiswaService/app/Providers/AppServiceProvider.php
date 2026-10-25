<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // `:format` di pesan date_format berisi token PHP (Y-m-d, H:i) yang tak dipahami
        // admin sekolah; tampilkan pola + contoh. Sama di Guru/Siswa/Akademik.
        \Illuminate\Support\Facades\Validator::replacer('date_format', fn ($pesan, $atribut, $aturan, $param) =>
            str_replace(':format', [
                'Y-m-d' => 'TTTT-BB-HH (mis. 2010-12-31)',
                'H:i'   => 'JJ:MM (mis. 07:30)',
            ][$param[0]] ?? $param[0], $pesan));
    }
}
