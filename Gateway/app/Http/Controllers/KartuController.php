<?php

namespace App\Http\Controllers;

use Bersama\Tolak;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class KartuController extends Controller
{
    /** QR dari UID kartu untuk dicetak. SVG: PNG butuh ekstensi imagick. */
    public function qr(Request $request): Response
    {
        $data = $request->query('data');
        $data = is_string($data) ? trim($data) : '';
        if ($data === '' || strlen($data) > 64) {
            throw new Tolak('UID kartu (parameter data) wajib diisi, maksimal 64 karakter.', 422);
        }

        return response(QrCode::format('svg')->size(320)->margin(1)->errorCorrection('M')->generate($data), 200, [
            'Content-Type'  => 'image/svg+xml',
            'Cache-Control' => 'no-store',
        ]);
    }
}
