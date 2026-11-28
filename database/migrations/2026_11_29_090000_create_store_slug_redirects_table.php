<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat tautan toko. Saat pemilik mengubah tautan (slug) tokonya, tautan lama
 * disimpan di sini supaya /antar/{slug-lama} yang sudah dibagikan ke pelanggan
 * (WhatsApp, bio, QR cetak) tetap dialihkan ke tautan baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_slug_redirects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('old_slug')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_slug_redirects');
    }
};
