/**
 * Layar Pelanggan — sisi kasir (POS).
 *
 * POS menyerahkan "potret" keranjang lewat fungsi `source`; composable ini mengubahnya
 * menjadi keadaan layar lalu mengirimkannya ke dua jalur sekaligus:
 *  - BroadcastChannel → jendela layar di browser yang sama (instan, tetap jalan saat offline);
 *  - POST ke server   → layar di tablet/HP lain (dikirim hanya saat ada perubahan).
 *
 * Bila fitur mati (`config` kosong) tidak ada yang dikirim sama sekali.
 */
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

export interface CustomerDisplayLine {
    name: string;
    /** Varian + pilihan tambahan, sudah digabung jadi satu baris. */
    detail: string;
    qty: number;
    unit: string;
    /** Harga baris setelah diskon baris. */
    total: number;
    discount: number;
}

export interface CustomerDisplayTotals {
    subtotal: number;
    discount: number;
    service: number;
    tax: number;
    tip: number;
    delivery: number;
    deposit: number;
    total: number;
    due: number;
}

export interface CustomerDisplayPayment {
    method: string;
    label: string;
    paid: number;
    change: number;
}

export interface CustomerDisplayState {
    phase: 'idle' | 'cart' | 'payment' | 'paid';
    /** Penanda urutan (waktu kirim); layar memakai yang terbaru. */
    ver: number;
    items: CustomerDisplayLine[];
    item_count: number;
    totals: CustomerDisplayTotals;
    tax_name: string;
    payment: CustomerDisplayPayment;
    customer: string;
    cashier: string;
}

/** Potret keranjang yang disusun halaman POS. */
export interface CustomerDisplaySnapshot {
    lines: CustomerDisplayLine[];
    totals: CustomerDisplayTotals;
    taxName: string;
    /** Popup pembayaran sedang terbuka. */
    paying: boolean;
    payment: CustomerDisplayPayment;
    /** Terisi sesaat setelah transaksi berhasil (selama struk masih tampil). */
    paid: { total: number; paid: number; change: number; method: string; label: string } | null;
    customer: string;
    cashier: string;
}

export interface CustomerDisplayConfig {
    url: string;
    channel: string;
}

const zeroTotals = (): CustomerDisplayTotals => ({ subtotal: 0, discount: 0, service: 0, tax: 0, tip: 0, delivery: 0, deposit: 0, total: 0, due: 0 });

export function emptyDisplayState(): CustomerDisplayState {
    return {
        phase: 'idle',
        ver: 0,
        items: [],
        item_count: 0,
        totals: zeroTotals(),
        tax_name: '',
        payment: { method: '', label: '', paid: 0, change: 0 },
        customer: '',
        cashier: '',
    };
}

function xsrfHeaders(): Record<string, string> {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (match) {
        try {
            return { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) };
        } catch {
            /* lanjut ke meta tag */
        }
    }
    return { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '' };
}

export function useCustomerDisplay(
    config: () => CustomerDisplayConfig | null | undefined,
    source: () => CustomerDisplaySnapshot,
    registerId: () => number | null | undefined,
) {
    const enabled = computed(() => !!config()?.url);
    /** Ada layar di perangkat lain yang sedang mengambil data (diketahui dari jawaban server). */
    const remoteConnected = ref(false);

    let channel: BroadcastChannel | null = null;
    let pushTimer: ReturnType<typeof setTimeout> | null = null;
    let serverOff = false;
    let current: CustomerDisplayState = emptyDisplayState();
    /** Belanjaan terakhir: dipakai layar "terima kasih" setelah keranjang dikosongkan. */
    let lastOrder: Pick<CustomerDisplayState, 'items' | 'item_count' | 'totals' | 'tax_name' | 'customer'> | null = null;

    function build(): CustomerDisplayState {
        const snap = source();
        const base = { ...emptyDisplayState(), ver: Date.now(), cashier: snap.cashier ?? '' };

        if (snap.paid) {
            const order = lastOrder ?? { items: [], item_count: 0, totals: { ...zeroTotals(), total: snap.paid.total, due: snap.paid.total }, tax_name: '', customer: '' };
            return {
                ...base,
                ...order,
                phase: 'paid',
                payment: { method: snap.paid.method, label: snap.paid.label, paid: snap.paid.paid, change: snap.paid.change },
            };
        }

        if (snap.lines.length === 0) return base;

        lastOrder = {
            items: snap.lines,
            item_count: snap.lines.reduce((sum, line) => sum + (Number.isInteger(line.qty) ? line.qty : 1), 0),
            totals: snap.totals,
            tax_name: snap.taxName ?? '',
            customer: snap.customer ?? '',
        };

        return { ...base, ...lastOrder, phase: snap.paying ? 'payment' : 'cart', payment: snap.paying ? snap.payment : base.payment };
    }

    function sendLocal() {
        try {
            // Salinan polos: objek reaktif Vue tidak bisa dikirim lewat BroadcastChannel.
            channel?.postMessage({ type: 'state', state: JSON.parse(JSON.stringify(current)) });
        } catch {
            /* jendela layar tidak ada: abaikan */
        }
    }

    async function sendServer() {
        if (serverOff || !enabled.value) return;
        try {
            const res = await fetch('/pos/customer-display/state', {
                method: 'POST',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...xsrfHeaders() },
                body: JSON.stringify({ state: current }),
            });
            if (!res.ok) return;
            const data = (await res.json()) as { enabled?: boolean; remote?: boolean };
            if (data.enabled === false) serverOff = true;
            remoteConnected.value = !!data.remote;
        } catch {
            /* offline: layar di browser yang sama tetap menerima lewat BroadcastChannel */
        }
    }

    function publish() {
        if (!enabled.value) return;
        current = build();
        sendLocal();
        // Ketukan beruntun (mis. tombol +) cukup dikirim sekali ke server.
        if (pushTimer) clearTimeout(pushTimer);
        pushTimer = setTimeout(() => void sendServer(), 300);
    }

    /**
     * Buka jendela layar pelanggan. Bila browser mengizinkan (Window Management API),
     * jendela langsung ditempatkan di monitor kedua; selain itu kasir tinggal menggesernya.
     */
    async function open(): Promise<boolean> {
        const cfg = config();
        if (!cfg) return false;
        const id = registerId();
        const url = id ? `${cfg.url}?k=${id}` : cfg.url;
        let features = 'popup,width=1280,height=720';
        try {
            const w = window as Window & {
                getScreenDetails?: () => Promise<{ currentScreen: unknown; screens: { availLeft: number; availTop: number; availWidth: number; availHeight: number }[] }>;
            };
            const details = await w.getScreenDetails?.();
            const other = details?.screens.find((screen) => screen !== details.currentScreen);
            if (other) features = `popup,left=${other.availLeft},top=${other.availTop},width=${other.availWidth},height=${other.availHeight}`;
        } catch {
            /* izin ditolak / tidak didukung: pakai jendela biasa */
        }
        const win = window.open(url, 'kasir-layar-pelanggan', features);
        if (win) setTimeout(sendLocal, 1500);
        return !!win;
    }

    let stopWatch: (() => void) | null = null;
    const goIdle = () => {
        if (!enabled.value || current.phase === 'idle') return;
        current = { ...emptyDisplayState(), ver: Date.now() };
        sendLocal();
        void sendServer();
    };

    onMounted(() => {
        if (!enabled.value) return;
        const cfg = config();
        if (cfg && 'BroadcastChannel' in window) {
            channel = new BroadcastChannel(cfg.channel);
            // Layar yang baru dibuka meminta keadaan terbaru.
            channel.onmessage = (event: MessageEvent<{ type?: string }>) => {
                if (event.data?.type === 'hello') sendLocal();
            };
        }
        // Dipasang setelah halaman siap: `source` membaca nilai yang dideklarasikan belakangan di POS.
        stopWatch = watch(() => JSON.stringify(source()), publish, { immediate: true });
        window.addEventListener('pagehide', goIdle);
    });

    onUnmounted(() => {
        stopWatch?.();
        window.removeEventListener('pagehide', goIdle);
        if (pushTimer) clearTimeout(pushTimer);
        // Kasir meninggalkan POS: layar kembali ke banner.
        goIdle();
        channel?.close();
        channel = null;
    });

    return { enabled, remoteConnected, open };
}
