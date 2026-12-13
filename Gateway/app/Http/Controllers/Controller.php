<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\Layanan;
use Bersama\Kontroler;
use Symfony\Component\HttpFoundation\Response;

abstract class Controller extends Kontroler
{
    /**
     * Teruskan respons service apa adanya; $lanjut(data) hanya dijalankan bila service benar-benar
     * melakukannya (2xx) — di situlah audit dicatat.
     */
    protected function bilaBerhasil(Response $r, callable $lanjut): Response
    {
        if ($r->isSuccessful()) {
            $lanjut(Layanan::isi($r)['data'] ?? []);
        }

        return $r;
    }

    /** Ganti isi `data` sebuah respons 200; selain itu (atau bukan JSON) respons diteruskan apa adanya. */
    protected function ubahData(Response $r, callable $ubah): Response
    {
        $isi = Layanan::isi($r);

        return ($isi['resCode'] ?? null) === 200 && is_array($isi['data'] ?? null)
            ? $this->response($isi['resMsg'] ?? 'OK', 200, $ubah($isi['data']))
            : $r;
    }

    /** Nilai kredensial dan berkas tak pernah masuk audit. */
    protected function audit(string $aksi, string $sumber, mixed $id, array $rincian = []): void
    {
        $pelaku  = auth()->user();
        $rincian = array_filter($rincian, fn ($v, $k) => !$v instanceof \Illuminate\Http\UploadedFile && !str_contains(strtolower((string) $k), 'password'), ARRAY_FILTER_USE_BOTH);
        AuditLog::create([
            'action'       => $aksi,
            'resource'     => $sumber,
            'resource_id'  => $id === null ? null : (string) $id,
            'performed_by' => $pelaku?->email,
            'role'         => $pelaku?->role,
            'ip_address'   => request()->ip(),
            'payload'      => $rincian ?: null,
        ]);
    }
}
