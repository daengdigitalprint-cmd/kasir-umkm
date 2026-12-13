<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Masa simpan log aktivitas
    |--------------------------------------------------------------------------
    |
    | Log aktivitas yang lebih tua dari jumlah hari ini dihapus oleh jadwal
    | harian `model:prune`. Kosong/0 = tidak pernah dihapus.
    |
    */

    'retention_days' => env('ACTIVITY_LOG_RETENTION_DAYS'),

];
