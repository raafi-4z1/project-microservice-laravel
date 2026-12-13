<?php

// Alamat & secret HMAC tiap service: CLASS_SERVICE_BASE_URL, CLASS_SERVICE_SECRET, dst.
$service = fn (string $nama) => ['base_uri' => env("{$nama}_SERVICE_BASE_URL"), 'secret' => env("{$nama}_SERVICE_SECRET")];

return array_map($service, [
    'class'    => 'CLASS',
    'mapel'    => 'MAPEL',
    'guru'     => 'GURU',
    'siswa'    => 'SISWA',
    'karyawan' => 'KARYAWAN',
    'akademik' => 'AKADEMIK',
]);
