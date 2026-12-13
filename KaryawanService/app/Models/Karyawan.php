<?php

namespace App\Models;

class Karyawan extends \Bersama\Orang
{
    // boolean asli di JSON, bukan 1/0 — klien memakainya untuk gating menu
    protected $casts = ['kartu_diterbitkan_at' => 'datetime', 'is_admin_sekolah' => 'boolean'];
}
