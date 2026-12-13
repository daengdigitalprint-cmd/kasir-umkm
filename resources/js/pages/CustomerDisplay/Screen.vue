<script setup lang="ts">
/**
 * Layar Pelanggan: halaman yang menghadap pembeli (monitor kedua atau tablet).
 *
 * Empat tampilan mengikuti keadaan kasir:
 *  - idle     → banner promo layar penuh + sambutan;
 *  - cart     → daftar belanja + rincian total, susunannya mengikuti tata letak pilihan toko
 *               (gaya minimarket: promo di kiri, belanjaan di kanan);
 *  - payment  → total yang harus dibayar, uang diterima, kembalian, atau QRIS;
 *  - paid     → ucapan terima kasih + kembalian, lalu kembali ke banner.
 *
 * Sumber data: BroadcastChannel (POS di browser yang sama, instan) dan pengambilan
 * berkala ke server (POS di perangkat lain). Yang lebih baru yang dipakai.
 */
import type { CustomerDisplayState } from '@/composables/useCustomerDisplay';
import { emptyDisplayState } from '@/composables/useCustomerDisplay';
import { Head } from '@inertiajs/vue3';
import { CheckCircle2, Maximize, MonitorOff, ShoppingBag } from 'lucide-vue-next';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';

interface ScreenConfig {
    store_name: string;
    logo_url: string | null;
    welcome: string;
    tagline: string;
    thanks: string;
    banner_urls: string[];
    banner_seconds: number;
    layout: string;
    accent_color: string | null;
    qris_image_url: string | null;
    currency: string;
    version: string;
}

const props = defineProps<{
    config: ScreenConfig | null;
    token: string;
    channel?: string;
    initialState?: CustomerDisplayState | null;
}>();

const query = new URLSearchParams(typeof window !== 'undefined' ? window.location.search : '');
const register = /^\d{1,12}$/.test(query.get('k') ?? '') ? (query.get('k') as string) : '';
const demo = query.get('demo') === '1';

const state = ref<CustomerDisplayState>(props.initialState ?? emptyDisplayState());
/** Layar tidak lagi berlaku (fitur dimatikan / tautan diganti) — dicek ulang berkala. */
const gone = ref(props.config === null);
const offline = ref(false);
const now = ref(Date.now());

let lastLocalAt = 0;
let lastChangeAt = Date.now();

function apply(next: CustomerDisplayState | null | undefined, source: 'local' | 'server' | 'demo') {
    if (!next) return;
    // Server bisa tertinggal sepersekian detik dari kiriman lokal: jangan mundur ke keadaan lama.
    if (source === 'server' && (next.ver === state.value.ver || Date.now() - lastLocalAt < 3000)) return;
    if (source === 'local') lastLocalAt = Date.now();
    lastChangeAt = Date.now();
    state.value = next;
}

// ── Tampilan aktif ──
const PAID_SECONDS = demo ? 4 : 15;
const STALE_MS = 4 * 60 * 60 * 1000;
const paidDone = ref(false);
let paidTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => [state.value.phase, state.value.ver] as const,
    ([phase]) => {
        if (paidTimer) clearTimeout(paidTimer);
        paidDone.value = false;
        if (phase === 'paid') paidTimer = setTimeout(() => (paidDone.value = true), PAID_SECONDS * 1000);
    },
    { immediate: true },
);

const view = computed<'idle' | 'cart' | 'payment' | 'paid'>(() => {
    const phase = state.value.phase;
    if (phase === 'paid') return paidDone.value ? 'idle' : 'paid';
    // Keranjang yang ditinggal berjam-jam (kasir tutup tanpa mengosongkan) tidak terus dipajang.
    if (now.value - lastChangeAt > STALE_MS) return 'idle';
    if ((phase === 'cart' || phase === 'payment') && state.value.items.length > 0) return phase;
    return 'idle';
});

// ── Format ──
const currency = computed(() => props.config?.currency || 'IDR');
const money = (value: number) =>
    new Intl.NumberFormat('id-ID', { style: 'currency', currency: currency.value, maximumFractionDigits: 0 }).format(Math.round(value || 0));
const qty = (value: number) => (Number.isInteger(value) ? String(value) : value.toLocaleString('id-ID', { maximumFractionDigits: 3 }));
const clock = computed(() => new Date(now.value).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }));
const today = computed(() => new Date(now.value).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long' }));

const totals = computed(() => state.value.totals);
/** Baris rincian yang layak tampil (nol disembunyikan supaya layar tetap ringkas). */
const breakdown = computed(() => {
    const t = totals.value;
    const rows: { label: string; value: string; minus?: boolean }[] = [];
    if (t.discount > 0) rows.push({ label: 'Diskon', value: `− ${money(t.discount)}`, minus: true });
    if (t.service > 0) rows.push({ label: 'Biaya layanan', value: money(t.service) });
    if (t.tax > 0) rows.push({ label: state.value.tax_name || 'Pajak', value: money(t.tax) });
    if (t.tip > 0) rows.push({ label: 'Tip', value: money(t.tip) });
    if (t.delivery > 0) rows.push({ label: 'Ongkos kirim', value: money(t.delivery) });
    if (t.deposit > 0) rows.push({ label: 'Uang muka (DP)', value: `− ${money(t.deposit)}`, minus: true });
    if (rows.length > 0) rows.unshift({ label: 'Subtotal', value: money(t.subtotal) });
    return rows;
});
/** Yang harus dibayar sekarang: sisa setelah DP bila ada, selain itu total. */
const payable = computed(() => (totals.value.deposit > 0 ? totals.value.due : totals.value.total));
const itemCount = computed(() => state.value.item_count || state.value.items.reduce((sum, item) => sum + item.qty, 0));
const isCash = computed(() => state.value.payment.method === 'cash');
/** Di POS, QRIS dipilih lewat metode E-Wallet. */
const showQris = computed(
    () => view.value === 'payment' && ['qris', 'ewallet'].includes(state.value.payment.method) && !!props.config?.qris_image_url,
);

// ── Banner ──
const banners = computed(() => props.config?.banner_urls ?? []);
const bannerIndex = ref(0);

// ── Tata letak saat ada belanjaan ──
type Layout = 'minimarket' | 'minimarket2' | 'klasik' | 'fokus';
const LAYOUTS: Layout[] = ['minimarket', 'minimarket2', 'klasik', 'fokus'];
/** Pratinjau di halaman pengaturan boleh mencoba tata letak yang belum disimpan (?layout=). */
const layoutOverride = demo ? query.get('layout') : null;
const layout = computed<Layout>(() => {
    const want = (layoutOverride ?? props.config?.layout ?? '') as Layout;
    return LAYOUTS.includes(want) ? want : 'minimarket';
});
/** Gaya minimarket: panel promo besar di kiri, belanjaan + total di kanan. */
const promoPane = computed(() => layout.value === 'minimarket' || layout.value === 'minimarket2');
/** Dua gambar sekaligus butuh minimal dua banner; kalau kurang, tampil satu gambar besar. */
const twoUp = computed(() => layout.value === 'minimarket2' && banners.value.length >= 2);
/** Pasangan gambar berganti bersamaan: (0,1) → (2,3) → … berputar. */
const pair = computed(() => {
    const n = banners.value.length || 1;
    return [(bannerIndex.value * 2) % n, (bannerIndex.value * 2 + 1) % n];
});
let bannerTimer: ReturnType<typeof setInterval> | null = null;

// ── Daftar belanja: gulir ke item terbaru + sorot baris yang berubah ──
/** TransitionGroup: elemen <ul>-nya ada di $el. */
const listRef = ref<{ $el: HTMLElement } | null>(null);
const flash = ref(-1);
let flashTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => state.value.items,
    (items, before) => {
        if (!items.length) return;
        let changed = items.length - 1;
        if (before && before.length === items.length) {
            changed = items.findIndex((item, i) => item.qty !== before[i]?.qty || item.total !== before[i]?.total || item.name !== before[i]?.name);
        }
        if (changed < 0) return;
        flash.value = changed;
        if (flashTimer) clearTimeout(flashTimer);
        flashTimer = setTimeout(() => (flash.value = -1), 1400);
        void nextTick(() => {
            const row = listRef.value?.$el?.children[changed] as HTMLElement | undefined;
            row?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        });
    },
);

/** Angka total "berdenyut" singkat tiap berubah supaya mata pembeli tertarik ke sana. */
const totalBump = ref(false);
watch(payable, () => {
    totalBump.value = false;
    void nextTick(() => (totalBump.value = true));
});

// ── Sumber data ──
let localChannel: BroadcastChannel | null = null;
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollCount = 0;
let stopped = false;

async function poll() {
    if (stopped) return;
    let delay = 1000;
    try {
        const params = new URLSearchParams({ since: String(state.value.ver) });
        if (register) params.set('k', register);
        if (pollCount % 10 === 0) params.set('ping', '1');
        pollCount += 1;

        const res = await fetch(`/layar/${props.token}/state?${params}`, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (res.status === 404) {
            gone.value = true;
            delay = 10000;
        } else if (res.ok) {
            const data = (await res.json()) as { config: string; ver: number; state: CustomerDisplayState | null; same: boolean };
            offline.value = false;
            // Fitur baru diaktifkan lagi atau pengaturan berubah: muat ulang untuk mengambil tampilan baru.
            if (gone.value || (props.config && data.config !== props.config.version)) {
                window.location.reload();
                return;
            }
            if (!data.same) apply(data.state ?? emptyDisplayState(), 'server');
            // POS di browser yang sama sudah mengirim langsung: server cukup dicek sesekali.
            if (Date.now() - lastLocalAt < 15000) delay = 5000;
            else if (view.value === 'idle') delay = 2000;
        } else {
            delay = 4000;
        }
    } catch {
        offline.value = true;
        delay = 4000;
    }
    pollTimer = setTimeout(poll, delay);
}

// ── Mode contoh (pratinjau di halaman pengaturan): memutar semua tampilan tanpa server ──
function runDemo() {
    const line = (name: string, detail: string, q: number, total: number, discount = 0) => ({ name, detail, qty: q, unit: '', total, discount });
    const lines = [
        line('Kopi Susu Aren', 'Dingin · Less sugar', 2, 44000),
        line('Croissant Mentega', '', 1, 22000, 3000),
        line('Matcha Latte', 'Panas · Oat milk', 1, 32000),
    ];
    const make = (
        phase: CustomerDisplayState['phase'],
        count: number,
        payment = { method: '', label: '', paid: 0, change: 0 },
    ): CustomerDisplayState => {
        const items = lines.slice(0, count);
        const subtotal = items.reduce((sum, item) => sum + item.total + item.discount, 0);
        const discount = items.reduce((sum, item) => sum + item.discount, 0);
        const tax = Math.round((subtotal - discount) * 0.1);
        const total = subtotal - discount + tax;
        return {
            ...emptyDisplayState(),
            phase,
            ver: Date.now(),
            items,
            item_count: items.reduce((sum, item) => sum + item.qty, 0),
            totals: { subtotal, discount, service: 0, tax, tip: 0, delivery: 0, deposit: 0, total, due: total },
            tax_name: 'PB1 10%',
            payment,
        };
    };
    const steps: [number, () => CustomerDisplayState][] = [
        [3500, () => make('idle', 0)],
        [1600, () => make('cart', 1)],
        [1600, () => make('cart', 2)],
        [2600, () => make('cart', 3)],
        [3200, () => make('payment', 3, { method: 'cash', label: 'Tunai', paid: 150000, change: 150000 - make('cart', 3).totals.total })],
        [
            PAID_SECONDS * 1000 + 300,
            () => make('paid', 3, { method: 'cash', label: 'Tunai', paid: 150000, change: 150000 - make('cart', 3).totals.total }),
        ],
    ];
    let i = 0;
    const next = () => {
        if (stopped) return;
        const [wait, build] = steps[i % steps.length];
        apply(build(), 'demo');
        i += 1;
        pollTimer = setTimeout(next, wait);
    };
    next();
}

// ── Layar tetap menyala + layar penuh ──
let wakeLock: { release: () => Promise<void> } | null = null;
async function keepAwake() {
    try {
        const nav = navigator as Navigator & { wakeLock?: { request: (type: 'screen') => Promise<{ release: () => Promise<void> }> } };
        if (document.visibilityState === 'visible') wakeLock = (await nav.wakeLock?.request('screen')) ?? null;
    } catch {
        /* tidak didukung / ditolak: layar mengikuti pengaturan perangkat */
    }
}

const isFullscreen = ref(false);
const controlsVisible = ref(true);
let controlsTimer: ReturnType<typeof setTimeout> | null = null;
function showControls() {
    controlsVisible.value = true;
    if (controlsTimer) clearTimeout(controlsTimer);
    controlsTimer = setTimeout(() => (controlsVisible.value = false), 3500);
}
function toggleFullscreen() {
    if (document.fullscreenElement) void document.exitFullscreen();
    else void document.documentElement.requestFullscreen?.().catch(() => {});
}
const onFullscreenChange = () => (isFullscreen.value = !!document.fullscreenElement);

let clockTimer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    clockTimer = setInterval(() => (now.value = Date.now()), 15000);
    bannerTimer = setInterval(
        () => {
            if (banners.value.length > 1) bannerIndex.value = (bannerIndex.value + 1) % banners.value.length;
        },
        (props.config?.banner_seconds ?? 6) * 1000,
    );

    document.addEventListener('fullscreenchange', onFullscreenChange);
    document.addEventListener('visibilitychange', keepAwake);
    window.addEventListener('pointermove', showControls, { passive: true });
    window.addEventListener('pointerdown', showControls, { passive: true });
    showControls();
    void keepAwake();

    if (demo) {
        runDemo();
        return;
    }

    if (props.channel && 'BroadcastChannel' in window) {
        localChannel = new BroadcastChannel(props.channel);
        localChannel.onmessage = (event: MessageEvent<{ type?: string; state?: CustomerDisplayState }>) => {
            if (event.data?.type === 'state') apply(event.data.state, 'local');
        };
        // Minta POS yang sedang terbuka mengirim keadaan terbarunya.
        localChannel.postMessage({ type: 'hello' });
    }
    void poll();
});

onUnmounted(() => {
    stopped = true;
    for (const timer of [pollTimer, paidTimer, flashTimer, controlsTimer]) if (timer) clearTimeout(timer);
    for (const timer of [clockTimer, bannerTimer]) if (timer) clearInterval(timer);
    localChannel?.close();
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    document.removeEventListener('visibilitychange', keepAwake);
    window.removeEventListener('pointermove', showControls);
    window.removeEventListener('pointerdown', showControls);
    void wakeLock?.release().catch(() => {});
});
</script>

<template>
    <Head :title="config ? `Layar Pelanggan · ${config.store_name}` : 'Layar Pelanggan'">
        <meta name="robots" content="noindex,nofollow" />
    </Head>

    <!-- Tautan tidak berlaku / fitur dimatikan -->
    <div v-if="gone || !config" class="cd cd-center" data-testid="cd-gone">
        <MonitorOff class="cd-gone-icon" />
        <p class="cd-gone-title">Layar pelanggan belum aktif</p>
        <p class="cd-gone-text">Aktifkan di menu Layar Pelanggan pada aplikasi kasir, lalu buka ulang tautannya.</p>
    </div>

    <div
        v-else
        class="cd"
        :class="{ 'cd-hide-cursor': !controlsVisible }"
        :style="config.accent_color ? { '--cd-accent': config.accent_color } : undefined"
        :data-view="view"
        data-testid="cd-screen"
    >
        <!-- ═══ IDLE: banner layar penuh ═══ -->
        <Transition name="cd-fade">
            <section v-if="view === 'idle'" key="idle" class="cd-idle">
                <template v-if="banners.length">
                    <img
                        v-for="(url, i) in banners"
                        :key="url"
                        :src="url"
                        alt=""
                        class="cd-slide"
                        :class="{ 'cd-slide-on': i === bannerIndex }"
                        draggable="false"
                    />
                    <div class="cd-idle-shade" />
                </template>
                <div v-else class="cd-idle-plain">
                    <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-hero-logo" />
                    <p class="cd-hero-welcome">{{ config.welcome }}</p>
                    <p class="cd-hero-store">{{ config.store_name }}</p>
                    <p v-if="config.tagline" class="cd-hero-tagline">{{ config.tagline }}</p>
                </div>

                <footer class="cd-idle-bar" :class="{ 'cd-idle-bar-plain': !banners.length }">
                    <div v-if="banners.length" class="cd-brand">
                        <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-brand-logo" />
                        <div class="cd-brand-text">
                            <p class="cd-brand-welcome">{{ config.welcome }}</p>
                            <p class="cd-brand-store">{{ config.tagline || config.store_name }}</p>
                        </div>
                    </div>
                    <div v-if="banners.length > 1" class="cd-dots">
                        <span v-for="(url, i) in banners" :key="url" class="cd-dot" :class="{ 'cd-dot-on': i === bannerIndex }" />
                    </div>
                    <div class="cd-clock">
                        <p class="cd-clock-time">{{ clock }}</p>
                        <p class="cd-clock-date">{{ today }}</p>
                    </div>
                </footer>
            </section>
        </Transition>

        <!-- ═══ CART / PAYMENT: daftar belanja + total ═══ -->
        <Transition name="cd-fade">
            <section v-if="view === 'cart' || view === 'payment'" key="order" class="cd-order" :class="`cd-layout-${layout}`" :data-layout="layout">
                <!-- Panel promo (gaya minimarket): gambar besar di kiri -->
                <div v-if="promoPane" class="cd-promo" data-testid="cd-promo">
                    <div v-if="showQris" class="cd-promo-qris">
                        <img :src="config.qris_image_url ?? ''" alt="Kode QRIS toko" />
                        <p class="cd-promo-qris-title">Pindai kode QRIS untuk membayar</p>
                        <p class="cd-promo-qris-amount">{{ money(payable) }}</p>
                    </div>
                    <div v-else-if="twoUp" class="cd-promo-two">
                        <div v-for="(active, slot) in pair" :key="slot" class="cd-promo-tile">
                            <img
                                v-for="(url, i) in banners"
                                :key="url"
                                :src="url"
                                alt=""
                                class="cd-slide"
                                :class="{ 'cd-slide-on': i === active }"
                                draggable="false"
                            />
                        </div>
                    </div>
                    <template v-else-if="banners.length">
                        <!-- Gambar tampil utuh; sisanya diisi salinan buram supaya tidak ada bidang kosong. -->
                        <img
                            v-for="(url, i) in banners"
                            :key="`b-${url}`"
                            :src="url"
                            alt=""
                            class="cd-slide cd-slide-blur"
                            :class="{ 'cd-slide-on': i === bannerIndex }"
                            draggable="false"
                        />
                        <img
                            v-for="(url, i) in banners"
                            :key="`f-${url}`"
                            :src="url"
                            alt=""
                            class="cd-slide cd-slide-fit"
                            :class="{ 'cd-slide-on': i === bannerIndex }"
                            draggable="false"
                        />
                    </template>
                    <div v-else class="cd-promo-brand">
                        <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-hero-logo" />
                        <p class="cd-hero-welcome">{{ config.welcome }}</p>
                        <p class="cd-promo-brand-store">{{ config.store_name }}</p>
                        <p v-if="config.tagline" class="cd-hero-tagline">{{ config.tagline }}</p>
                    </div>
                </div>

                <div class="cd-side">
                    <div class="cd-list-pane">
                        <header class="cd-list-head">
                            <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-head-logo" />
                            <div class="cd-head-text">
                                <p class="cd-head-store">{{ config.store_name }}</p>
                                <p class="cd-head-sub">{{ state.customer ? `Pesanan ${state.customer}` : 'Pesanan Anda' }}</p>
                            </div>
                            <span class="cd-count"><ShoppingBag class="cd-count-icon" />{{ qty(itemCount) }} item</span>
                        </header>

                        <TransitionGroup ref="listRef" tag="ul" name="cd-row" class="cd-list">
                            <li
                                v-for="(item, i) in state.items"
                                :key="`${i}-${item.name}-${item.detail}`"
                                class="cd-row"
                                :class="{ 'cd-row-flash': i === flash }"
                            >
                                <span class="cd-row-qty"
                                    >{{ qty(item.qty) }}<small v-if="item.unit">{{ item.unit }}</small
                                    ><small v-else>×</small></span
                                >
                                <span class="cd-row-main">
                                    <span class="cd-row-name">{{ item.name }}</span>
                                    <span v-if="item.detail" class="cd-row-detail">{{ item.detail }}</span>
                                    <span v-if="item.discount > 0" class="cd-row-save">Hemat {{ money(item.discount) }}</span>
                                </span>
                                <span class="cd-row-total">{{ money(item.total) }}</span>
                            </li>
                        </TransitionGroup>
                    </div>

                    <aside class="cd-sum-pane">
                        <div v-if="breakdown.length" class="cd-breakdown">
                            <p v-for="row in breakdown" :key="row.label" class="cd-break-row" :class="{ 'cd-break-minus': row.minus }">
                                <span>{{ row.label }}</span
                                ><span>{{ row.value }}</span>
                            </p>
                        </div>

                        <div class="cd-total">
                            <p class="cd-total-label">{{ view === 'payment' ? 'Total bayar' : 'Total' }}</p>
                            <p class="cd-total-value" :class="{ 'cd-bump': totalBump }" data-testid="cd-total">{{ money(payable) }}</p>
                        </div>

                        <!-- Pembayaran -->
                        <div v-if="view === 'payment'" class="cd-pay">
                            <p v-if="state.payment.label" class="cd-pay-method">
                                Bayar dengan <strong>{{ state.payment.label }}</strong>
                            </p>
                            <p v-if="showQris && promoPane" class="cd-pay-hint">Pindai kode QRIS di sebelah kiri layar</p>
                            <div v-else-if="showQris" class="cd-qris">
                                <img :src="config.qris_image_url ?? ''" alt="Kode QRIS toko" />
                                <p>Pindai kode QRIS untuk membayar</p>
                            </div>
                            <!-- Uang diterima baru ditampilkan setelah cukup, supaya ketikan kasir tidak ikut berkedip di layar. -->
                            <template v-else-if="isCash && payable > 0 && state.payment.paid >= payable">
                                <p class="cd-pay-row">
                                    <span>Uang diterima</span><span>{{ money(state.payment.paid) }}</span>
                                </p>
                                <p class="cd-pay-row cd-pay-change">
                                    <span>Kembalian</span><span data-testid="cd-change">{{ money(state.payment.change) }}</span>
                                </p>
                            </template>
                        </div>

                        <!-- Banner kecil saat belanja berlangsung (tata letak klasik) -->
                        <div v-else-if="layout === 'klasik' && banners.length" class="cd-mini">
                            <img
                                v-for="(url, i) in banners"
                                :key="url"
                                :src="url"
                                alt=""
                                class="cd-slide"
                                :class="{ 'cd-slide-on': i === bannerIndex }"
                                draggable="false"
                            />
                        </div>
                    </aside>
                </div>
            </section>
        </Transition>

        <!-- ═══ PAID: terima kasih ═══ -->
        <Transition name="cd-fade">
            <section v-if="view === 'paid'" key="paid" class="cd-paid" data-testid="cd-paid">
                <CheckCircle2 class="cd-paid-icon" />
                <p class="cd-paid-title">Pembayaran berhasil</p>
                <p class="cd-paid-thanks">{{ config.thanks }}</p>
                <div class="cd-paid-box">
                    <p class="cd-paid-row">
                        <span>Total belanja</span><span>{{ money(payable) }}</span>
                    </p>
                    <template v-if="isCash && state.payment.paid > 0">
                        <p class="cd-paid-row">
                            <span>Uang diterima</span><span>{{ money(state.payment.paid) }}</span>
                        </p>
                        <p class="cd-paid-row cd-paid-change">
                            <span>Kembalian</span><span>{{ money(state.payment.change) }}</span>
                        </p>
                    </template>
                    <p v-else-if="state.payment.label" class="cd-paid-row">
                        <span>Metode</span><span>{{ state.payment.label }}</span>
                    </p>
                </div>
                <p class="cd-paid-store">{{ config.store_name }}</p>
            </section>
        </Transition>

        <!-- Kontrol kecil: muncul saat layar disentuh / mouse digerakkan -->
        <button
            v-show="controlsVisible && !isFullscreen"
            type="button"
            class="cd-fs"
            title="Layar penuh"
            data-testid="cd-fullscreen"
            @click="toggleFullscreen"
        >
            <Maximize class="cd-fs-icon" /> Layar penuh
        </button>
        <span v-if="offline" class="cd-offline" title="Koneksi ke kasir terputus" />
    </div>
</template>

<style scoped>
/* Ukuran memakai satuan layar (vw/vh) supaya proporsinya sama di tablet 8" maupun TV 32". */
.cd {
    --cd-accent: #6d28d9;
    --cd-accent-deep: color-mix(in srgb, var(--cd-accent) 78%, #000);
    --cd-accent-soft: color-mix(in srgb, var(--cd-accent) 10%, #fff);
    --cd-ink: #0f172a;
    --cd-muted: #64748b;
    position: fixed;
    inset: 0;
    overflow: hidden;
    background: #f8fafc;
    color: var(--cd-ink);
    font-family: inherit;
    user-select: none;
    -webkit-user-select: none;
}
.cd-hide-cursor {
    cursor: none;
}
.cd-center {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.2vh;
    padding: 6vw;
    text-align: center;
}
.cd-gone-icon {
    width: clamp(48px, 8vw, 96px);
    height: clamp(48px, 8vw, 96px);
    color: #94a3b8;
}
.cd-gone-title {
    font-size: clamp(20px, 3vw, 40px);
    font-weight: 800;
}
.cd-gone-text {
    max-width: 34em;
    font-size: clamp(14px, 1.6vw, 22px);
    color: var(--cd-muted);
}

/* ── Transisi antar-tampilan ── */
.cd-fade-enter-active,
.cd-fade-leave-active {
    transition: opacity 0.45s ease;
}
.cd-fade-enter-from,
.cd-fade-leave-to {
    opacity: 0;
}

/* ── Slide banner (dipakai layar penuh & banner kecil) ── */
.cd-slide {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    opacity: 0;
    transition: opacity 1s ease;
}
.cd-slide-on {
    opacity: 1;
}

/* ── IDLE ── */
.cd-idle {
    position: absolute;
    inset: 0;
    background: #0b1020;
}
.cd-idle-shade {
    position: absolute;
    inset: auto 0 0 0;
    height: 38%;
    background: linear-gradient(to top, rgba(2, 6, 23, 0.82), rgba(2, 6, 23, 0));
    pointer-events: none;
}
.cd-idle-plain {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.4vh;
    padding: 6vh 6vw 16vh;
    text-align: center;
    color: #fff;
    background:
        radial-gradient(circle at 18% 20%, color-mix(in srgb, var(--cd-accent) 70%, #fff) 0%, transparent 46%),
        radial-gradient(circle at 85% 80%, var(--cd-accent-deep) 0%, transparent 55%),
        linear-gradient(135deg, var(--cd-accent), var(--cd-accent-deep));
}
.cd-hero-logo {
    width: clamp(88px, 14vmin, 220px);
    height: clamp(88px, 14vmin, 220px);
    margin-bottom: 1.5vh;
    border-radius: 24%;
    background: #fff;
    object-fit: contain;
    padding: 1.4vmin;
    box-shadow: 0 1.5vmin 5vmin rgba(0, 0, 0, 0.25);
}
.cd-hero-welcome {
    font-size: clamp(18px, 3.2vmin, 44px);
    font-weight: 600;
    opacity: 0.9;
}
.cd-hero-store {
    font-size: clamp(34px, 8vmin, 120px);
    font-weight: 900;
    line-height: 1.05;
    letter-spacing: -0.02em;
}
.cd-hero-tagline {
    font-size: clamp(16px, 2.8vmin, 38px);
    opacity: 0.85;
}
.cd-idle-bar {
    position: absolute;
    inset: auto 0 0 0;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 3vw;
    padding: 3.2vh 3.4vw;
    color: #fff;
}
.cd-idle-bar-plain {
    justify-content: flex-end;
}
.cd-brand {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 1.6vw;
}
.cd-brand-logo {
    width: clamp(48px, 8vmin, 110px);
    height: clamp(48px, 8vmin, 110px);
    flex-shrink: 0;
    border-radius: 22%;
    background: #fff;
    object-fit: contain;
    padding: 0.8vmin;
}
.cd-brand-text {
    min-width: 0;
}
.cd-brand-welcome {
    font-size: clamp(20px, 4.2vmin, 60px);
    font-weight: 900;
    line-height: 1.1;
    text-shadow: 0 2px 14px rgba(0, 0, 0, 0.45);
}
.cd-brand-store {
    font-size: clamp(13px, 2.2vmin, 30px);
    opacity: 0.92;
    text-shadow: 0 1px 8px rgba(0, 0, 0, 0.5);
}
.cd-dots {
    display: flex;
    gap: 0.9vmin;
    padding-bottom: 1vh;
}
.cd-dot {
    width: 1.1vmin;
    height: 1.1vmin;
    min-width: 7px;
    min-height: 7px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.45);
    transition: all 0.4s ease;
}
.cd-dot-on {
    width: 3.4vmin;
    background: #fff;
}
.cd-clock {
    flex-shrink: 0;
    text-align: right;
    text-shadow: 0 2px 12px rgba(0, 0, 0, 0.45);
}
.cd-clock-time {
    font-size: clamp(22px, 5vmin, 68px);
    font-weight: 800;
    line-height: 1;
    font-variant-numeric: tabular-nums;
}
.cd-clock-date {
    margin-top: 0.6vh;
    font-size: clamp(12px, 1.9vmin, 26px);
    opacity: 0.9;
}

/* ── CART / PAYMENT ── */
.cd-order {
    position: absolute;
    inset: 0;
    display: grid;
    grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr);
}
/* Klasik/fokus: daftar dan total langsung menjadi dua kolom kisi. */
.cd-side {
    display: contents;
}
.cd-list-pane {
    display: flex;
    min-height: 0;
    flex-direction: column;
    padding: 3.2vh 2.6vw 2vh 3vw;
}
.cd-list-head {
    display: flex;
    align-items: center;
    gap: 1.4vw;
    padding-bottom: 2.2vh;
    border-bottom: 2px solid #e2e8f0;
}
.cd-head-logo {
    width: clamp(40px, 7vmin, 84px);
    height: clamp(40px, 7vmin, 84px);
    flex-shrink: 0;
    border-radius: 22%;
    border: 1px solid #e2e8f0;
    background: #fff;
    object-fit: contain;
    padding: 0.6vmin;
}
.cd-head-text {
    min-width: 0;
    flex: 1;
}
.cd-head-store {
    overflow: hidden;
    font-size: clamp(13px, 2vmin, 26px);
    font-weight: 700;
    color: var(--cd-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-head-sub {
    overflow: hidden;
    font-size: clamp(20px, 3.8vmin, 50px);
    font-weight: 900;
    line-height: 1.15;
    letter-spacing: -0.01em;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-count {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    gap: 0.7vmin;
    border-radius: 999px;
    background: var(--cd-accent-soft);
    padding: 1vmin 2vmin;
    font-size: clamp(13px, 2.1vmin, 28px);
    font-weight: 800;
    color: var(--cd-accent-deep);
}
.cd-count-icon {
    width: 1.2em;
    height: 1.2em;
}
.cd-list {
    min-height: 0;
    flex: 1;
    overflow-y: auto;
    margin: 0;
    padding: 1.2vh 0 2vh;
    list-style: none;
    scrollbar-width: none;
}
.cd-list::-webkit-scrollbar {
    display: none;
}
.cd-row {
    display: flex;
    align-items: flex-start;
    gap: 1.6vw;
    border-radius: 1.6vmin;
    padding: 1.7vh 1.2vw;
    transition: background-color 0.9s ease;
}
.cd-row + .cd-row {
    border-top: 1px solid #eef2f7;
}
.cd-row-flash {
    background: var(--cd-accent-soft);
    transition-duration: 0.15s;
}
.cd-row-qty {
    flex-shrink: 0;
    min-width: 3.2em;
    border-radius: 1.2vmin;
    background: #fff;
    border: 1px solid #e2e8f0;
    padding: 0.5vmin 1vmin;
    text-align: center;
    font-size: clamp(16px, 2.9vmin, 38px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--cd-accent-deep);
}
.cd-row-qty small {
    margin-left: 0.15em;
    font-size: 0.6em;
    font-weight: 700;
    color: var(--cd-muted);
}
.cd-row-main {
    display: flex;
    min-width: 0;
    flex: 1;
    flex-direction: column;
    gap: 0.3vh;
}
.cd-row-name {
    font-size: clamp(17px, 3.1vmin, 42px);
    font-weight: 800;
    line-height: 1.2;
    overflow-wrap: anywhere;
}
.cd-row-detail {
    font-size: clamp(12px, 2vmin, 26px);
    color: var(--cd-muted);
    overflow-wrap: anywhere;
}
.cd-row-save {
    align-self: flex-start;
    border-radius: 999px;
    background: #dcfce7;
    padding: 0.2vmin 1.2vmin;
    font-size: clamp(11px, 1.7vmin, 22px);
    font-weight: 800;
    color: #166534;
}
.cd-row-total {
    flex-shrink: 0;
    font-size: clamp(17px, 3.1vmin, 42px);
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.cd-row-enter-active {
    transition:
        opacity 0.35s ease,
        transform 0.35s ease;
}
.cd-row-enter-from {
    opacity: 0;
    transform: translateY(1.6vh);
}

.cd-sum-pane {
    display: flex;
    min-height: 0;
    flex-direction: column;
    gap: 2.2vh;
    padding: 3.2vh 2.6vw;
    color: #fff;
    background: linear-gradient(160deg, var(--cd-accent), var(--cd-accent-deep));
}
.cd-breakdown {
    display: flex;
    flex-direction: column;
    gap: 1.1vh;
    border-bottom: 1px solid rgba(255, 255, 255, 0.25);
    padding-bottom: 2.2vh;
}
.cd-break-row,
.cd-pay-row,
.cd-paid-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1.5vw;
    font-variant-numeric: tabular-nums;
}
.cd-break-row {
    font-size: clamp(14px, 2.4vmin, 32px);
    font-weight: 600;
    opacity: 0.92;
}
.cd-break-minus span:last-child {
    color: #bbf7d0;
}
.cd-total-label {
    font-size: clamp(14px, 2.6vmin, 34px);
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    opacity: 0.85;
}
.cd-total-value {
    font-size: clamp(34px, 8.4vmin, 124px);
    font-weight: 900;
    line-height: 1.05;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    transform-origin: left center;
}
.cd-bump {
    animation: cd-bump 0.4s ease;
}
@keyframes cd-bump {
    0% {
        transform: scale(1);
    }
    40% {
        transform: scale(1.06);
    }
    100% {
        transform: scale(1);
    }
}
.cd-pay {
    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    gap: 1.6vh;
    border-top: 1px solid rgba(255, 255, 255, 0.25);
    padding-top: 2.2vh;
}
.cd-pay-method {
    font-size: clamp(14px, 2.5vmin, 34px);
    opacity: 0.95;
}
.cd-pay-row {
    font-size: clamp(16px, 2.9vmin, 40px);
    font-weight: 700;
}
.cd-pay-change {
    margin-top: auto;
    border-radius: 2vmin;
    background: #fff;
    padding: 2vh 1.6vw;
    color: var(--cd-ink);
    font-size: clamp(16px, 2.9vmin, 40px);
}
.cd-pay-change span:last-child {
    font-size: clamp(26px, 5.6vmin, 84px);
    font-weight: 900;
    color: #15803d;
}
.cd-qris {
    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.4vh;
    border-radius: 2.4vmin;
    background: #fff;
    padding: 2vmin;
    color: var(--cd-ink);
    font-size: clamp(13px, 2.2vmin, 30px);
    font-weight: 700;
    text-align: center;
}
.cd-qris img {
    min-height: 0;
    max-width: 100%;
    flex: 1;
    object-fit: contain;
}
.cd-mini {
    position: relative;
    min-height: 0;
    flex: 1;
    overflow: hidden;
    border-radius: 2.4vmin;
    background: rgba(255, 255, 255, 0.12);
}

/* ── Gaya minimarket: promo di kiri, belanjaan + total di kanan ── */
.cd-layout-minimarket,
.cd-layout-minimarket2 {
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
}
.cd-promo {
    position: relative;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    background: #0b1020;
}
.cd-slide-blur {
    filter: blur(28px) brightness(0.55);
    transform: scale(1.18);
}
.cd-slide-fit {
    object-fit: contain;
}
.cd-promo-two {
    position: absolute;
    inset: 0;
    display: grid;
    grid-template-rows: minmax(0, 1fr) minmax(0, 1fr);
    gap: 1.4vmin;
    padding: 1.4vmin;
}
.cd-promo-tile {
    position: relative;
    overflow: hidden;
    border-radius: 2vmin;
    background: #111827;
}
.cd-promo-brand {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.4vh;
    padding: 6vh 4vw;
    text-align: center;
    color: #fff;
    background:
        radial-gradient(circle at 18% 20%, color-mix(in srgb, var(--cd-accent) 70%, #fff) 0%, transparent 46%),
        radial-gradient(circle at 85% 80%, var(--cd-accent-deep) 0%, transparent 55%),
        linear-gradient(135deg, var(--cd-accent), var(--cd-accent-deep));
}
.cd-promo-brand-store {
    font-size: clamp(28px, 6.4vmin, 96px);
    font-weight: 900;
    line-height: 1.05;
    letter-spacing: -0.02em;
}
.cd-promo-qris {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.6vh;
    padding: 4vh 4vw;
    background: #fff;
    text-align: center;
}
.cd-promo-qris img {
    min-height: 0;
    max-width: 78%;
    flex: 0 1 68%;
    object-fit: contain;
}
.cd-promo-qris-title {
    font-size: clamp(16px, 3vmin, 40px);
    font-weight: 700;
    color: var(--cd-muted);
}
.cd-promo-qris-amount {
    font-size: clamp(28px, 6.4vmin, 96px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--cd-accent-deep);
}
.cd-pay-hint {
    border-radius: 1.6vmin;
    background: rgba(255, 255, 255, 0.16);
    padding: 1.2vh 1.2vw;
    font-size: clamp(13px, 2.2vmin, 28px);
    font-weight: 700;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-side {
    z-index: 1;
    display: flex;
    min-width: 0;
    min-height: 0;
    flex-direction: column;
    background: #f8fafc;
    box-shadow: -1vmin 0 3vmin rgba(2, 6, 23, 0.22);
}
/* Kolom kanan lebih sempit: huruf sedikit dikecilkan supaya nama barang tidak cepat terpotong. */
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-list-pane {
    flex: 1;
    padding: 2.4vh 1.6vw 0.6vh;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-list-head {
    gap: 1vw;
    padding-bottom: 1.6vh;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-head-logo {
    width: clamp(34px, 5.6vmin, 64px);
    height: clamp(34px, 5.6vmin, 64px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-head-store {
    font-size: clamp(12px, 1.7vmin, 22px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-head-sub {
    font-size: clamp(18px, 3vmin, 40px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-count {
    padding: 0.8vmin 1.5vmin;
    font-size: clamp(12px, 1.8vmin, 24px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row {
    gap: 1vw;
    padding: 1.3vh 0.5vw;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row-qty {
    min-width: 2.9em;
    font-size: clamp(14px, 2.3vmin, 30px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) :is(.cd-row-name, .cd-row-total) {
    font-size: clamp(15px, 2.5vmin, 34px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row-detail {
    font-size: clamp(11px, 1.7vmin, 22px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-sum-pane {
    flex: none;
    gap: 1.4vh;
    padding: 2vh 1.6vw 2.2vh;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-breakdown {
    gap: 0.7vh;
    padding-bottom: 1.4vh;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-break-row {
    font-size: clamp(13px, 2vmin, 26px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-total-label {
    font-size: clamp(12px, 2vmin, 26px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-total-value {
    font-size: clamp(30px, 6.6vmin, 96px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay {
    flex: none;
    gap: 1vh;
    padding-top: 1.4vh;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) :is(.cd-pay-method, .cd-pay-row) {
    font-size: clamp(14px, 2.3vmin, 30px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay-change {
    margin-top: 0.4vh;
    padding: 1.4vh 1.2vw;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay-change span:last-child {
    font-size: clamp(22px, 4.6vmin, 68px);
}

/* ── PAID ── */
.cd-paid {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.6vh;
    padding: 5vh 6vw;
    text-align: center;
    color: #fff;
    background: linear-gradient(150deg, #16a34a, #166534);
}
.cd-paid-icon {
    width: clamp(72px, 16vmin, 220px);
    height: clamp(72px, 16vmin, 220px);
    animation: cd-pop 0.55s cubic-bezier(0.2, 1.4, 0.4, 1);
}
@keyframes cd-pop {
    0% {
        transform: scale(0.4);
        opacity: 0;
    }
    100% {
        transform: scale(1);
        opacity: 1;
    }
}
.cd-paid-title {
    font-size: clamp(26px, 6.4vmin, 96px);
    font-weight: 900;
    line-height: 1.1;
    letter-spacing: -0.02em;
}
.cd-paid-thanks {
    font-size: clamp(16px, 3.2vmin, 44px);
    opacity: 0.95;
}
.cd-paid-box {
    display: flex;
    width: min(88vw, 44em);
    flex-direction: column;
    gap: 1.4vh;
    margin-top: 2vh;
    border-radius: 2.6vmin;
    background: #fff;
    padding: 3vh 3vw;
    color: var(--cd-ink);
    font-size: clamp(16px, 2.9vmin, 40px);
    font-weight: 700;
    text-align: left;
}
.cd-paid-change {
    border-top: 2px dashed #cbd5e1;
    padding-top: 1.6vh;
}
.cd-paid-change span:last-child {
    font-size: clamp(28px, 6vmin, 88px);
    font-weight: 900;
    color: #15803d;
}
.cd-paid-store {
    margin-top: 1.6vh;
    font-size: clamp(13px, 2.2vmin, 30px);
    font-weight: 700;
    opacity: 0.85;
}

/* ── Kontrol ── */
.cd-fs {
    position: absolute;
    top: 2vh;
    right: 2vw;
    z-index: 10;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    border: 0;
    border-radius: 999px;
    background: rgba(15, 23, 42, 0.78);
    padding: 10px 18px;
    font-size: 14px;
    font-weight: 700;
    color: #fff;
    cursor: pointer;
    backdrop-filter: blur(6px);
}
.cd-fs-icon {
    width: 16px;
    height: 16px;
}
.cd-offline {
    position: absolute;
    bottom: 1.2vh;
    left: 1.2vw;
    width: 10px;
    height: 10px;
    border-radius: 999px;
    background: #f59e0b;
    opacity: 0.8;
}

/* ── Layar tegak (tablet/HP berdiri): daftar di atas, total di bawah ── */
@media (orientation: portrait) {
    .cd-order {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: minmax(0, 1fr) auto;
    }
    .cd-list-pane {
        padding: 2.4vh 4vw 1vh;
    }
    .cd-sum-pane {
        gap: 1.4vh;
        padding: 2.2vh 4vw 2.6vh;
        border-radius: 4vmin 4vmin 0 0;
    }
    .cd-mini {
        display: none;
    }
    .cd-pay {
        flex: none;
    }
    .cd-qris img {
        max-height: 30vh;
    }
    /* Gaya minimarket berdiri: promo di atas, belanjaan di bawah. */
    .cd-layout-minimarket,
    .cd-layout-minimarket2 {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: 28vh minmax(0, 1fr);
    }
    .cd-promo-two {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        grid-template-rows: none;
    }
    :is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-side {
        box-shadow: 0 -1vmin 3vmin rgba(2, 6, 23, 0.22);
    }
    .cd-total-value {
        font-size: clamp(34px, 11vmin, 124px);
    }
}
</style>
