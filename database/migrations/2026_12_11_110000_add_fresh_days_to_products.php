<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Toko ikan: berapa hari produk layak jual sejak stok masuk (null = tidak dipantau).
            $table->unsignedSmallInteger('fresh_days')->nullable()->after('min_stock_level');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('fresh_days');
        });
    }
};
