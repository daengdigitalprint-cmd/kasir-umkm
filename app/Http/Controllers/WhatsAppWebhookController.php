<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWaInbound;
use App\Models\WaBotSetting;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\SalesBot\SalesBotService;
use App\Services\SalesBot\TopicFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pintu masuk chat WhatsApp dari gateway pusat (services/whatsapp-gateway).
 *
 * Gateway meneruskan setiap pesan ke POST /api/webhooks/whatsapp/{kunci}.
 * Bentuk payload antar-gateway berbeda-beda, jadi nama kolom yang umum
 * dikenali semuanya (lihat parse()).
 */
class WhatsAppWebhookController extends Controller
{
    public function inbound(Request $request, string $secret, SalesBotService $bot): JsonResponse
    {
        $setting = WaBotSetting::current();

        if (! hash_equals((string) $setting->webhook_secret, $secret)) {
            abort(404);
        }

        $event = $this->parse($request->all());

        if ($event === null) {
            Log::debug('Webhook WhatsApp: payload dilewati', ['keys' => array_keys($request->all())]);

            return response()->json(['ok' => true, 'ignored' => true]);
        }

        if ($event['id'] !== null && WaMessage::query()->where('wa_message_id', $event['id'])->exists()) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        // Nomor pusat bisa sekaligus nomor pribadi admin: chat di luar cakupan
        // bot tidak disimpan sama sekali, baik yang masuk maupun balasan admin.
        if (! $this->inScope($setting, $event)) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $contact = WaContact::forPhone($event['phone'], $event['from_me'] ? null : $event['name'], $event['jid']);

        if ($event['from_me']) {
            $this->recordOwnMessage($contact, $event, $bot);

            return response()->json(['ok' => true]);
        }

        $message = $contact->record('in', WaMessage::SENDER_CONTACT, $event['text'], ['wa_message_id' => $event['id']]);

        if ($this->isOptOut($event['text'])) {
            $contact->forceFill(['opted_out_at' => now()])->save();
        } elseif ($contact->hasOptedOut()) {
            // Orangnya sendiri yang chat lagi: boleh dihubungi kembali.
            $contact->forceFill(['opted_out_at' => null])->save();
        }

        if ($bot->blockedReason($contact, $setting) === null) {
            ProcessWaInbound::dispatch($contact->id, $message->id)
                ->delay(now()->addSeconds((int) config('salesbot.reply_delay', 6)));
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Apakah chat ini termasuk urusan bot menurut pengaturan "Bot membalas siapa".
     *
     *  - all      : semua chat pribadi.
     *  - known    : hanya lead iklan dan pengguna terdaftar.
     *  - relevant : kontak dikenal, kontak yang sudah ada di inbox bot, dan
     *               nomor baru yang chatnya membahas Kasir UMKM.
     *
     * @param  array{phone: string, jid: string|null, name: string|null, text: string, id: string|null, from_me: bool}  $event
     */
    private function inScope(WaBotSetting $setting, array $event): bool
    {
        if ($setting->reply_scope === 'all') {
            return true;
        }

        // Dicek tanpa menyimpan apa pun.
        $contact = WaContact::query()->firstOrNew(['phone' => $event['phone']]);
        $contact->linkKnownRecords();

        if ($contact->isKnown()) {
            return true;
        }

        if ($setting->reply_scope === 'known') {
            return false;
        }

        // Percakapan yang sudah berjalan dengan bot tetap dilayani walau chat berikutnya singkat ("oke", "berapa?").
        if ($contact->exists && $contact->last_message_at !== null) {
            return true;
        }

        // Balasan pribadi admin ke nomor di luar inbox bukan urusan bot.
        return ! $event['from_me'] && TopicFilter::isAboutProduct($event['text'], $setting->scope_keywords);
    }

    /**
     * Pesan yang dikirim dari nomor pusat sendiri. Gema kiriman bot diabaikan;
     * selain itu berarti admin membalas langsung dari HP, jadi dicatat sebagai
     * balasan admin (bahan belajar gaya) dan bot dijeda sementara.
     *
     * @param  array{phone: string, jid: string|null, name: string|null, text: string, id: string|null, from_me: bool}  $event
     */
    private function recordOwnMessage(WaContact $contact, array $event, SalesBotService $bot): void
    {
        $isEcho = Cache::has(SalesBotService::echoKey($contact->phone, $event['text']))
            || $contact->messages()
                ->where('direction', 'out')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->where('body', $event['text'])
                ->exists();

        if ($isEcho) {
            return;
        }

        $contact->record('out', WaMessage::SENDER_ADMIN, $event['text'], ['wa_message_id' => $event['id']]);
        $bot->markTakenOver($contact);
    }

    /** Permintaan berhenti dihubungi. */
    private function isOptOut(string $text): bool
    {
        $text = Str::lower(trim($text));

        return preg_match('/^(stop|berhenti|unsubscribe|unsub)\b/u', $text) === 1
            || preg_match('/\b(jangan|stop|berhenti)\s+(chat|wa|hubungi|kirim|ganggu|spam)/u', $text) === 1;
    }

    /**
     * Ambil pengirim, isi, dan penanda dari payload gateway.
     * null untuk yang bukan chat pribadi berisi teks/media (grup, status, event lain).
     *
     * @param  array<string, mixed>  $payload
     * @return array{phone: string, jid: string|null, name: string|null, text: string, id: string|null, from_me: bool}|null
     */
    private function parse(array $payload): ?array
    {
        // Sebagian gateway membungkus isi di "data" atau "payload".
        foreach (['data', 'payload'] as $wrapper) {
            if (is_array($payload[$wrapper] ?? null) && ! array_is_list($payload[$wrapper])) {
                $payload = array_merge($payload, $payload[$wrapper]);
            }
        }

        $first = function (array $keys) use ($payload): mixed {
            foreach ($keys as $key) {
                $value = Arr::get($payload, $key);

                if ($value !== null && $value !== '' && ! is_array($value)) {
                    return $value;
                }
            }

            return null;
        };

        $truthy = fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN);

        if ($truthy($first(['isGroup', 'is_group', 'group']))) {
            return null;
        }

        $fromMe = $truthy($first(['fromMe', 'from_me', 'isFromMe', 'is_from_me', 'key.fromMe', 'info.IsFromMe']));

        // Alamat chat (untuk membalas) dan pengirim. Untuk pesan kita sendiri,
        // lawan bicara adalah chat/tujuannya, bukan pengirim.
        $chat = $first(['chat', 'chat_jid', 'chatJid', 'remoteJid', 'key.remoteJid', 'jid', 'info.Chat', ...($fromMe ? ['to'] : [])]);
        $sender = $fromMe
            ? $chat
            : ($first(['phone', 'sender_pn', 'from', 'sender', 'number', 'info.Sender']) ?? $chat);

        if (! is_scalar($sender)) {
            return null;
        }

        $sender = (string) $sender;
        $chat = is_scalar($chat) ? (string) $chat : $sender;
        $phone = WaContact::normalizePhone($sender) ?? WaContact::lidKey($sender) ?? WaContact::lidKey($chat);

        if ($phone === null) {
            return null;
        }

        // Balasan dikirim ke alamat chat aslinya bila gateway memberikannya.
        $address = collect([$chat, $sender])->first(fn (string $value) => str_contains($value, '@') && WaContact::isPrivateAddress($value)) ?? $sender;

        $text = $first([
            'message', 'text', 'body', 'content', 'caption',
            'message.text', 'message.body', 'message.conversation', 'message.caption',
            'message.extendedTextMessage.text', 'text.body',
        ]);
        $text = is_scalar($text) ? trim((string) $text) : '';

        if ($text === '') {
            $type = Str::lower((string) ($first(['type', 'message_type', 'messageType', 'media_type', 'mimetype']) ?? ''));

            if (! Str::contains($type, ['image', 'video', 'document', 'audio', 'ptt', 'sticker', 'application', 'media'])) {
                return null;
            }

            $text = Str::contains($type, ['audio', 'ptt']) ? '[mengirim pesan suara]' : '[mengirim gambar/berkas]';
        }

        $id = $first(['id', 'message_id', 'messageId', 'msg_id', 'key.id', 'info.ID']);
        $name = $first(['pushName', 'push_name', 'pushname', 'name', 'sender_name', 'senderName', 'notify', 'info.PushName']);

        return [
            'phone' => $phone,
            'jid' => str_contains($address, '@') ? $address : null,
            'name' => is_scalar($name) ? (string) $name : null,
            'text' => Str::limit($text, 4000, ''),
            'id' => is_scalar($id) ? Str::limit((string) $id, 120, '') : null,
            'from_me' => $fromMe,
        ];
    }
}
