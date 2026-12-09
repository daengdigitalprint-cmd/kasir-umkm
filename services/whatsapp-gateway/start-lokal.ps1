# Menjalankan gateway di komputer pengembangan (Laravel Herd).
# Node tidak mengenal sertifikat HTTPS buatan Herd, jadi sertifikat CA Herd
# ditambahkan supaya gateway bisa meneruskan chat masuk ke https://<situs>.test.
$ca = Join-Path $env:USERPROFILE '.config\herd\config\valet\CA\LaravelValetCASelfSigned.crt'

if (Test-Path $ca) {
    $env:NODE_EXTRA_CA_CERTS = $ca
}

Set-Location $PSScriptRoot
node index.js
