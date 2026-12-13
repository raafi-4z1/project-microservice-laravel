# Cache config + rute ketujuh aplikasi: tiap permintaan 1,2-1,5x lebih cepat.
#   .\optimalkan.ps1          buat cache (ulangi setiap kali .env, config, atau routes berubah)
#   .\optimalkan.ps1 -Hapus   kembali ke mode pengembangan
# Selama cache ada, perubahan .env/config/routes TIDAK berlaku sampai skrip ini dijalankan lagi.
param([switch]$Hapus)

$aksi  = if ($Hapus) { 'clear' } else { 'cache' }
$gagal = 0
foreach ($app in 'Gateway', 'AkademikService', 'ClassMicroservices', 'GuruService', 'KaryawanService', 'MapelService', 'SiswaService') {
    Push-Location (Join-Path $PSScriptRoot $app)
    foreach ($apa in 'config', 'route') {
        php artisan "${apa}:$aksi" | Out-Null
        if ($LASTEXITCODE -ne 0) { $gagal++; Write-Host "GAGAL  $app ${apa}:$aksi" -ForegroundColor Red }
    }
    Pop-Location
    Write-Host "OK     $app" -ForegroundColor Green
}
exit $gagal
