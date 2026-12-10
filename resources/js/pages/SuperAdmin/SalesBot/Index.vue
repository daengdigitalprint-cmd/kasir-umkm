<script setup lang="ts">
import SuperAdminLayout from '@/layouts/SuperAdminLayout.vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    Bot,
    Brain,
    CheckCircle,
    ChevronDown,
    Copy,
    FlaskConical,
    Hand,
    MessagesSquare,
    Pause,
    Play,
    QrCode,
    RefreshCw,
    Search,
    Send,
    Settings2,
    Smartphone,
    Sparkles,
    Unplug,
    UserRound,
} from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

interface ContactRow {
    id: number;
    name: string;
    phone: string | null;
    preview: string | null;
    last_message_at: string | null;
    unread_count: number;
    needs_human: boolean;
    handover_note: string | null;
    bot_paused: boolean;
    is_lead: boolean;
    is_user: boolean;
}

interface ActiveContact extends ContactRow {
    raw_name: string | null;
    bot_paused_manual: boolean;
    paused_until: string | null;
    opted_out: boolean;
    memory: string | null;
    followup_count: number;
    followup_total: number;
    lead: { business_name: string; city: string | null; business_type: string; tier_label: string; status: string } | null;
    account: { name: string; store: string | null } | null;
}

interface ChatMessage {
    id: number;
    direction: 'in' | 'out';
    sender: 'contact' | 'bot' | 'admin';
    kind: string;
    body: string;
    status: string;
    error: string | null;
    at: string | null;
}

interface Props {
    contacts: {
        data: ContactRow[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    active: ActiveContact | null;
    messages: ChatMessage[];
    stats: { contacts: number; attention: number; bot_replies_today: number; followups_today: number };
    settings: {
        enabled: boolean;
        reply_scope: 'all' | 'relevant' | 'known';
        scope_keywords: string | null;
        lead_outreach_enabled: boolean;
        store_outreach_enabled: boolean;
        store_outreach_min_hours: number;
        store_outreach_max_days: number;
        followup_enabled: boolean;
        agent_name: string;
        style: string | null;
        knowledge: string | null;
        setup_help_enabled: boolean;
        setup_help_text: string | null;
        setup_help_default: string;
        followup_hours: string;
        active_start: number;
        active_end: number;
        daily_followup_limit: number;
        notify_number: string | null;
    };
    webhook_url: string;
    gateway_configured: boolean;
    filters: { q: string | null; filter: string | null };
}

const props = defineProps<Props>();
const page = usePage();

/* ===================== Daftar & pemilihan kontak ===================== */
const search = ref(props.filters.q ?? '');
const filter = ref(props.filters.filter ?? '');

const filterOptions = [
    { value: '', label: 'Semua' },
    { value: 'attention', label: 'Perlu admin' },
    { value: 'unread', label: 'Belum dibaca' },
    { value: 'leads', label: 'Lead iklan' },
];

const query = (contactId?: number | null) => ({
    q: search.value || undefined,
    filter: filter.value || undefined,
    contact: contactId ?? undefined,
});

const applyFilter = () => {
    router.get('/superadmin/sales-bot', query(props.active?.id), { preserveState: true, preserveScroll: true, replace: true });
};

const setFilter = (value: string) => {
    filter.value = value;
    applyFilter();
};

const openContact = (id: number | null) => {
    router.get('/superadmin/sales-bot', query(id), { preserveState: true, preserveScroll: true });
};

/* Segarkan inbox berkala selama tab terlihat, supaya chat baru muncul sendiri. */
let timer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    timer = setInterval(() => {
        if (document.visibilityState === 'visible' && !sendForm.processing) {
            router.reload({ only: ['contacts', 'messages', 'active', 'stats', 'sales_bot_attention'] });
        }
    }, 8000);

    loadWa();
    // Saat menunggu scan, status dicek tiap 3 detik supaya QR baru dan hasil scan langsung tampil.
    waTimer = setInterval(() => {
        if (document.visibilityState !== 'visible' || waBusy.value) return;
        waTick += 1;
        const waiting = wa.value?.status === 'qr' || wa.value?.status === 'connecting';
        if (waiting || waTick % 7 === 0) loadWa();
    }, 3000);
});

onBeforeUnmount(() => {
    if (timer) clearInterval(timer);
    if (waTimer) clearInterval(waTimer);
});

/* ===================== Sambungan WhatsApp ===================== */
interface WaState {
    reachable: boolean;
    status: 'connected' | 'qr' | 'connecting' | 'disconnected' | 'unknown';
    qr: string | null;
    phone: string | null;
    name: string | null;
    connected_at: string | null;
    last_error: string | null;
    webhook_set: boolean;
    error: string | null;
}

const wa = ref<WaState | null>(null);
const waBusy = ref(false);
const waError = ref('');
const confirmLogout = ref(false);
let waTimer: ReturnType<typeof setInterval> | null = null;
let waTick = 0;

const loadWa = async () => {
    try {
        const response = await fetch('/superadmin/sales-bot/whatsapp', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (response.ok) wa.value = (await response.json()) as WaState;
    } catch {
        /* jaringan putus sesaat: biarkan status terakhir */
    }
};

const waAction = async (path: string) => {
    waBusy.value = true;
    waError.value = '';
    try {
        wa.value = await postJson<WaState>(`/superadmin/sales-bot/whatsapp/${path}`, {});
    } catch (error) {
        waError.value = (error as Error).message;
    } finally {
        waBusy.value = false;
        confirmLogout.value = false;
    }
};

const connectWa = () => waAction('connect');
const logoutWa = () => waAction('logout');

/* ===================== Percakapan ===================== */
const thread = ref<HTMLElement | null>(null);

const scrollToEnd = () => nextTick(() => thread.value?.scrollTo({ top: thread.value.scrollHeight }));

watch(() => [props.active?.id, props.messages.length], scrollToEnd, { immediate: true });

const sendForm = useForm({ body: '' });

const sendMessage = () => {
    if (!props.active || !sendForm.body.trim()) return;
    sendForm.post(`/superadmin/sales-bot/contacts/${props.active.id}/send`, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => sendForm.reset(),
    });
};

async function postJson<T>(url: string, body: unknown): Promise<T> {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': String((page.props as any).csrf_token ?? ''),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data?.message || 'Permintaan gagal. Coba lagi.');
    return data as T;
}

const suggesting = ref(false);
const suggestError = ref('');

const suggestReply = async () => {
    if (!props.active || suggesting.value) return;
    suggesting.value = true;
    suggestError.value = '';
    try {
        const data = await postJson<{ text: string }>(`/superadmin/sales-bot/contacts/${props.active.id}/suggest`, {});
        sendForm.body = data.text;
    } catch (error) {
        suggestError.value = (error as Error).message;
    } finally {
        suggesting.value = false;
    }
};

const patchContact = (data: Record<string, unknown>) => {
    if (!props.active) return;
    router.patch(`/superadmin/sales-bot/contacts/${props.active.id}`, data as any, { preserveScroll: true, preserveState: true });
};

/* Info kontak & memori */
const infoOpen = ref(false);
const memoryDraft = ref('');
const memorySaved = ref(false);

watch(
    () => [props.active?.id, props.active?.memory],
    () => {
        memoryDraft.value = props.active?.memory ?? '';
        memorySaved.value = false;
    },
    { immediate: true },
);

const saveMemory = () => {
    if (!props.active) return;
    router.patch(
        `/superadmin/sales-bot/contacts/${props.active.id}`,
        { memory: memoryDraft.value || null },
        { preserveScroll: true, preserveState: true, onSuccess: () => (memorySaved.value = true) },
    );
};

const refreshingMemory = ref(false);
const refreshMemory = () => {
    if (!props.active) return;
    refreshingMemory.value = true;
    router.post(
        `/superadmin/sales-bot/contacts/${props.active.id}/memory`,
        {},
        { preserveScroll: true, preserveState: true, onFinish: () => (refreshingMemory.value = false) },
    );
};

/* ===================== Pengaturan ===================== */
const settingsOpen = ref(false);
const settingsSaved = ref(false);

const settingsForm = useForm({
    enabled: props.settings.enabled,
    reply_scope: props.settings.reply_scope,
    scope_keywords: props.settings.scope_keywords ?? '',
    lead_outreach_enabled: props.settings.lead_outreach_enabled,
    store_outreach_enabled: props.settings.store_outreach_enabled,
    followup_enabled: props.settings.followup_enabled,
    agent_name: props.settings.agent_name,
    style: props.settings.style ?? '',
    knowledge: props.settings.knowledge ?? '',
    setup_help_enabled: props.settings.setup_help_enabled,
    setup_help_text: props.settings.setup_help_text ?? '',
    followup_hours: props.settings.followup_hours,
    active_start: props.settings.active_start,
    active_end: props.settings.active_end,
    daily_followup_limit: props.settings.daily_followup_limit,
    notify_number: props.settings.notify_number ?? '',
});

const saveSettings = () => {
    settingsSaved.value = false;
    settingsForm.put('/superadmin/sales-bot/settings', {
        preserveScroll: true,
        onSuccess: () => (settingsSaved.value = true),
    });
};

const copied = ref(false);
const copyWebhook = async () => {
    await navigator.clipboard.writeText(props.webhook_url);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
};

/* ===================== Uji coba bot ===================== */
const simOpen = ref(false);
const simInput = ref('');
const simTurns = ref<{ role: 'user' | 'assistant'; content: string; handover?: boolean; note?: string | null }[]>([]);
const simBusy = ref(false);
const simError = ref('');
const simThread = ref<HTMLElement | null>(null);

const simSend = async () => {
    const text = simInput.value.trim();
    if (!text || simBusy.value) return;
    simTurns.value.push({ role: 'user', content: text });
    simInput.value = '';
    simBusy.value = true;
    simError.value = '';
    try {
        const data = await postJson<{ bubbles: string[]; handover: boolean; handover_note: string | null }>('/superadmin/sales-bot/simulate', {
            history: simTurns.value.map(({ role, content }) => ({ role, content })),
        });
        data.bubbles.forEach((bubble, index) => {
            const last = index === data.bubbles.length - 1;
            simTurns.value.push({ role: 'assistant', content: bubble, handover: data.handover && last, note: last ? data.handover_note : null });
        });
    } catch (error) {
        simError.value = (error as Error).message;
    } finally {
        simBusy.value = false;
        nextTick(() => simThread.value?.scrollTo({ top: simThread.value.scrollHeight }));
    }
};

const simReset = () => {
    simTurns.value = [];
    simError.value = '';
};

/* ===================== Tampilan ===================== */
const timeShort = (iso: string | null) => {
    if (!iso) return '';
    const date = new Date(iso);
    const sameDay = date.toDateString() === new Date().toDateString();
    return sameDay
        ? date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : date.toLocaleDateString('id-ID', { day: '2-digit', month: 'short' });
};

const timeFull = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

const kindLabel = (message: ChatMessage) => ({ followup: 'Follow-up', outreach: 'Sapaan lead' })[message.kind] ?? null;

const senderLabel = (message: ChatMessage) => (message.sender === 'bot' ? 'Bot' : message.sender === 'admin' ? 'Admin' : '');

const botState = computed(() => {
    const contact = props.active;
    if (!contact) return null;
    if (!props.settings.enabled) return { tone: 'slate', text: 'Bot dimatikan di pengaturan' };
    if (contact.needs_human) return { tone: 'amber', text: 'Bot menunggu admin' };
    if (contact.bot_paused_manual) return { tone: 'slate', text: 'Bot dijeda untuk kontak ini' };
    if (contact.paused_until) return { tone: 'slate', text: `Bot dijeda sampai ${timeFull(contact.paused_until)}` };
    return { tone: 'emerald', text: 'Bot membalas otomatis' };
});

const toneClass = (tone: string) =>
    ({
        emerald: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        amber: 'bg-amber-50 text-amber-700 ring-amber-200',
        slate: 'bg-slate-100 text-slate-600 ring-slate-200',
    })[tone] ?? 'bg-slate-100 text-slate-600 ring-slate-200';

const inputClass =
    'w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-violet-400 focus:ring-2 focus:ring-violet-100 focus:outline-none';
</script>

<template>
    <SuperAdminLayout title="Bot WhatsApp" active-tab="sales-bot">
        <div class="space-y-6">
            <header class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-slate-900">Bot WhatsApp</h1>
                    <p class="text-sm text-slate-500">
                        Bot CS/Sales yang membalas dan menindaklanjuti chat di nomor pusat. Admin bisa ambil alih kapan saja.
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <span
                        :class="[
                            'inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ring-inset',
                            toneClass(settings.enabled ? 'emerald' : 'slate'),
                        ]"
                    >
                        <span :class="['h-2 w-2 rounded-full', settings.enabled ? 'bg-emerald-500' : 'bg-slate-400']" />
                        {{ settings.enabled ? 'Bot aktif' : 'Bot mati' }}
                    </span>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                        @click="simOpen = !simOpen"
                    >
                        <FlaskConical class="h-4 w-4" /> Uji coba
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3.5 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        @click="settingsOpen = !settingsOpen"
                    >
                        <Settings2 class="h-4 w-4" /> Pengaturan
                    </button>
                </div>
            </header>

            <!-- Sambungan WhatsApp -->
            <section class="rounded-xl border border-slate-200 bg-white p-5" aria-live="polite">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-start gap-3">
                        <span
                            :class="[
                                'flex h-10 w-10 shrink-0 items-center justify-center rounded-xl',
                                wa?.status === 'connected' ? 'bg-emerald-100 text-emerald-600' : 'bg-slate-100 text-slate-500',
                            ]"
                        >
                            <Smartphone class="h-5 w-5" />
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Sambungan WhatsApp</h2>
                            <p v-if="!wa" class="text-sm text-slate-500">Memeriksa sambungan…</p>
                            <p v-else-if="wa.status === 'connected'" class="text-sm text-slate-600">
                                Tersambung ke <span class="font-semibold text-slate-900">+{{ wa.phone }}</span>
                                <template v-if="wa.name"> ({{ wa.name }})</template>
                                <template v-if="wa.connected_at"> sejak {{ timeFull(wa.connected_at) }}</template
                                >.
                            </p>
                            <p v-else-if="wa.status === 'qr'" class="text-sm text-slate-600">Menunggu QR dipindai dari HP.</p>
                            <p v-else-if="wa.status === 'connecting'" class="text-sm text-slate-600">Menyambungkan ke WhatsApp…</p>
                            <p v-else-if="wa.reachable" class="text-sm text-slate-600">
                                Belum ada nomor yang tertaut. Bot dan peringatan toko belum bisa mengirim pesan.
                            </p>
                            <p v-else class="text-sm text-slate-600">Status sambungan belum bisa dibaca.</p>
                        </div>
                    </div>

                    <div class="flex shrink-0 items-center gap-2">
                        <template v-if="wa?.status === 'connected'">
                            <template v-if="confirmLogout">
                                <button
                                    type="button"
                                    :disabled="waBusy"
                                    class="rounded-xl bg-red-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-60"
                                    @click="logoutWa"
                                >
                                    {{ waBusy ? 'Memutuskan…' : 'Ya, putuskan' }}
                                </button>
                                <button
                                    type="button"
                                    class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                                    @click="confirmLogout = false"
                                >
                                    Batal
                                </button>
                            </template>
                            <button
                                v-else
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                                @click="confirmLogout = true"
                            >
                                <Unplug class="h-4 w-4" /> Putuskan
                            </button>
                        </template>
                        <button
                            v-else-if="wa && wa.reachable && wa.status === 'disconnected'"
                            type="button"
                            :disabled="waBusy"
                            class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60"
                            @click="connectWa"
                        >
                            <QrCode class="h-4 w-4" /> {{ waBusy ? 'Menyiapkan QR…' : 'Sambungkan WhatsApp' }}
                        </button>
                        <button
                            v-else-if="wa && !wa.reachable"
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                            @click="loadWa"
                        >
                            <RefreshCw class="h-4 w-4" /> Periksa lagi
                        </button>
                    </div>
                </div>

                <p v-if="confirmLogout && wa?.status === 'connected'" class="mt-3 text-sm text-red-700">
                    Nomor akan dicabut dari perangkat tertaut. Bot dan peringatan toko berhenti terkirim sampai Anda memindai QR lagi.
                </p>

                <p
                    v-if="wa && (wa.error || waError || (wa.status === 'disconnected' && wa.last_error))"
                    class="mt-4 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                    role="alert"
                >
                    <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                    {{ waError || wa.error || wa.last_error }}
                </p>

                <div
                    v-if="wa?.status === 'qr' && wa.qr"
                    class="mt-5 flex flex-col items-center gap-5 border-t border-slate-100 pt-5 sm:flex-row sm:items-start"
                >
                    <img
                        :src="wa.qr"
                        alt="Kode QR untuk menautkan WhatsApp"
                        width="240"
                        height="240"
                        class="h-60 w-60 rounded-xl border border-slate-200 bg-white p-2"
                    />
                    <div class="text-sm text-slate-600">
                        <p class="font-semibold text-slate-900">Pindai dari HP nomor pusat</p>
                        <ol class="mt-2 list-decimal space-y-1.5 pl-5">
                            <li>Buka WhatsApp di HP.</li>
                            <li>Ketuk menu (⋮ atau Setelan), lalu <span class="font-medium text-slate-800">Perangkat tertaut</span>.</li>
                            <li>Ketuk <span class="font-medium text-slate-800">Tautkan perangkat</span>.</li>
                            <li>Arahkan kamera ke kode QR ini.</li>
                        </ol>
                        <p class="mt-3 text-xs text-slate-500">
                            Kode diperbarui otomatis. Bila tidak dipindai dalam beberapa menit, tekan "Sambungkan WhatsApp" lagi.
                        </p>
                    </div>
                </div>
            </section>

            <!-- Ringkasan -->
            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <dt class="text-xs font-medium text-slate-500">Percakapan</dt>
                    <dd class="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{{ stats.contacts }}</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <dt class="text-xs font-medium text-slate-500">Perlu admin</dt>
                    <dd :class="['mt-1 text-2xl font-bold tabular-nums', stats.attention > 0 ? 'text-amber-600' : 'text-slate-900']">
                        {{ stats.attention }}
                    </dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <dt class="text-xs font-medium text-slate-500">Balasan bot hari ini</dt>
                    <dd class="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{{ stats.bot_replies_today }}</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <dt class="text-xs font-medium text-slate-500">Follow-up hari ini</dt>
                    <dd class="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{{ stats.followups_today }}</dd>
                </div>
            </dl>

            <!-- Pengaturan -->
            <section v-show="settingsOpen" class="rounded-xl border border-slate-200 bg-white">
                <form class="p-5" @submit.prevent="saveSettings">
                    <h2 class="text-base font-semibold text-slate-900">Pengaturan bot</h2>

                    <div class="mt-4 grid gap-6 lg:grid-cols-2">
                        <div class="space-y-4">
                            <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                                <input v-model="settingsForm.enabled" type="checkbox" class="mt-0.5 rounded border-slate-300" />
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">Bot membalas chat masuk</span>
                                    <span class="block text-xs text-slate-500"
                                        >Saklar utama. Selama mati, chat tetap tercatat di sini tapi tidak dibalas otomatis.</span
                                    >
                                </span>
                            </label>

                            <div>
                                <label for="bot-scope" class="mb-1 block text-xs font-semibold text-slate-600">Bot membalas siapa</label>
                                <select id="bot-scope" v-model="settingsForm.reply_scope" :class="inputClass">
                                    <option value="relevant">Kontak terdaftar + chat yang membahas Kasir UMKM (untuk nomor pribadi)</option>
                                    <option value="known">Hanya lead iklan dan pengguna terdaftar</option>
                                    <option value="all">Semua chat yang masuk (nomor khusus usaha)</option>
                                </select>
                                <p v-if="settingsForm.reply_scope === 'all'" class="mt-1 text-xs font-medium text-amber-700">
                                    Semua chat ke nomor ini dibalas bot dan tersimpan di inbox, termasuk chat pribadi.
                                </p>
                                <p v-else class="mt-1 text-xs text-slate-500">
                                    Chat di luar pilihan ini tidak dibalas dan tidak disimpan di inbox, jadi chat pribadi Anda tetap pribadi.
                                </p>
                            </div>

                            <div v-show="settingsForm.reply_scope === 'relevant'">
                                <label for="bot-keywords" class="mb-1 block text-xs font-semibold text-slate-600"
                                    >Kata kunci tambahan (opsional)</label
                                >
                                <textarea
                                    id="bot-keywords"
                                    v-model="settingsForm.scope_keywords"
                                    rows="2"
                                    maxlength="1000"
                                    placeholder="mis. promo ramadan, kode iklan, nama kampanye"
                                    :class="inputClass"
                                />
                                <p v-if="settingsForm.errors.scope_keywords" class="mt-1 text-xs font-medium text-red-600">
                                    {{ settingsForm.errors.scope_keywords }}
                                </p>
                                <p v-else class="mt-1 text-xs text-slate-500">
                                    Nomor baru dilayani bila chatnya menyebut Kasir UMKM, MaccaPOS, "aplikasi kasir", atau kata "kasir" bersama kata
                                    seperti harga, paket, daftar, atau fitur. Tambahkan frasa lain di sini, dipisah koma.
                                </p>
                            </div>

                            <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                                <input v-model="settingsForm.lead_outreach_enabled" type="checkbox" class="mt-0.5 rounded border-slate-300" />
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">Sapa lead iklan baru</span>
                                    <span class="block text-xs text-slate-500">
                                        Lead serius yang mengisi form /mulai disapa lebih dulu, lalu ditandai "Sudah dihubungi".
                                    </span>
                                </span>
                            </label>

                            <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                                <input v-model="settingsForm.store_outreach_enabled" type="checkbox" class="mt-0.5 rounded border-slate-300" />
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">Sapa toko baru yang produknya masih kosong</span>
                                    <span class="block text-xs text-slate-500">
                                        Hanya pemilik yang baru mendaftar ({{ settings.store_outreach_min_hours }} jam sampai
                                        {{ settings.store_outreach_max_days }} hari lalu), punya nomor WhatsApp yang valid, dan belum pernah di-chat.
                                        Disapa satu kali; toko lama dan outlet tambahan tidak disentuh.
                                    </span>
                                </span>
                            </label>

                            <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3">
                                <input v-model="settingsForm.followup_enabled" type="checkbox" class="mt-0.5 rounded border-slate-300" />
                                <span>
                                    <span class="block text-sm font-semibold text-slate-900">Follow-up chat yang belum dibalas</span>
                                    <span class="block text-xs text-slate-500">
                                        Bila orangnya diam setelah pesan terakhir kita. Berhenti sendiri saat dia membalas atau minta berhenti.
                                    </span>
                                </span>
                            </label>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="bot-hours" class="mb-1 block text-xs font-semibold text-slate-600">Jeda follow-up (jam)</label>
                                    <input
                                        id="bot-hours"
                                        v-model="settingsForm.followup_hours"
                                        type="text"
                                        placeholder="24, 72, 168"
                                        :class="inputClass"
                                    />
                                    <p v-if="settingsForm.errors.followup_hours" class="mt-1 text-xs font-medium text-red-600">
                                        {{ settingsForm.errors.followup_hours }}
                                    </p>
                                    <p v-else class="mt-1 text-xs text-slate-500">Satu angka per follow-up, dihitung dari pesan terakhir kita.</p>
                                </div>
                                <div>
                                    <label for="bot-limit" class="mb-1 block text-xs font-semibold text-slate-600">Batas kontak per hari</label>
                                    <input
                                        id="bot-limit"
                                        v-model.number="settingsForm.daily_followup_limit"
                                        type="number"
                                        min="1"
                                        max="200"
                                        :class="inputClass"
                                    />
                                    <p v-if="settingsForm.errors.daily_followup_limit" class="mt-1 text-xs font-medium text-red-600">
                                        {{ settingsForm.errors.daily_followup_limit }}
                                    </p>
                                    <p v-else class="mt-1 text-xs text-slate-500">Sapaan + follow-up. Jaga tetap kecil agar nomor tidak diblokir.</p>
                                </div>
                                <div>
                                    <label for="bot-start" class="mb-1 block text-xs font-semibold text-slate-600">Kirim mulai jam (WIB)</label>
                                    <input
                                        id="bot-start"
                                        v-model.number="settingsForm.active_start"
                                        type="number"
                                        min="0"
                                        max="23"
                                        :class="inputClass"
                                    />
                                </div>
                                <div>
                                    <label for="bot-end" class="mb-1 block text-xs font-semibold text-slate-600">Sampai jam (WIB)</label>
                                    <input id="bot-end" v-model.number="settingsForm.active_end" type="number" min="1" max="24" :class="inputClass" />
                                    <p v-if="settingsForm.errors.active_end" class="mt-1 text-xs font-medium text-red-600">
                                        {{ settingsForm.errors.active_end }}
                                    </p>
                                </div>
                            </div>
                            <p class="text-xs text-slate-500">Jam kirim hanya membatasi sapaan dan follow-up. Chat masuk tetap dibalas kapan pun.</p>

                            <div>
                                <label for="bot-notify" class="mb-1 block text-xs font-semibold text-slate-600"
                                    >Nomor WhatsApp admin (opsional)</label
                                >
                                <input
                                    id="bot-notify"
                                    v-model="settingsForm.notify_number"
                                    type="text"
                                    placeholder="0812xxxxxxx"
                                    :class="inputClass"
                                />
                                <p v-if="settingsForm.errors.notify_number" class="mt-1 text-xs font-medium text-red-600">
                                    {{ settingsForm.errors.notify_number }}
                                </p>
                                <p v-else class="mt-1 text-xs text-slate-500">Dikabari saat bot menyerahkan percakapan ke admin.</p>
                            </div>
                        </div>

                        <div class="space-y-4">
                            <div>
                                <label for="bot-name" class="mb-1 block text-xs font-semibold text-slate-600">Nama yang dipakai bot</label>
                                <input id="bot-name" v-model="settingsForm.agent_name" type="text" maxlength="40" :class="inputClass" />
                                <p v-if="settingsForm.errors.agent_name" class="mt-1 text-xs font-medium text-red-600">
                                    {{ settingsForm.errors.agent_name }}
                                </p>
                            </div>
                            <div>
                                <label for="bot-style" class="mb-1 block text-xs font-semibold text-slate-600">Arahan gaya bahasa (opsional)</label>
                                <textarea
                                    id="bot-style"
                                    v-model="settingsForm.style"
                                    rows="3"
                                    maxlength="2000"
                                    placeholder="mis. Pakai 'ki' untuk orang Makassar. Jangan terlalu banyak emoji."
                                    :class="inputClass"
                                />
                                <p class="mt-1 text-xs text-slate-500">
                                    Bot juga meniru balasan yang Anda ketik sendiri (dari halaman ini atau dari HP), jadi makin sering Anda membalas,
                                    makin mirip gayanya.
                                </p>
                            </div>
                            <div>
                                <label for="bot-knowledge" class="mb-1 block text-xs font-semibold text-slate-600">Pengetahuan produk tambahan</label>
                                <textarea
                                    id="bot-knowledge"
                                    v-model="settingsForm.knowledge"
                                    rows="8"
                                    maxlength="8000"
                                    placeholder="Fitur unggulan, promo yang sedang berjalan, cara bayar, jam layanan, jawaban untuk pertanyaan yang sering muncul…"
                                    :class="inputClass"
                                />
                                <p class="mt-1 text-xs text-slate-500">
                                    Daftar paket dan harganya sudah diambil otomatis dari menu Paket. Di luar itu bot hanya menjawab yang tertulis di
                                    sini; sisanya diserahkan ke admin.
                                </p>
                            </div>

                            <div class="rounded-lg border border-slate-200 p-3">
                                <label class="flex items-start gap-3">
                                    <input v-model="settingsForm.setup_help_enabled" type="checkbox" class="mt-0.5 rounded border-slate-300" />
                                    <span>
                                        <span class="block text-sm font-semibold text-slate-900">Tawarkan bantu setup</span>
                                        <span class="block text-xs text-slate-500">
                                            Bot mengenali tahap orangnya (belum daftar, produk kosong, belum transaksi) lalu menawarkan bantuan tim.
                                            Saat orangnya setuju atau mengirim daftar produk, percakapan diserahkan ke Anda beserta ringkasan
                                            kebutuhannya.
                                        </span>
                                    </span>
                                </label>
                                <div v-show="settingsForm.setup_help_enabled" class="mt-3">
                                    <label for="bot-setup" class="mb-1 block text-xs font-semibold text-slate-600"
                                        >Layanan yang boleh dijanjikan bot</label
                                    >
                                    <textarea
                                        id="bot-setup"
                                        v-model="settingsForm.setup_help_text"
                                        rows="5"
                                        maxlength="2000"
                                        :placeholder="settings.setup_help_default"
                                        :class="inputClass"
                                    />
                                    <p v-if="settingsForm.errors.setup_help_text" class="mt-1 text-xs font-medium text-red-600">
                                        {{ settingsForm.errors.setup_help_text }}
                                    </p>
                                    <p v-else class="mt-1 text-xs text-slate-500">
                                        Kosongkan untuk memakai uraian bawaan (yang tampil samar di atas). Tulis hanya bantuan yang benar-benar
                                        sanggup dikerjakan tim.
                                    </p>
                                </div>
                            </div>

                            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                                <p class="text-xs font-semibold text-slate-600">Alamat webhook untuk gateway</p>
                                <div class="mt-1.5 flex items-center gap-2">
                                    <code
                                        class="min-w-0 flex-1 truncate rounded bg-white px-2 py-1.5 font-mono text-[11px] text-slate-700 ring-1 ring-slate-200"
                                        >{{ webhook_url }}</code
                                    >
                                    <button
                                        type="button"
                                        class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                        @click="copyWebhook"
                                    >
                                        <Copy class="h-3.5 w-3.5" /> {{ copied ? 'Tersalin' : 'Salin' }}
                                    </button>
                                </div>
                                <p class="mt-1.5 text-xs text-slate-500">
                                    Dikirim otomatis ke gateway saat Anda menekan "Sambungkan WhatsApp". Hanya perlu disalin bila memakai gateway
                                    lain.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="mt-5 flex items-center gap-3">
                        <button
                            type="submit"
                            :disabled="settingsForm.processing"
                            class="rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60"
                        >
                            {{ settingsForm.processing ? 'Menyimpan…' : 'Simpan pengaturan' }}
                        </button>
                        <p v-if="settingsSaved" class="flex items-center gap-1.5 text-sm font-medium text-emerald-700" role="status">
                            <CheckCircle class="h-4 w-4" /> Tersimpan.
                        </p>
                    </div>
                </form>
            </section>

            <!-- Uji coba -->
            <section v-show="simOpen" class="rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Uji coba bot</h2>
                        <p class="text-xs text-slate-500">Anda berperan sebagai calon pengguna. Tidak ada pesan yang dikirim ke WhatsApp.</p>
                    </div>
                    <button v-if="simTurns.length" type="button" class="text-xs font-medium text-slate-500 hover:text-slate-800" @click="simReset">
                        Mulai ulang
                    </button>
                </div>
                <div ref="simThread" class="mt-4 flex max-h-80 min-h-32 flex-col gap-2 overflow-y-auto rounded-lg bg-slate-50 p-3">
                    <p v-if="!simTurns.length" class="m-auto text-sm text-slate-400">Coba tulis: "kak ini aplikasinya bayar ga?"</p>
                    <div v-for="(turn, index) in simTurns" :key="index" :class="['flex', turn.role === 'user' ? 'justify-start' : 'justify-end']">
                        <div
                            :class="[
                                'max-w-[80%] rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap',
                                turn.role === 'user' ? 'bg-white text-slate-800 ring-1 ring-slate-200' : 'bg-violet-600 text-white',
                            ]"
                        >
                            {{ turn.content }}
                            <span v-if="turn.handover" class="mt-1 block text-[11px] font-medium text-violet-100"
                                >→ diserahkan ke admin<template v-if="turn.note">: {{ turn.note }}</template></span
                            >
                        </div>
                    </div>
                    <p v-if="simBusy" class="self-end text-xs text-slate-400">Bot sedang mengetik…</p>
                </div>
                <p v-if="simError" class="mt-2 text-xs font-medium text-red-600" role="alert">{{ simError }}</p>
                <form class="mt-3 flex gap-2" @submit.prevent="simSend">
                    <input
                        v-model="simInput"
                        type="text"
                        placeholder="Tulis sebagai calon pengguna…"
                        aria-label="Pesan uji coba"
                        :class="inputClass"
                    />
                    <button
                        type="submit"
                        :disabled="simBusy || !simInput.trim()"
                        class="inline-flex shrink-0 items-center gap-1.5 rounded-xl bg-violet-600 px-4 py-2 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-50"
                    >
                        <Send class="h-4 w-4" /> Kirim
                    </button>
                </form>
            </section>

            <!-- Inbox -->
            <section class="grid overflow-hidden rounded-xl border border-slate-200 bg-white lg:h-[640px] lg:grid-cols-[320px_minmax(0,1fr)]">
                <!-- Daftar kontak -->
                <div :class="['flex min-h-0 flex-col border-slate-200 lg:border-r', active ? 'hidden lg:flex' : 'flex']">
                    <div class="space-y-2 border-b border-slate-100 p-3">
                        <div class="relative">
                            <Search class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-slate-400" />
                            <input
                                v-model="search"
                                type="search"
                                placeholder="Cari nama atau nomor"
                                aria-label="Cari kontak"
                                :class="[inputClass, 'pl-9']"
                                @keyup.enter="applyFilter"
                            />
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="option in filterOptions"
                                :key="option.value"
                                type="button"
                                :aria-pressed="filter === option.value"
                                :class="[
                                    'rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset',
                                    filter === option.value
                                        ? 'bg-slate-900 text-white ring-slate-900'
                                        : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50',
                                ]"
                                @click="setFilter(option.value)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <ul class="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto">
                        <li v-if="!contacts.data.length" class="px-4 py-10 text-center text-sm text-slate-400">
                            <MessagesSquare class="mx-auto mb-2 h-8 w-8 text-slate-300" />
                            Belum ada percakapan.
                        </li>
                        <li v-for="contact in contacts.data" :key="contact.id">
                            <button
                                type="button"
                                :class="[
                                    'flex w-full items-start gap-3 px-3 py-3 text-left hover:bg-slate-50',
                                    active?.id === contact.id ? 'bg-violet-50' : '',
                                ]"
                                @click="openContact(contact.id)"
                            >
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500">
                                    <UserRound class="h-4 w-4" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="truncate text-sm font-semibold text-slate-900">{{ contact.name }}</span>
                                        <span class="shrink-0 text-[11px] text-slate-400">{{ timeShort(contact.last_message_at) }}</span>
                                    </span>
                                    <span class="mt-0.5 flex items-center justify-between gap-2">
                                        <span class="truncate text-xs text-slate-500">{{ contact.preview }}</span>
                                        <span
                                            v-if="contact.unread_count > 0"
                                            class="shrink-0 rounded-full bg-violet-600 px-1.5 text-[11px] font-semibold text-white"
                                            :aria-label="`${contact.unread_count} belum dibaca`"
                                            >{{ contact.unread_count }}</span
                                        >
                                    </span>
                                    <span class="mt-1 flex flex-wrap gap-1">
                                        <span
                                            v-if="contact.needs_human"
                                            class="rounded bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700"
                                            >Perlu admin</span
                                        >
                                        <span
                                            v-else-if="contact.bot_paused"
                                            class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-500"
                                            >Bot dijeda</span
                                        >
                                        <span
                                            v-if="contact.is_lead"
                                            class="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700"
                                            >Lead iklan</span
                                        >
                                        <span v-if="contact.is_user" class="rounded bg-sky-50 px-1.5 py-0.5 text-[10px] font-medium text-sky-700"
                                            >Pengguna</span
                                        >
                                    </span>
                                </span>
                            </button>
                        </li>
                    </ul>

                    <nav v-if="contacts.links.length > 3" class="flex flex-wrap gap-1 border-t border-slate-100 p-2" aria-label="Halaman">
                        <template v-for="link in contacts.links" :key="link.label">
                            <button
                                v-if="link.url"
                                type="button"
                                :class="['rounded px-2 py-1 text-xs', link.active ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100']"
                                @click="router.get(link.url, {}, { preserveState: true })"
                                v-html="link.label"
                            />
                        </template>
                    </nav>
                </div>

                <!-- Percakapan -->
                <div :class="['min-h-0 flex-col', active ? 'flex h-[70vh] lg:h-auto' : 'hidden lg:flex']">
                    <div v-if="!active" class="m-auto px-6 text-center text-sm text-slate-400">
                        <MessagesSquare class="mx-auto mb-2 h-10 w-10 text-slate-300" />
                        Pilih percakapan untuk melihat chat.
                    </div>

                    <template v-else>
                        <div class="flex items-center gap-3 border-b border-slate-100 px-4 py-3">
                            <button
                                type="button"
                                class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 lg:hidden"
                                aria-label="Kembali ke daftar"
                                @click="openContact(null)"
                            >
                                <ArrowLeft class="h-4 w-4" />
                            </button>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-slate-900">{{ active.name }}</p>
                                <p class="truncate text-xs text-slate-500">
                                    {{ active.phone ? `+${active.phone}` : 'Nomor disembunyikan WhatsApp' }}
                                    <template v-if="active.lead"> · {{ active.lead.business_name }}</template>
                                    <template v-else-if="active.account?.store"> · {{ active.account.store }}</template>
                                </p>
                            </div>
                            <span
                                v-if="botState"
                                :class="[
                                    'hidden items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset sm:inline-flex',
                                    toneClass(botState.tone),
                                ]"
                            >
                                <Bot class="h-3.5 w-3.5" /> {{ botState.text }}
                            </span>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                :aria-expanded="infoOpen"
                                @click="infoOpen = !infoOpen"
                            >
                                <Brain class="h-3.5 w-3.5" /> Info &amp; memori
                                <ChevronDown :class="['h-3.5 w-3.5 transition-transform', infoOpen ? 'rotate-180' : '']" />
                            </button>
                        </div>

                        <!-- Info & memori -->
                        <div v-show="infoOpen" class="max-h-72 space-y-3 overflow-y-auto border-b border-slate-100 bg-slate-50 px-4 py-3 text-sm">
                            <p
                                v-if="botState"
                                :class="[
                                    'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset sm:hidden',
                                    toneClass(botState.tone),
                                ]"
                            >
                                <Bot class="h-3.5 w-3.5" /> {{ botState.text }}
                            </p>
                            <dl class="grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
                                <template v-if="active.lead">
                                    <div class="flex gap-2">
                                        <dt class="text-slate-500">Lead iklan</dt>
                                        <dd class="font-medium text-slate-800">{{ active.lead.tier_label }} · {{ active.lead.business_type }}</dd>
                                    </div>
                                    <div v-if="active.lead.city" class="flex gap-2">
                                        <dt class="text-slate-500">Kota</dt>
                                        <dd class="font-medium text-slate-800">{{ active.lead.city }}</dd>
                                    </div>
                                </template>
                                <div v-if="active.account" class="flex gap-2">
                                    <dt class="text-slate-500">Akun</dt>
                                    <dd class="font-medium text-slate-800">
                                        {{ active.account.name }}<template v-if="active.account.store"> · {{ active.account.store }}</template>
                                    </dd>
                                </div>
                                <div class="flex gap-2">
                                    <dt class="text-slate-500">Follow-up</dt>
                                    <dd class="font-medium text-slate-800">{{ active.followup_count }} dari {{ active.followup_total }}</dd>
                                </div>
                                <div v-if="active.opted_out" class="flex gap-2">
                                    <dt class="text-slate-500">Status</dt>
                                    <dd class="font-medium text-red-600">Minta berhenti dihubungi</dd>
                                </div>
                            </dl>

                            <div>
                                <div class="mb-1 flex items-center justify-between gap-2">
                                    <label for="contact-memory" class="text-xs font-semibold text-slate-600">Memori bot tentang kontak ini</label>
                                    <button
                                        type="button"
                                        :disabled="refreshingMemory"
                                        class="inline-flex items-center gap-1 text-xs font-medium text-violet-700 hover:text-violet-900 disabled:opacity-50"
                                        @click="refreshMemory"
                                    >
                                        <RefreshCw :class="['h-3.5 w-3.5', refreshingMemory ? 'animate-spin' : '']" /> Perbarui dari chat
                                    </button>
                                </div>
                                <textarea
                                    id="contact-memory"
                                    v-model="memoryDraft"
                                    rows="4"
                                    maxlength="1500"
                                    placeholder="Bot mencatat sendiri hal penting dari obrolan. Anda boleh menambah atau mengoreksinya."
                                    :class="[inputClass, 'bg-white']"
                                />
                                <div class="mt-1.5 flex items-center gap-3">
                                    <button
                                        type="button"
                                        class="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800"
                                        @click="saveMemory"
                                    >
                                        Simpan memori
                                    </button>
                                    <span v-if="memorySaved" class="text-xs font-medium text-emerald-700" role="status">Tersimpan.</span>
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                <button
                                    v-if="active.needs_human || active.bot_paused"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                    @click="patchContact({ resume_bot: true })"
                                >
                                    <Play class="h-3.5 w-3.5" /> Aktifkan bot lagi
                                </button>
                                <button
                                    v-if="!active.bot_paused_manual"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                    @click="patchContact({ bot_paused: true })"
                                >
                                    <Pause class="h-3.5 w-3.5" /> Jeda bot untuk kontak ini
                                </button>
                            </div>
                        </div>

                        <p
                            v-if="active.needs_human"
                            class="flex items-start gap-2 border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs font-medium text-amber-800"
                            role="status"
                        >
                            <Hand class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                Bot menyerahkan percakapan ini ke Anda dan berhenti membalas sampai Anda menjawab.
                                <span v-if="active.handover_note" class="mt-0.5 block font-semibold text-amber-900"
                                    >Kebutuhan: {{ active.handover_note }}</span
                                >
                            </span>
                        </p>

                        <!-- Gelembung chat -->
                        <div ref="thread" class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto bg-slate-50 px-4 py-4">
                            <div
                                v-for="message in messages"
                                :key="message.id"
                                :class="['flex', message.direction === 'in' ? 'justify-start' : 'justify-end']"
                            >
                                <div class="max-w-[80%]">
                                    <div
                                        :class="[
                                            'rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap',
                                            message.direction === 'in'
                                                ? 'bg-white text-slate-800 ring-1 ring-slate-200'
                                                : message.status === 'failed'
                                                  ? 'bg-red-50 text-red-800 ring-1 ring-red-200'
                                                  : message.sender === 'admin'
                                                    ? 'bg-slate-900 text-white'
                                                    : 'bg-violet-600 text-white',
                                        ]"
                                    >
                                        {{ message.body }}
                                    </div>
                                    <p :class="['mt-0.5 text-[11px] text-slate-400', message.direction === 'in' ? 'text-left' : 'text-right']">
                                        <template v-if="senderLabel(message)">{{ senderLabel(message) }} · </template>
                                        <template v-if="kindLabel(message)">{{ kindLabel(message) }} · </template>
                                        {{ timeFull(message.at) }}
                                        <span v-if="message.status === 'failed'" class="font-medium text-red-600">
                                            · Gagal terkirim<template v-if="message.error">: {{ message.error }}</template></span
                                        >
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Balas manual -->
                        <form class="border-t border-slate-100 p-3" @submit.prevent="sendMessage">
                            <p v-if="sendForm.errors.body" class="mb-2 text-xs font-medium text-red-600" role="alert">{{ sendForm.errors.body }}</p>
                            <p v-if="suggestError" class="mb-2 text-xs font-medium text-red-600" role="alert">{{ suggestError }}</p>
                            <div class="flex items-end gap-2">
                                <textarea
                                    v-model="sendForm.body"
                                    rows="2"
                                    maxlength="4000"
                                    placeholder="Tulis balasan sebagai admin…"
                                    aria-label="Balasan admin"
                                    :class="[inputClass, 'resize-none']"
                                    @keydown.enter.exact.prevent="sendMessage"
                                />
                                <div class="flex shrink-0 flex-col gap-1.5">
                                    <button
                                        type="button"
                                        :disabled="suggesting"
                                        class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 text-xs font-semibold text-violet-700 hover:bg-violet-100 disabled:opacity-50"
                                        @click="suggestReply"
                                    >
                                        <Sparkles class="h-3.5 w-3.5" /> {{ suggesting ? 'Menulis…' : 'Draf AI' }}
                                    </button>
                                    <button
                                        type="submit"
                                        :disabled="sendForm.processing || !sendForm.body.trim()"
                                        class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                                    >
                                        <Send class="h-3.5 w-3.5" /> {{ sendForm.processing ? 'Mengirim…' : 'Kirim' }}
                                    </button>
                                </div>
                            </div>
                            <p class="mt-1.5 text-[11px] text-slate-400">
                                Setelah Anda membalas, bot diam 2 jam untuk kontak ini supaya tidak menyela.
                            </p>
                        </form>
                    </template>
                </div>
            </section>
        </div>
    </SuperAdminLayout>
</template>
