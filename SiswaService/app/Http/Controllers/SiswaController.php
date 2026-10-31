<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Siswa;
use App\Traits\ApiResponser;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Intervention\Image\ImageManager;

class SiswaController extends Controller
{
    use ApiResponser;

    // Harus sama persis dengan enum di migrasi create_siswas_table.
    private const AGAMA = 'Islam,Budha,Kristen Protestan,Katolik,Hindu';

    public function index(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'page'     => 'sometimes|numeric|min:1',
                // Batas atas 200 seragam di seluruh endpoint berpaginasi. Tanpa batas,
                // satu request `per_page=100000` memaksa query tak terbatas —
                // tidak terasa selagi data kecil, mahal begitu data bertambah.
                // Batas per_page berbeda antara dua mode; lihat komentar di bawah.
                'per_page' => 'sometimes|numeric|min:1|max:200',
                'foto'     => 'sometimes|in:0,1',
                'search'   => 'sometimes|string|max:100',
                // Diset Gateway, bukan diteruskan dari klien: lihat blok pencarian.
                'search_publik' => 'sometimes|in:0,1',
            ]);

            if ($validate->fails()) {
                return $this->response(
                    $validate->errors()->first(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $validate->errors()
                );
            }

            $columns = [
                'id', 'nama_lengkap', 'nisn', 'jenis_kelamin',
                'tempat_lahir', 'tanggal_lahir', 'tanggal_masuk', 'status',
            ];

            // DUA MODE yang saling tarik:
            //  - foto=1  (daftar-UI): tiap baris membawa foto -> halaman KECIL
            //            (maks 25, default 5) supaya tak membebani server.
            //  - tanpa foto (cache nama): halaman BESAR (maks 200) supaya klien
            //            bisa memuat banyak nama sekaligus.
            // Untuk memuat SELURUH nama sekolah besar, pakai endpoint /nama.
            $modeFoto = (string) $request->input('foto', '0') === '1';
            $maksPerPage = $modeFoto ? 25 : 200;
            $perPage = (int) $request->input('per_page', $modeFoto ? 5 : 5);
            if ($perPage < 1) { $perPage = 1; }
            if ($perPage > $maksPerPage) {
                return $this->response(
                    "Jumlah per halaman maksimal {$maksPerPage}" . ($modeFoto ? ' saat memuat foto.' : '.'),
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $query = Siswa::select($columns);

            // Cari di nama lengkap atau NISN.
            //
            // PENCARIAN IKUT DISARING. Membuang kolom `nisn` dari respons saja
            // tidak cukup: selama NISN masih dipakai sebagai kunci cari, jumlah
            // baris yang cocok menjadi oracle. Terbukti bisa memulihkan NISN utuh
            // digit demi digit — "0" cocok 5 baris, "012" 2 baris, "0123456784"
            // 1 baris — lengkap dengan nama pemiliknya, padahal field nisn-nya
            // sudah hilang dari respons.
            //
            // Gateway menyalakan `search_publik` untuk pemanggil yang tidak berhak
            // melihat NISN (viewer role Siswa). Flag ini ditentukan server dari
            // token; klien tidak bisa mengirimnya sendiri karena Gateway hanya
            // meneruskan page/per_page/search.
            if ($request->filled('search')) {
                $s = $request->input('search');
                $hanyaNama = filter_var($request->input('search_publik', false), FILTER_VALIDATE_BOOLEAN);
                $query->where(function ($q) use ($s, $hanyaNama) {
                    $q->where('nama_lengkap', 'like', "%{$s}%");
                    if (!$hanyaNama) {
                        $q->orWhere('nisn', 'like', "%{$s}%");
                    }
                });
            }

            $paginator = $query->paginate($perPage)->withQueryString();

            $current = $paginator->currentPage();
            $last    = $paginator->lastPage();
            $start   = max(1, $current - 2);
            $end     = min($last, $current + 2);

            $urlRange = $paginator->getUrlRange($start, $end);

            $links = collect($urlRange)
                ->map(function ($url, $page) use ($current) {
                    return [
                        'query'  => parse_url($url, PHP_URL_QUERY),
                        'label'  => (string) $page,
                        'page'   => (int) $page,
                        'active' => $page == $current,
                    ];
                })
                ->values()
                ->all();

            if ($paginator->onFirstPage() === false) {
                array_unshift($links, [
                    'query'  => parse_url($paginator->previousPageUrl(), PHP_URL_QUERY),
                    'label'  => '&laquo; Previous',
                    'page'   => $current - 1,
                    'active' => false,
                ]);
            }

            if ($paginator->hasMorePages()) {
                $links[] = [
                    'query'  => parse_url($paginator->nextPageUrl(), PHP_URL_QUERY),
                    'label'  => 'Next &raquo;',
                    'page'   => $current + 1,
                    'active' => false,
                ];
            }

            $pageArr          = $paginator->toArray();
            $pageArr['data']  = collect($pageArr['data'])->map(fn($item) => $this->toApiArray($item))->all();
            // Mode foto: tandai baris mana yang PUNYA foto. Kolom `foto` sengaja
            // TIDAK di-select lewat model — accessor-nya mengubah path jadi Base64,
            // persis beban yang ingin dihindari di daftar. DB::table melewati
            // accessor sehingga yang terbaca tetap path mentah.
            //
            // Yang dikirim hanya penanda boolean, bukan path: tata letak
            // penyimpanan bukan urusan klien, dan Gateway-lah yang menyusun URL-nya.
            if ($modeFoto) {
                $ids = array_column($pageArr['data'], 'idSiswa');
                $punya = empty($ids)
                    ? collect()
                    : \Illuminate\Support\Facades\DB::table('siswas')->whereIn('id', $ids)->pluck('foto', 'id');

                // Path saja tidak cukup: berkasnya bisa hilang (storage tidak ikut git,
                // tertinggal saat proyek disalin ulang) dan URL-nya lalu 404 di setiap
                // baris. Samakan dengan detail & endpoint foto: tanpa berkas = tanpa foto.
                // Paling banyak 25 cek `exists` per halaman (batas per_page mode foto).
                $disk = Storage::disk('private');
                $pageArr['data'] = array_map(function ($row) use ($punya, $disk) {
                    $path = $punya[$row['idSiswa'] ?? null] ?? null;
                    $row['punyaFoto'] = !empty($path) && $disk->exists($path);
                    return $row;
                }, $pageArr['data']);
            }

            $pageArr['links'] = $links;

            unset(
                $pageArr['first_page_url'],
                $pageArr['last_page_url'],
                $pageArr['next_page_url'],
                $pageArr['prev_page_url'],
                $pageArr['path']
            );

            return $this->response("List Data Siswa.", Response::HTTP_OK, $pageArr);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function show(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'idSiswa' => 'required|integer|exists:siswas,id',
            ], [
                'idSiswa.exists' => 'Siswa dengan id :input tidak ada di database.',
            ]);

            if ($validate->fails()) {
                return $this->response(
                    $validate->errors()->first(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $validate->errors()
                );
            }

            $siswa = Siswa::find($request->idSiswa);
            if ($siswa === null) {
                return $this->response("Data sudah dihapus.", Response::HTTP_NOT_FOUND);
            }

            return $this->response(
                "Siswa dengan id:{$request->idSiswa}.",
                Response::HTTP_OK,
                $this->toApiArray($siswa->toArray())
            );
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function store(Request $request)
    {
        $path = '';
        try {
            $validate = Validator::make($request->all(), [
                // Unik di level DB — tanpa aturan unique di sini duplikatnya
                // meledak jadi 500 dari driver, bukan 422 yang bisa ditampilkan.
                // Setiap batas = lebar kolomnya. Tanpa itu input kepanjangan lolos validasi
                // lalu MySQL menolaknya ("Data too long") -> 500, bukan 422. Nomor memakai
                // digits_between: `numeric|max:N` membatasi NILAI angka, bukan jumlah digit.
                'email'        => ['required', 'email', 'max:50', \Illuminate\Validation\Rule::unique('siswas', 'email')->whereNull('deleted_at')],
                'nisn'         => 'required|digits_between:1,16|unique:siswas,nisn',
                'namaLengkap'  => 'required|string|max:75',
                'telephone'    => 'required|digits_between:1,15',
                'jenisKelamin' => 'required|in:Laki-Laki,Perempuan',
                'tempatLahir'  => 'required|string|max:75',
                'tanggalLahir' => 'required|date_format:Y-m-d',
                'agama'        => 'sometimes|nullable|in:' . self::AGAMA,
                'tanggalMasuk' => 'required|date_format:Y-m-d',
                'alamat'       => 'required|string|max:1000',
                'foto'         => [
                    'required', 'file', 'image',
                    'mimes:jpeg,png,jpg', 'max:2048', 'bail',
                    // max_* menutup decompression bomb: `max:2048` membatasi ukuran BERKAS,
                    // bukan ukuran GAMBAR. PNG warna solid 20000x20000 px terkompresi
                    // jadi ratusan KB, lolos batas 2 MB, lalu GD harus men-decode-nya
                    // (20000*20000*4 = 1,6 GB) sebelum coverDown() sempat mengecilkan —
                    // PHP mati kehabisan memori. Aturan `dimensions` memakai getimagesize()
                    // yang hanya membaca header, jadi penolakan terjadi SEBELUM decode.
                    'dimensions:min_width=360,min_height=480,max_width=6000,max_height=6000',
                ],
                'namaAyah'     => 'sometimes|nullable|string|max:75',
                'namaIbu'      => 'required|string|max:75',
                'pekerjaanAyah'=> 'sometimes|nullable|string|max:75',
                'pekerjaanIbu' => 'sometimes|nullable|string|max:75',
                'noTelpAyah'   => 'sometimes|nullable|digits_between:1,15',
                'noTelpIbu'    => 'sometimes|nullable|digits_between:1,15',
                'namaWali'     => 'sometimes|nullable|string|max:75',
                'hubunganWali' => 'sometimes|nullable|string|max:75',
                'noTelpWali'   => 'sometimes|nullable|digits_between:1,15',
            ]);

            if ($validate->fails()) {
                return $this->response(
                    $validate->errors()->first(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $validate->errors()
                );
            }

            $directoryStorage = 'profiles';
            $filename = $this->generateUniqueFilename($directoryStorage, 'webp');
            $path     = "{$directoryStorage}/{$filename}";
            Storage::disk('private')->put($path, (string) $this->convertImage($request->file('foto')));

            $data = [
                'email'        => $request->email,
                'nisn'         => $request->nisn,
                'nama_lengkap' => $request->namaLengkap,
                'telephone'    => $request->telephone,
                'jenis_kelamin'=> $request->jenisKelamin,
                'tempat_lahir' => $request->tempatLahir,
                'tanggal_lahir'=> $request->tanggalLahir,
                'alamat'       => $request->alamat,
                'foto'         => $path,
                'tanggal_masuk'=> $request->tanggalMasuk,
                'nama_ibu'     => $request->namaIbu,
            ];

            if ($request->filled('agama')) {
                $data['agama'] = $request->agama;
            }
            if ($request->filled('namaAyah')) {
                $data['nama_ayah'] = $request->namaAyah;
            }
            if ($request->filled('pekerjaanAyah')) {
                $data['pekerjaan_ayah'] = $request->pekerjaanAyah;
            }
            if ($request->filled('pekerjaanIbu')) {
                $data['pekerjaan_ibu'] = $request->pekerjaanIbu;
            }
            if ($request->filled('noTelpAyah')) {
                $data['no_telp_ayah'] = $request->noTelpAyah;
            }
            if ($request->filled('noTelpIbu')) {
                $data['no_telp_ibu'] = $request->noTelpIbu;
            }
            if ($request->filled('namaWali')) {
                $data['nama_wali'] = $request->namaWali;
            }
            if ($request->filled('hubunganWali')) {
                $data['hubungan_wali'] = $request->hubunganWali;
            }
            if ($request->filled('noTelpWali')) {
                $data['no_telp_wali'] = $request->noTelpWali;
            }

            // Email yang dipegang baris TERHAPUS dipulihkan, bukan ditolak.
            //
            // `siswas.email` unik di level DB dan model memakai soft delete, jadi
            // baris yang "dihapus" tetap menahan emailnya selamanya. Sebelumnya itu
            // membuat email tak bisa dipakai ulang sama sekali — masalah nyata di
            // sekolah: siswa pindah lalu kembali, atau akun salah ketik terlanjur
            // dihapus. Memulihkan baris lama sekaligus menjaga riwayat akademiknya
            // (nilai, kelas, absensi) tetap tertaut, yang justru hilang kalau
            // dibuatkan baris baru.
            //
            // `nip`/`nik`/`nisn` SENGAJA tetap unique penuh: kalau nomor itu dipegang
            // baris lain — termasuk yang terhapus — datanya memang berbeda orang,
            // dan menimpanya diam-diam jauh lebih berbahaya daripada menolak.
            $dipulihkan = false;
            $siswa = Siswa::onlyTrashed()->where('email', $request->email)->first();
            if ($siswa) {
                $siswa->restore();
                $siswa->update($data);
                $dipulihkan = true;
            } else {
                $siswa = Siswa::create($data);
            }

            // `dipulihkan` diteruskan ke Gateway agar jejak auditnya jujur:
            // memulihkan record lama berbeda dari membuat yang baru — riwayat
            // akademiknya ikut hidup kembali, dan itu perlu terlihat di log.
            return $this->response(
                $dipulihkan
                    ? "Data Siswa dipulihkan dari record yang sebelumnya dihapus."
                    : "Data Siswa berhasil disimpan.",
                Response::HTTP_CREATED,
                ['idSiswa' => $siswa->id, 'dipulihkan' => $dipulihkan]
            );
        } catch (Exception $e) {
            if (!empty($path) && Storage::disk('private')->exists($path)) {
                Storage::disk('private')->delete($path);
            }
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function update(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'idSiswa'      => 'required|integer|exists:siswas,id',
                // Unik terhadap siswa LAIN (termasuk yang terhapus — index DB mencakupnya).
                // Dulu tanpa cek ini, NISN milik siswa lain lolos lalu jadi 500 duplicate key.
                'nisn'         => ['sometimes', 'nullable', 'digits_between:1,16', \Illuminate\Validation\Rule::unique('siswas', 'nisn')->ignore(filter_var($request->input('idSiswa'), FILTER_VALIDATE_INT) ?: null)],
                'namaLengkap'  => 'sometimes|nullable|string|max:75',
                'telephone'    => 'sometimes|nullable|digits_between:1,15',
                'jenisKelamin' => 'sometimes|in:Laki-Laki,Perempuan',
                'status'       => 'sometimes|in:Aktif,Lulus,Berhenti,Pindah',
                'statusDate'   => 'sometimes|date_format:Y-m-d',
                'tempatLahir'  => 'sometimes|nullable|string|max:75',
                'tanggalLahir' => 'sometimes|date_format:Y-m-d',
                'agama'        => 'sometimes|nullable|in:' . self::AGAMA,
                'tanggalMasuk' => 'sometimes|date_format:Y-m-d',
                'alamat'       => 'sometimes|nullable|string|max:1000',
                'foto'         => [
                    'sometimes', 'file', 'image',
                    'mimes:jpeg,png,jpg', 'max:2048', 'bail',
                    'dimensions:min_width=360,min_height=480,max_width=6000,max_height=6000',
                ],
                'namaAyah'     => 'sometimes|nullable|string|max:75',
                'namaIbu'      => 'sometimes|nullable|string|max:75',
                'pekerjaanAyah'=> 'sometimes|nullable|string|max:75',
                'pekerjaanIbu' => 'sometimes|nullable|string|max:75',
                'noTelpAyah'   => 'sometimes|nullable|digits_between:1,15',
                'noTelpIbu'    => 'sometimes|nullable|digits_between:1,15',
                'namaWali'     => 'sometimes|nullable|string|max:75',
                'hubunganWali' => 'sometimes|nullable|string|max:75',
                'noTelpWali'   => 'sometimes|nullable|digits_between:1,15',
            ]);

            if ($validate->fails()) {
                return $this->response(
                    $validate->errors()->first(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $validate->errors()
                );
            }

            $siswa = Siswa::find($request->idSiswa);
            if ($siswa === null) {
                return $this->response("Data sudah dihapus.", Response::HTTP_NOT_FOUND);
            }

            $updateData = [];
            if ($request->filled('nisn')) {
                $updateData['nisn'] = $request->nisn;
            }
            if ($request->filled('namaLengkap')) {
                $updateData['nama_lengkap'] = $request->namaLengkap;
            }
            if ($request->filled('telephone')) {
                $updateData['telephone'] = $request->telephone;
            }
            if ($request->filled('jenisKelamin')) {
                $updateData['jenis_kelamin'] = $request->jenisKelamin;
            }
            if ($request->filled('status')) {
                $updateData['status'] = $request->status;
            }
            if ($request->filled('statusDate')) {
                $updateData['status_date'] = $request->statusDate;
            }
            if ($request->filled('tempatLahir')) {
                $updateData['tempat_lahir'] = $request->tempatLahir;
            }
            if ($request->filled('tanggalLahir')) {
                $updateData['tanggal_lahir'] = $request->tanggalLahir;
            }
            if ($request->filled('alamat')) {
                $updateData['alamat'] = $request->alamat;
            }
            if ($request->filled('tanggalMasuk')) {
                $updateData['tanggal_masuk'] = $request->tanggalMasuk;
            }
            if ($request->hasFile('foto')) {
                $directoryStorage = 'profiles';
                $filename = $this->generateUniqueFilename($directoryStorage, 'webp');
                $newPath  = "{$directoryStorage}/{$filename}";
                Storage::disk('private')->put($newPath, (string) $this->convertImage($request->file('foto')));

                // getRawOriginal: ambil PATH asli, bukan accessor foto (base64)
                $oldFoto = $siswa->getRawOriginal('foto');
                if ($oldFoto && Storage::disk('private')->exists($oldFoto)) {
                    Storage::disk('private')->delete($oldFoto);
                }
                $updateData['foto'] = $newPath;
            }
            if ($request->filled('agama')) {
                $updateData['agama'] = $request->agama;
            }
            if ($request->filled('namaAyah')) {
                $updateData['nama_ayah'] = $request->namaAyah;
            }
            if ($request->filled('namaIbu')) {
                $updateData['nama_ibu'] = $request->namaIbu;
            }
            if ($request->filled('pekerjaanAyah')) {
                $updateData['pekerjaan_ayah'] = $request->pekerjaanAyah;
            }
            if ($request->filled('pekerjaanIbu')) {
                $updateData['pekerjaan_ibu'] = $request->pekerjaanIbu;
            }
            if ($request->filled('noTelpAyah')) {
                $updateData['no_telp_ayah'] = $request->noTelpAyah;
            }
            if ($request->filled('noTelpIbu')) {
                $updateData['no_telp_ibu'] = $request->noTelpIbu;
            }
            if ($request->filled('namaWali')) {
                $updateData['nama_wali'] = $request->namaWali;
            }
            if ($request->filled('hubunganWali')) {
                $updateData['hubungan_wali'] = $request->hubunganWali;
            }
            if ($request->filled('noTelpWali')) {
                $updateData['no_telp_wali'] = $request->noTelpWali;
            }

            if (empty($updateData)) {
                // `email` sengaja TIDAK bisa diubah lewat endpoint ini: ia kunci
                // penghubung antara akun login (Gateway `users`) dan record domain.
                // Seluruh endpoint layan-diri meresolusi lewat email (`/lookup?email=`,
                // dipakai `rekap/pegawai/saya`, `siswa/saya`, scoping guru), dan tidak
                // ada transaksi lintas-service — mengubahnya di satu sisi saja akan
                // memutus tautan itu tanpa ada yang gagal.
                //
                // Dulu pesannya generik "Tidak ada data yang diperbarui", sehingga
                // pemanggil yang memang bermaksud mengganti email mengira request-nya
                // yang salah bentuk, bukan bahwa field-nya memang immutable.
                return $this->response(
                    $request->filled('email')
                        ? "Email tidak dapat diubah di sini. Tidak ada data lain yang diperbarui."
                        : "Tidak ada data yang diperbarui.",
                    Response::HTTP_BAD_REQUEST
                );
            }

            $siswa->update($updateData);

            // Jangan balas "berhasil diupdate" polos saat pemanggil mengirim email
            // BERBEDA — field lain memang tersimpan, tapi emailnya diam-diam
            // diabaikan dan pemanggil berhak tahu.
            $pesanSukses = "Siswa dengan id:{$request->idSiswa} berhasil diupdate.";
            if ($request->filled('email')
                && strcasecmp(trim((string) $request->email), (string) $siswa->email) !== 0) {
                $pesanSukses .= " Email TIDAK ikut diubah — email adalah kunci penghubung ke akun login.";
            }

            return $this->response(
                $pesanSukses,
                Response::HTTP_ACCEPTED,
                $this->toApiArray($siswa->fresh()->toArray())
            );
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $validate = Validator::make(['id' => $id], [
                'id' => 'required|integer|exists:siswas,id',
            ], [
                'id.exists' => "Siswa dengan id:{$id} tidak ada di database.",
            ]);

            if ($validate->fails()) {
                return $this->response(
                    $validate->errors()->first(),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    $validate->errors()
                );
            }

            $siswa = Siswa::withTrashed()->find($id);
            if (!$siswa || $siswa->trashed()) {
                return $this->response("Data sudah dihapus.", Response::HTTP_NOT_FOUND);
            }

            $siswa->delete();

            return $this->response(
                "Siswa dengan id:{$id} berhasil dihapus.",
                Response::HTTP_ACCEPTED,
                ['email' => $siswa->email]
            );
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Lookup minimal untuk keperluan internal (Gateway resolve siswa_id dari email)
    public function lookupByEmail(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'email' => 'required|email',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $siswa = Siswa::where('email', $request->email)->first();
            if (!$siswa) {
                return $this->response('Siswa tidak ditemukan.', Response::HTTP_NOT_FOUND);
            }

            return $this->response("Siswa ditemukan.", Response::HTTP_OK, [
                'idSiswa'     => $siswa->id,
                'namaLengkap' => $siswa->nama_lengkap,
                'email'       => $siswa->email,
            ]);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Lookup NAMA siswa secara batch berdasarkan daftar id.
     * Dipakai Gateway untuk melengkapi nama pada respons akademik/absensi yang
     * hanya berisi id — menggantikan pola lama "ambil SEMUA siswa lalu petakan",
     * yang mentransfer seluruh tabel hanya untuk mencari puluhan nama.
     */
    public function byIds(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'ids'   => 'required|array|min:1|max:1000',
                'ids.*' => 'integer|min:1',
            ], [
                'ids.max' => 'Maksimal 1000 id per permintaan.',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $ids = array_values(array_unique($request->ids));

            // 'status' disertakan agar pemanggil bisa menyaring siswa non-aktif
            // (Lulus/Berhenti/Pindah) — dipakai laporan ranking se-angkatan.
            $siswa = Siswa::whereIn('id', $ids)
                ->get(['id', 'nama_lengkap', 'nisn', 'status'])
                ->map(fn($s) => [
                    'idSiswa'     => $s->id,
                    'namaLengkap' => $s->nama_lengkap,
                    'nisn'        => $s->nisn,
                    'status'      => $s->status,
                ]);

            return $this->response('Nama siswa (batch).', Response::HTTP_OK, $siswa);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Lookup untuk Gateway resolve kartu absensi (scan) -> siswa
    public function lookupByKartu(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'uid' => 'required|string|max:32',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $siswa = Siswa::where('kartu_uid', $request->uid)->first();
            if (!$siswa) {
                return $this->response('Kartu tidak dikenali.', Response::HTTP_NOT_FOUND);
            }

            return $this->response("Kartu ditemukan.", Response::HTTP_OK, [
                'idSiswa'     => $siswa->id,
                'namaLengkap' => $siswa->nama_lengkap,
                'kartuStatus' => $siswa->kartu_status,
            ]);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Terbitkan/ganti kartu absensi: generate UID unik (prefix SIS-), set aktif.
    // Re-terbitkan menimpa UID lama -> kartu fisik lama otomatis mati.
    public function terbitkanKartu(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'idSiswa' => 'required|integer|exists:siswas,id',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $siswa = Siswa::find($request->idSiswa);
            if (!$siswa) {
                return $this->response("Data sudah dihapus.", Response::HTTP_NOT_FOUND);
            }

            do {
                $uid = 'SIS-' . strtoupper(Str::random(12));
            } while (Siswa::where('kartu_uid', $uid)->exists());

            $siswa->update([
                'kartu_uid'            => $uid,
                'kartu_status'         => 'aktif',
                'kartu_diterbitkan_at' => now(),
            ]);

            return $this->response("Kartu diterbitkan.", Response::HTTP_OK, [
                'idSiswa'            => $siswa->id,
                'kartuUid'          => $uid,
                'kartuStatus'       => 'aktif',
                'kartuDiterbitkanAt'=> $siswa->kartu_diterbitkan_at,
            ]);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // Blokir kartu (hilang/blokir) tanpa menerbitkan yang baru -> scan ditolak.
    public function blokirKartu(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'idSiswa' => 'required|integer|exists:siswas,id',
                'status'  => 'sometimes|in:hilang,blokir',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $siswa = Siswa::find($request->idSiswa);
            if (!$siswa) {
                return $this->response("Data sudah dihapus.", Response::HTTP_NOT_FOUND);
            }
            if (!$siswa->kartu_uid) {
                return $this->response("Siswa belum memiliki kartu.", Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $status = $request->input('status', 'hilang');
            $siswa->update(['kartu_status' => $status]);

            return $this->response("Kartu diblokir ({$status}).", Response::HTTP_OK, [
                'idSiswa'     => $siswa->id,
                'kartuStatus' => $status,
            ]);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function toApiArray(array $data): array
    {
        $map = [
            'id'            => 'idSiswa',
            'nama_lengkap'  => 'namaLengkap',
            'jenis_kelamin' => 'jenisKelamin',
            'tempat_lahir'  => 'tempatLahir',
            'tanggal_lahir' => 'tanggalLahir',
            'tanggal_masuk' => 'tanggalMasuk',
            'status_date'   => 'statusDate',
            'nama_ayah'     => 'namaAyah',
            'nama_ibu'      => 'namaIbu',
            'pekerjaan_ayah'=> 'pekerjaanAyah',
            'pekerjaan_ibu' => 'pekerjaanIbu',
            'no_telp_ayah'  => 'noTelpAyah',
            'no_telp_ibu'   => 'noTelpIbu',
            'nama_wali'     => 'namaWali',
            'hubungan_wali' => 'hubunganWali',
            'no_telp_wali'  => 'noTelpWali',
            // Dulu tak dipetakan -> detail siswa mengirim snake_case, padahal karyawan &
            // respons terbitkan/blokir kartu camelCase (temuan app 2026-10-31).
            'kartu_uid'            => 'kartuUid',
            'kartu_status'         => 'kartuStatus',
            'kartu_diterbitkan_at' => 'kartuDiterbitkanAt',
        ];
        $result = [];
        foreach ($data as $key => $value) {
            $result[$map[$key] ?? $key] = $value;
        }
        return $result;
    }

    private function generateUniqueFilename(string $directory, string $extension): string
    {
        do {
            $filename = Carbon::now()->format('Y-m-d')
                . '_' . Str::random(12)
                . '.' . $extension;
        } while (Storage::disk('private')->exists("{$directory}/{$filename}"));

        return $filename;
    }

    private function convertImage(\Illuminate\Http\UploadedFile $file, int $quality = 85): mixed
    {
        // autoOrientation dimatikan: kalau aktif, read() memutar gambar RESOLUSI PENUH
        // sesuai EXIF — foto potret HP 12 MP jadi ~194 MB, 6000x6000 ~568 MB, lewat
        // memory_limit. Crop dulu (dimensi ditukar bila EXIF 5-8 menukar sisi), baru
        // putar hasil kecilnya: puncak tinggal biaya decode (~150 MB di 6000x6000).
        $gambar   = ImageManager::gd(autoOrientation: false)->read($file->getPathname());
        $tertukar = in_array($gambar->exif('IFD0.Orientation'), [5, 6, 7, 8], true);

        return $gambar->coverDown($tertukar ? 480 : 360, $tertukar ? 360 : 480)
            ->orient()
            ->toWebp($quality);
    }

    /**
     * GET /{prefix}/nama — daftar id + nama saja, TERMASUK yang sudah dihapus.
     *
     * Dua kebutuhan yang dijawab satu endpoint:
     *
     *  1. Resolusi nama historis. Endpoint riwayat hanya membalas id, dan klien
     *     meresolusinya dari cache roster AKTIF. Entitas yang sudah lulus/pindah/
     *     dihapus tak ada di sana, sehingga tampil sebagai "#<id>". Karena itu
     *     endpoint ini memakai withTrashed() — justru yang non-aktif yang jadi
     *     masalah, dan menyembunyikannya di sini akan mempertahankan bug-nya.
     *
     *  2. Cache nama sekolah besar. `/all` dibatasi per_page<=200; sekolah dengan
     *     ribuan siswa akan terpotong dan sisanya tampil "#<id>". Endpoint ini
     *     ringan (2 kolom, tanpa foto/PII) sehingga aman dimuat sekaligus.
     *
     * `?ids=1,2,3` menyaring ke id tertentu (dipakai Gateway saat memperkaya
     * respons); tanpa `ids` mengembalikan seluruhnya.
     *
     * BUKAN pengganti `/all` untuk dropdown: daftar ini memuat entitas non-aktif.
     */
    public function nama(Request $request)
    {
        try {
            $validate = Validator::make($request->all(), [
                'ids' => 'sometimes|string|max:4000',
            ]);
            if ($validate->fails()) {
                return $this->response($validate->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY, $validate->errors());
            }

            $q = Siswa::withTrashed()->select('id', 'nama_lengkap');

            if ($request->filled('ids')) {
                $ids = collect(explode(',', (string) $request->input('ids')))
                    ->map(fn($v) => (int) trim($v))
                    ->filter(fn($v) => $v > 0)
                    ->unique()
                    ->values();

                // ids= yang dikirim tapi tak menyisakan angka valid harus balas
                // kosong, bukan SELURUH tabel — kalau tidak, satu salah ketik di
                // klien menarik seluruh data sekolah.
                if ($ids->isEmpty()) {
                    return $this->response('Daftar nama.', Response::HTTP_OK, []);
                }
                $q->whereIn('id', $ids->all());
            }

            $rows = $q->orderBy('nama_lengkap')->get()->map(fn($r) => [
                'idSiswa'   => $r->id,
                'namaLengkap' => $r->nama_lengkap,
            ])->all();

            return $this->response('Daftar nama.', Response::HTTP_OK, $rows);
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GET /{prefix}/foto/{id} — kirim berkas foto apa adanya (bukan Base64).
     *
     * Brief menyarankan URL gaya `/storage/...`, tapi foto disimpan di disk
     * `private` dan TIDAK dilayani langsung web server — disengaja: memindahkannya
     * ke disk publik membuat foto setiap siswa bisa diambil siapa saja yang
     * menebak URL-nya. Karena itu URL-nya menunjuk ke endpoint ini, yang tetap
     * melewati autentikasi + gating role Gateway seperti endpoint lain.
     *
     * Klien (Coil/OkHttp) cukup mengirim header Authorization seperti biasa.
     */
    public function foto(Request $request, $id)
    {
        try {
            $row = Siswa::withTrashed()->find($id);
            if (!$row) {
                return $this->response('Data tidak ditemukan.', Response::HTTP_NOT_FOUND);
            }

            // getRawOriginal: lewati accessor yang mengubah path menjadi Base64.
            $path = $row->getRawOriginal('foto');
            if (!$path || !Storage::disk('private')->exists($path)) {
                return $this->response('Foto tidak tersedia.', Response::HTTP_NOT_FOUND);
            }

            return response(Storage::disk('private')->get($path), 200)
                ->header('Content-Type', Storage::disk('private')->mimeType($path) ?: 'image/webp')
                // Foto jarang berubah dan berat; biarkan klien menyimpannya.
                // `private` supaya proxy bersama tidak ikut menyimpan.
                ->header('Cache-Control', 'private, max-age=86400');
        } catch (Exception $e) {
            return $this->response($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
