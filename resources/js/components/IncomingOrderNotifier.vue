<script setup lang="ts">
/**
 * Popup + bunyi saat ada pesanan online baru (scan meja / tautan pesan antar).
 * Dipasang di AdminLayout sehingga ikut tampil di halaman POS layar penuh:
 * kasir tahu ada pesanan tanpa harus keluar dari POS.
 *
 * Jumlah pesanan menunggu datang dari shared props yang dipoll AdminLayout tiap 10 detik.
 * Jumlah yang sudah "dilihat" disimpan per toko di sessionStorage, supaya popup tidak
 * muncul ulang tiap pindah halaman — hanya saat jumlahnya bertambah.
 */
import { router, usePage } from '@inertiajs/vue3';
import { Bell, Bike, Utensils, Volume2, VolumeX, X } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

type Kind = 'table' | 'delivery';

const page = usePage();
const storeId = computed(() => Number((page.props.auth?.user as { store_id?: number | null } | undefined)?.store_id ?? 0));
const counts = computed<Record<Kind, number>>(() => ({
    table: Number((page.props as { pending_table_order_count?: number }).pending_table_order_count ?? 0),
    delivery: Number((page.props as { pending_delivery_order_count?: number }).pending_delivery_order_count ?? 0),
}));

const rows = computed(() =>
    [
        { kind: 'table' as Kind, icon: Utensils, label: 'Pesanan meja', hint: 'menunggu konfirmasi', href: '/table-orders', count: counts.value.table },
        { kind: 'delivery' as Kind, icon: Bike, label: 'Pesanan antar', hint: 'menunggu diterima', href: '/deliveries?status=pending', count: counts.value.delivery },
    ].filter((row) => row.count > 0),
);
const total = computed(() => counts.value.table + counts.value.delivery);

// ── Jumlah yang sudah dilihat kasir (per toko, selama tab terbuka) ──
const seenKey = computed(() => `incoming_orders_seen_${storeId.value}`);
/** `open`: popup sudah muncul tetapi belum ditanggapi — tetap tampil setelah pindah halaman. */
type Seen = Record<Kind, number> & { open: boolean };
const readSeen = (): Seen => {
    try {
        const raw = JSON.parse(sessionStorage.getItem(seenKey.value) ?? '{}') as Partial<Seen>;
        return { table: Number(raw.table ?? 0), delivery: Number(raw.delivery ?? 0), open: Boolean(raw.open) };
    } catch {
        return { table: 0, delivery: 0, open: false };
    }
};
const writeSeen = (seen: Seen) => {
    try {
        sessionStorage.setItem(seenKey.value, JSON.stringify(seen));
    } catch {
        /* penyimpanan diblokir: popup hanya muncul lagi saat halaman dimuat ulang */
    }
};

const visible = ref(false);

// ── Bunyi ding-dong (Web Audio, tanpa file) ──
const SOUND_KEY = 'incoming_order_sound';
const soundEnabled = ref(true);
let audioContext: AudioContext | null = null;
/** Bunyi yang tertahan karena browser belum mengizinkan suara; dimainkan saat layar disentuh. */
let pendingChime = false;
let repeatTimer: ReturnType<typeof setInterval> | null = null;

const tone = (freq: number, start: number, duration: number, volume: number) => {
    const ctx = audioContext;
    if (!ctx) return;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = 'triangle';
    osc.frequency.value = freq;
    gain.gain.setValueAtTime(0.0001, ctx.currentTime + start);
    gain.gain.exponentialRampToValueAtTime(volume, ctx.currentTime + start + 0.02);
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + start + duration);
    osc.connect(gain).connect(ctx.destination);
    osc.start(ctx.currentTime + start);
    osc.stop(ctx.currentTime + start + duration + 0.02);
};

const playChime = () => {
    if (!soundEnabled.value) return;
    try {
        const Ctor = window.AudioContext || (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
        if (!Ctor) return;
        audioContext ??= new Ctor();
        if (audioContext.state !== 'running') {
            pendingChime = true;
            void audioContext.resume().catch(() => {});
            return;
        }
        pendingChime = false;
        tone(1318.5, 0, 0.45, 0.4);
        tone(1046.5, 0.32, 0.55, 0.4);
        tone(1318.5, 0.7, 0.6, 0.35);
        navigator.vibrate?.([200, 100, 200]);
    } catch {
        /* perangkat tanpa audio */
    }
};

/** Sentuhan pertama membuka izin suara browser; bunyi yang tertahan langsung dimainkan. */
const unlockSound = () => {
    if (!pendingChime || !visible.value) return;
    void audioContext
        ?.resume()
        .then(() => playChime())
        .catch(() => {});
};

const stopRepeat = () => {
    if (repeatTimer !== null) {
        clearInterval(repeatTimer);
        repeatTimer = null;
    }
};

/** Bunyi sekali, lalu diulang tiap 20 detik (maks. 2x lagi) selama popup belum ditanggapi. */
const startAlert = () => {
    visible.value = true;
    playChime();
    stopRepeat();
    let left = 2;
    repeatTimer = setInterval(() => {
        if (!visible.value || left <= 0) return stopRepeat();
        left -= 1;
        playChime();
    }, 20000);
};

const acknowledge = () => {
    writeSeen({ ...counts.value, open: false });
    visible.value = false;
    pendingChime = false;
    stopRepeat();
};

const open = (href: string) => {
    acknowledge();
    router.visit(href);
};

const toggleSound = () => {
    soundEnabled.value = !soundEnabled.value;
    try {
        localStorage.setItem(SOUND_KEY, soundEnabled.value ? '1' : '0');
    } catch {
        /* abaikan */
    }
    if (soundEnabled.value) playChime();
};

/** Bandingkan jumlah sekarang dengan yang sudah dilihat; bertambah = pesanan baru. */
const evaluate = () => {
    if (!storeId.value) return;
    const seen = readSeen();
    const now = counts.value;
    const hasNew = now.table > seen.table || now.delivery > seen.delivery;
    if (hasNew) {
        if (!visible.value) startAlert();
        else playChime();
        // Catat sebagai "sudah diberitahukan" agar poll berikutnya tidak membunyikan ulang;
        // popup tetap tampil sampai kasir menanggapinya.
        writeSeen({ ...now, open: true });
        return;
    }
    const stillOpen = seen.open && total.value > 0;
    // Pesanan sudah diproses: turunkan patokan supaya pesanan berikutnya terdeteksi.
    if (now.table < seen.table || now.delivery < seen.delivery || stillOpen !== seen.open) {
        writeSeen({ table: Math.min(seen.table, now.table), delivery: Math.min(seen.delivery, now.delivery), open: stillOpen });
    }
    if (!stillOpen) stopRepeat();
    // Pindah halaman saat popup belum ditanggapi: tampilkan lagi tanpa bunyi.
    visible.value = stillOpen;
};

watch(counts, evaluate, { deep: true });

onMounted(() => {
    try {
        soundEnabled.value = localStorage.getItem(SOUND_KEY) !== '0';
    } catch {
        /* abaikan */
    }
    window.addEventListener('pointerdown', unlockSound, { passive: true });
    evaluate();
});

onUnmounted(() => {
    window.removeEventListener('pointerdown', unlockSound);
    stopRepeat();
    void audioContext?.close().catch(() => {});
    audioContext = null;
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-300 ease-out"
            enter-from-class="-translate-y-4 opacity-0"
            leave-active-class="transition duration-200 ease-in"
            leave-to-class="-translate-y-4 opacity-0"
        >
            <div
                v-if="visible && total > 0"
                class="fixed inset-x-3 top-3 z-[70] mx-auto max-w-sm rounded-2xl border border-orange-200 bg-white p-3 shadow-2xl shadow-orange-900/10 sm:inset-x-auto sm:right-4 sm:top-4 sm:mx-0 sm:w-[22rem]"
                role="alertdialog"
                aria-live="assertive"
                aria-label="Pesanan baru masuk"
            >
                <div class="flex items-center gap-3">
                    <span class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-orange-500 text-white">
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-xl bg-orange-400 opacity-40" />
                        <Bell class="relative h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-black text-slate-900">Pesanan baru masuk</p>
                        <p class="text-xs text-slate-500">{{ total }} pesanan menunggu ditanggapi</p>
                    </div>
                    <button
                        type="button"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                        :title="soundEnabled ? 'Matikan bunyi pesanan masuk' : 'Nyalakan bunyi pesanan masuk'"
                        @click="toggleSound"
                    >
                        <component :is="soundEnabled ? Volume2 : VolumeX" class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                        title="Tutup"
                        @click="acknowledge"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </div>
                <div class="mt-3 space-y-2">
                    <div
                        v-for="row in rows"
                        :key="row.kind"
                        class="flex items-center gap-3 rounded-xl border border-slate-100 bg-slate-50 px-3 py-2"
                    >
                        <component :is="row.icon" class="h-4 w-4 shrink-0 text-orange-600" />
                        <div class="min-w-0 flex-1 leading-tight">
                            <p class="truncate text-sm font-bold text-slate-800">{{ row.label }}</p>
                            <p class="truncate text-xs text-slate-500">{{ row.count }} {{ row.hint }}</p>
                        </div>
                        <button
                            type="button"
                            class="shrink-0 rounded-lg bg-orange-500 px-3 py-1.5 text-xs font-bold text-white hover:bg-orange-600"
                            @click="open(row.href)"
                        >
                            Lihat
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
