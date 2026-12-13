<?php

namespace App\Http\Controllers\Akademik;

use App\Services\Layanan;
use Barryvdh\DomPDF\Facade\Pdf;
use Bersama\Angka;
use Bersama\Tolak;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laporan peringkat satu angkatan (satu tingkat, opsional satu jurusan). Nilainya dari AkademikService,
 * kelasnya dari ClassMicroservices, nama & statusnya dari SiswaService. Peringkat dihitung di sini:
 * seri diurutkan menurut nama, yang baru diketahui setelah ketiganya digabung.
 */
class PeringkatAngkatanController extends AkademikController
{
    private const TINGKAT = [1 => 'X', 2 => 'XI', 3 => 'XII'];

    /** Skala predikat bawaan sekolah: ambang bawah => huruf. */
    private const PREDIKAT = [90 => 'A', 80 => 'B', 70 => 'C', 60 => 'D', 0 => 'E'];

    public function index(Request $request): Response
    {
        $d = $this->hitung($request);

        return $this->response($d['ranking'] ? 'Peringkat se-angkatan.' : 'Tidak ada siswa aktif pada angkatan tersebut.', 200, $d);
    }

    /** ?format=csv|pdf — perhitungannya sama dengan index(), jadi angka di layar dan di berkas tak pernah beda. */
    public function export(Request $request): Response
    {
        $format = $request->input('format', 'csv');
        $format = is_string($format) ? strtolower($format) : '';
        if (!in_array($format, ['csv', 'pdf'], true)) {
            throw new Tolak('Format harus csv atau pdf.', 422);
        }
        $d = $this->hitung($request);

        // Satu-satunya endpoint yang mengeluarkan nama + NISN + nilai satu angkatan sebagai berkas.
        $this->audit('exported', 'ranking_angkatan', $d['tingkat'], [
            'tingkat'     => (string) $d['tingkat'],
            'jurusan'     => $d['jurusan'] ?? 'semua',
            'tahunAjaran' => $d['tahunAjaran'],
            'semester'    => (string) $d['semester'],
            'format'      => $format,
            'jumlahSiswa' => (string) $d['totalSiswa'],
        ]);

        $tingkat = self::TINGKAT[$d['tingkat']];
        // Jurusan dan tahun ajaran berasal dari klien: '/' atau petik di nama berkas merusak header-nya.
        $nama    = preg_replace('/[^\w.-]+/', '-', "peringkat-angkatan-{$tingkat}-" . ($d['jurusan'] ?? 'SEMUA') . "-{$d['tahunAjaran']}-sem{$d['semester']}.{$format}");

        return $format === 'pdf'
            ? Pdf::loadView('laporan.ranking-angkatan', ['d' => $d, 'tingkat' => $tingkat])->setPaper('a4', 'portrait')->download($nama)
            : response($this->csv($d, $tingkat), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$nama}\""]);
    }

    private function hitung(Request $request): array
    {
        $request->validate(['tingkat' => 'required|in:1,2,3', 'jurusan' => 'sometimes|string|max:20', 'detail' => 'sometimes|in:0,1']);
        [$ta, $sem] = $this->periode($request, 'Belum ada semester aktif; kirim tahun_ajaran & semester secara eksplisit.', 422);
        $jurusan = $request->filled('jurusan') ? strtoupper($request->jurusan) : null;
        $detail  = $request->boolean('detail');

        $kelas = Layanan::dari('class')->semua('all', array_filter(['tingkat' => $request->tingkat, 'jurusan' => $jurusan]))
            ?? throw new \RuntimeException('Gagal mengambil data kelas.');
        $kelas = array_column($kelas, 'namaKelas', 'idKelas') ?: throw new Tolak('Tidak ada kelas pada tingkat/jurusan tersebut.', 404);

        $r = Layanan::dari('akademik')->kirim('GET', 'nilai/angkatan/rekap', [
            'kelas_ids' => implode(',', array_keys($kelas)), 'tahun_ajaran' => $ta, 'semester' => $sem, 'detail' => (int) $detail,
        ]);
        if ($r->getStatusCode() !== 200) {
            throw new HttpResponseException($r);
        }
        $baris = Layanan::isi($r)['data']['siswa'];
        $siswa = Layanan::dari('siswa')->menurutId(array_values(array_unique(array_column($baris, 'siswaId'))))
            ?? throw new \RuntimeException('Gagal mengambil data siswa.');
        $siswa = array_column($siswa, null, 'idSiswa');

        // Siswa yang lulus/berhenti/pindah dibuang SEBELUM peringkat dihitung.
        $baris = array_values(array_filter($baris, fn ($b) => ($siswa[$b['siswaId']]['status'] ?? null) === 'Aktif'));
        usort($baris, fn ($a, $b) => $b['rataRata'] <=> $a['rataRata']
            ?: strcasecmp($siswa[$a['siswaId']]['namaLengkap'], $siswa[$b['siswaId']]['namaLengkap'])
            ?: $a['siswaId'] <=> $b['siswaId']);
        $rata = array_column($baris, 'rataRata');

        return [
            'tingkat'          => (int) $request->tingkat,
            'jurusan'          => $jurusan,
            'tahunAjaran'      => $ta,
            'semester'         => (int) $sem,
            'rataRataAngkatan' => Angka::rata($rata),
            'totalSiswa'       => count($baris),
            'ranking'          => array_map(fn ($peringkat, $b) => [
                'peringkat'    => $peringkat,
                'siswaId'      => $b['siswaId'],
                'namaLengkap'  => $siswa[$b['siswaId']]['namaLengkap'],
                'nisn'         => $siswa[$b['siswaId']]['nisn'],
                'kelas'        => $kelas[$b['kelasId']] ?? null,
                'rataRata'     => (float) $b['rataRata'],
                'predikat'     => self::predikat((float) $b['rataRata']),
                'jumlahMapel'  => $b['jumlahMapel'],
                'belumDinilai' => $b['belumDinilai'],
            ] + ($detail ? ['nilai' => array_map(fn ($n) => $n + ['predikat' => self::predikat((float) $n['nilaiAkhir'])], $b['nilai'])] : []), Angka::peringkat($rata), $baris),
        ];
    }

    public static function predikat(float $nilai): string
    {
        foreach (self::PREDIKAT as $min => $huruf) {
            if ($nilai >= $min) {
                return $huruf;
            }
        }

        return 'E';
    }

    private function csv(array $d, string $tingkat): string
    {
        $baris = [
            ['Laporan Peringkat Se-Angkatan'],
            ['Tingkat', $tingkat],
            ['Jurusan', $d['jurusan'] ?? 'Semua jurusan'],
            ['Tahun Ajaran', $d['tahunAjaran']],
            ['Semester', $d['semester']],
            ['Rata-rata Angkatan', $d['rataRataAngkatan']],
            ['Jumlah Siswa', $d['totalSiswa']],
            [],
            ['Peringkat', 'NISN', 'Nama', 'Kelas', 'Rata-rata', 'Predikat', 'Mapel Dinilai', 'Belum Dinilai'],
            ...array_map(fn ($r) => [$r['peringkat'], $r['nisn'], $r['namaLengkap'], $r['kelas'], $r['rataRata'], $r['predikat'], $r['jumlahMapel'] - $r['belumDinilai'], $r['belumDinilai']], $d['ranking']),
        ];
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF");   // BOM: Excel membaca huruf beraksen dengan benar
        foreach ($baris as $b) {
            fputcsv($f, array_map(self::amankanSel(...), $b), ';', '"', '');   // titik koma = bawaan Excel Indonesia
        }
        rewind($f);

        return stream_get_contents($f);
    }

    /**
     * Sel berawalan = + - @ tab atau CR dijalankan Excel/Sheets sebagai RUMUS (mis. nama siswa
     * `=HYPERLINK(...)`), jadi diberi petik di depan. Angka, termasuk yang negatif, dibiarkan.
     */
    public static function amankanSel(mixed $v): mixed
    {
        return is_string($v) && !is_numeric($v) && preg_match('/\A(?:[=@\t\r]|[+-].)/s', $v) ? "'{$v}" : $v;
    }
}
