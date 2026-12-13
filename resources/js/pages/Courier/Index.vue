<script setup lang="ts">
/**
 * Tugas Antar — halaman kurir (mobile-first, gaya aplikasi pengemudi).
 * Kurir melihat tujuan pengantarannya, membuka rute di Google Maps, menekan
 * "Mulai antar" lalu "Sampai" dengan foto bukti paket diterima.
 */
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Banknote,
    Bike,
    Camera,
    Check,
    CheckCircle2,
    ChevronDown,
    ClipboardList,
    Hand,
    ImageIcon,
    LogOut,
    MapPin,
    MessageCircle,
    Navigation,
    Package,
    Phone,
    RefreshCw,
    Route,
    Smartphone,
    X,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

type Status = 'preparing' | 'on_the_way' | 'delivered';

interface Task {
    id: number;
    status: Status;
    status_label: string;
    recipient_name: string | null;
    phone: string | null;
    whatsapp: string | null;
    address: string;
    /** Titik peta dari pembeli (pesan antar), bila dipilih. */
    latitude: number | null;
    longitude: number | null;
    notes: string | null;
    number: string | null;
    total: number;
    /** Belum lunas: kurir menagih saat sampai. */
    collect: boolean;
    items: { name: string; quantity: number; note: string | null }[];
    created_at: string | null;
    dispatched_at: string | null;
    delivered_at: string | null;
    proof_url: string | null;
    /** Sudah lunas (dibayar di kasir, atau tunai sudah diterima kurir). */
    paid: boolean;
    cod_status: 'cash_held' | 'transfer_claimed' | 'settled' | null;
    cod_method: 'cash' | 'transfer' | null;
    cod_amount: number | null;
}

const props = defineProps<{
    storeName: string;
    courierName: string;
    enabled: boolean;
    mine: Task[];
    open: Task[];
    done: Task[];
    /** Uang tunai COD yang masih dipegang kurir ini (belum disetor ke kasir). */
    cashHeld: { orders: number; total: number };
}>();

type Tab = 'mine' | 'open' | 'done';
const tab = ref<Tab>(props.mine.length === 0 && props.open.length > 0 ? 'open' : 'mine');
const list = computed<Task[]>(() => props[tab.value]);

const fmt = (n: number) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(n);
const qty = (n: number) => Number(n).toLocaleString('id-ID');
const clock = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '');
const firstName = computed(() => props.courierName.trim().split(/\s+/)[0] ?? props.courierName);

/** Tujuan untuk Google Maps: titik peta dari pembeli bila ada (tepat), selain itu teks alamat. */
const mapsTarget = (t: Task) => (t.latitude !== null && t.longitude !== null ? `${t.latitude},${t.longitude}` : t.address);
/** Buka navigasi Google Maps ke satu alamat. */
const mapsUrl = (t: Task) => `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(mapsTarget(t))}&travelmode=driving`;
/** Rute beruntun ke semua tujuan aktif (maksimal 10 titik, batas tautan Google Maps). */
const routeUrl = computed(() => {
    const stops = props.mine.slice(0, 10).map(mapsTarget);
    if (stops.length < 2) return null;
    const destination = encodeURIComponent(stops[stops.length - 1]);
    const waypoints = stops.slice(0, -1).map(encodeURIComponent).join('%7C');
    return `https://www.google.com/maps/dir/?api=1&destination=${destination}&waypoints=${waypoints}&travelmode=driving`;
});
const waUrl = (t: Task) =>
    `https://wa.me/${t.whatsapp}?text=${encodeURIComponent(`Halo ${t.recipient_name ?? ''}, saya kurir ${props.storeName}. Pesanan Anda${t.number ? ` (${t.number})` : ''} sedang saya antar.`)}`;

const expanded = ref<Set<number>>(new Set());
function toggleItems(id: number) {
    const next = new Set(expanded.value);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    expanded.value = next;
}

// ── Aksi ───────────────────────────────────────────────────────────────
const busyId = ref<number | null>(null);
function act(task: Task, action: 'ambil' | 'berangkat') {
    busyId.value = task.id;
    router.post(
        `/kurir/${task.id}/${action}`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                if (action === 'ambil') tab.value = 'mine';
            },
            onFinish: () => (busyId.value = null),
        },
    );
}

// ── Sampai + foto bukti ────────────────────────────────────────────────
/** Foto bukti terima yang sedang dilihat (popup), atau null. */
const viewProof = ref<Task | null>(null);

const proofTask = ref<Task | null>(null);
const proofPreview = ref<string | null>(null);
const preparing = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);
const proofForm = useForm<{ photo: File | null; cod_method: 'cash' | 'transfer' | null }>({ photo: null, cod_method: null });

function openProof(task: Task) {
    proofForm.reset();
    proofForm.clearErrors();
    clearPreview();
    proofTask.value = task;
}
function closeProof() {
    if (proofForm.processing) return;
    proofTask.value = null;
    clearPreview();
}
function clearPreview() {
    if (proofPreview.value) URL.revokeObjectURL(proofPreview.value);
    proofPreview.value = null;
}

/** Perkecil foto kamera (sering 3–8 MB) agar cepat terunggah di jaringan seluler. */
async function shrink(file: File, maxSide = 1600, quality = 0.8): Promise<File> {
    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d')?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close?.();
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
        if (!blob || blob.size >= file.size) return file;
        return new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
    } catch {
        // Browser tidak bisa memproses fotonya: kirim apa adanya.
        return file;
    }
}

async function onPhotoPicked(event: Event) {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) return;
    proofForm.clearErrors();
    preparing.value = true;
    const small = await shrink(file);
    preparing.value = false;
    proofForm.photo = small;
    clearPreview();
    proofPreview.value = URL.createObjectURL(small);
}

function submitProof() {
    if (!proofTask.value || !proofForm.photo) return;
    proofForm.post(`/kurir/${proofTask.value.id}/sampai`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            proofTask.value = null;
            clearPreview();
            proofForm.reset();
        },
    });
}

// ── Penyegaran (notifikasi sukses/galat ditampilkan global oleh app.ts) ──

const refreshing = ref(false);
function refresh() {
    if (refreshing.value || proofTask.value) return;
    refreshing.value = true;
    router.reload({ only: ['mine', 'open', 'done', 'cashHeld'], onFinish: () => (refreshing.value = false) });
}
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    // Tugas baru dari kasir muncul sendiri tanpa perlu memuat ulang halaman.
    timer = setInterval(() => document.visibilityState === 'visible' && refresh(), 30000);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    clearPreview();
});

const tabs: { key: Tab; label: string; icon: typeof Bike }[] = [
    { key: 'mine', label: 'Tugas saya', icon: Bike },
    { key: 'open', label: 'Tersedia', icon: Hand },
    { key: 'done', label: 'Selesai', icon: CheckCircle2 },
];
const emptyText: Record<Tab, { title: string; text: string }> = {
    mine: { title: 'Belum ada tugas antar', text: 'Tugas dari kasir akan muncul di sini. Cek juga tab Tersedia.' },
    open: { title: 'Tidak ada pengantaran tersedia', text: 'Pengantaran yang belum punya kurir akan muncul di sini.' },
    done: { title: 'Belum ada yang selesai hari ini', text: 'Pengantaran yang sudah sampai hari ini tercatat di sini.' },
};
</script>

<template>
    <Head title="Tugas Antar" />

    <div class="min-h-screen bg-slate-100 pb-24 text-slate-900" data-testid="courier-page">
        <!-- Kepala: latar lavender + maskot, sama dengan kartu sambutan di dashboard -->
        <header class="relative overflow-hidden bg-[#d4ceff] px-4 pt-3 pb-8 sm:pt-4 sm:pb-14">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <img
                    width="195"
                    height="337"
                    src="/sastik-assets/img/shape/das_shape03.png"
                    alt=""
                    decoding="async"
                    class="absolute top-0 left-0 h-full w-auto"
                />
                <img
                    width="195"
                    height="337"
                    src="/sastik-assets/img/shape/das_shape04.png"
                    alt=""
                    decoding="async"
                    class="absolute top-0 right-0 h-full w-auto"
                />
                <img
                    width="1328"
                    height="388"
                    src="/sastik-assets/img/shape/circle-blur.webp"
                    alt=""
                    decoding="async"
                    class="absolute bottom-0 left-1/2 h-auto w-full -translate-x-1/2"
                />
            </div>
            <div class="relative z-10 mx-auto flex max-w-xl items-end justify-between gap-2">
                <!-- Kiri: tombol muat ulang & keluar, lalu sapaan -->
                <div class="min-w-0 flex-1 pb-2 sm:pb-3">
                    <div class="mb-2 flex gap-2">
                        <button
                            type="button"
                            class="flex h-9 w-9 items-center justify-center rounded-full border border-violet-300 bg-white/70 text-violet-800 active:bg-white sm:h-10 sm:w-10"
                            aria-label="Muat ulang"
                            @click="refresh"
                        >
                            <RefreshCw class="h-[18px] w-[18px] sm:h-5 sm:w-5" :class="{ 'animate-spin': refreshing }" />
                        </button>
                        <Link
                            href="/logout"
                            method="post"
                            as="button"
                            class="flex h-9 w-9 items-center justify-center rounded-full border border-violet-300 bg-white/70 text-violet-800 active:bg-white sm:h-10 sm:w-10"
                            aria-label="Keluar"
                        >
                            <LogOut class="h-[18px] w-[18px] sm:h-5 sm:w-5" />
                        </Link>
                    </div>
                    <p class="mb-0.5 truncate text-[10px] font-black tracking-[0.16em] text-violet-700 uppercase">{{ storeName }}</p>
                    <h1
                        class="truncate bg-gradient-to-r from-violet-800 via-purple-800 to-fuchsia-700 bg-clip-text font-display text-xl leading-[1.2] font-black text-transparent"
                    >
                        Halo, {{ firstName }}!
                    </h1>
                    <p class="mt-0.5 text-xs leading-tight text-violet-950/75">Siap antar pesanan hari ini? Hati-hati di jalan.</p>
                </div>
                <!-- Kanan: maskot kurir, sebesar tinggi kepala halaman -->
                <img
                    src="/maskot-kurir.png"
                    alt=""
                    width="410"
                    height="512"
                    decoding="async"
                    class="pointer-events-none h-32 w-auto shrink-0 translate-y-6 object-contain object-bottom select-none sm:h-40 sm:translate-y-10"
                />
            </div>
        </header>

        <main class="relative z-10 mx-auto -mt-6 max-w-xl space-y-3 px-4 sm:-mt-10">
            <!-- Ringkasan -->
            <section class="grid grid-cols-3 gap-2 rounded-lg border border-slate-200 bg-white p-3">
                <div class="text-center">
                    <p class="text-2xl font-extrabold text-violet-700">{{ mine.length }}</p>
                    <p class="text-[11px] font-medium text-slate-500">Tugas aktif</p>
                </div>
                <div class="border-x border-slate-100 text-center">
                    <p class="text-2xl font-extrabold text-amber-600">{{ open.length }}</p>
                    <p class="text-[11px] font-medium text-slate-500">Tersedia</p>
                </div>
                <div class="text-center">
                    <p class="text-2xl font-extrabold text-slate-700">{{ done.length }}</p>
                    <p class="text-[11px] font-medium text-slate-500">Selesai hari ini</p>
                </div>
            </section>

            <!-- Uang tunai COD yang belum disetor -->
            <div
                v-if="cashHeld.total > 0"
                class="flex items-center gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3"
                data-testid="cash-held"
            >
                <Banknote class="h-6 w-6 shrink-0 text-amber-600" />
                <div class="min-w-0 flex-1">
                    <p class="text-xs font-semibold text-amber-800">Uang tunai di tangan — belum disetor</p>
                    <p class="text-lg font-extrabold text-amber-900">Rp{{ fmt(cashHeld.total) }}</p>
                </div>
                <p class="shrink-0 text-right text-xs text-amber-800">{{ cashHeld.orders }} pesanan<br />setorkan ke kasir</p>
            </div>

            <p v-if="!enabled" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Modul Pesanan Antar sedang dimatikan di toko ini. Hubungi admin toko.
            </p>

            <!-- Rute beruntun ke semua tujuan -->
            <a
                v-if="tab === 'mine' && routeUrl"
                :href="routeUrl"
                target="_blank"
                rel="noopener"
                class="flex items-center gap-3 rounded-lg bg-slate-900 px-4 py-3 text-white active:bg-slate-800"
            >
                <Route class="h-5 w-5 shrink-0 text-violet-300" />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-bold">Buka rute {{ Math.min(mine.length, 10) }} tujuan</span>
                    <span class="block text-xs text-slate-300">Semua alamat berurutan di Google Maps</span>
                </span>
                <Navigation class="h-4 w-4 shrink-0" />
            </a>

            <!-- Daftar tugas -->
            <article
                v-for="(t, index) in list"
                :key="t.id"
                class="overflow-hidden rounded-lg border border-slate-200 bg-white"
                :data-testid="`task-${t.id}`"
            >
                <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-2.5">
                    <div class="flex min-w-0 items-center gap-2">
                        <span
                            v-if="tab === 'mine'"
                            class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-violet-600 text-xs font-bold text-white"
                            >{{ index + 1 }}</span
                        >
                        <span class="truncate font-mono text-xs text-slate-500">{{ t.number ?? `#${t.id}` }}</span>
                    </div>
                    <span
                        class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-bold"
                        :class="{
                            'bg-amber-100 text-amber-800': t.status === 'preparing',
                            'bg-blue-100 text-blue-800': t.status === 'on_the_way',
                            'bg-emerald-100 text-emerald-800': t.status === 'delivered',
                        }"
                        >{{ t.status === 'delivered' ? `Sampai ${clock(t.delivered_at)}` : t.status_label }}</span
                    >
                </div>

                <div class="space-y-3 px-4 py-3">
                    <!-- Tujuan -->
                    <div class="flex gap-3">
                        <div class="flex flex-col items-center pt-1">
                            <span class="h-2.5 w-2.5 rounded-full bg-slate-300" />
                            <span class="my-1 w-px flex-1 border-l border-dashed border-slate-300" />
                            <MapPin class="h-5 w-5 text-red-500" />
                        </div>
                        <div class="min-w-0 flex-1 space-y-2">
                            <p class="text-xs text-slate-500">Dari {{ storeName }}</p>
                            <div>
                                <p class="text-xs font-semibold tracking-wide text-slate-400 uppercase">Antar ke</p>
                                <p class="text-base leading-snug font-bold">{{ t.address }}</p>
                                <p class="mt-0.5 text-sm text-slate-600">
                                    {{ t.recipient_name || 'Penerima' }}<template v-if="t.phone"> · {{ t.phone }}</template>
                                </p>
                            </div>
                        </div>
                    </div>

                    <p v-if="t.notes" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900"><strong>Catatan:</strong> {{ t.notes }}</p>

                    <!-- Tagihan bayar di tempat -->
                    <div
                        v-if="t.collect && t.status !== 'delivered'"
                        class="flex items-center gap-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm font-semibold text-red-700"
                    >
                        <Banknote class="h-4 w-4 shrink-0" /> Belum lunas — tagih Rp{{ fmt(t.total) }} saat sampai
                    </div>
                    <p v-else-if="t.status !== 'delivered' && t.paid" class="flex items-center gap-2 text-sm text-emerald-700">
                        <Check class="h-4 w-4" /> Sudah lunas · Rp{{ fmt(t.total) }}
                    </p>
                    <p v-else-if="t.status !== 'delivered'" class="flex items-center gap-2 text-sm text-slate-600">
                        <Banknote class="h-4 w-4" /> Pembayaran diurus toko — tidak perlu ditagih
                    </p>
                    <!-- Riwayat: cara bayar yang dicatat saat sampai -->
                    <p v-else-if="t.cod_status === 'cash_held'" class="flex items-center gap-2 text-sm font-semibold text-amber-700">
                        <Banknote class="h-4 w-4" /> Tunai Rp{{ fmt(t.cod_amount ?? t.total) }} — belum disetor
                    </p>
                    <p v-else-if="t.cod_status === 'transfer_claimed'" class="flex items-center gap-2 text-sm text-blue-700">
                        <Banknote class="h-4 w-4" /> Transfer/QRIS — menunggu dicek kasir
                    </p>
                    <p v-else-if="t.cod_status === 'settled'" class="flex items-center gap-2 text-sm text-emerald-700">
                        <Check class="h-4 w-4" /> {{ t.cod_method === 'cash' ? 'Tunai sudah disetor' : 'Transfer sudah dicek kasir' }}
                    </p>

                    <!-- Isi pesanan -->
                    <div v-if="t.items.length">
                        <button
                            type="button"
                            class="flex w-full items-center gap-2 text-left text-sm font-semibold text-slate-600"
                            @click="toggleItems(t.id)"
                        >
                            <Package class="h-4 w-4" /> {{ t.items.length }} barang
                            <ChevronDown class="ml-auto h-4 w-4 transition-transform" :class="{ 'rotate-180': expanded.has(t.id) }" />
                        </button>
                        <ul v-if="expanded.has(t.id)" class="mt-2 space-y-1 rounded-md bg-slate-50 px-3 py-2 text-sm">
                            <li v-for="(item, i) in t.items" :key="i">
                                <span class="font-semibold">{{ qty(item.quantity) }}×</span> {{ item.name }}
                                <span v-if="item.note" class="block pl-6 text-xs text-slate-500">{{ item.note }}</span>
                            </li>
                        </ul>
                    </div>

                    <!-- Bukti terima (riwayat) -->
                    <button
                        v-if="t.status === 'delivered' && t.proof_url"
                        type="button"
                        class="flex items-center gap-2 text-sm font-semibold text-violet-700"
                        @click="viewProof = t"
                    >
                        <ImageIcon class="h-4 w-4" /> Lihat foto bukti terima
                    </button>

                    <!-- Kontak & navigasi -->
                    <div v-if="t.status !== 'delivered'" class="grid grid-cols-3 gap-2">
                        <a
                            :href="mapsUrl(t)"
                            target="_blank"
                            rel="noopener"
                            class="flex flex-col items-center gap-1 rounded-md bg-slate-100 py-2.5 text-xs font-semibold text-slate-700 active:bg-slate-200"
                        >
                            <Navigation class="h-5 w-5 text-blue-600" /> Peta
                        </a>
                        <a
                            v-if="t.phone"
                            :href="`tel:${t.phone}`"
                            class="flex flex-col items-center gap-1 rounded-md bg-slate-100 py-2.5 text-xs font-semibold text-slate-700 active:bg-slate-200"
                        >
                            <Phone class="h-5 w-5 text-slate-700" /> Telepon
                        </a>
                        <a
                            v-if="t.whatsapp"
                            :href="waUrl(t)"
                            target="_blank"
                            rel="noopener"
                            class="flex flex-col items-center gap-1 rounded-md bg-slate-100 py-2.5 text-xs font-semibold text-slate-700 active:bg-slate-200"
                        >
                            <MessageCircle class="h-5 w-5 text-emerald-600" /> WhatsApp
                        </a>
                    </div>
                </div>

                <!-- Tombol utama -->
                <div v-if="t.status !== 'delivered'" class="px-4 pb-4">
                    <button
                        v-if="tab === 'open'"
                        type="button"
                        class="flex h-12 w-full items-center justify-center gap-2 rounded-md bg-amber-500 text-base font-bold text-white active:bg-amber-600 disabled:opacity-60"
                        :disabled="busyId === t.id"
                        @click="act(t, 'ambil')"
                    >
                        <Hand class="h-5 w-5" /> Ambil pengantaran
                    </button>
                    <button
                        v-else-if="t.status === 'preparing'"
                        type="button"
                        class="flex h-12 w-full items-center justify-center gap-2 rounded-md bg-violet-600 text-base font-bold text-white active:bg-violet-700 disabled:opacity-60"
                        :disabled="busyId === t.id"
                        @click="act(t, 'berangkat')"
                    >
                        <Bike class="h-5 w-5" /> Mulai antar
                    </button>
                    <button
                        v-else
                        type="button"
                        class="flex h-12 w-full items-center justify-center gap-2 rounded-md bg-blue-600 text-base font-bold text-white active:bg-blue-700"
                        @click="openProof(t)"
                    >
                        <Camera class="h-5 w-5" /> Sampai — foto bukti
                    </button>
                </div>
            </article>

            <!-- Kosong -->
            <div v-if="!list.length" class="rounded-lg border border-slate-200 bg-white px-6 py-12 text-center">
                <ClipboardList class="mx-auto h-10 w-10 text-slate-300" />
                <p class="mt-3 font-bold text-slate-700">{{ emptyText[tab].title }}</p>
                <p class="mt-1 text-sm text-slate-500">{{ emptyText[tab].text }}</p>
            </div>
        </main>

        <!-- Navigasi bawah -->
        <nav class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)]">
            <div class="mx-auto grid max-w-xl grid-cols-3">
                <button
                    v-for="item in tabs"
                    :key="item.key"
                    type="button"
                    class="relative flex flex-col items-center gap-0.5 py-2.5 text-[11px] font-semibold"
                    :class="tab === item.key ? 'text-violet-700' : 'text-slate-400'"
                    :aria-current="tab === item.key ? 'page' : undefined"
                    @click="tab = item.key"
                >
                    <component :is="item.icon" class="h-6 w-6" />
                    {{ item.label }}
                    <span
                        v-if="item.key !== 'done' && props[item.key].length"
                        class="absolute top-1 right-[calc(50%-22px)] min-w-[18px] rounded-full px-1 text-center text-[10px] leading-[18px] font-bold text-white"
                        :class="item.key === 'open' ? 'bg-amber-500' : 'bg-violet-600'"
                        >{{ props[item.key].length }}</span
                    >
                </button>
            </div>
        </nav>

        <!-- Popup: lihat foto bukti terima -->
        <div
            v-if="viewProof"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4"
            role="dialog"
            aria-modal="true"
            aria-label="Foto bukti terima"
            data-testid="proof-popup"
            @click.self="viewProof = null"
            @keydown.esc="viewProof = null"
        >
            <div class="w-full max-w-md overflow-hidden rounded-lg border border-slate-200 bg-white">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                    <div class="min-w-0">
                        <p class="text-sm font-bold">Bukti terima</p>
                        <p class="truncate text-xs text-slate-500">
                            {{ viewProof.recipient_name || 'Penerima' }} · sampai {{ clock(viewProof.delivered_at) }}
                        </p>
                    </div>
                    <button
                        type="button"
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100"
                        aria-label="Tutup"
                        @click="viewProof = null"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <img :src="viewProof.proof_url ?? ''" alt="Foto bukti paket diterima" class="max-h-[70vh] w-full bg-slate-900 object-contain" />
            </div>
        </div>

        <!-- Lembar bawah: foto bukti paket diterima -->
        <div
            v-if="proofTask"
            class="fixed inset-0 z-40 flex items-end justify-center bg-black/50"
            role="dialog"
            aria-modal="true"
            aria-label="Bukti paket diterima"
            @click.self="closeProof"
        >
            <div class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-t-xl bg-white p-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))]">
                <div class="mb-4 flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-lg font-bold">Bukti paket diterima</h2>
                        <p class="truncate text-sm text-slate-500">{{ proofTask.recipient_name || 'Penerima' }} · {{ proofTask.address }}</p>
                    </div>
                    <button
                        type="button"
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-100"
                        aria-label="Tutup"
                        @click="closeProof"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <!-- Pesanan belum lunas: kurir wajib memilih cara bayar pelanggan -->
                <fieldset v-if="proofTask.collect" class="mb-4" data-testid="cod-choice">
                    <legend class="mb-2 text-sm font-bold text-slate-800">Pelanggan membayar Rp{{ fmt(proofTask.total) }} dengan:</legend>
                    <div class="grid gap-2">
                        <button
                            type="button"
                            class="flex items-center gap-3 rounded-lg border-2 px-3 py-3 text-left"
                            :class="proofForm.cod_method === 'cash' ? 'border-violet-600 bg-violet-50' : 'border-slate-200 bg-white'"
                            :aria-pressed="proofForm.cod_method === 'cash'"
                            @click="proofForm.cod_method = 'cash'"
                        >
                            <Banknote class="h-6 w-6 shrink-0 text-emerald-600" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-bold">Tunai — uang saya terima</span>
                                <span class="block text-xs text-slate-500"
                                    >Rp{{ fmt(proofTask.total) }} dicatat di tangan Anda, setorkan ke kasir</span
                                >
                            </span>
                            <Check v-if="proofForm.cod_method === 'cash'" class="h-5 w-5 shrink-0 text-violet-600" />
                        </button>
                        <button
                            type="button"
                            class="flex items-center gap-3 rounded-lg border-2 px-3 py-3 text-left"
                            :class="proofForm.cod_method === 'transfer' ? 'border-violet-600 bg-violet-50' : 'border-slate-200 bg-white'"
                            :aria-pressed="proofForm.cod_method === 'transfer'"
                            @click="proofForm.cod_method = 'transfer'"
                        >
                            <Smartphone class="h-6 w-6 shrink-0 text-blue-600" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-bold">Transfer / QRIS ke toko</span>
                                <span class="block text-xs text-slate-500">Kasir yang mengecek uangnya sudah masuk</span>
                            </span>
                            <Check v-if="proofForm.cod_method === 'transfer'" class="h-5 w-5 shrink-0 text-violet-600" />
                        </button>
                    </div>
                    <p v-if="proofForm.errors.cod_method" class="mt-2 text-sm font-medium text-red-600" role="alert">
                        {{ proofForm.errors.cod_method }}
                    </p>
                </fieldset>

                <input
                    ref="fileInput"
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="hidden"
                    data-testid="proof-input"
                    @change="onPhotoPicked"
                />

                <button
                    type="button"
                    class="flex aspect-[4/3] w-full flex-col items-center justify-center gap-2 overflow-hidden rounded-lg border-2 border-dashed border-slate-300 bg-slate-50 text-slate-500 active:bg-slate-100"
                    @click="fileInput?.click()"
                >
                    <img v-if="proofPreview" :src="proofPreview" alt="Foto bukti paket diterima" class="h-full w-full object-cover" />
                    <template v-else>
                        <Camera class="h-10 w-10" />
                        <span class="text-sm font-semibold">{{ preparing ? 'Menyiapkan foto…' : 'Ketuk untuk memotret paket yang diterima' }}</span>
                    </template>
                </button>
                <button v-if="proofPreview" type="button" class="mt-2 text-sm font-semibold text-blue-600" @click="fileInput?.click()">
                    Foto ulang
                </button>

                <p v-if="proofForm.errors.photo" class="mt-2 text-sm font-medium text-red-600" role="alert">{{ proofForm.errors.photo }}</p>

                <div v-if="proofForm.progress" class="mt-3 h-2 overflow-hidden rounded-full bg-slate-200">
                    <div class="h-full bg-violet-600 transition-all" :style="{ width: `${proofForm.progress.percentage ?? 0}%` }" />
                </div>

                <button
                    type="button"
                    class="mt-4 flex h-12 w-full items-center justify-center gap-2 rounded-md bg-violet-600 text-base font-bold text-white active:bg-violet-700 disabled:bg-slate-300"
                    :disabled="!proofForm.photo || (proofTask.collect && !proofForm.cod_method) || proofForm.processing || preparing"
                    @click="submitProof"
                >
                    <CheckCircle2 class="h-5 w-5" /> {{ proofForm.processing ? 'Mengunggah…' : 'Selesai — paket diterima' }}
                </button>
            </div>
        </div>
    </div>
</template>
