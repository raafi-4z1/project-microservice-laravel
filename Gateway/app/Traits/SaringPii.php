<?php

namespace App\Traits;

use Illuminate\Http\Response;

/**
 * Menyaring respons direktori menjadi "info publik" saja.
 *
 * Keputusan produk: direktori guru/karyawan/siswa adalah info sekolah — boleh
 * dibuka seluruh warga sekolah. Yang TIDAK boleh ikut adalah data pribadi:
 * NIK, alamat, telepon, tanggal lahir, NISN, data orang tua. Hanya PENGELOLA
 * (SuperAdmin/Admin/Administrator Sekolah) — plus guru khusus untuk data siswa —
 * yang menerima versi penuh.
 *
 * Penyaringan wajib di sisi server. Menyembunyikannya di UI saja tidak cukup:
 * klien bisa dimodifikasi, dan aplikasi menampilkan apa pun field yang dikirim.
 *
 * Cara pakai: whitelist field yang BOLEH keluar (bukan blacklist yang harus
 * dilarang). Kolom baru di service otomatis ikut tersaring, bukan otomatis bocor.
 */
trait SaringPii
{
    /**
     * Saring respons DETAIL (data berupa satu objek).
     *
     * Record MILIK PEMANGGIL SENDIRI tidak disaring. Tanpa pengecualian ini,
     * seorang karyawan tidak bisa melihat alamat & nomor teleponnya sendiri di
     * layar profil — padahal yang hendak dilindungi adalah data ORANG LAIN.
     * Kecocokan diambil dari email pada payload service dibandingkan email di
     * token, bukan dari id yang dikirim klien.
     *
     * @param  \Illuminate\Http\Response  $response  hasil performRequest()
     * @param  list<string>              $fields    field yang boleh keluar
     */
    protected function saringDetail($response, array $fields)
    {
        $decode = $this->decodeUntukSaring($response);

        if (($decode['resCode'] ?? null) !== Response::HTTP_OK || !is_array($decode['data'] ?? null)) {
            return $response;
        }

        if ($this->milikPemanggil($decode['data'])) {
            return $response;
        }

        return $this->response(
            $decode['resMsg'] ?? 'OK',
            Response::HTTP_OK,
            array_intersect_key($decode['data'], array_flip($fields))
        );
    }

    /**
     * Saring respons DAFTAR berpaginasi (data berupa envelope dengan `data` array).
     *
     * Meta paginasi (current_page, total, links, dst.) dipertahankan apa adanya
     * supaya klien tidak perlu membedakan bentuk respons per role.
     *
     * @param  \Illuminate\Http\Response  $response
     * @param  list<string>              $fields
     * @param  list<string>              $tambahanMilikSendiri  field yang tetap dikirim HANYA di
     *                                   baris milik pemanggil (mis. `email`: app mengenali
     *                                   "guru/karyawan saya" dari situ)
     */
    protected function saringDaftar($response, array $fields, array $tambahanMilikSendiri = [])
    {
        $decode = $this->decodeUntukSaring($response);

        if (($decode['resCode'] ?? null) !== Response::HTTP_OK || !is_array($decode['data']['data'] ?? null)) {
            return $response;
        }

        $flip        = array_flip($fields);
        $flipSendiri = $flip + array_flip($tambahanMilikSendiri);
        $data = $decode['data'];
        $data['data'] = array_map(
            fn($baris) => is_array($baris)
                ? array_intersect_key($baris, $this->milikPemanggil($baris) ? $flipSendiri : $flip)
                : $baris,
            $data['data']
        );

        return $this->response($decode['resMsg'] ?? 'OK', Response::HTTP_OK, $data);
    }

    /**
     * Apakah record ini milik akun yang sedang login? Dicocokkan lewat email pada payload
     * SERVICE vs email di token — bukan id kiriman klien. Tak peka huruf besar/spasi tepi,
     * sama dengan app dan dengan indeks unik email di MySQL.
     */
    private function milikPemanggil(array $record): bool
    {
        $akun   = auth()->user()->email ?? null;
        $pemilik = $record['email'] ?? null;
        if (!is_string($akun) || !is_string($pemilik) || trim($pemilik) === '') {
            return false;
        }

        return mb_strtolower(trim($akun)) === mb_strtolower(trim($pemilik));
    }

    /**
     * performRequest() mengembalikan Illuminate\Http\Response, tapi respons yang
     * dibentuk sendiri lewat ApiResponser adalah JsonResponse. Keduanya turunan
     * Symfony Response — pakai tipe induknya supaya tidak ada bentuk yang lolos
     * tanpa disaring (pernah terjadi: decode yang terlalu sempit membuat isinya
     * jatuh ke [] dan respons balik 500).
     */
    private function decodeUntukSaring($response): array
    {
        $raw = $response instanceof \Symfony\Component\HttpFoundation\Response
            ? $response->getContent()
            : $response;

        return json_decode($raw, true) ?? [];
    }
}
