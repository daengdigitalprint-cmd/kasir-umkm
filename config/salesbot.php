<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Bot CS/Sales WhatsApp (Super Admin > Bot WhatsApp)
    |--------------------------------------------------------------------------
    |
    | Saklar, persona, dan pengetahuan diatur dari panel Super Admin. Berkas
    | ini hanya memuat batas teknis yang jarang diubah.
    |
    */

    // Zona waktu untuk jam kirim (jam aktif di pengaturan memakai zona ini).
    'timezone' => env('SALESBOT_TIMEZONE', 'Asia/Jakarta'),

    // Detik menunggu sebelum membalas, supaya beberapa chat beruntun dijawab sekaligus.
    'reply_delay' => (int) env('SALESBOT_REPLY_DELAY', 6),

    // Jeda "mengetik" antar gelembung balasan (detik per 40 huruf, dibatasi).
    'typing_delay' => (bool) env('SALESBOT_TYPING_DELAY', true),

    // Jumlah pesan terakhir yang dibawa sebagai konteks ke AI.
    'history_limit' => 30,

    // Memori kontak diperbarui tiap sekian pesan baru.
    'memory_every' => 6,

    // Jam bot diam setelah admin membalas sendiri (dari panel atau dari HP).
    'takeover_hours' => (int) env('SALESBOT_TAKEOVER_HOURS', 2),

    // Follow-up/sapaan maksimal sekali jalan penjadwal (dijalankan tiap 15 menit).
    'max_per_run' => 5,

    // Lead iklan hanya disapa bila mengisi form dalam rentang ini.
    'outreach_min_minutes' => 3,
    'outreach_max_days' => 14,

    // Toko baru yang produknya masih kosong disapa bila pemiliknya mendaftar dalam rentang ini:
    // cukup lama untuk sempat mencoba sendiri, tetapi masih terhitung baru.
    'store_outreach_min_hours' => (int) env('SALESBOT_STORE_OUTREACH_MIN_HOURS', 3),
    'store_outreach_max_days' => (int) env('SALESBOT_STORE_OUTREACH_MAX_DAYS', 3),

    // Cukup rendah supaya fakta (harga, batas paket) tidak "dikreasikan", cukup tinggi supaya tidak kaku.
    'temperature' => (float) env('SALESBOT_TEMPERATURE', 0.5),

    // Longgar: sebagian model memakai jatah ini untuk "berpikir" sebelum menulis,
    // dan jatah yang sempit membuat balasan terpotong di tengah kalimat.
    'max_tokens' => (int) env('SALESBOT_MAX_TOKENS', 2000),
];
