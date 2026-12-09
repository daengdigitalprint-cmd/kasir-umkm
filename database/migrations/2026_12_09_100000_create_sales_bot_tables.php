<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bot CS/Sales WhatsApp (Super Admin): kontak, riwayat chat, memori per
     * kontak, dan satu baris pengaturan bot.
     */
    public function up(): void
    {
        Schema::create('wa_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique(); // dinormalkan: 628xxxx
            // JID asli dari gateway; balasan dikirim ke sini agar sampai ke chat yang sama.
            $table->string('jid', 80)->nullable();
            $table->string('name', 120)->nullable();
            $table->foreignId('ad_lead_id')->nullable()->constrained('ad_leads')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Kendali bot per kontak
            $table->boolean('bot_paused')->default(false);
            $table->timestamp('paused_until')->nullable(); // jeda sementara saat admin ambil alih
            $table->boolean('needs_human')->default(false)->index();
            $table->timestamp('opted_out_at')->nullable();

            // Memori: catatan yang dipelajari bot dari percakapan dengan kontak ini
            $table->text('memory')->nullable();
            $table->unsignedBigInteger('memory_message_id')->nullable();

            // Ringkasan untuk daftar inbox
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_message_preview', 160)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_outbound_at')->nullable();

            // Follow-up otomatis
            $table->unsignedTinyInteger('followup_count')->default(0);
            $table->timestamp('last_followup_at')->nullable();

            $table->timestamps();
        });

        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wa_contact_id')->constrained('wa_contacts')->cascadeOnDelete();
            $table->string('direction', 3); // in|out
            $table->string('sender', 10); // contact|bot|admin
            $table->string('kind', 12)->default('chat'); // chat|followup|outreach
            $table->text('body');
            $table->string('wa_message_id', 120)->nullable()->unique(); // ID dari gateway, untuk cegah dobel
            $table->string('status', 10)->default('sent'); // sent|failed
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->index(['wa_contact_id', 'id']);
            $table->index(['kind', 'created_at']);
        });

        Schema::create('wa_bot_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false); // saklar utama: bot membalas chat masuk
            $table->string('reply_scope', 10)->default('all'); // all|known
            $table->boolean('lead_outreach_enabled')->default(false); // sapa lead iklan baru
            $table->boolean('followup_enabled')->default(false); // tindak lanjut chat yang menggantung
            $table->string('agent_name', 40)->default('Nisa');
            $table->text('style')->nullable(); // arahan gaya bahasa dari admin
            $table->text('knowledge')->nullable(); // pengetahuan produk dari admin
            $table->json('followup_hours')->nullable(); // jeda tiap follow-up, dalam jam
            $table->unsignedTinyInteger('active_start')->default(8); // jam mulai kirim (WIB)
            $table->unsignedTinyInteger('active_end')->default(20); // jam berhenti kirim (WIB)
            $table->unsignedSmallInteger('daily_followup_limit')->default(30);
            $table->string('notify_number', 20)->nullable(); // nomor admin yang dikabari saat perlu ditangani manusia
            $table->string('webhook_secret', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_bot_settings');
        Schema::dropIfExists('wa_messages');
        Schema::dropIfExists('wa_contacts');
    }
};
