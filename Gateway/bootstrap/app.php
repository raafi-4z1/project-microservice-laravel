<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //"alias(string $name, string $class)" membuat kita bisa memanggilnya di route seperti "->middleware('check.role:SuperAdmin,Admin')".
        $middleware->alias([
            'check.role' => \App\Http\Middleware\CheckRole::class,
            // Akun dengan password default (auto-created) diblokir dari semua
            // endpoint kecuali /password, /user, /logout sampai ganti password.
            // Dipasang per-group SETELAH auth:api (global tidak bekerja —
            // guard belum aktif saat middleware global berjalan)
            'force.pwd'  => \App\Http\Middleware\ForcePasswordChange::class,
            // Kurung akun Petugas Acara ke urusan agenda. WAJIB dipasang di grup
            // route (sesudah auth:api), BUKAN sebagai middleware global: global
            // berjalan sebelum autentikasi, sehingga $request->user() masih null
            // dan pembatasannya diam-diam tidak pernah aktif.
            'batasi.acara' => \App\Http\Middleware\BatasiPetugasAcara::class,
            // Autentikasi terminal absensi (scan). Dipakai di route scan (#5).
            'auth.terminal' => \App\Http\Middleware\AuthenticateTerminal::class,
        ]);
        $middleware->append(\App\Http\Middleware\CollectForwardedIps::class);
        // Global, bukan per-route: harus jalan SEBELUM auth:api. Passport membuka
        // setiap berkas unggahan saat membaca token; berkas yang ditolak PHP
        // (melewati upload_max_filesize) membuatnya meledak jadi 500.
        $middleware->append(\App\Http\Middleware\TolakUploadGagal::class);

        // WAJIB. Sejak Laravel 11 grup `api` bawaan TIDAK lagi memuat throttle:
        // ia hanya disisipkan kalau apiLimiter diset, dan itu hanya terjadi lewat
        // panggilan ini. Tanpa baris ini, RateLimiter::for('api') di
        // RouteServiceProvider terdefinisi tapi tidak pernah dipakai — konfigurasi
        // yang terbaca aktif padahal seluruh API tak berbatas (terbukti: 75
        // permintaan beruntun, 0 respons 429). Hanya login/refresh/password yang
        // terlindungi, karena ketiganya memasang throttle sendiri di route.
        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 🚦 Rate limit
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            // Header dari exception WAJIB diteruskan. Membangun respons baru
            // tanpa menyalinnya membuang `Retry-After` dan `X-RateLimit-Reset`,
            // sehingga klien tidak tahu harus menunggu berapa lama dan biasanya
            // langsung mencoba lagi — memperpanjang penguncian yang sedang
            // dialaminya sendiri.
            $headers = $e->getHeaders();
            $tunggu  = (int) ($headers['Retry-After'] ?? 60);

            // Dulu pesannya menyebut "percobaan login" karena hanya /login yang
            // dibatasi. Sejak throttle API menyala, 429 bisa muncul di endpoint
            // mana pun — menyalahkan login di situ menyesatkan.
            $pesan = $request->is('api/login', 'api/refresh', 'api/password', 'oauth/token')
                ? "Terlalu banyak percobaan. Coba lagi dalam {$tunggu} detik."
                : "Terlalu banyak permintaan. Coba lagi dalam {$tunggu} detik.";

            return response()->json([
                'resCode'   => 429,
                'resPhrase' => 'Too Many Requests',
                'resStatus' => 'fail',
                'resMsg'    => $pesan,
                'data'      => ['retryAfter' => $tunggu],
            ], 429, $headers);
        });

        // 📦 Not Found
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            // if ($request->is('api/*')) {
                return response()->json([
                    'resCode' => 404,
                    'resPhrase' => "Not Found",
                    'resStatus' => "fail",
                    'resMsg' => "Data atau alamat tidak ditemukan.",
                    'data' => $e->getMessage()
                ], 404);
            // }
        });

        // 🚫 Fallback untuk semua API exception
        $exceptions->render(function (Throwable $e, Request $request) {
            // Dua exception yang membawa jawabannya sendiri — dulu ikut jatuh ke 500 di bawah.
            // Belum ada kode Gateway yang melemparnya, tapi `$request->validate()` / FormRequest
            // kelak akan langsung 500 tanpa ini.
            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                return $e->getResponse();
            }
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return response()->json([
                    'resCode'   => 422,
                    'resPhrase' => 'Unprocessible Entity',   // sama dengan ApiResponser
                    'resStatus' => 'fail',
                    'resMsg'    => $e->validator->errors()->first(),
                    'data'      => $e->errors(),
                ], 422);
            }
            // if ($request->is('api/*')) {
                // resPhrase = frasa HTTP teknis (Inggris, seperti ApiResponser; dipakai
                // security-tests untuk membedakan Gateway dari service). resMsg = kalimat
                // untuk pengguna: app menampilkannya apa adanya, jadi Bahasa Indonesia.
                $phrase = "Unexpected Error";
                $msg    = "Terjadi kesalahan yang tidak terduga.";
                $err    = 500;
                $sesiHabis = "Sesi tidak valid atau sudah berakhir. Silakan masuk lagi.";

                if (str_contains($e->getMessage(), '[login]')) {
                    $phrase = "Unauthenticated";
                    $msg    = $sesiHabis;
                    $err    = 401;
                } elseif (str_contains($e->getMessage(), 'method is not')) {
                    $phrase = "Method Not Allowed";
                    $msg    = "Metode permintaan tidak diizinkan untuk alamat ini.";
                    $err    = 405;
                } elseif (str_contains($e->getMessage(), 'Unauthenticated')) {
                    $phrase = "Unauthenticated";
                    $msg    = $sesiHabis;
                    $err    = 401;
                } elseif ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    // Status bawaan exception HTTP (413 PostTooLarge, abort(403), ...)
                    // dulu dibuang dan jatuh ke 500 — klien mengira server yang rusak.
                    $err    = $e->getStatusCode();
                    $phrase = \Symfony\Component\HttpFoundation\Response::$statusTexts[$err] ?? 'Error';
                    // resMsg tidak boleh frasa Inggris ("Forbidden", "Service Unavailable"):
                    // app menampilkannya apa adanya.
                    $msg    = match (true) {
                        $e instanceof \Illuminate\Http\Exceptions\PostTooLargeException
                              => 'Ukuran permintaan melebihi batas server (maks ' . strtoupper(ini_get('post_max_size')) . 'B).',
                        $err === 400 => 'Permintaan tidak valid.',
                        $err === 403 => 'Anda tidak berhak mengakses fitur ini.',
                        $err === 409 => 'Permintaan bentrok dengan data yang ada.',
                        $err === 415 => 'Format isi permintaan tidak didukung.',
                        $err === 503 => 'Server sedang dalam pemeliharaan. Coba lagi nanti.',
                        default      => "Permintaan tidak dapat diproses (kode {$err}).",
                    };
                }

                // `data` dulu selalu berisi pesan exception mentah. Untuk 401/405
                // isinya info routing yang tidak sensitif dan membantu debugging,
                // tapi untuk 500 bisa apa saja — pernah terjadi SQL utuh beserta
                // hash password. Jadi khusus 5xx: detail ke log, klien dapat kode.
                $detail = $e->getMessage();
                // 503 = mode pemeliharaan (artisan down), bukan galat: jangan dicatat
                // sebagai error dan jangan timpa pesannya dengan "kesalahan di server".
                $galat  = $err >= 500 && $err !== 503;
                if ($galat) {
                    $ref = strtoupper(bin2hex(random_bytes(4)));
                    \Illuminate\Support\Facades\Log::error("[{$ref}] " . $detail);
                    $msg    = "Terjadi kesalahan di server. Sertakan kode {$ref} saat melaporkannya.";
                    $detail = "";
                }

                return response()->json([
                    'resCode' => $err,
                    'resPhrase' => $galat ? "Internal Server Error" : $phrase,
                    'resStatus' => "fail",
                    'resMsg' => $msg,
                    'data' => $detail
                ], $err);
            // }
        });
    })->create();
