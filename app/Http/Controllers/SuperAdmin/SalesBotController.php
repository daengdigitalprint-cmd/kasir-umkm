<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\WaBotSetting;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\SalesBot\SalesBotBrain;
use App\Services\SalesBot\SalesBotService;
use App\Services\WhatsApp\WhatsAppGateway;
use App\Support\AdLeadQualifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bot CS/Sales WhatsApp: inbox percakapan, ambil alih oleh admin, memori
 * kontak, pengaturan bot, dan uji coba jawaban.
 */
class SalesBotController extends Controller
{
    public function index(Request $request, WhatsAppGateway $gateway): Response
    {
        $setting = WaBotSetting::current();
        $filter = $request->string('filter')->toString();
        $search = trim($request->string('q')->toString());

        $contacts = WaContact::query()
            ->whereNotNull('last_message_at')
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.$search.'%';
                $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('phone', 'like', '%'.preg_replace('/\D+/', '', $search).'%'));
            })
            ->when($filter === 'attention', fn ($q) => $q->where('needs_human', true))
            ->when($filter === 'unread', fn ($q) => $q->where('unread_count', '>', 0))
            ->when($filter === 'leads', fn ($q) => $q->whereNotNull('ad_lead_id'))
            ->orderByDesc('needs_human')
            ->orderByDesc('last_message_at')
            ->paginate(40)
            ->withQueryString()
            ->through(fn (WaContact $contact) => $this->contactRow($contact));

        $active = $request->integer('contact') ? WaContact::with(['lead', 'user'])->find($request->integer('contact')) : null;

        if ($active && $active->unread_count > 0) {
            $active->forceFill(['unread_count' => 0])->save();
        }

        return Inertia::render('SuperAdmin/SalesBot/Index', [
            'contacts' => $contacts,
            'active' => $active ? $this->contactDetail($active, $setting) : null,
            'messages' => $active
                ? $active->messages()->latest('id')->limit(150)->get()->reverse()->values()->map(fn (WaMessage $m) => [
                    'id' => $m->id,
                    'direction' => $m->direction,
                    'sender' => $m->sender,
                    'kind' => $m->kind,
                    'body' => $m->body,
                    'status' => $m->status,
                    'error' => $m->error,
                    'at' => $m->created_at?->toIso8601String(),
                ])
                : [],
            'stats' => [
                'contacts' => WaContact::query()->whereNotNull('last_message_at')->count(),
                'attention' => WaContact::query()->where('needs_human', true)->count(),
                'bot_replies_today' => WaMessage::query()->where('sender', WaMessage::SENDER_BOT)->where('status', 'sent')->where('created_at', '>=', now()->startOfDay())->count(),
                'followups_today' => WaMessage::query()->whereIn('kind', ['followup', 'outreach'])->where('status', 'sent')->where('created_at', '>=', now()->startOfDay())->count(),
            ],
            'settings' => [
                'enabled' => $setting->enabled,
                'reply_scope' => $setting->reply_scope,
                'scope_keywords' => $setting->scope_keywords,
                'lead_outreach_enabled' => $setting->lead_outreach_enabled,
                'store_outreach_enabled' => $setting->store_outreach_enabled,
                'store_outreach_min_hours' => (int) config('salesbot.store_outreach_min_hours', 3),
                'store_outreach_max_days' => (int) config('salesbot.store_outreach_max_days', 3),
                'followup_enabled' => $setting->followup_enabled,
                'agent_name' => $setting->agent_name,
                'style' => $setting->style,
                'knowledge' => $setting->knowledge,
                'setup_help_enabled' => $setting->setup_help_enabled,
                'setup_help_text' => $setting->setup_help_text,
                'setup_help_default' => WaBotSetting::DEFAULT_SETUP_HELP,
                'followup_hours' => implode(', ', $setting->followupSchedule()),
                'active_start' => $setting->active_start,
                'active_end' => $setting->active_end,
                'daily_followup_limit' => $setting->daily_followup_limit,
                'notify_number' => $setting->notify_number,
            ],
            'webhook_url' => url('/api/webhooks/whatsapp/'.$setting->webhook_secret),
            'gateway_configured' => $gateway->configured(),
            'filters' => ['q' => $search ?: null, 'filter' => $filter ?: null],
        ]);
    }

    /** Status sambungan nomor WhatsApp di gateway (dipanggil berkala oleh panel). */
    public function whatsapp(WhatsAppGateway $gateway): JsonResponse
    {
        return response()->json($gateway->state());
    }

    /** Mulai menautkan nomor: gateway membuat QR untuk dipindai dari HP. */
    public function whatsappConnect(WhatsAppGateway $gateway): JsonResponse
    {
        $setting = WaBotSetting::current();

        return response()->json($gateway->connect(url('/api/webhooks/whatsapp/'.$setting->webhook_secret)));
    }

    /** Putuskan tautan nomor. Bot dan peringatan toko berhenti terkirim sampai ditautkan lagi. */
    public function whatsappLogout(WhatsAppGateway $gateway): JsonResponse
    {
        return response()->json($gateway->logout());
    }

    public function send(Request $request, WaContact $contact, SalesBotService $bot): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);

        $message = $bot->sendManual($contact, trim($data['body']));

        if ($message->status !== 'sent') {
            return back()->withErrors(['body' => 'Pesan gagal terkirim: '.($message->error ?? 'gateway bermasalah')]);
        }

        return back();
    }

    public function updateContact(Request $request, WaContact $contact): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'bot_paused' => ['sometimes', 'boolean'],
            'needs_human' => ['sometimes', 'boolean'],
            'resume_bot' => ['sometimes', 'boolean'],
            'memory' => ['sometimes', 'nullable', 'string', 'max:1500'],
        ]);

        if (! empty($data['resume_bot'])) {
            // Bot langsung aktif lagi untuk kontak ini.
            $data += ['bot_paused' => false, 'needs_human' => false];
            $contact->handover_note = null;
            $contact->paused_until = null;
        }

        unset($data['resume_bot']);

        $contact->fill($data)->save();

        return back();
    }

    public function refreshMemory(WaContact $contact, SalesBotBrain $brain): RedirectResponse
    {
        $brain->refreshMemory($contact, force: true);

        return back();
    }

    /** Draf balasan dari AI untuk disunting admin sebelum dikirim. */
    public function suggest(WaContact $contact, SalesBotBrain $brain): JsonResponse
    {
        $reply = $brain->reply($contact, WaBotSetting::current());

        if (! $reply->ok()) {
            return response()->json(['message' => $reply->error], 422);
        }

        return response()->json(['text' => $reply->text(), 'handover' => $reply->handover]);
    }

    /** Uji coba: admin berperan sebagai calon pengguna, tidak ada yang dikirim ke WhatsApp. */
    public function simulate(Request $request, SalesBotBrain $brain): JsonResponse
    {
        $data = $request->validate([
            'history' => ['required', 'array', 'min:1', 'max:40'],
            'history.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'history.*.content' => ['required', 'string', 'max:2000'],
        ]);

        $reply = $brain->simulate($data['history'], WaBotSetting::current());

        if (! $reply->ok()) {
            return response()->json(['message' => $reply->error], 422);
        }

        return response()->json(['bubbles' => $reply->bubbles, 'handover' => $reply->handover, 'handover_note' => $reply->handoverNote]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reply_scope' => ['required', Rule::in(['all', 'relevant', 'known'])],
            'scope_keywords' => ['nullable', 'string', 'max:1000'],
            'lead_outreach_enabled' => ['required', 'boolean'],
            'store_outreach_enabled' => ['required', 'boolean'],
            'followup_enabled' => ['required', 'boolean'],
            'agent_name' => ['required', 'string', 'max:40'],
            'style' => ['nullable', 'string', 'max:2000'],
            'knowledge' => ['nullable', 'string', 'max:8000'],
            'setup_help_enabled' => ['required', 'boolean'],
            'setup_help_text' => ['nullable', 'string', 'max:2000'],
            'followup_hours' => ['nullable', 'string', 'max:60', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3}){0,4}\s*$/'],
            'active_start' => ['required', 'integer', 'min:0', 'max:23'],
            'active_end' => ['required', 'integer', 'min:1', 'max:24', 'gt:active_start'],
            'daily_followup_limit' => ['required', 'integer', 'min:1', 'max:200'],
            'notify_number' => ['nullable', 'string', 'max:20'],
        ], [
            'followup_hours.regex' => 'Isi jeda follow-up dengan angka jam dipisah koma, mis. 24, 72, 168 (maksimal 5).',
            'active_end.gt' => 'Jam selesai harus setelah jam mulai.',
        ]);

        if (filled($data['notify_number'] ?? null)) {
            $normalized = AdLeadQualifier::normalizeWhatsapp($data['notify_number']);

            if ($normalized === null) {
                return back()->withErrors(['notify_number' => 'Nomor WhatsApp admin tidak valid.']);
            }

            $data['notify_number'] = $normalized;
        }

        $data['followup_hours'] = filled($data['followup_hours'] ?? null)
            ? array_map('intval', preg_split('/\s*,\s*/', trim($data['followup_hours'])) ?: [])
            : null;

        WaBotSetting::current()->update($data);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function contactRow(WaContact $contact): array
    {
        return [
            'id' => $contact->id,
            'name' => $contact->displayName(),
            // null bila WhatsApp menyembunyikan nomornya (alamat @lid).
            'phone' => $contact->hasHiddenNumber() ? null : $contact->phone,
            'preview' => $contact->last_message_preview,
            'last_message_at' => $contact->last_message_at?->toIso8601String(),
            'unread_count' => $contact->unread_count,
            'needs_human' => $contact->needs_human,
            'handover_note' => $contact->needs_human ? $contact->handover_note : null,
            'bot_paused' => $contact->botIsPaused(),
            'is_lead' => $contact->ad_lead_id !== null,
            'is_user' => $contact->user_id !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contactDetail(WaContact $contact, WaBotSetting $setting): array
    {
        $lead = $contact->lead;
        $store = rescue(fn () => $contact->user?->store, null, false);

        return $this->contactRow($contact) + [
            'raw_name' => $contact->name,
            'bot_paused_manual' => $contact->bot_paused,
            'paused_until' => $contact->paused_until?->isFuture() ? $contact->paused_until->toIso8601String() : null,
            'opted_out' => $contact->hasOptedOut(),
            'memory' => $contact->memory,
            'followup_count' => $contact->followup_count,
            'followup_total' => count($setting->followupSchedule()),
            'lead' => $lead ? [
                'business_name' => $lead->business_name,
                'city' => $lead->city,
                'business_type' => AdLeadQualifier::label('business_type', $lead->business_type),
                'tier_label' => AdLeadQualifier::tierLabel($lead->tier),
                'status' => $lead->status,
            ] : null,
            'account' => $contact->user ? [
                'name' => $contact->user->name,
                'store' => $store?->name,
            ] : null,
        ];
    }
}
