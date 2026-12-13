<?php

// Bawaan framework menumpuk satu berkas selamanya; di sini berkas harian, dibuang setelah LOG_DAILY_DAYS.
return ['channels' => ['stack' => ['driver' => 'stack', 'channels' => explode(',', (string) env('LOG_STACK', 'daily')), 'ignore_exceptions' => false]]];
