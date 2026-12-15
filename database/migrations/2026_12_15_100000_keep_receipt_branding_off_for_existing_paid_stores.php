<?php

use App\Models\Store;
use App\Support\ReceiptSettings;
use Illuminate\Database\Migrations\Migration;

/**
 * Tulisan "Kasir UMKM by MaccaPOS" di struk kini menyala secara bawaan untuk toko berbayar.
 * Toko berbayar yang sudah ada selama ini struknya bersih, jadi saklarnya dimatikan di sini
 * agar struk mereka tidak berubah tiba-tiba. Toko Gratis dan masa coba dilewati: di sana
 * tulisan wajib tampil dan saklar ini tidak dibaca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Store::withoutEvents(function (): void {
            Store::query()->with('subscriptionPlan')->chunkById(200, function ($stores): void {
                foreach ($stores as $store) {
                    $settings = $store->settings ?? [];
                    if (array_key_exists('receipt_show_branding', $settings) || ReceiptSettings::brandingLocked($store)) {
                        continue;
                    }

                    $settings['receipt_show_branding'] = false;
                    $store->timestamps = false;
                    $store->forceFill(['settings' => $settings])->save();
                }
            });
        });
    }

    public function down(): void
    {
        // Tidak dibalik: setelah migrasi, nilai mati bisa juga berasal dari pilihan pemilik toko.
    }
};
