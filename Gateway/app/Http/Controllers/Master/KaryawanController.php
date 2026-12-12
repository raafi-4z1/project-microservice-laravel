<?php

namespace App\Http\Controllers\Master;

use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Traits\ApiResponser;
use App\Traits\LogsAudit;
use App\Traits\SaringPii;
use App\Traits\SertakanPasswordAwal;
use App\Services\UserService;
use App\Http\Controllers\Controller;
use App\Traits\ConsumeMicroserviceService;

class KaryawanController extends Controller
{
    use ConsumeMicroserviceService, ApiResponser, LogsAudit, SaringPii, SertakanPasswordAwal;
    private $userService, $baseUri, $secret, $reqUrl;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
        $this->reqUrl = config('gateway.karyawan_prefix');
        $this->baseUri = config('services.karyawan.base_uri');
        $this->secret = config('services.karyawan.secret');
    }

    public function index(Request $request) {
        $pengelola = auth()->user()->isPengelola();

        // Whitelist dulu, baru flag (lihat GuruController::index): pencarian non-pengelola
        // tidak boleh mencocokkan email yang tidak ikut dikirim.
        $params = $request->only(['page', 'per_page', 'search', 'foto']);
        if (!$pengelola) {
            $params['search_publik'] = '1';
        }

        $response = $this->petakanUrlFoto(
            $this->performRequest($request->method(), "{$this->reqUrl}/all", $params)
        );

        // Sama dengan show(): non-pengelola (Guru, karyawan biasa) hanya field publik, tanpa
        // `kartuStatus` dan (sejak 2026-12-12) tanpa `email` — KECUALI email di barisnya
        // sendiri: app mengenali "karyawan saya" dari situ.
        return $pengelola ? $response : $this->saringDaftar($response, self::KARYAWAN_PUBLIC_FIELDS, ['email']);
    }

    // Field profil karyawan yang boleh dilihat non-pengelola (Guru dan karyawan
    // biasa). Data pribadi (email, alamat, no_telp) hanya untuk SuperAdmin, Admin, dan
    // Administrator Sekolah. `isAdminSekolah` ikut karena penanda jabatan itu
    // memang informasi publik — supaya warga sekolah tahu siapa yang mengurus TU.
    private const KARYAWAN_PUBLIC_FIELDS = [
        'idKaryawan', 'namaLengkap', 'nip', 'jabatan',
        'isAdminSekolah', 'statusKepegawaian', 'foto',
    ];

    public function show(Request $request) {
        $response = $this->performRequest($request->method(), "{$this->reqUrl}", $request->only(['idKaryawan']));

        // Karyawan biasa dulu lolos penuh karena kondisinya menyebut role yang
        // disaring, bukan yang berhak. Sekarang hanya pengelola yang penuh.
        if (!auth()->user()->isPengelola()) {
            return $this->saringDetail($response, self::KARYAWAN_PUBLIC_FIELDS);
        }

        return $response;
    }

    /**
     * Penanda Administrator Sekolah hanya boleh diberikan oleh SuperAdmin/Admin.
     * Kalau Administrator Sekolah sendiri boleh menyalakannya, ia bisa mencetak
     * "admin" baru sesuka hati — eskalasi hak. Nilainya dipaksa apa adanya untuk
     * pemanggil lain, dan dibuang dari payload yang diteruskan ke service.
     */
    private function bolehSetAdminSekolah(Request $request): bool
    {
        return in_array(auth()->user()->role, ['SuperAdmin', 'Admin'], true);
    }

    private function flagAdminSekolah(Request $request): bool
    {
        return $this->bolehSetAdminSekolah($request)
            && filter_var($request->input('isAdminSekolah', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function store(Request $request) {
        try {
            // Dicek SEBELUM record domain dibuat: kalau tidak, record-nya
            // terlanjur tersimpan lalu pembuatan akun gagal (lihat
            // UserService::emailDipakai).
            if ($request->filled('email') && $this->userService->emailDipakaiAktif($request->email)) {
                return $this->response(
                    'Email sudah terpakai akun lain yang masih aktif. Pakai email berbeda.',
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $payload = $request->all();
            $payload['isAdminSekolah'] = $this->flagAdminSekolah($request);

            $response = $this->performRequest($request->method(), "{$this->reqUrl}", $payload);
            $decode = $this->decode($response);

            if (($decode['resCode'] ?? null) === Response::HTTP_CREATED) {
                $passwordAwal = $this->userService->create(
                    $request->namaLengkap,
                    $request->email,
                    "Karyawan",
                    $payload['isAdminSekolah']
                );
                $this->auditLog('created', 'karyawan', $decode['data']['idKaryawan'] ?? null, [
                    'namaLengkap' => $request->namaLengkap,
                    'email'       => $request->email,
                    'nip'         => $request->nip,
                    'jabatan'     => $request->jabatan,
                    // Pemberian hak istimewa harus terekam sejak awal, bukan hanya
                    // saat diubah — kalau tidak, TU yang dibuat langsung bertanda
                    // tidak meninggalkan jejak siapa yang mengangkatnya.
                    'isAdminSekolah' => $payload['isAdminSekolah'] ? 'true' : 'false',
                ]);
            }

            // Password awal hanya ada di respons ini — admin menyerahkannya ke pemilik akun.
            return isset($passwordAwal) ? $this->denganPasswordAwal($decode, $passwordAwal) : $response;
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function update(Request $request) {
        try {
            $payload = $request->all();
            // Hanya SuperAdmin/Admin yang boleh mengubah penanda ini; kalau
            // pemanggil tidak berhak, field-nya dibuang agar nilai lama bertahan.
            $ubahFlag = $request->has('isAdminSekolah') && $this->bolehSetAdminSekolah($request);
            if (!$ubahFlag) {
                unset($payload['isAdminSekolah']);
            } else {
                $payload['isAdminSekolah'] = filter_var($request->input('isAdminSekolah'), FILTER_VALIDATE_BOOLEAN);
            }

            $response = $this->performRequest($request->method(), "{$this->reqUrl}/update", $payload);
            $decode = $this->decode($response);

            if (($decode['resCode'] ?? null) === Response::HTTP_ACCEPTED) {
                if ($request->filled('namaLengkap')) {
                    $this->userService->update($decode['data']['email'], $request->namaLengkap);
                }
                // Sinkronkan penanda ke akun user (dipakai middleware otorisasi)
                if ($ubahFlag && !empty($decode['data']['email'])) {
                    $this->userService->setAdminSekolah($decode['data']['email'], $payload['isAdminSekolah']);
                }
                $this->auditLog('updated', 'karyawan', $request->idKaryawan, array_filter([
                    'namaLengkap'    => $request->namaLengkap,
                    'jabatan'        => $request->jabatan,
                    'alamat'         => $request->alamat,
                    'isAdminSekolah' => $ubahFlag ? ($payload['isAdminSekolah'] ? 'true' : 'false') : null,
                ]));
            }

            return $response;
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function destroy(Request $request, $id) {
        try {
            // Ambil data karyawan sebelum hapus untuk cek role dan dapatkan email
            $getResponse = $this->performRequest('GET', $this->reqUrl, ['idKaryawan' => $id]);
            $getData = $this->decode($getResponse);

            if (($getData['resCode'] ?? null) !== Response::HTTP_OK) {
                return $getResponse;
            }

            $targetEmail = $getData['data']['email'] ?? null;

            // Admin tidak boleh menghapus data milik Admin/SuperAdmin lain
            if ($targetEmail && auth()->user()->role === 'Admin') {
                $targetUser = User::where('email', $targetEmail)->first();
                if ($targetUser && in_array($targetUser->role, ['Admin', 'SuperAdmin'])) {
                    return $this->response(
                        'Admin tidak dapat menghapus data milik Admin atau SuperAdmin.',
                        Response::HTTP_FORBIDDEN
                    );
                }
            }

            // Administrator Sekolah tidak boleh menyingkirkan sesamanya —
            // menghapus karyawan ikut menghapus akunnya, jadi ini jalur yang
            // sama berbahayanya dengan DELETE /users/{id}.
            if ($targetEmail && auth()->user()->isAdminSekolah()) {
                $targetUser = User::where('email', $targetEmail)->first();
                if ($targetUser && $targetUser->isAdminSekolah()) {
                    return $this->response(
                        'Administrator Sekolah tidak dapat menghapus sesama Administrator Sekolah.',
                        Response::HTTP_FORBIDDEN
                    );
                }
            }

            $response = $this->performRequest('DELETE', "{$this->reqUrl}/{$id}");
            $decode = $this->decode($response);

            if (($decode['resCode'] ?? null) === Response::HTTP_ACCEPTED) {
                $email = $decode['data']['email'] ?? $targetEmail;
                if ($email) {
                    $this->userService->delete($email);
                }
                $this->auditLog('deleted', 'karyawan', $id, [
                    'email' => $email,
                ]);
            }

            return $response;
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Terbitkan/ganti kartu absensi karyawan
    public function terbitkanKartu(Request $request)
    {
        try {
            $response = $this->performRequest('POST', "{$this->reqUrl}/kartu/terbitkan", $request->all());
            $decode = $this->decode($response);
            if (($decode['resCode'] ?? null) === Response::HTTP_OK) {
                $this->auditLog('updated', 'karyawan', $request->idKaryawan, ['kartu' => 'diterbitkan']);
            }
            return $response;
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Blokir kartu absensi karyawan (hilang/blokir)
    public function blokirKartu(Request $request)
    {
        try {
            $response = $this->performRequest('POST', "{$this->reqUrl}/kartu/blokir", $request->all());
            $decode = $this->decode($response);
            if (($decode['resCode'] ?? null) === Response::HTTP_OK) {
                $this->auditLog('updated', 'karyawan', $request->idKaryawan, ['kartu' => 'diblokir', 'status' => $request->input('status', 'hilang')]);
            }
            return $response;
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function decode($response): array
    {
        $raw = $response instanceof \Illuminate\Http\Response
            ? $response->getContent()
            : $response;
        return json_decode($raw, true) ?? [];
    }

    /**
     * GET /{prefix}/nama — id + nama saja, termasuk entitas yang sudah dihapus.
     *
     * Dipakai klien sebagai cache resolusi id->nama. Sengaja TIDAK disaring per
     * role seperti detail: isinya hanya id + nama, tanpa PII sama sekali. Gating
     * aksesnya tetap sama dengan `/all` masing-masing modul (lihat route).
     */
    public function nama(Request $request)
    {
        return $this->performRequest('GET', "{$this->reqUrl}/nama", $request->only(['ids']));
    }

    /**
     * Ubah penanda `punyaFoto` dari service menjadi URL foto yang bisa dipanggil klien.
     *
     * URL-nya menunjuk endpoint ber-autentikasi, BUKAN `/storage/...`: foto ada di
     * disk private dan memindahkannya ke publik akan membuat foto setiap orang bisa
     * diambil siapa pun yang menebak URL. Klien (Coil/OkHttp) mengirim header
     * Authorization seperti permintaan lain.
     */
    private function petakanUrlFoto($response)
    {
        $decode = $this->decode($response);
        if (($decode['resCode'] ?? null) !== \Illuminate\Http\Response::HTTP_OK
            || !is_array($decode['data']['data'] ?? null)) {
            return $response;
        }

        $decode['data']['data'] = array_map(function ($row) {
            if (!is_array($row) || !array_key_exists('punyaFoto', $row)) {
                return $row;
            }
            $id = $row['idKaryawan'] ?? null;
            $row['foto'] = ($row['punyaFoto'] && $id)
                ? '/api/' . $this->reqUrl . '/foto/' . $id
                : null;
            unset($row['punyaFoto']);
            return $row;
        }, $decode['data']['data']);

        return $this->response($decode['resMsg'] ?? 'OK', \Illuminate\Http\Response::HTTP_OK, $decode['data']);
    }

    /** GET /{prefix}/foto/{id} — teruskan berkas foto apa adanya. */
    public function foto(Request $request, $id)
    {
        return $this->performRequest('GET', "{$this->reqUrl}/foto/{$id}");
    }
}
