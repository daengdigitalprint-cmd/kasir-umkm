<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Pengaturan bot CS/Sales WhatsApp (satu baris), diisi dari Super Admin > Bot WhatsApp.
 */
class WaBotSetting extends Model
{
    /** Jeda bawaan tiap follow-up (jam): besok, 3 hari, seminggu. */
    public const DEFAULT_FOLLOWUP_HOURS = [24, 72, 168];

    protected $fillable = [
        'enabled',
        'reply_scope',
        'scope_keywords',
        'lead_outreach_enabled',
        'store_outreach_enabled',
        'followup_enabled',
        'agent_name',
        'style',
        'knowledge',
        'setup_help_enabled',
        'setup_help_text',
        'followup_hours',
        'active_start',
        'active_end',
        'daily_followup_limit',
        'notify_number',
        'webhook_secret',
    ];

    protected $hidden = ['webhook_secret'];

    protected $attributes = [
        'enabled' => false,
        'setup_help_enabled' => true,
        'reply_scope' => 'relevant',
        'lead_outreach_enabled' => false,
        'store_outreach_enabled' => false,
        'followup_enabled' => false,
        'agent_name' => 'Nisa',
        'active_start' => 8,
        'active_end' => 20,
        'daily_followup_limit' => 30,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'lead_outreach_enabled' => 'boolean',
            'store_outreach_enabled' => 'boolean',
            'followup_enabled' => 'boolean',
            'setup_help_enabled' => 'boolean',
            'followup_hours' => 'array',
            'active_start' => 'integer',
            'active_end' => 'integer',
            'daily_followup_limit' => 'integer',
        ];
    }

    /**
     * Layanan bantu setup bawaan, sama dengan yang selama ini ditawarkan tim
     * lewat template follow-up. Admin bisa menggantinya di pengaturan bot.
     */
    public const DEFAULT_SETUP_HELP = 'Tim Kasir UMKM membantu menyiapkan aplikasi sampai siap dipakai jualan, gratis. '
        .'Yang bisa dibantu: memandu pendaftaran akun; menginputkan produk (orangnya cukup mengirim daftar produk dan harganya ke chat ini, '
        .'boleh foto menu, foto daftar harga, catatan tulisan tangan, atau file Excel, lalu tim yang memasukkannya ke aplikasi dan orangnya tinggal mengecek); '
        .'dan memandu transaksi pertama lewat chat. Penginputan dikerjakan admin, bukan oleh kamu.';

    /** Uraian layanan bantu setup yang berlaku: tulisan admin, atau bawaan bila kosong. */
    public function setupHelpText(): string
    {
        return filled($this->setup_help_text) ? trim((string) $this->setup_help_text) : self::DEFAULT_SETUP_HELP;
    }

    /** Baris pengaturan; dibuat (lengkap dengan kunci webhook) saat pertama diminta. */
    public static function current(): self
    {
        $setting = static::query()->first();

        if (! $setting) {
            $setting = static::query()->create(['webhook_secret' => Str::random(40)]);
        } elseif (blank($setting->webhook_secret)) {
            $setting->update(['webhook_secret' => Str::random(40)]);
        }

        return $setting;
    }

    /**
     * Jeda follow-up yang berlaku (jam), urut dari yang paling awal.
     *
     * @return array<int, int>
     */
    public function followupSchedule(): array
    {
        $hours = collect($this->followup_hours ?: self::DEFAULT_FOLLOWUP_HOURS)
            ->map(fn ($hour) => (int) $hour)
            ->filter(fn (int $hour) => $hour >= 1)
            ->take(5)
            ->values()
            ->all();

        return $hours === [] ? self::DEFAULT_FOLLOWUP_HOURS : $hours;
    }

    /** Apakah sekarang dalam jam kirim (zona waktu bot), supaya tidak menyapa orang tengah malam. */
    public function withinActiveHours(?Carbon $now = null): bool
    {
        $hour = ($now ?? now())->copy()->setTimezone(config('salesbot.timezone', 'Asia/Jakarta'))->hour;

        return $hour >= $this->active_start && $hour < $this->active_end;
    }
}
