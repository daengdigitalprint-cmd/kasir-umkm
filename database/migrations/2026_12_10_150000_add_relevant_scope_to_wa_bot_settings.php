<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bot CS/Sales: mode balas "relevant" (kontak terdaftar + chat yang membahas
     * Kasir UMKM) menjadi bawaan, karena nomor pusat bisa sekaligus nomor pribadi
     * admin. Pengaturan yang masih "semua chat" ikut dipindahkan.
     */
    public function up(): void
    {
        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->string('reply_scope', 10)->default('relevant')->change();
            $table->text('scope_keywords')->nullable()->after('reply_scope');
        });

        DB::table('wa_bot_settings')->where('reply_scope', 'all')->update(['reply_scope' => 'relevant']);
    }

    public function down(): void
    {
        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->dropColumn('scope_keywords');
            $table->string('reply_scope', 10)->default('all')->change();
        });
    }
};
