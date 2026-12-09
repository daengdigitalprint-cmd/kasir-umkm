<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bot CS/Sales: saklar untuk menyapa toko yang baru daftar dan produknya masih kosong.
     */
    public function up(): void
    {
        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->boolean('store_outreach_enabled')->default(false)->after('lead_outreach_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->dropColumn('store_outreach_enabled');
        });
    }
};
