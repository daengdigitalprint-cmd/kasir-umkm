<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bayar di tempat (COD) lewat kurir.
 *
 * 1. Saat sampai, kurir mencatat cara bayar pelanggan:
 *    - tunai  → pesanan lunas, uangnya "di kurir" (belum masuk shift kasir mana pun);
 *    - transfer/QRIS ke toko → menunggu kasir mencocokkan dengan mutasi rekening.
 * 2. Kasir menerima setoran tunai kurir: uangnya masuk ke shift kas kasir yang sedang buka,
 *    dan jumlah yang diterima vs seharusnya dicatat di courier_settlements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('courier_name', 120)->nullable();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->nullOnDelete();
            $table->unsignedInteger('order_count')->default(0);
            $table->decimal('expected_amount', 15, 2)->default(0);
            $table->decimal('received_amount', 15, 2)->default(0);
            /** Diterima − seharusnya. Negatif = setoran kurang. */
            $table->decimal('difference', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'created_at']);
        });

        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->string('cod_status', 20)->nullable()->after('delivered_by_user_id');
            $table->string('cod_method', 10)->nullable()->after('cod_status');
            $table->decimal('cod_amount', 15, 2)->nullable()->after('cod_method');
            $table->timestamp('cod_collected_at')->nullable()->after('cod_amount');
            $table->foreignId('cod_collected_by')->nullable()->after('cod_collected_at')->constrained('users')->nullOnDelete();
            $table->foreignId('courier_settlement_id')->nullable()->after('cod_collected_by')->constrained('courier_settlements')->nullOnDelete();

            $table->index(['store_id', 'cod_status', 'cod_collected_by']);
        });
    }

    public function down(): void
    {
        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'cod_status', 'cod_collected_by']);
            $table->dropConstrainedForeignId('courier_settlement_id');
            $table->dropConstrainedForeignId('cod_collected_by');
            $table->dropColumn(['cod_status', 'cod_method', 'cod_amount', 'cod_collected_at']);
        });

        Schema::dropIfExists('courier_settlements');
    }
};
