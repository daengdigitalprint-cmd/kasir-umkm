<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WhatsApp Gateway (services/whatsapp-gateway)
    |--------------------------------------------------------------------------
    |
    | base_url  : alamat HTTP gateway (tanpa trailing slash), mis. http://127.0.0.1:3000.
    |             Gateway bawaan ada di services/whatsapp-gateway (lihat README-nya).
    | token     : kunci gateway; sama dengan GATEWAY_API_KEY di .env gateway.
    | timeout   : timeout HTTP ke gateway dalam detik.
    | recipients: fallback daftar nomor tujuan — dipisah koma, mis: "62812...,62813...".
    |             Jika dikosongkan, AlertPushService hanya akan kirim ke user yang
    |             punya kolom phone terisi.
    |
    | Endpoint gateway yang dipakai aplikasi:
    |   POST {base_url}/api/send     { to: "628xxx" | "628xxx@s.whatsapp.net" | "xxx@g.us", message: "..." }
    |   GET  {base_url}/api/state    status sambungan + QR (Super Admin > Bot WhatsApp)
    |   POST {base_url}/api/connect  mulai menautkan nomor (membuat QR)
    |   POST {base_url}/api/logout   putuskan tautan nomor
    */

    'base_url' => env('WHATSAPP_GATEWAY_URL', env('WHATSAPP_WEBHOOK_URL', 'http://localhost:3000')),

    'token' => env('WHATSAPP_TOKEN'),

    'timeout' => (int) env('WHATSAPP_TIMEOUT', 10),

    'recipients' => env('WHATSAPP_RECIPIENTS', env('ALERT_WHATSAPP_RECIPIENTS', '')),
];
