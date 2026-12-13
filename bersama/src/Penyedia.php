<?php

namespace Bersama;

use Illuminate\Support\Facades\Validator as Pabrik;
use Illuminate\Support\ServiceProvider;

class Penyedia extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('db.connector.mysql', Penyambung::class);
    }

    public function boot(): void
    {
        Pabrik::resolver(fn (...$isi) => new Validator(...$isi));

        // `:format` di pesan date_format berisi token PHP (Y-m-d, H:i) yang tak dipahami admin
        // sekolah; tampilkan pola + contoh.
        Pabrik::replacer('date_format', fn ($pesan, $atribut, $aturan, $param) => str_replace(':format', [
            'Y-m-d' => 'TTTT-BB-HH (mis. 2010-12-31)',
            'H:i'   => 'JJ:MM (mis. 07:30)',
        ][$param[0]] ?? $param[0], $pesan));
    }
}
