<script setup lang="ts">
import PwaInstallBanner from '@/components/PwaInstallBanner.vue';
import UnclosedPeriodBanner from '@/components/UnclosedPeriodBanner.vue';
import UserMenuContent from '@/components/UserMenuContent.vue';
import MainMenu from '@/components/MainMenu.vue';
import ConnectionStatus from '@/components/ConnectionStatus.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { getInitials } from '@/composables/useInitials';
import { useRememberScroll } from '@/composables/useRememberScroll';
import { resolveProfileImageSrc } from '@/lib/profileAvatar';
import { toastWarning } from '@/lib/swal';
import { Head, Link, usePage, router } from '@inertiajs/vue3';
import { BarChart3, Bell, CalendarCheck, Crown, History, Home, Menu, Package, Settings, ShoppingCart, Store, Users, UsersRound, X, PanelLeft, Shirt, ReceiptText, Clock, ArrowRightLeft, Boxes, ClipboardCheck } from 'lucide-vue-next';
import { useElementSize } from '@vueuse/core';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

interface AccessibleStoreRow {
    id: number;
    name: string;
    slug: string;
    organization_id?: number | null;
    organization_name?: string | null;
}

interface Props {
    title: string;
    /** Mode layar penuh: sembunyikan sidebar, header, & bottom nav (khusus halaman POS tablet/desktop). */
    fullscreen?: boolean;
    /** Sembunyikan bottom nav mobile (mis. formulir tambah/ubah produk agar fokus & tidak salah tekan). */
    hideBottomNav?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    fullscreen: false,
    hideBottomNav: false,
});
const page = usePage();

const aiChatEnabled = computed(() => Boolean((page.props as { ai_chat_enabled?: boolean }).ai_chat_enabled));
const authUser = computed(() => page.props.auth?.user);
const pendingTableOrderCount = computed(() => Number((page.props as { pending_table_order_count?: number }).pending_table_order_count ?? 0));
/** Pesanan dari tautan pesan antar yang menunggu diterima/ditolak. */
const pendingDeliveryOrderCount = computed(() => Number((page.props as { pending_delivery_order_count?: number }).pending_delivery_order_count ?? 0));
const pendingIncomingCount = computed(() => pendingTableOrderCount.value + pendingDeliveryOrderCount.value);
/** Lonceng membuka daftar yang punya pesanan menunggu; pesanan meja didahulukan. */
const openIncomingOrders = () => router.visit(pendingTableOrderCount.value > 0 ? '/table-orders' : '/deliveries?status=pending');

/** Store aktif user login — dipakai driver sinkronisasi offline global. */
const activeStoreId = computed(() => Number((authUser.value as { store_id?: number | null } | undefined)?.store_id ?? 0));
const activeUserId = computed(() => Number((authUser.value as { id?: number | null } | undefined)?.id ?? 0));

const accessibleStores = computed(() => page.props.accessible_stores ?? []);

const storeSelectGroups = computed((): { label: string; options: AccessibleStoreRow[] }[] => {
    const raw = accessibleStores.value as AccessibleStoreRow[];
    if (!raw.length) {
        return [];
    }
    const withOrg = new Map<number, AccessibleStoreRow[]>();
    const without: AccessibleStoreRow[] = [];
    for (const s of raw) {
        if (s.organization_id != null && s.organization_name) {
            const list = withOrg.get(s.organization_id) ?? [];
            list.push(s);
            withOrg.set(s.organization_id, list);
        } else {
            without.push(s);
        }
    }
    const out: { label: string; options: AccessibleStoreRow[] }[] = [];
    const orgIds = [...withOrg.keys()].sort((a, b) => {
        const na = withOrg.get(a)?.[0]?.organization_name ?? '';
        const nb = withOrg.get(b)?.[0]?.organization_name ?? '';
        return na.localeCompare(nb, 'id');
    });
    for (const id of orgIds) {
        const opts = (withOrg.get(id) ?? []).slice().sort((a, b) => a.name.localeCompare(b.name, 'id'));
        const label = opts[0]?.organization_name ?? 'Grup';
        out.push({ label, options: opts });
    }
    if (without.length) {
        out.push({
            label: 'Lainnya',
            options: without.slice().sort((a, b) => a.name.localeCompare(b.name, 'id')),
        });
    }
    if (!out.length) {
        return [{ label: 'Toko', options: raw.slice().sort((a, b) => a.name.localeCompare(b.name, 'id')) }];
    }
    return out;
});

const canBackoffice = computed(() => Boolean((page.props as { abilities?: { backoffice?: boolean } }).abilities?.backoffice));

const canInventory = computed(() => Boolean((page.props as { abilities?: { inventory?: boolean } }).abilities?.inventory));

const canPos = computed(() => Boolean((page.props as { abilities?: { pos?: boolean } }).abilities?.pos));
const isOwner = computed(() => Boolean((page.props as { abilities?: { owner?: boolean } }).abilities?.owner));
const isCashier = computed(() => Boolean((page.props as { abilities?: { cashier?: boolean } }).abilities?.cashier));
const laundryEnabled = computed(() => Boolean((page.props as { laundry_enabled?: boolean }).laundry_enabled));
const attendanceEnabled = computed(() => Boolean((page.props as { attendance_enabled?: boolean }).attendance_enabled));

// --- Navigasi bawah HP khusus admin gudang: tugas harian gudang dalam satu ketukan ---
const isWarehouseStaff = computed(() => (page.props as { auth?: { active_role?: string } }).auth?.active_role === 'warehouse');
const allowedMenuKeys = computed(() => (page.props as { allowed_menus?: string[] }).allowed_menus ?? []);
/** Ikuti Tim & Akses: menu yang dicabut tidak tampil (daftar kosong = mode lama, semua tampil). */
const menuAllowed = (key: string) => allowedMenuKeys.value.length === 0 || allowedMenuKeys.value.includes(key);
const incomingTransfers = computed(() => Number((page.props as { incoming_transfer_count?: number }).incoming_transfer_count ?? 0));
/** Menu bawah owner: SDM + jumlah pengajuan menunggu di semua outlet. */
const ownerHrPending = computed(() => {
    const p = (page.props as { pending_hr_requests?: { leave?: number; overtime?: number; total?: number } }).pending_hr_requests;
    return Number(p?.total ?? Number(p?.leave ?? 0) + Number(p?.overtime ?? 0));
});
const ownerHrEnabled = computed(() => attendanceEnabled.value || ownerHrPending.value > 0);
const ownerHrHref = computed(() => {
    const p = (page.props as { pending_hr_requests?: { leave?: number; overtime?: number } }).pending_hr_requests;
    if ((p?.leave ?? 0) > 0) return '/attendance/leaves';
    if ((p?.overtime ?? 0) > 0) return '/attendance/overtimes';
    // Pengajuan hanya di outlet lain: buka Dashboard Owner (kartu SDM per outlet).
    return attendanceEnabled.value ? '/attendance/report' : '/owner/dashboard';
});

// --- Menu bawah HP: bar berlekuk dengan tombol tengah mengambang ---
const bottomNavRef = ref<HTMLElement | null>(null);
const { width: bottomNavWidth } = useElementSize(bottomNavRef);
/** Lekukan hanya digambar bila peran ini memang punya tombol tengah. */
const hasCenterAction = computed(() => {
    if (isOwner.value) return canPos.value;
    if (isCashier.value) return true;
    if (isWarehouseStaff.value) return menuAllowed('stock_transfers');
    return canPos.value || canInventory.value;
});
/** Bentuk bar: sudut atas membulat, tepi atas sedikit menanjak ke tengah, lalu melekuk mengikuti tombol. */
const bottomNavPath = computed(() => {
    const w = Math.round(bottomNavWidth.value);
    if (w <= 0) return '';
    const h = 80;
    const r = 22;
    if (!hasCenterAction.value) {
        return `M0 ${h}V${r}Q0 0 ${r} 0H${w - r}Q${w} 0 ${w} ${r}V${h}Z`;
    }
    const cx = w / 2;
    const cy = 4; // pusat tombol tengah (tombol 56px, menonjol 24px di atas bar)
    const R = 35; // jari-jari lekukan = tombol + celah 7px
    const f = 12; // pembulatan bahu lekukan
    const s = 7; // turunnya tepi atas di sisi luar
    const d = Math.sqrt((R + f) ** 2 - (f - cy) ** 2);
    const k = R / (R + f);
    const tx = d * k;
    const ty = cy + (f - cy) * k;
    const yr = s * (1 - r / (cx - d));
    const n = (v: number) => Number(v.toFixed(2));
    return [
        `M0 ${h}V${s + r}`,
        `Q0 ${s} ${r} ${n(yr)}`,
        `L${n(cx - d)} 0`,
        `A${f} ${f} 0 0 1 ${n(cx - tx)} ${n(ty)}`,
        `A${R} ${R} 0 0 0 ${n(cx + tx)} ${n(ty)}`,
        `A${f} ${f} 0 0 1 ${n(cx + d)} 0`,
        `L${w - r} ${n(yr)}`,
        `Q${w} ${s} ${w} ${s + r}`,
        `V${h}Z`,
    ].join('');
});
/** Item menu bawah: yang aktif berwarna utama dengan titik penanda di bawahnya. */
const bottomNavItem = (active: boolean) => [
    'relative flex min-w-0 shrink flex-col items-center justify-center h-16 w-16 px-1',
    active
        ? "text-primary after:absolute after:bottom-0.5 after:h-1 after:w-1 after:rounded-full after:bg-primary after:content-['']"
        : 'text-slate-400 hover:text-slate-700',
];
const bottomNavCenter =
    'relative flex items-center justify-center h-14 w-14 p-0 rounded-full text-white shadow-none transition-transform active:scale-95';
/** Tombol tengah: warna utama aplikasi, tanpa bayangan. */
const bottomNavCenterPrimary = 'bg-primary hover:bg-primary/90';

function onSwitchStore(ev: Event) {
    const el = ev.target as HTMLSelectElement;
    const id = Number(el.value);
    if (!id || id === authUser.value?.store_id) {
        return;
    }
    router.post('/stores/switch', { store_id: id }, { preserveScroll: true });
}

const isMobileMenuOpen = ref(false);

// Menu samping tetap di posisi gulir terakhir saat pindah halaman (tidak melompat ke atas).
const desktopSidebarRef = ref<HTMLElement | null>(null);
const mobileSidebarRef = ref<HTMLElement | null>(null);
useRememberScroll(desktopSidebarRef, 'menu-desktop');
useRememberScroll(mobileSidebarRef, 'menu-ponsel');

// Track landscape orientation on mobile/tablet
const isLandscape = ref(false);
const isMobileOrTablet = ref(false);

const checkOrientation = () => {
    isLandscape.value = window.matchMedia('(orientation: landscape)').matches;
    // Tampilan lebar (menu samping) untuk layar >= 1024px, dan untuk tablet mendatar >= 768px (tinggi >= 480px, bukan HP mendatar)
    // (tablet 10 inci umumnya 850–960px). Tablet tegak & HP tetap memakai menu laci.
    const w = window.innerWidth;
    isMobileOrTablet.value = !(w >= 1024 || (w >= 768 && isLandscape.value && window.innerHeight >= 480));
};

// Desktop sidebar hanya tampil di desktop (lg breakpoint >= 1024px)
// Mobile/tablet selalu pakai hamburger menu drawer, termasuk landscape
const showDesktopSidebar = computed(() => {
    return !isMobileOrTablet.value;
});

// ─── Peringatan AI proaktif (bell + push real-time WebSocket) ────────
interface AiAlertItem {
    id: number;
    type: string;
    title: string;
    message: string;
    is_read: boolean;
    created_at: string | null;
}

const aiAlerts = ref<AiAlertItem[]>([]);
const unreadAiAlertCount = computed(() => aiAlerts.value.filter((a) => !a.is_read).length);
let aiAlertUnsubscribe: (() => void) | null = null;

function aiCsrfHeaders(): Record<string, string> {
    // Cookie XSRF-TOKEN selalu diperbarui tiap response; nilainya ter-encrypt,
    // jadi dikirim via header X-XSRF-TOKEN (didecrypt VerifyCsrfToken).
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (match) {
        try {
            return { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) };
        } catch {
            // lanjut ke fallback meta tag
        }
    }
    return {
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
    };
}

async function refreshAiAlerts(): Promise<void> {
    if (!aiChatEnabled.value || !activeUserId.value) return;
    try {
        const res = await fetch('/ai/alerts', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...aiCsrfHeaders() },
        });
        if (!res.ok) return;
        const data = (await res.json()) as { alerts?: AiAlertItem[] };
        if (aiChatEnabled.value) {
            aiAlerts.value = data.alerts ?? [];
        }
    } catch (e) {
        console.debug('Gagal memuat peringatan AI:', e);
    }
}

/** Klik peringatan: server menandai dibaca, memindah toko aktif bila perlu, lalu mengarahkan ke halaman detail. */
function openAiAlert(alert: AiAlertItem): void {
    if (!aiChatEnabled.value) return;
    alert.is_read = true;
    router.post(`/ai/alerts/${alert.id}/open`);
}

const setupAiAlertEcho = () => {
    const echo = (typeof window !== 'undefined' && window.Echo) || null;
    if (!aiChatEnabled.value || !echo || !activeUserId.value) return;

    const channelName = `App.Models.User.${activeUserId.value}`;
    const channel = echo.private(channelName);

    channel.listen('.ai.alert.created', (payload: { title?: string; message?: string }) => {
        if (!aiChatEnabled.value || !payload) return;
        void refreshAiAlerts();
        const head = payload.title || 'Peringatan AI';
        const detail = payload.message ? ` — ${payload.message}` : '';
        toastWarning(`${head}${detail}`.slice(0, 180), 6000);
    });

    aiAlertUnsubscribe = () => {
        try {
            echo.leave(channelName);
        } catch {
            // noop
        }
    };
};

watch(aiChatEnabled, (isEnabled) => {
    if (!isEnabled) {
        aiAlerts.value = [];
        if (aiAlertUnsubscribe) {
            aiAlertUnsubscribe();
            aiAlertUnsubscribe = null;
        }
        return;
    }

    void refreshAiAlerts();
    setupAiAlertEcho();
});

onMounted(() => {
    checkOrientation();
    window.addEventListener('resize', checkOrientation);
    window.addEventListener('orientationchange', checkOrientation);
    pendingOrderPollId = setInterval(refreshPendingOrders, 10000);
    if (aiChatEnabled.value) {
        void refreshAiAlerts();
        setupAiAlertEcho();
    } else {
        aiAlerts.value = [];
    }
});

onUnmounted(() => {
    window.removeEventListener('resize', checkOrientation);
    window.removeEventListener('orientationchange', checkOrientation);
    if (pendingOrderPollId !== null) {
        clearInterval(pendingOrderPollId);
    }
    if (aiAlertUnsubscribe) {
        aiAlertUnsubscribe();
        aiAlertUnsubscribe = null;
    }
});

// Toggle desktop sidebar dengan persistensi localStorage
const SIDEBAR_LS_KEY = 'sidebar_state';
const isDesktopSidebarOpen = ref(
    typeof localStorage !== 'undefined'
        ? localStorage.getItem(SIDEBAR_LS_KEY) !== 'false'
        : true,
);
const toggleDesktopSidebar = () => {
    isDesktopSidebarOpen.value = !isDesktopSidebarOpen.value;
    if (typeof localStorage !== 'undefined') {
        localStorage.setItem(SIDEBAR_LS_KEY, String(isDesktopSidebarOpen.value));
    }
};

const toggleMobileMenu = () => {
    isMobileMenuOpen.value = !isMobileMenuOpen.value;
};

const closeMobileMenu = () => {
    isMobileMenuOpen.value = false;
};

let pendingOrderPollId: ReturnType<typeof setInterval> | null = null;

const refreshPendingOrders = () => {
    try {
        router.reload({ only: ['pending_table_order_count', 'pending_delivery_order_count'], preserveScroll: true, preserveState: true });
    } catch (e) {
        console.debug('Refresh pesanan tertunda gagal:', e);
    }
};

const isCurrentRoute = (href: string) => {
    if (href === '/dashboard' && page.url !== '/dashboard') {
        return false;
    }
    // `/pos/transactions` jangan match `/pos`
    if (href === '/pos' && page.url.startsWith('/pos/')) {
        return false;
    }
    return page.url.startsWith(href);
};
</script>

<template>
    <Head :title="title + ' - Kasir UMKM by MaccaPOS'">
        <meta
            name="description"
            content="Kasir UMKM by MaccaPOS — aplikasi kasir untuk UMKM: POS, produk & stok, laporan, dan pengaturan toko dalam satu panel."
        />
    </Head>

    <div class="min-h-screen bg-gradient-to-br from-slate-50 to-slate-100">
        <!-- Mobile Header -->
        <!-- Disembunyikan saat desktop sidebar terlihat (landscape di tablet) -->
        <div 
            class="lg:hidden bg-white border-b border-slate-200 sticky top-0 z-40"
            v-if="!showDesktopSidebar && !props.fullscreen"
        >
            <div class="px-4 py-3">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <img src="/logo-kasir-umkm.png?v=2" alt="Kasir UMKM by MaccaPOS" style="height:44px;width:auto" />
                    </div>
                    <div class="flex items-center gap-2">
                        <Button
                            v-if="pendingIncomingCount > 0"
                            variant="ghost"
                            size="sm"
                            class="relative size-9 rounded-2xl p-0 text-orange-600"
                            title="Pesanan masuk"
                            @click="openIncomingOrders"
                        >
                            <Bell class="h-5 w-5" />
                            <span class="absolute -right-1 -top-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white">{{ pendingIncomingCount > 99 ? '99+' : pendingIncomingCount }}</span>
                            <span class="sr-only">{{ pendingIncomingCount }} pesanan masuk</span>
                        </Button>
                        <Button
                            v-if="pendingIncomingCount > 0"
                            variant="ghost"
                            size="sm"
                            class="relative size-9 rounded-2xl p-0 text-orange-600"
                            title="Pesanan masuk"
                            @click="openIncomingOrders"
                        >
                            <Bell class="h-5 w-5" />
                            <span class="absolute -right-1 -top-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white">{{ pendingIncomingCount > 99 ? '99+' : pendingIncomingCount }}</span>
                            <span class="sr-only">{{ pendingIncomingCount }} pesanan masuk</span>
                        </Button>
                        <DropdownMenu v-if="aiChatEnabled">
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    class="relative size-9 rounded-2xl p-0 text-slate-600"
                                    title="Peringatan AI"
                                >
                                    <Bell class="h-5 w-5" />
                                    <span
                                        v-if="unreadAiAlertCount > 0"
                                        class="absolute -right-1 -top-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white"
                                    >{{ unreadAiAlertCount > 99 ? '99+' : unreadAiAlertCount }}</span>
                                    <span class="sr-only">Peringatan AI</span>
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" class="z-[60] w-80 rounded-2xl border border-slate-200 p-2 shadow-lg">
                                <p class="px-2 py-1.5 text-[10px] font-black uppercase tracking-widest text-slate-400">Peringatan AI</p>
                                <p v-if="!aiAlerts.length" class="px-2 py-6 text-center text-sm text-slate-400">Belum ada peringatan.</p>
                                <button
                                    v-for="alert in aiAlerts"
                                    :key="alert.id"
                                    type="button"
                                    class="flex w-full items-start gap-2 rounded-xl px-2 py-2 text-left hover:bg-slate-50"
                                    @click="openAiAlert(alert)"
                                >
                                    <span class="mt-1.5 size-2 shrink-0 rounded-full" :class="alert.is_read ? 'bg-slate-300' : 'bg-red-500'"></span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-bold text-slate-800">{{ alert.title }}</span>
                                        <span class="mt-0.5 line-clamp-2 block text-xs leading-relaxed text-slate-500">{{ alert.message }}</span>
                                    </span>
                                </button>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <slot name="mobile-header-actions" />
                        <DropdownMenu v-if="authUser">
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    class="relative size-9 rounded-2xl p-0 ring-offset-2 focus-visible:ring-2 focus-visible:ring-primary"
                                >
                                    <Avatar class="size-9 overflow-hidden rounded-2xl border border-slate-200">
                                        <AvatarImage
                                            :src="resolveProfileImageSrc(authUser.avatar)"
                                            :alt="authUser.name"
                                        />
                                        <AvatarFallback
                                            class="rounded-2xl bg-primary/10 text-xs font-bold text-primary"
                                        >
                                            {{ getInitials(authUser?.name) }}
                                        </AvatarFallback>
                                    </Avatar>
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                class="z-[60] w-64 rounded-2xl border border-slate-200 p-2 shadow-lg"
                            >
                                <UserMenuContent :user="authUser" />
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <Button
                            @click="toggleMobileMenu"
                            variant="ghost"
                            size="sm"
                            class="p-2"
                        >
                            <Menu v-if="!isMobileMenuOpen" class="h-5 w-5" />
                            <X v-else class="h-5 w-5" />
                        </Button>
                    </div>
                </div>
                <div v-if="accessibleStores.length > 1" class="mt-3 border-t border-slate-100 pt-3">
                    <label class="sr-only" for="mobile-active-store">Toko aktif</label>
                    <select
                        id="mobile-active-store"
                        class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary/40"
                        :value="authUser?.store_id ?? ''"
                        @change="onSwitchStore"
                    >
                        <template v-for="grp in storeSelectGroups" :key="grp.label">
                            <optgroup :label="grp.label">
                                <option v-for="s in grp.options" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </optgroup>
                        </template>
                    </select>
                </div>
            </div>
        </div>

        <div class="flex w-full">
            <!-- Desktop Sidebar -->
            <div
                v-if="showDesktopSidebar && !props.fullscreen"
                ref="desktopSidebarRef"
                :class="[
                    'bg-white border-r border-slate-200 sticky top-0 h-screen overflow-y-auto overflow-x-hidden transition-[width] duration-200 ease-linear shrink-0 sidebar-scroll',
                    isDesktopSidebarOpen ? 'w-52 lg:w-60' : 'w-0 overflow-hidden border-r-0',
                ]"
            >
                <div class="px-3 py-5">
                    <div class="mb-5 flex justify-center">
                        <img src="/logo-kasir-umkm.png?v=2" alt="Kasir UMKM by MaccaPOS" style="height:52px;width:auto" />
                    </div>
                    <div v-if="accessibleStores.length > 1" class="mb-5 pb-5 border-b border-slate-100">
                        <label
                            for="sidebar-active-store"
                            class="block text-[10px] font-black uppercase tracking-widest text-slate-400 mb-2"
                        >
                            {{ isOwner ? 'Outlet yang dikelola' : 'Toko aktif' }}
                        </label>
                        <select
                            id="sidebar-active-store"
                            class="w-full max-w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary/40 truncate"
                            :value="authUser?.store_id ?? ''"
                            @change="onSwitchStore"
                        >
                            <template v-for="grp in storeSelectGroups" :key="grp.label">
                                <optgroup :label="grp.label">
                                    <option v-for="s in grp.options" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </optgroup>
                            </template>
                        </select>
                        <p v-if="isOwner" class="mt-1.5 text-[11px] leading-snug text-slate-400">
                            Menu di bawah berlaku untuk outlet ini. Dashboard &amp; laporan bisa menampilkan semua outlet.
                        </p>
                    </div>
                    <MainMenu @close-mobile-menu="closeMobileMenu" />
                </div>
            </div>

            <!-- Mobile Sidebar Overlay -->
            <div 
                v-if="isMobileMenuOpen && !showDesktopSidebar" 
                class="lg:hidden fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-sm transition-opacity"
                @click="closeMobileMenu"
            ></div>

            <!-- Mobile Sidebar -->
            <div 
                v-if="!showDesktopSidebar"
                ref="mobileSidebarRef"
                :class="[
                    'lg:hidden fixed top-0 left-0 z-50 w-64 h-full bg-white transform transition-transform duration-300 ease-in-out shadow-2xl overflow-y-auto overflow-x-hidden sidebar-scroll',
                    isMobileMenuOpen ? 'translate-x-0' : '-translate-x-full'
                ]"
            >
                <div class="p-6">
                    <div class="relative flex items-center justify-center mb-8">
                        <div class="flex items-center justify-center">
                            <img src="/logo-kasir-umkm.png?v=2" alt="Kasir UMKM by MaccaPOS" style="height:58px;width:auto" />
                        </div>
                        <Button 
                            @click="closeMobileMenu" 
                            variant="ghost" 
                            size="sm"
                            class="absolute top-1/2 right-0 -translate-y-1/2 p-2 -mr-2 bg-slate-50 hover:bg-red-50 text-slate-400 hover:text-red-500 rounded-full"
                        >
                            <X class="h-4 w-4" />
                        </Button>
                    </div>

                    <div v-if="accessibleStores.length > 1" class="mb-6 pb-6 border-b border-slate-100">
                        <label
                            for="drawer-active-store"
                            class="block text-[10px] font-black uppercase tracking-widest text-slate-400 mb-2"
                        >
                            {{ isOwner ? 'Outlet yang dikelola' : 'Toko aktif' }}
                        </label>
                        <select
                            id="drawer-active-store"
                            class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm font-medium text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary/40"
                            :value="authUser?.store_id ?? ''"
                            @change="onSwitchStore"
                        >
                            <template v-for="grp in storeSelectGroups" :key="grp.label">
                                <optgroup :label="grp.label">
                                    <option v-for="s in grp.options" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </optgroup>
                            </template>
                        </select>
                        <p v-if="isOwner" class="mt-1.5 text-[11px] leading-snug text-slate-400">
                            Menu di bawah berlaku untuk outlet ini. Dashboard &amp; laporan bisa menampilkan semua outlet.
                        </p>
                    </div>

                    <MainMenu @close-mobile-menu="closeMobileMenu" />
                </div>
            </div>

            <!-- Main Content -->
            <div class="flex-1 lg:ml-0 overflow-x-hidden min-w-0">
                <!-- Desktop Header -->
                <!-- Tampil saat desktop sidebar terlihat (lg+ atau landscape di tablet) -->
                <div 
                    v-if="showDesktopSidebar && !props.fullscreen"
                    class="bg-white/80 backdrop-blur-md border-b border-slate-200/60 sticky top-0 z-10"
                >
                    <div class="max-w-7xl mx-auto px-4 lg:px-8">
                        <div class="flex items-center justify-between gap-3 h-16 lg:h-20">
                            <div class="flex items-center gap-3 lg:gap-4 min-w-0">
                                <!-- Tombol toggle sidebar desktop -->
                                <button
                                    @click="toggleDesktopSidebar"
                                    class="flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 shadow-sm hover:bg-slate-50 hover:text-slate-900 transition-colors shrink-0"
                                >
                                    <PanelLeft class="h-4 w-4" />
                                </button>
                                <h1 class="truncate text-xl lg:text-2xl font-black text-slate-900 tracking-tight">{{ title }}</h1>
                            </div>
                            <div class="flex shrink-0 items-center gap-3 lg:gap-6">
                                <ConnectionStatus :store-id="activeStoreId" :cashier-id="activeUserId" />
                                <DropdownMenu v-if="aiChatEnabled">
                                    <DropdownMenuTrigger as-child>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            class="relative size-10 rounded-2xl p-0 text-slate-600"
                                            title="Peringatan AI"
                                        >
                                            <Bell class="h-5 w-5" />
                                            <span
                                                v-if="unreadAiAlertCount > 0"
                                                class="absolute -right-1 -top-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white"
                                            >{{ unreadAiAlertCount > 99 ? '99+' : unreadAiAlertCount }}</span>
                                            <span class="sr-only">Peringatan AI</span>
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" class="z-[60] w-80 rounded-2xl border border-slate-200 p-2 shadow-lg">
                                        <p class="px-2 py-1.5 text-[10px] font-black uppercase tracking-widest text-slate-400">Peringatan AI</p>
                                        <p v-if="!aiAlerts.length" class="px-2 py-6 text-center text-sm text-slate-400">Belum ada peringatan.</p>
                                        <button
                                            v-for="alert in aiAlerts"
                                            :key="alert.id"
                                            type="button"
                                            class="flex w-full items-start gap-2 rounded-xl px-2 py-2 text-left hover:bg-slate-50"
                                            @click="openAiAlert(alert)"
                                        >
                                            <span class="mt-1.5 size-2 shrink-0 rounded-full" :class="alert.is_read ? 'bg-slate-300' : 'bg-red-500'"></span>
                                            <span class="min-w-0 flex-1">
                                                <span class="block truncate text-sm font-bold text-slate-800">{{ alert.title }}</span>
                                                <span class="mt-0.5 line-clamp-2 block text-xs leading-relaxed text-slate-500">{{ alert.message }}</span>
                                            </span>
                                        </button>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                                <Button
                                    v-if="pendingIncomingCount > 0"
                                    variant="ghost"
                                    size="sm"
                                    class="relative size-10 rounded-2xl p-0 text-orange-600"
                                    title="Pesanan masuk"
                                    @click="openIncomingOrders"
                                >
                                    <Bell class="h-5 w-5" />
                                    <span class="absolute -right-1 -top-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] font-bold leading-5 text-white">{{ pendingIncomingCount > 99 ? '99+' : pendingIncomingCount }}</span>
                                    <span class="sr-only">{{ pendingIncomingCount }} pesanan masuk</span>
                                </Button>
                                <slot name="header-actions" />
                                
                                <div v-if="authUser" class="flex items-center gap-3 border-l border-slate-200 pl-3 lg:pl-6">
                                    <div class="hidden text-right lg:block">
                                        <p class="text-sm font-bold text-slate-800">{{ authUser.name }}</p>
                                    </div>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                class="relative h-10 gap-2 rounded-2xl px-1.5 hover:bg-slate-100"
                                            >
                                                <Avatar class="size-10 overflow-hidden rounded-2xl border border-slate-200">
                                                    <AvatarImage
                                                        :src="resolveProfileImageSrc(authUser.avatar)"
                                                        :alt="authUser.name"
                                                    />
                                                    <AvatarFallback
                                                        class="rounded-2xl bg-primary/10 text-sm font-bold text-primary"
                                                    >
                                                        {{ getInitials(authUser.name) }}
                                                    </AvatarFallback>
                                                </Avatar>
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            class="w-64 rounded-2xl border border-slate-200 p-2 shadow-lg"
                                        >
                                            <UserMenuContent :user="authUser" />
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Page Body Content — jarak konsisten di bawah header (mobile & desktop) -->
                <div
                    :class="[
                        props.fullscreen
                            ? ''
                            : `max-w-7xl px-4 sm:px-6 lg:px-8 pt-5 sm:pt-6 lg:pt-8 lg:pb-8 ${props.hideBottomNav ? 'pb-6' : 'pb-24'}`,
                        showDesktopSidebar && !props.fullscreen ? 'ml-auto' : 'mx-auto',
                    ]"
                >
                    <UnclosedPeriodBanner v-if="!props.fullscreen" />
                    <slot />
                </div>
            </div>
        </div>

        <!-- Mobile Bottom Nav: bar berlekuk, tombol tengah mengambang di dalam lekukan -->
        <!-- Disembunyikan di mode landscape pada mobile/tablet -->
        <div
            ref="bottomNavRef"
            class="lg:hidden fixed bottom-0 left-0 right-0 z-30 selection:bg-transparent transition-opacity duration-200"
            :class="{
                'opacity-0 pointer-events-none': (isLandscape && isMobileOrTablet) || props.fullscreen,
                hidden: props.hideBottomNav || showDesktopSidebar,
            }"
        >
            <!-- Latar bar (bentuk dihitung dari lebar layar) -->
            <svg
                v-if="bottomNavPath"
                class="pointer-events-none absolute inset-0 h-full w-full overflow-visible drop-shadow-[0_-6px_14px_rgba(15,23,42,0.08)]"
                aria-hidden="true"
            >
                <path :d="bottomNavPath" class="fill-white stroke-slate-200/80" stroke-width="1" />
            </svg>

            <!-- Owner Mobile Nav -->
            <div v-if="isOwner" class="relative flex items-center h-20 px-1 sm:px-6">
                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/owner/dashboard" variant="ghost" :class="bottomNavItem(isCurrentRoute('/owner/dashboard'))">
                        <Crown class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Dashboard</span>
                    </Button>
                    <!-- SDM (absensi & gaji) menggantikan Produk bila modul absensi aktif; badge = pengajuan menunggu -->
                    <Button
                        v-if="ownerHrEnabled"
                        :as="Link"
                        :href="ownerHrHref"
                        variant="ghost"
                        :class="bottomNavItem(isCurrentRoute('/attendance') || isCurrentRoute('/payroll'))"
                    >
                        <UsersRound class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">SDM</span>
                        <span
                            v-if="ownerHrPending > 0"
                            class="absolute right-2 top-1.5 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-red-500 px-1 text-[9px] font-black text-white"
                        >
                            {{ ownerHrPending > 99 ? '99+' : ownerHrPending }}
                        </span>
                    </Button>
                    <Button v-else :as="Link" href="/products" variant="ghost" :class="bottomNavItem(isCurrentRoute('/products'))">
                        <Package class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Produk</span>
                    </Button>
                </div>

                <!-- Ruang untuk lekukan + tombol Kasir (owner juga bisa berjualan) -->
                <div v-if="canPos" class="w-[88px] shrink-0" aria-hidden="true"></div>
                <div v-if="canPos" class="absolute left-1/2 -top-6 -translate-x-1/2">
                    <Button
                        :as="Link"
                        :href="laundryEnabled ? '/laundry-orders' : '/pos'"
                        :aria-label="laundryEnabled ? 'Order laundry' : 'Kasir'"
                        :class="[bottomNavCenter, bottomNavCenterPrimary]"
                    >
                        <Shirt v-if="laundryEnabled" class="!h-6 !w-6" />
                        <ShoppingCart v-else class="!h-6 !w-6" />
                    </Button>
                </div>

                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/reports" variant="ghost" :class="bottomNavItem(isCurrentRoute('/reports'))">
                        <BarChart3 class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Laporan</span>
                    </Button>
                    <Button :as="Link" href="/settings" variant="ghost" :class="bottomNavItem(isCurrentRoute('/settings'))">
                        <Settings class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Pengaturan</span>
                    </Button>
                </div>
            </div>

            <!-- Non-Owner Mobile Nav -->
            <!-- Kasir: 5 menu (dinamis berdasarkan status modul absensi) -->
            <div v-else-if="isCashier" class="relative flex items-center h-20 px-1 sm:px-6">
                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/dashboard" variant="ghost" :class="bottomNavItem(isCurrentRoute('/dashboard'))">
                        <Home class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Beranda</span>
                    </Button>
                    <!-- Absensi: tampil jika modul aktif -->
                    <Button v-if="attendanceEnabled" :as="Link" href="/attendance" variant="ghost" :class="bottomNavItem(isCurrentRoute('/attendance'))">
                        <CalendarCheck class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Absensi</span>
                    </Button>
                    <!-- Shift: tampil jika modul absensi tidak aktif -->
                    <Button v-else :as="Link" href="/cash-shifts" variant="ghost" :class="bottomNavItem(isCurrentRoute('/cash-shifts'))">
                        <Clock class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Shift</span>
                    </Button>
                </div>

                <!-- Ruang untuk lekukan -->
                <div class="w-[88px] shrink-0" aria-hidden="true"></div>

                <!-- POS (tombol mengambang di lekukan) -->
                <div class="absolute left-1/2 -top-6 -translate-x-1/2">
                    <Button :as="Link" href="/pos" aria-label="Kasir" :class="[bottomNavCenter, bottomNavCenterPrimary]">
                        <ShoppingCart class="!h-6 !w-6" />
                    </Button>
                </div>

                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/pos/transactions" variant="ghost" :class="bottomNavItem(isCurrentRoute('/pos/transactions'))">
                        <ReceiptText class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Riwayat</span>
                    </Button>
                    <!-- Absensi aktif: Setelan diganti Stok agar tetap 5 menu -->
                    <Button v-if="attendanceEnabled" :as="Link" href="/stock-overview" variant="ghost" :class="bottomNavItem(isCurrentRoute('/stock-overview'))">
                        <History class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Stok</span>
                    </Button>
                    <!-- Absensi tidak aktif: tampilkan Setelan -->
                    <Button v-else :as="Link" href="/settings" variant="ghost" :class="bottomNavItem(isCurrentRoute('/settings'))">
                        <Settings class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Setelan</span>
                    </Button>
                </div>
            </div>

            <!-- Admin gudang: Beranda · Stok · Transfer (tengah) · Opname · Riwayat -->
            <div v-else-if="isWarehouseStaff" class="relative flex items-center h-20 px-1 sm:px-6">
                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/dashboard" variant="ghost" :class="bottomNavItem(isCurrentRoute('/dashboard'))">
                        <Home class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Beranda</span>
                    </Button>
                    <Button v-if="menuAllowed('stock_overview')" :as="Link" href="/stock-overview" variant="ghost" :class="bottomNavItem(isCurrentRoute('/stock-overview'))">
                        <Boxes class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Stok</span>
                    </Button>
                </div>

                <!-- Ruang untuk lekukan -->
                <div v-if="menuAllowed('stock_transfers')" class="w-[88px] shrink-0" aria-hidden="true"></div>

                <!-- Transfer stok (tombol tengah), dengan penanda kiriman yang menunggu diterima -->
                <div v-if="menuAllowed('stock_transfers')" class="absolute left-1/2 -top-6 flex -translate-x-1/2 flex-col items-center">
                    <Button
                        :as="Link"
                        href="/stock-transfers"
                        aria-label="Transfer stok"
                        :class="[bottomNavCenter, bottomNavCenterPrimary]"
                    >
                        <ArrowRightLeft class="!h-6 !w-6" />
                        <span
                            v-if="incomingTransfers > 0"
                            class="absolute -top-1 -right-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white"
                        >{{ incomingTransfers }}</span>
                    </Button>
                    <span class="mt-3 text-[10px] font-bold text-slate-600">Transfer</span>
                </div>

                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button v-if="menuAllowed('stock_opnames')" :as="Link" href="/stock-opnames" variant="ghost" :class="bottomNavItem(isCurrentRoute('/stock-opnames'))">
                        <ClipboardCheck class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Opname</span>
                    </Button>
                    <Button v-if="menuAllowed('stock_movements')" :as="Link" href="/stock-movements" variant="ghost" :class="bottomNavItem(isCurrentRoute('/stock-movements'))">
                        <History class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Riwayat</span>
                    </Button>
                </div>
            </div>

            <!-- Non-Kasir / Non-Owner: footer default -->
            <div v-else-if="!isOwner" class="relative flex items-center h-20 px-1 sm:px-6">
                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button :as="Link" href="/dashboard" variant="ghost" :class="bottomNavItem(isCurrentRoute('/dashboard'))">
                        <Home class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Beranda</span>
                    </Button>
                    <Button
                        v-if="canInventory"
                        :as="Link"
                        href="/products"
                        variant="ghost"
                        :class="bottomNavItem(isCurrentRoute('/products'))"
                    >
                        <Package class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Produk</span>
                    </Button>
                </div>

                <!-- Ruang untuk lekukan -->
                <div v-if="hasCenterAction" class="w-[88px] shrink-0" aria-hidden="true"></div>

                <!-- POS (kasir/manajer/admin) atau pintu stok (admin gudang) -->
                <div class="absolute left-1/2 -top-6 -translate-x-1/2">
                    <Button
                        v-if="canPos && laundryEnabled"
                        :as="Link"
                        href="/laundry-orders"
                        aria-label="Order laundry"
                        :class="[bottomNavCenter, bottomNavCenterPrimary]"
                    >
                        <Shirt class="!h-6 !w-6" />
                    </Button>
                    <Button
                        v-else-if="canPos"
                        :as="Link"
                        href="/pos"
                        aria-label="Kasir"
                        :class="[bottomNavCenter, bottomNavCenterPrimary]"
                    >
                        <ShoppingCart class="!h-6 !w-6" />
                    </Button>
                    <Button
                        v-else-if="canInventory"
                        :as="Link"
                        href="/stock-movements"
                        aria-label="Riwayat stok"
                        :class="[bottomNavCenter, 'bg-slate-800 hover:bg-slate-900']"
                    >
                        <History class="!h-6 !w-6" />
                    </Button>
                </div>

                <div class="flex min-w-0 flex-1 items-center justify-evenly">
                    <Button
                        v-if="canBackoffice"
                        :as="Link"
                        href="/customers"
                        variant="ghost"
                        :class="bottomNavItem(isCurrentRoute('/customers'))"
                    >
                        <Users class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Member</span>
                    </Button>
                    <Button
                        v-if="canBackoffice"
                        :as="Link"
                        href="/reports"
                        variant="ghost"
                        :class="bottomNavItem(isCurrentRoute('/reports'))"
                    >
                        <BarChart3 class="!h-6 !w-6 mb-1" />
                        <span class="text-[10px] font-bold">Laporan</span>
                    </Button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.sidebar-scroll {
    -ms-overflow-style: none;
    scrollbar-width: none;
}
.sidebar-scroll::-webkit-scrollbar {
    display: none;
}
</style>
