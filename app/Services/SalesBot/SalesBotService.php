<?php

declare(strict_types=1);

namespace App\Services\SalesBot;

use App\Models\AdLead;
use App\Models\Store;
use App\Models\User;
use App\Models\WaBotSetting;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Alur kerja bot CS/Sales: memutuskan boleh/tidaknya membalas, mengirim
 * gelembung lewat gateway, mencatat riwayat, dan menyerahkan ke admin.
 */
class SalesBotService
{
    public function __construct(
        private readonly SalesBotBrain $brain,
        private readonly WhatsAppGateway $gateway,
    ) {}

    /** Alasan bot tidak membalas otomatis; null berarti boleh membalas. */
    public function blockedReason(WaContact $contact, WaBotSetting $setting): ?string
    {
        return match (true) {
            ! $setting->enabled => 'Bot dimatikan',
            $contact->botIsPaused() => 'Bot dijeda untuk kontak ini',
            $contact->needs_human => 'Menunggu admin',
            $setting->reply_scope === 'known' && ! $contact->isKnown() => 'Bukan lead atau pengguna terdaftar',
            // Mode "relevant" disaring saat chat masuk (lihat WhatsAppWebhookController::inScope).
            default => null,
        };
    }

    /** Balas chat masuk terakhir. Dipanggil dari antrean setelah jeda singkat. */
    public function replyTo(WaContact $contact): void
    {
        $setting = WaBotSetting::current();

        if ($this->blockedReason($contact, $setting) !== null) {
            return;
        }

        $reply = $this->brain->reply($contact, $setting);

        if (! $reply->ok()) {
            // AI bermasalah: jangan diam-diam; tandai supaya admin yang membalas.
            Log::warning('Sales bot gagal membuat balasan', ['contact_id' => $contact->id, 'error' => $reply->error]);
            $this->handover($contact, $setting, 'Bot gagal membuat balasan: '.$reply->error, notify: false);

            return;
        }

        if (! $reply->isEmpty()) {
            $this->sendBubbles($contact, $reply->bubbles, WaMessage::SENDER_BOT, 'chat');
        }

        if ($reply->handover) {
            $this->handover($contact, $setting, $reply->handoverNote ?? 'Bot meminta bantuan admin');
        }

        rescue(fn () => $this->brain->refreshMemory($contact), null, false);
    }

    /**
     * Kirim gelembung berurutan dengan jeda "mengetik". Berhenti di kegagalan pertama.
     *
     * @param  array<int, string>  $bubbles
     */
    public function sendBubbles(WaContact $contact, array $bubbles, string $sender, string $kind): bool
    {
        foreach (array_values($bubbles) as $index => $bubble) {
            if ($index > 0) {
                $this->typingPause($bubble);
            }

            $result = $this->deliver($contact->phone, $contact->address(), $bubble);

            $contact->record('out', $sender, $bubble, [
                'kind' => $kind,
                'status' => $result['ok'] ? 'sent' : 'failed',
                'error' => $result['error'],
            ]);

            if (! $result['ok']) {
                return false;
            }
        }

        return true;
    }

    /** Balasan yang diketik admin dari panel. Bot diam sementara supaya tidak menyela. */
    public function sendManual(WaContact $contact, string $text): WaMessage
    {
        $result = $this->deliver($contact->phone, $contact->address(), $text);

        $message = $contact->record('out', WaMessage::SENDER_ADMIN, $text, [
            'kind' => 'chat',
            'status' => $result['ok'] ? 'sent' : 'failed',
            'error' => $result['error'],
        ]);

        if ($result['ok']) {
            $this->markTakenOver($contact);
        }

        return $message;
    }

    /** Admin mengambil alih: tanda "perlu admin" hilang, bot dijeda beberapa jam. */
    public function markTakenOver(WaContact $contact): void
    {
        $contact->forceFill([
            'needs_human' => false,
            'handover_note' => null,
            'unread_count' => 0,
            'paused_until' => now()->addHours((int) config('salesbot.takeover_hours', 2)),
        ])->save();

        Cache::forget('salesbot:admin-examples');
    }

    /** Serahkan percakapan ke admin beserta kebutuhannya, dan (bila diatur) kabari nomor admin. */
    public function handover(WaContact $contact, WaBotSetting $setting, string $reason, bool $notify = true): void
    {
        $already = $contact->needs_human;

        // Catatan terbaru menggantikan yang lama: itulah kebutuhan orangnya saat ini.
        $contact->forceFill(['needs_human' => true, 'handover_note' => Str::limit($reason, 190, '…')])->save();

        if ($already || ! $notify || blank($setting->notify_number)) {
            return;
        }

        $text = "Bot WhatsApp butuh bantuan admin.\n\n"
            .$contact->displayName().($contact->hasHiddenNumber() ? '' : ' (+'.$contact->phone.')')."\n"
            .'Kebutuhan: '.$reason."\n"
            .'Chat terakhir: "'.Str::limit((string) $contact->last_message_preview, 120).'"'."\n\n"
            .url('/superadmin/sales-bot?contact='.$contact->id);

        $number = WaContact::normalizePhone((string) $setting->notify_number) ?? (string) $setting->notify_number;

        $this->deliver($number, $number, $text);
    }

    /**
     * Gateway memantulkan pesan yang kita kirim sebagai event "dari saya".
     * Kiriman ditandai dulu supaya pantulan itu tidak dikira balasan manual admin.
     */
    public static function echoKey(string $phone, string $body): string
    {
        return 'salesbot:echo:'.sha1($phone.'|'.trim($body));
    }

    /**
     * @return array{ok: bool, error: string|null}
     */
    private function deliver(string $phone, string $address, string $body): array
    {
        Cache::put(self::echoKey($phone, $body), true, now()->addMinutes(10));

        return $this->gateway->send($address, $body);
    }

    /**
     * Follow-up untuk percakapan yang menggantung.
     *
     * @return string sent|skipped|failed
     */
    public function sendFollowUp(WaContact $contact, WaBotSetting $setting): string
    {
        $schedule = $setting->followupSchedule();
        $nth = $contact->followup_count + 1;

        $reply = $this->brain->followUp($contact, $setting, $nth, count($schedule));

        if (! $reply->ok()) {
            Log::warning('Sales bot gagal membuat follow-up', ['contact_id' => $contact->id, 'error' => $reply->error]);

            return 'failed';
        }

        if ($reply->skip || $reply->isEmpty()) {
            // AI menilai tidak pantas di-follow-up: hentikan rangkaiannya.
            $contact->forceFill(['followup_count' => count($schedule), 'last_followup_at' => now()])->save();

            return 'skipped';
        }

        if (! $this->sendBubbles($contact, array_slice($reply->bubbles, 0, 2), WaMessage::SENDER_BOT, 'followup')) {
            return 'failed';
        }

        $contact->forceFill(['followup_count' => $nth, 'last_followup_at' => now()])->save();

        return 'sent';
    }

    /**
     * Sapaan pertama untuk lead iklan yang belum pernah di-chat.
     *
     * @return string sent|skipped|failed
     */
    public function sendOutreach(AdLead $lead, WaBotSetting $setting): string
    {
        $contact = WaContact::forPhone((string) $lead->whatsapp, $lead->name);

        if ($contact->messages()->exists() || $contact->hasOptedOut()) {
            return 'skipped';
        }

        $reply = $this->brain->outreach($lead, $setting, $contact);

        if (! $reply->ok() || $reply->skip || $reply->isEmpty()) {
            Log::warning('Sales bot gagal membuat sapaan lead', ['lead_id' => $lead->id, 'error' => $reply->error]);

            return 'failed';
        }

        if (! $this->sendBubbles($contact, array_slice($reply->bubbles, 0, 2), WaMessage::SENDER_BOT, 'outreach')) {
            return 'failed';
        }

        if ($lead->status === 'new') {
            $lead->forceFill(['status' => 'contacted', 'contacted_at' => now()])->save();
        }

        return 'sent';
    }

    /**
     * Sapaan pertama untuk pemilik toko baru yang produknya masih kosong.
     *
     * @return string sent|skipped|failed
     */
    public function sendStoreOutreach(Store $store, User $owner, string $phone, WaBotSetting $setting): string
    {
        $contact = WaContact::forPhone($phone, $owner->name);

        if ($contact->messages()->exists() || $contact->hasOptedOut()) {
            return 'skipped';
        }

        // Nomor di akun bisa tersimpan dalam format lain; tautkan langsung ke pemiliknya.
        if ($contact->user_id !== $owner->id) {
            $contact->forceFill(['user_id' => $owner->id])->save();
        }

        $reply = $this->brain->storeOutreach($contact, $setting, $store, $owner);

        if (! $reply->ok() || $reply->skip || $reply->isEmpty()) {
            Log::warning('Sales bot gagal membuat sapaan toko baru', ['store_id' => $store->id, 'error' => $reply->error]);

            return 'failed';
        }

        return $this->sendBubbles($contact, array_slice($reply->bubbles, 0, 2), WaMessage::SENDER_BOT, 'outreach') ? 'sent' : 'failed';
    }

    private function typingPause(string $bubble): void
    {
        if (! config('salesbot.typing_delay', true) || app()->runningUnitTests()) {
            return;
        }

        $seconds = min(4.0, max(1.0, mb_strlen($bubble) / 40));

        usleep((int) ($seconds * 1_000_000));
    }
}
