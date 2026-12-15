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
 * Tampilannya mengikuti pedoman UI aplikasi dan gaya POS (kartu putih di latar terang,
 * warna utama aplikasi, label kecil huruf besar) supaya terasa satu produk dengan kasir.
 *
 * Sumber data: BroadcastChannel (POS di browser yang sama, instan) dan pengambilan
 * berkala ke server (POS di perangkat lain). Yang lebih baru yang dipakai.
 */
import type { CustomerDisplayState } from '@/composables/useCustomerDisplay';
import { emptyDisplayState } from '@/composables/useCustomerDisplay';
import { Head } from '@inertiajs/vue3';
import { Check, Maximize, MonitorOff, ShoppingCart } from 'lucide-vue-next';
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
        <span class="cd-chip cd-chip-xl cd-chip-muted"><MonitorOff /></span>
        <p class="cd-gone-title">Layar pelanggan belum aktif</p>
        <p class="cd-gone-text">Nyalakan Layar Pelanggan di Pengaturan → Fitur pada aplikasi kasir, lalu buka ulang tautannya.</p>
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
            <section v-if="view === 'idle'" key="idle" class="cd-idle" :class="{ 'cd-idle-plain': !banners.length }">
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
                </template>
                <div v-else class="cd-hero">
                    <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-hero-logo" />
                    <p class="cd-label cd-hero-welcome">{{ config.welcome }}</p>
                    <p class="cd-hero-store">{{ config.store_name }}</p>
                    <p v-if="config.tagline" class="cd-hero-tagline">{{ config.tagline }}</p>
                </div>

                <footer class="cd-idle-bar">
                    <div v-if="banners.length" class="cd-glass cd-brand">
                        <img v-if="config.logo_url" :src="config.logo_url" alt="" class="cd-brand-logo" />
                        <div class="cd-brand-text">
                            <p class="cd-brand-welcome">{{ config.welcome }}</p>
                            <p class="cd-brand-store">{{ config.tagline || config.store_name }}</p>
                        </div>
                    </div>
                    <div v-if="banners.length > 1" class="cd-glass cd-dots">
                        <span v-for="(url, i) in banners" :key="url" class="cd-dot" :class="{ 'cd-dot-on': i === bannerIndex }" />
                    </div>
                    <div class="cd-glass cd-clock">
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
                <div v-if="promoPane" class="cd-promo" :class="{ 'cd-promo-split': twoUp && !showQris }" data-testid="cd-promo">
                    <div v-if="showQris" class="cd-promo-qris">
                        <p class="cd-label">Bayar dengan QRIS</p>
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
                        <p class="cd-label cd-hero-welcome">{{ config.welcome }}</p>
                        <p class="cd-promo-brand-store">{{ config.store_name }}</p>
                        <p v-if="config.tagline" class="cd-hero-tagline">{{ config.tagline }}</p>
                    </div>
                </div>

                <div class="cd-side">
                    <!-- Kartu belanjaan: susunannya meniru kartu Keranjang di POS -->
                    <div class="cd-list-pane">
                        <header class="cd-list-head">
                            <div class="cd-head-text">
                                <p class="cd-label">{{ config.store_name }}</p>
                                <p class="cd-head-sub">{{ state.customer ? `Pesanan ${state.customer}` : 'Pesanan Anda' }}</p>
                                <p class="cd-head-count">{{ qty(itemCount) }} item</p>
                            </div>
                            <span class="cd-chip"><ShoppingCart /></span>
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
                        <div class="cd-sum-card">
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
                                    <span class="cd-badge"
                                        >Bayar dengan <strong>{{ state.payment.label }}</strong></span
                                    >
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
                                    <p class="cd-change">
                                        <span>Kembalian</span><span data-testid="cd-change">{{ money(state.payment.change) }}</span>
                                    </p>
                                </template>
                            </div>
                        </div>

                        <!-- Banner kecil saat belanja berlangsung (tata letak klasik) -->
                        <div v-if="view !== 'payment' && layout === 'klasik' && banners.length" class="cd-mini">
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
                <div class="cd-paid-card">
                    <span class="cd-paid-icon"><Check /></span>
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
                            <p class="cd-change">
                                <span>Kembalian</span><span>{{ money(state.payment.change) }}</span>
                            </p>
                        </template>
                        <p v-else-if="state.payment.label" class="cd-paid-row">
                            <span>Metode</span><span>{{ state.payment.label }}</span>
                        </p>
                    </div>
                    <p class="cd-label cd-paid-store">{{ config.store_name }}</p>
                </div>
            </section>
        </Transition>

        <!-- Kontrol kecil: muncul saat layar disentuh / mouse digerakkan -->
        <button
            v-show="controlsVisible && !isFullscreen"
            type="button"
            class="cd-glass cd-fs"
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
/*
 * Mengikuti pedoman UI aplikasi (Guideline UI.md) dan tampilan POS:
 * latar terang, kartu putih bersudut besar dengan garis tipis + bayangan lembut,
 * warna utama aplikasi sebagai aksen, label kecil huruf besar berjarak lebar, dan efek kaca.
 * Ukuran memakai satuan layar (vmin) supaya proporsinya sama di tablet 8" maupun TV 32".
 */
.cd {
    --cd-accent: #7943e5; /* = --primary aplikasi; bisa diganti toko */
    --cd-accent-deep: color-mix(in srgb, var(--cd-accent) 80%, #000);
    --cd-accent-soft: color-mix(in srgb, var(--cd-accent) 10%, #fff);
    --cd-surface: #f8fafc;
    --cd-card: #fff;
    --cd-border: #e2e8f0;
    --cd-line: #f1f5f9;
    --cd-ink: #0f172a;
    --cd-muted: #64748b;
    --cd-faint: #94a3b8;
    --cd-ok: #047857;
    --cd-ok-soft: #ecfdf5;
    --cd-ok-line: #a7f3d0;
    --cd-gap: clamp(10px, 2vmin, 28px);
    --cd-radius: clamp(18px, 3.4vmin, 44px);
    --cd-radius-sm: clamp(12px, 1.9vmin, 26px);
    --cd-shadow: 0 4px 6px -1px rgb(15 23 42 / 0.06), 0 14px 34px -14px rgb(15 23 42 / 0.14);
    position: fixed;
    inset: 0;
    overflow: hidden;
    background: var(--cd-surface);
    color: var(--cd-ink);
    font-family: inherit;
    user-select: none;
    -webkit-user-select: none;
}
.cd-hide-cursor {
    cursor: none;
}

/* ── Komponen dasar ── */
/* Label metadata: huruf besar, tebal, berjarak lebar (pedoman UI §3). */
.cd-label {
    font-size: clamp(10px, 1.5vmin, 18px);
    font-weight: 800;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    color: var(--cd-faint);
}
/* Ikon dalam kotak lembut, seperti ikon keranjang di POS. */
.cd-chip {
    display: inline-flex;
    width: clamp(36px, 6.2vmin, 76px);
    height: clamp(36px, 6.2vmin, 76px);
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    border-radius: var(--cd-radius-sm);
    background: var(--cd-accent-soft);
    color: var(--cd-accent);
}
.cd-chip :deep(svg) {
    width: 50%;
    height: 50%;
}
.cd-chip-xl {
    width: clamp(64px, 12vmin, 140px);
    height: clamp(64px, 12vmin, 140px);
    border-radius: var(--cd-radius);
}
.cd-chip-muted {
    background: #f1f5f9;
    color: var(--cd-faint);
}
.cd-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.35em;
    border-radius: 999px;
    background: var(--cd-accent-soft);
    padding: 0.45em 1.1em;
    font-size: clamp(13px, 2.1vmin, 28px);
    font-weight: 500;
    color: var(--cd-accent-deep);
}
.cd-badge strong {
    font-weight: 800;
}
/* Efek kaca (pedoman UI §5) untuk elemen di atas gambar. */
.cd-glass {
    border: 1px solid rgb(255 255 255 / 0.45);
    border-radius: var(--cd-radius-sm);
    background: rgb(255 255 255 / 0.78);
    box-shadow: var(--cd-shadow);
    color: var(--cd-ink);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
/* Blok kembalian: hijau lembut, sama dengan warna "berhasil" di aplikasi. */
.cd-change {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 2vmin;
    border: 1px solid var(--cd-ok-line);
    border-radius: var(--cd-radius-sm);
    background: var(--cd-ok-soft);
    padding: 1.8vmin 2.4vmin;
    font-size: clamp(15px, 2.6vmin, 34px);
    font-weight: 700;
    color: #065f46;
    font-variant-numeric: tabular-nums;
}
.cd-change span:last-child {
    font-size: clamp(26px, 5.4vmin, 80px);
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: -0.02em;
    color: var(--cd-ok);
    white-space: nowrap;
}

/* ── Tautan tidak berlaku ── */
.cd-center {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.6vmin;
    padding: 6vmin;
    text-align: center;
}
.cd-gone-title {
    margin-top: 1vmin;
    font-size: clamp(20px, 3.4vmin, 44px);
    font-weight: 800;
    letter-spacing: -0.02em;
}
.cd-gone-text {
    max-width: 34em;
    font-size: clamp(14px, 2vmin, 24px);
    color: var(--cd-muted);
}

/* ── Transisi antar-tampilan ── */
.cd-fade-enter-active,
.cd-fade-leave-active {
    transition: opacity 0.45s ease-in-out;
}
.cd-fade-enter-from,
.cd-fade-leave-to {
    opacity: 0;
}

/* ── Slide banner (dipakai layar penuh, panel promo, dan banner kecil) ── */
.cd-slide {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    opacity: 0;
    transition: opacity 1s ease-in-out;
}
.cd-slide-on {
    opacity: 1;
}
.cd-slide-blur {
    filter: blur(28px) brightness(0.6);
    transform: scale(1.18);
}
.cd-slide-fit {
    object-fit: contain;
}

/* ── IDLE ── */
.cd-idle {
    position: absolute;
    inset: 0;
    background: #0b1020;
}
/* Tanpa banner: halaman sambutan terang dengan pendar warna utama. */
.cd-idle-plain,
.cd-promo-brand {
    background:
        radial-gradient(circle at 14% 16%, color-mix(in srgb, var(--cd-accent) 20%, transparent) 0%, transparent 46%),
        radial-gradient(circle at 88% 86%, color-mix(in srgb, var(--cd-accent) 14%, transparent) 0%, transparent 52%), var(--cd-surface);
}
.cd-hero,
.cd-promo-brand {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.6vmin;
    padding: 6vmin 6vmin 16vmin;
    text-align: center;
}
.cd-promo-brand {
    padding-bottom: 6vmin;
}
.cd-hero-logo {
    width: clamp(88px, 17vmin, 240px);
    height: clamp(88px, 17vmin, 240px);
    margin-bottom: 1.6vmin;
    border: 1px solid var(--cd-border);
    border-radius: var(--cd-radius);
    background: var(--cd-card);
    box-shadow: var(--cd-shadow);
    object-fit: contain;
    padding: 1.6vmin;
}
.cd-hero-welcome {
    font-size: clamp(12px, 2.2vmin, 28px);
    color: var(--cd-accent);
}
.cd-hero-store,
.cd-promo-brand-store {
    font-size: clamp(34px, 8.4vmin, 128px);
    font-weight: 800;
    line-height: 1.05;
    letter-spacing: -0.03em;
}
.cd-promo-brand-store {
    font-size: clamp(28px, 6.4vmin, 96px);
}
.cd-hero-tagline {
    font-size: clamp(16px, 2.8vmin, 38px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-idle-bar {
    position: absolute;
    inset: auto 0 0 0;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: var(--cd-gap);
    padding: var(--cd-gap);
}
.cd-idle-plain .cd-idle-bar {
    justify-content: flex-end;
}
.cd-brand {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 1.6vmin;
    padding: 1.4vmin 2.6vmin 1.4vmin 1.4vmin;
}
.cd-brand-logo {
    width: clamp(40px, 7vmin, 92px);
    height: clamp(40px, 7vmin, 92px);
    flex-shrink: 0;
    border: 1px solid var(--cd-border);
    border-radius: calc(var(--cd-radius-sm) * 0.8);
    background: var(--cd-card);
    object-fit: contain;
    padding: 0.6vmin;
}
.cd-brand-text {
    min-width: 0;
}
.cd-brand-welcome {
    overflow: hidden;
    font-size: clamp(16px, 3.2vmin, 44px);
    font-weight: 800;
    line-height: 1.15;
    letter-spacing: -0.02em;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-brand-store {
    overflow: hidden;
    font-size: clamp(12px, 1.9vmin, 24px);
    font-weight: 500;
    color: var(--cd-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-dots {
    display: flex;
    flex-shrink: 0;
    align-items: center;
    gap: 0.9vmin;
    border-radius: 999px;
    padding: 1.2vmin 1.6vmin;
}
.cd-dot {
    width: 1.1vmin;
    height: 1.1vmin;
    min-width: 7px;
    min-height: 7px;
    border-radius: 999px;
    background: #cbd5e1;
    transition: all 0.3s ease-in-out;
}
.cd-dot-on {
    width: 3.4vmin;
    background: var(--cd-accent);
}
.cd-clock {
    flex-shrink: 0;
    padding: 1.2vmin 2.4vmin;
    text-align: right;
}
.cd-clock-time {
    font-size: clamp(20px, 4.2vmin, 58px);
    font-weight: 800;
    line-height: 1.05;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
}
.cd-clock-date {
    font-size: clamp(11px, 1.7vmin, 22px);
    font-weight: 500;
    color: var(--cd-muted);
}

/* ── CART / PAYMENT ── */
.cd-order {
    position: absolute;
    inset: 0;
    display: grid;
    grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr);
    gap: var(--cd-gap);
    padding: var(--cd-gap);
    background: var(--cd-surface);
}
/* Klasik/fokus: kartu belanjaan dan kolom total langsung menjadi dua kolom kisi. */
.cd-side {
    display: contents;
}
.cd-list-pane,
.cd-sum-card,
.cd-mini,
.cd-paid-card {
    border: 1px solid var(--cd-border);
    border-radius: var(--cd-radius);
    background: var(--cd-card);
    box-shadow: var(--cd-shadow);
}
.cd-list-pane {
    display: flex;
    min-width: 0;
    min-height: 0;
    flex-direction: column;
    overflow: hidden;
}
.cd-list-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 2vmin;
    border-bottom: 1px solid var(--cd-line);
    padding: 2.6vmin 3vmin 2.2vmin;
}
.cd-head-text {
    min-width: 0;
}
.cd-head-text .cd-label {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-head-sub {
    overflow: hidden;
    font-size: clamp(20px, 3.6vmin, 48px);
    font-weight: 800;
    line-height: 1.2;
    letter-spacing: -0.02em;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cd-head-count {
    font-size: clamp(12px, 1.9vmin, 24px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-list {
    min-height: 0;
    flex: 1;
    overflow-y: auto;
    margin: 0;
    padding: 1vmin 1.6vmin 2vmin;
    list-style: none;
    scrollbar-width: none;
}
.cd-list::-webkit-scrollbar {
    display: none;
}
.cd-row {
    display: flex;
    align-items: flex-start;
    gap: 2vmin;
    border-radius: var(--cd-radius-sm);
    padding: 1.6vmin 1.4vmin;
    transition: background-color 0.9s ease-in-out;
}
.cd-row + .cd-row {
    box-shadow: 0 -1px 0 var(--cd-line);
}
.cd-row-flash {
    background: var(--cd-accent-soft);
    transition-duration: 0.15s;
}
.cd-row-qty {
    flex-shrink: 0;
    min-width: 2.7em;
    border-radius: calc(var(--cd-radius-sm) * 0.8);
    background: var(--cd-accent-soft);
    padding: 0.3em 0.5em;
    text-align: center;
    font-size: clamp(15px, 2.6vmin, 34px);
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    color: var(--cd-accent);
}
.cd-row-qty small {
    margin-left: 0.15em;
    font-size: 0.6em;
    font-weight: 700;
    opacity: 0.7;
}
.cd-row-main {
    display: flex;
    min-width: 0;
    flex: 1;
    flex-direction: column;
    gap: 0.4vmin;
}
.cd-row-name {
    font-size: clamp(16px, 2.8vmin, 38px);
    font-weight: 700;
    line-height: 1.25;
    overflow-wrap: anywhere;
}
.cd-row-detail {
    font-size: clamp(12px, 1.9vmin, 24px);
    font-weight: 500;
    color: var(--cd-muted);
    overflow-wrap: anywhere;
}
.cd-row-save {
    align-self: flex-start;
    border-radius: 999px;
    background: #d1fae5;
    padding: 0.2em 0.9em;
    font-size: clamp(11px, 1.6vmin, 20px);
    font-weight: 700;
    color: #065f46;
}
.cd-row-total {
    flex-shrink: 0;
    font-size: clamp(16px, 2.8vmin, 38px);
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.cd-row-enter-active {
    transition:
        opacity 0.3s ease-in-out,
        transform 0.3s ease-in-out;
}
.cd-row-enter-from {
    opacity: 0;
    transform: translateY(1.6vmin);
}

.cd-sum-pane {
    display: flex;
    min-width: 0;
    min-height: 0;
    flex-direction: column;
    gap: var(--cd-gap);
}
.cd-sum-card {
    display: flex;
    min-height: 0;
    flex-direction: column;
    gap: 2.2vmin;
    padding: 3vmin;
}
/* Sendirian di kolomnya (tanpa banner kecil): kartu total mengisi tinggi layar. */
.cd-sum-card:only-child {
    flex: 1;
    justify-content: center;
}
.cd-breakdown {
    display: flex;
    flex-direction: column;
    gap: 1.2vmin;
}
.cd-break-row,
.cd-pay-row,
.cd-paid-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 2vmin;
    font-variant-numeric: tabular-nums;
}
.cd-break-row {
    font-size: clamp(14px, 2.3vmin, 30px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-break-row span:last-child {
    font-weight: 700;
    color: var(--cd-ink);
}
.cd-break-minus span:last-child {
    color: var(--cd-ok);
}
/* Total: blok warna utama dengan bayangan berpendar (pedoman UI §4). */
.cd-total {
    border-radius: var(--cd-radius-sm);
    background: var(--cd-accent);
    box-shadow: 0 1.4vmin 3.2vmin -1.4vmin color-mix(in srgb, var(--cd-accent) 70%, transparent);
    padding: 2.2vmin 2.8vmin 2.4vmin;
    color: #fff;
}
.cd-total-label {
    font-size: clamp(10px, 1.6vmin, 20px);
    font-weight: 800;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    opacity: 0.82;
}
.cd-total-value {
    font-size: clamp(34px, 8vmin, 120px);
    font-weight: 800;
    line-height: 1.08;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    transform-origin: left center;
}
.cd-bump {
    animation: cd-bump 0.4s ease-in-out;
}
@keyframes cd-bump {
    0% {
        transform: scale(1);
    }
    40% {
        transform: scale(1.05);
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
    gap: 1.8vmin;
}
.cd-pay-row {
    font-size: clamp(15px, 2.6vmin, 34px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-pay-row span:last-child {
    font-weight: 800;
    color: var(--cd-ink);
}
.cd-pay .cd-change {
    margin-top: auto;
}
.cd-pay-hint {
    border-radius: var(--cd-radius-sm);
    background: var(--cd-accent-soft);
    padding: 1.4vmin 1.8vmin;
    font-size: clamp(13px, 2.2vmin, 28px);
    font-weight: 700;
    color: var(--cd-accent-deep);
}
.cd-qris {
    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.4vmin;
    border: 1px dashed var(--cd-border);
    border-radius: var(--cd-radius-sm);
    padding: 2vmin;
    font-size: clamp(13px, 2.1vmin, 28px);
    font-weight: 600;
    color: var(--cd-muted);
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
    background: #0b1020;
}

/* ── Gaya minimarket: promo di kiri, kartu belanjaan + total di kanan ── */
.cd-layout-minimarket,
.cd-layout-minimarket2 {
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
}
.cd-promo {
    position: relative;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    border-radius: var(--cd-radius);
    background: #0b1020;
    box-shadow: var(--cd-shadow);
}
/* Dua gambar: tiap gambar menjadi kartu sendiri. */
.cd-promo-split {
    overflow: visible;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
}
.cd-promo-two {
    position: absolute;
    inset: 0;
    display: grid;
    grid-template-rows: minmax(0, 1fr) minmax(0, 1fr);
    gap: var(--cd-gap);
}
.cd-promo-tile {
    position: relative;
    overflow: hidden;
    border-radius: var(--cd-radius);
    background: #0b1020;
    box-shadow: var(--cd-shadow);
}
.cd-promo-brand {
    border: 1px solid var(--cd-border);
    border-radius: var(--cd-radius);
}
.cd-promo-qris {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.8vmin;
    border: 1px solid var(--cd-border);
    border-radius: var(--cd-radius);
    background: var(--cd-card);
    padding: 4vmin;
    text-align: center;
}
.cd-promo-qris img {
    min-height: 0;
    max-width: 78%;
    flex: 0 1 62%;
    object-fit: contain;
}
.cd-promo-qris-title {
    font-size: clamp(15px, 2.6vmin, 36px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-promo-qris-amount {
    font-size: clamp(28px, 6.4vmin, 96px);
    font-weight: 800;
    line-height: 1;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
    color: var(--cd-accent);
}
/* Kolom kanan menjadi satu kartu (seperti kartu Keranjang POS): daftar di atas, total di bawah. */
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-side {
    display: flex;
    min-width: 0;
    min-height: 0;
    flex-direction: column;
    overflow: hidden;
    border: 1px solid var(--cd-border);
    border-radius: var(--cd-radius);
    background: var(--cd-card);
    box-shadow: var(--cd-shadow);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) :is(.cd-list-pane, .cd-sum-card) {
    border: 0;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-list-pane {
    flex: 1;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-sum-pane {
    flex: none;
    gap: 0;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-sum-card {
    gap: 1.6vmin;
    border-top: 1px solid var(--cd-border);
    background: var(--cd-surface);
    padding: 2.2vmin 2.4vmin 2.4vmin;
}
/* Kolom kanan lebih sempit: huruf sedikit dikecilkan supaya nama barang tidak cepat terpotong. */
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-list-head {
    padding: 2.2vmin 2.4vmin 1.8vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-head-sub {
    font-size: clamp(18px, 3vmin, 40px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-chip {
    width: clamp(34px, 5.4vmin, 64px);
    height: clamp(34px, 5.4vmin, 64px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-list {
    padding: 0.8vmin 1.2vmin 1.6vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row {
    gap: 1.6vmin;
    padding: 1.4vmin 1.2vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row-qty {
    font-size: clamp(14px, 2.2vmin, 28px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) :is(.cd-row-name, .cd-row-total) {
    font-size: clamp(15px, 2.4vmin, 32px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-row-detail {
    font-size: clamp(11px, 1.7vmin, 22px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-breakdown {
    gap: 0.8vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-break-row {
    font-size: clamp(13px, 2vmin, 26px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-total {
    padding: 1.8vmin 2.2vmin 2vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-total-value {
    font-size: clamp(30px, 6.4vmin, 96px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay {
    flex: none;
    gap: 1.4vmin;
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-badge,
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay-row {
    font-size: clamp(13px, 2.1vmin, 28px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay .cd-change {
    margin-top: 0;
    padding: 1.4vmin 2vmin;
    font-size: clamp(14px, 2.2vmin, 30px);
}
:is(.cd-layout-minimarket, .cd-layout-minimarket2) .cd-pay .cd-change span:last-child {
    font-size: clamp(22px, 4.4vmin, 66px);
}

/* ── PAID ── */
.cd-paid {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--cd-gap);
    background:
        radial-gradient(circle at 16% 14%, rgb(16 185 129 / 0.2) 0%, transparent 46%),
        radial-gradient(circle at 86% 88%, color-mix(in srgb, var(--cd-accent) 16%, transparent) 0%, transparent 52%), var(--cd-surface);
}
.cd-paid-card {
    display: flex;
    width: min(100%, 112vmin);
    max-height: 100%;
    flex-direction: column;
    align-items: center;
    gap: 1.6vmin;
    padding: 5vmin 5vmin 4vmin;
    text-align: center;
}
.cd-paid-icon {
    display: inline-flex;
    width: clamp(60px, 12vmin, 168px);
    height: clamp(60px, 12vmin, 168px);
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    margin-bottom: 1.4vmin;
    border-radius: 999px;
    background: #10b981;
    box-shadow: 0 0 0 1.6vmin #d1fae5;
    color: #fff;
    animation: cd-pop 0.5s cubic-bezier(0.2, 1.4, 0.4, 1);
}
.cd-paid-icon :deep(svg) {
    width: 56%;
    height: 56%;
    stroke-width: 3;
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
    font-size: clamp(24px, 5.6vmin, 84px);
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: -0.03em;
}
.cd-paid-thanks {
    font-size: clamp(15px, 2.8vmin, 38px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-paid-box {
    display: flex;
    width: 100%;
    flex-direction: column;
    gap: 1.6vmin;
    margin-top: 2vmin;
    border-top: 1px solid var(--cd-line);
    padding-top: 2.6vmin;
    text-align: left;
}
.cd-paid-row {
    font-size: clamp(15px, 2.6vmin, 36px);
    font-weight: 500;
    color: var(--cd-muted);
}
.cd-paid-row span:last-child {
    font-weight: 800;
    color: var(--cd-ink);
}
.cd-paid-store {
    margin-top: 1.4vmin;
}

/* ── Kontrol ── */
.cd-fs {
    position: absolute;
    top: var(--cd-gap);
    right: var(--cd-gap);
    z-index: 10;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    border-radius: 999px;
    padding: 10px 18px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition: transform 0.3s ease-in-out;
}
.cd-fs:hover {
    transform: scale(1.02);
}
.cd-fs:active {
    transform: scale(0.98);
}
.cd-fs-icon {
    width: 16px;
    height: 16px;
    color: var(--cd-accent);
}
.cd-offline {
    position: absolute;
    bottom: 1.2vmin;
    left: 1.2vmin;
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
    .cd-sum-pane .cd-mini {
        display: none;
    }
    .cd-sum-card:only-child,
    .cd-sum-card {
        flex: none;
    }
    .cd-pay {
        flex: none;
    }
    .cd-pay .cd-change {
        margin-top: 0;
    }
    .cd-qris img {
        max-height: 30vh;
    }
    .cd-total-value {
        font-size: clamp(34px, 11vmin, 124px);
    }
    /* Gaya minimarket berdiri: promo di atas, kartu belanjaan di bawah. */
    .cd-layout-minimarket,
    .cd-layout-minimarket2 {
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: 26vh minmax(0, 1fr);
    }
    .cd-promo-two {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        grid-template-rows: none;
    }
    .cd-idle-bar {
        flex-wrap: wrap;
    }
}
</style>
