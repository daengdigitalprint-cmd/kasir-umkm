<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            // Kasir timbang (toko ikan): harga dasar per satuan hasil tawar, dan nominal
            // yang diminta pembeli bila barang dijual "senilai rupiah".
            $table->decimal('negotiated_unit_price', 15, 2)->nullable()->after('unit_price');
            $table->decimal('target_amount', 15, 2)->nullable()->after('total_price');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->dropColumn(['negotiated_unit_price', 'target_amount']);
        });
    }
};
