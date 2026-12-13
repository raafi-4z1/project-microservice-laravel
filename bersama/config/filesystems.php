<?php

// Foto orang: tak pernah lewat URL publik, hanya lewat endpoint ber-otorisasi.
return ['disks' => ['private' => [
    'driver'     => 'local',
    'root'       => storage_path('app/private'),
    'visibility' => 'private',
    'throw'      => false,
    'report'     => false,
]]];
