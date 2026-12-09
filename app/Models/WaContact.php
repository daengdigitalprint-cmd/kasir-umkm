<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Orang yang chat dengan nomor WhatsApp pusat: calon pengguna, lead iklan,
 * atau pemilik toko yang sudah terdaftar.
 */
class WaContact extends Model
{
    protected $fillable = [
        'phone',
        'jid',
        'name',
        'ad_lead_id',
        'user_id',
        'bot_paused',
        'paused_until',
        'needs_human',
        'handover_note',
        'opted_out_at',
        'memory',
        'memory_message_id',
        'unread_count',
        'last_message_preview',
        'last_message_at',
        'last_inbound_at',
        'last_outbound_at',
        'followup_count',
        'last_followup_at',
    ];

    protected function casts(): array
    {
        return [
            'bot_paused' => 'boolean',
            'needs_human' => 'boolean',
            'paused_until' => 'datetime',
            'opted_out_at' => 'datetime',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_outbound_at' => 'datetime',
            'last_followup_at' => 'datetime',
            'unread_count' => 'integer',
            'followup_count' => 'integer',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaMessage::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(AdLead::class, 'ad_lead_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Kontak yang diserahkan bot dan menunggu dijawab admin. */
    public function scopeNeedsAttention(Builder $query): Builder
    {
        return $query->where('needs_human', true);
    }

    /**
     * Nomor ke bentuk 628xxxx. JID (628xx@s.whatsapp.net, 628xx:12@...) ikut dirapikan.
     * null bila bukan nomor yang masuk akal (grup, status, LID tanpa nomor).
     */
    public static function normalizePhone(?string $input): ?string
    {
        $input = trim((string) $input);

        if ($input === '' || (str_contains($input, '@') && ! str_contains($input, '@s.whatsapp.net') && ! str_contains($input, '@c.us'))) {
            // Grup, status, saluran, dan alamat @lid (tanpa nomor telepon) bukan nomor.
            return null;
        }

        $local = Str::before(Str::before($input, '@'), ':');
        $digits = preg_replace('/\D+/', '', $local) ?? '';

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8') && strlen($digits) <= 12) {
            $digits = '62'.$digits;
        }

        return preg_match('/^\d{9,15}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Kunci pengganti nomor untuk alamat "@lid": WhatsApp kadang menyembunyikan
     * nomor telepon lawan bicara. Kontaknya tetap bisa dibalas lewat alamat itu.
     */
    public static function lidKey(?string $address): ?string
    {
        $address = trim((string) $address);

        if (! str_ends_with($address, '@lid')) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', Str::before(Str::before($address, '@'), ':')) ?? '';

        return $digits === '' ? null : 'lid'.substr($digits, 0, 17);
    }

    /** Alamat chat pribadi (bukan grup, status, atau saluran). */
    public static function isPrivateAddress(string $address): bool
    {
        return str_ends_with($address, '@s.whatsapp.net') || str_ends_with($address, '@c.us') || str_ends_with($address, '@lid');
    }

    /** Nomor telepon kontak ini belum diketahui (hanya alamat @lid). */
    public function hasHiddenNumber(): bool
    {
        return str_starts_with((string) $this->phone, 'lid');
    }

    /** Cari atau buat kontak dari nomor, sekaligus tautkan ke lead iklan / pengguna terdaftar. */
    public static function forPhone(string $phone, ?string $name = null, ?string $jid = null): self
    {
        $contact = static::query()->firstOrNew(['phone' => $phone]);

        if (! $contact->exists) {
            $contact->name = filled($name) ? Str::limit(trim((string) $name), 120, '') : null;
        }

        if (filled($jid) && str_contains((string) $jid, '@')) {
            $contact->jid = $jid;
        }

        $contact->linkKnownRecords();
        $contact->save();

        return $contact;
    }

    /** Tautkan ke lead iklan dan akun pengguna yang nomornya sama (bila belum). */
    public function linkKnownRecords(): void
    {
        if (! $this->ad_lead_id) {
            $this->ad_lead_id = AdLead::query()->where('whatsapp', $this->phone)->value('id');
        }

        if (! $this->user_id) {
            $local = str_starts_with($this->phone, '62') ? '0'.substr($this->phone, 2) : $this->phone;

            $this->user_id = User::query()
                ->whereIn('phone', [$this->phone, '+'.$this->phone, $local])
                ->orderBy('id')
                ->value('id');
        }

        if (blank($this->name)) {
            $this->name = $this->lead?->name ?? $this->user?->name;
        }
    }

    /** Alamat kirim untuk gateway. */
    public function address(): string
    {
        return filled($this->jid) ? (string) $this->jid : $this->phone.'@s.whatsapp.net';
    }

    public function displayName(): string
    {
        if (filled($this->name)) {
            return (string) $this->name;
        }

        return $this->hasHiddenNumber() ? 'Kontak WhatsApp' : '+'.$this->phone;
    }

    public function isKnown(): bool
    {
        return $this->ad_lead_id !== null || $this->user_id !== null;
    }

    public function hasOptedOut(): bool
    {
        return $this->opted_out_at !== null;
    }

    /** Bot dijeda untuk kontak ini (permanen oleh admin, atau sementara saat admin ambil alih). */
    public function botIsPaused(): bool
    {
        return $this->bot_paused || ($this->paused_until !== null && $this->paused_until->isFuture());
    }

    /** Catat gelembung chat dan perbarui ringkasan kontak untuk inbox. */
    public function record(string $direction, string $sender, string $body, array $extra = []): WaMessage
    {
        $message = $this->messages()->create(array_merge([
            'direction' => $direction,
            'sender' => $sender,
            'body' => $body,
        ], $extra));

        $this->last_message_preview = Str::limit(preg_replace('/\s+/u', ' ', $body) ?? '', 150);
        $this->last_message_at = $message->created_at;

        if ($direction === 'in') {
            $this->last_inbound_at = $message->created_at;
            $this->unread_count++;
            // Orangnya sudah membalas: hitungan follow-up dimulai lagi dari awal.
            $this->followup_count = 0;
        } elseif (($extra['status'] ?? 'sent') === 'sent') {
            $this->last_outbound_at = $message->created_at;
        }

        $this->save();

        return $message;
    }
}
