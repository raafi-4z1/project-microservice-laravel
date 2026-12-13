<?php

// Dipanggil Serentak: php kirim.php <dir aplikasi> <waktu mulai> <json [method, url, isi, header]>
[, $dir, $mulai, $p] = $argv;
[$method, $url, $isi, $header] = json_decode($p, true) + [2 => [], 3 => []];

require "{$dir}/vendor/autoload.php";
$app    = require "{$dir}/bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
if (!str_starts_with((string) config('database.connections.mysql.database'), 'uji_')) {
    exit('bukan database uji');
}
$app->instance(Bersama\HanyaGateway::class, new class {
    public function handle($request, $next)
    {
        return $next($request);
    }
});
// Foto balapan ditulis ke folder sementara, bukan ke disk privat yang dipakai aplikasi sungguhan.
$folder = sys_get_temp_dir() . '/uji-foto-' . getmypid();
config(['filesystems.disks.private.root' => $folder]);
register_shutdown_function(fn () => Illuminate\Support\Facades\File::deleteDirectory($folder));
$berkas = [];
if (($isi['foto'] ?? null) === 'BERKAS') {
    $berkas['foto'] = Illuminate\Http\UploadedFile::fake()->image('foto.png', 360, 480);
    unset($isi['foto']);
}
$server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
foreach ($header as $k => $v) {
    $server['HTTP_' . strtoupper(strtr($k, '-', '_'))] = (string) $v;
}
Illuminate\Support\Facades\DB::select('SELECT 1');   // koneksi sudah terbuka sebelum garis start
usleep((int) max(0, ((float) $mulai - microtime(true)) * 1e6));
$r = $kernel->handle(Illuminate\Http\Request::create($url, $method, $berkas ? $isi : [], [], $berkas, $berkas ? ['CONTENT_TYPE' => 'multipart/form-data'] + $server : $server, $berkas ? null : json_encode($isi)));
echo json_encode([$r->getStatusCode(), json_decode($r->getContent(), true)]);
