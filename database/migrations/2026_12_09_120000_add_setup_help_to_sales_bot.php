<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bot CS/Sales: tawaran bantu setup (bisa dimatikan dan disunting admin) dan
     * catatan kebutuhan saat percakapan diserahkan ke admin.
     */
    public function up(): void
    {
        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->boolean('setup_help_enabled')->default(true)->after('knowledge');
            $table->text('setup_help_text')->nullable()->after('setup_help_enabled');
        });

        Schema::table('wa_contacts', function (Blueprint $table) {
            // Ringkasan dari bot: apa yang dibutuhkan orangnya dari admin.
            $table->string('handover_note', 200)->nullable()->after('needs_human');
        });
    }

    public function down(): void
    {
        Schema::table('wa_contacts', function (Blueprint $table) {
            $table->dropColumn('handover_note');
        });

        Schema::table('wa_bot_settings', function (Blueprint $table) {
            $table->dropColumn(['setup_help_enabled', 'setup_help_text']);
        });
    }
};
