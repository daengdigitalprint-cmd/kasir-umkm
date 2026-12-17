<script setup lang="ts">
import BarcodeScanner from '@/components/BarcodeScanner.vue';
import PinLoginModal from '@/components/CashierPin/PinLoginModal.vue';
import ThermalReceiptStruk from '@/components/pos/ThermalReceiptStruk.vue';
import KitchenReadyNotice from '@/components/pos/KitchenReadyNotice.vue';
import StampCardPicker from '@/components/pos/StampCardPicker.vue';
import type { StampCardCustomer, StampReceiptSummary } from '@/composables/useStampCard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { queueOfflineSale, setOfflineCashierId, useOfflineSync } from '@/composables/useOfflineSync';
import { useCustomerDisplay } from '@/composables/useCustomerDisplay';
import { useAllowsAdvancedRetail } from '@/composables/usePlanLimits';
import { usePrinter, type PrinterRole } from '@/composables/usePrinter';
import { useProductCache } from '@/composables/useProductCache';
import WeighSheet, { type WeighSheetResult } from '@/components/pos/WeighSheet.vue';
import AdminLayout from '@/layouts/AdminLayout.vue';
import { imageUrlToEscPosRaster, printableDotsFor, receiptLinesToEscPos } from '@/lib/escPosEncode';
import { printKitchenTicket } from '@/lib/kitchenTicketPrint';
import { printCupLabels } from '@/lib/cupLabelPrint';
import { getCachedProducts } from '@/lib/offlineDb';
import { resolveOnlinePrice } from '@/lib/onlinePrices';
import { buildKotPlainLines, buildReceiptPlainLinesFromPosResponse } from '@/lib/receiptPlainText';
import { scanFeedback } from '@/lib/scanFeedback';
import {
    confirmDialog,
    modalError,
    popupSuccessCenter,
    promptApprovalPin,
    promptFirstShift,
    toastError,
    toastInfo,
    toastSuccess,
    toastWarning,
} from '@/lib/swal';
import { mergeReceiptConfig, printThermalReceipt, type ReceiptConfig } from '@/lib/thermalReceipt';
import { dashboard } from '@/routes';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowLeft,
    ArrowRight,
    Banknote,
    Coins,
    Bell,
    CheckCircle2,
    ChefHat,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Circle,
    CircleDollarSign,
    Wallet,
    Clock,
    Flame,
    Loader2,
    MessageCircle,
    Minus,
    Package,
    Plus,
    Printer,
    ReceiptText,
    Save,
    ScanLine,
    Search,
    ShoppingBag,
    ShoppingCart,
    Smartphone,
    Split,
    Table2,
    Tag,
    Ticket,
    Trash2,
    WifiOff,
    X,
} from 'lucide-vue-next';
import { useBodyScrollLock } from 'reka-ui';
import Swal from 'sweetalert2';
import { ArrowUp } from 'lucide-vue-next';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';

interface ProductModifierOption {
    key: string;
    /** Teks di keranjang; opsi grup memakai awalan nama grup ("Gula: Sedikit"). */
    label: string;
    price: number;
    /** Teks di popup pilihan (tanpa awalan grup). */
    optionLabel?: string;
}

interface ProductModifierGroup {
    id: number;
    name: string;
    selection: 'single' | 'multiple';
    is_required: boolean;
    options?: Array<{ key: string; label: string; price: number | string }> | null;
}

/** Bagian di popup pilihan: satu grup, atau "Tambahan" untuk opsi khusus produk. */
interface ModifierPickerSection {
    id: string;
    name: string;
    single: boolean;
    required: boolean;
    options: ProductModifierOption[];
}

/** Kunci baris transaksi untuk catatan bebas per item (lihat ModifierOptions::NOTE_KEY). */
const ITEM_NOTE_KEY = '__note';
const ITEM_NOTE_MAX = 150;

interface ProductVariant {
    id: number;
    name: string;
    sku: string | null;
    barcode: string | null;
    price: number | string | null;
    wholesale_price?: number | string | null;
    /** Harga toko online per aplikasi (gofood/grabfood/shopeefood); kosong = harga toko. */
    online_prices?: Record<string, number | string | null> | null;
    stock_quantity: number;
}

interface ProductBundleItemRow {
    id: number;
    quantity: string | number;
    component_product_id: number;
    component_product_variant_id: number | null;
    component_product?: {
        id: number;
        name: string;
        sku?: string;
        stock_quantity: number;
        allows_decimal?: boolean;
        track_stock?: boolean;
        has_variants?: boolean;
        unlimited_stock?: boolean;
    };
    component_variant?: { id: number; name: string; stock_quantity: number } | null;
}

interface SaleConsumptionComponent {
    id: number;
    name: string;
    stock_quantity: number;
    track_stock: boolean;
    unlimited_stock: boolean;
    inventory_type: string;
    base_unit?: string | null;
}

interface SaleConsumption {
    id: number;
    product_variant_id: number | null;
    component_product_id: number;
    quantity: number;
    base_unit: string | null;
    sort_order: number;
    component?: SaleConsumptionComponent | null;
}

interface Product {
    id: number;
    name: string;
    price: number;
    wholesale_price?: number | string | null;
    /** Harga toko online per aplikasi (gofood/grabfood/shopeefood); kosong = harga toko. */
    online_prices?: Record<string, number | string | null> | null;
    stock_quantity: number;
    sku: string;
    barcode: string;
    category?: string | null;
    product_category_id?: number | null;
    inventory_type?: string | null;
    unit?: string | null;
    allows_decimal?: boolean;
    has_variants?: boolean;
    is_bundle?: boolean;
    track_stock?: boolean;
    unlimited_stock?: boolean;
    allow_negative_stock?: boolean;
    /** Stok Minimum produk; bila diisi, kasir menandai "Sisa N" saat stok mencapai batas ini. */
    min_stock_level?: number | string | null;
    bundle_items?: ProductBundleItemRow[];
    variants?: ProductVariant[];
    sale_consumptions?: SaleConsumption[];
    image_url?: string;
    modifier_options?: ProductModifierOption[] | null;
    modifier_groups?: ProductModifierGroup[] | null;
    pharmacy_sale_class?: string | null;
}

function stockNum(p: Product): number {
    return Number(p.stock_quantity);
}

function qtyStep(p: Product): number {
    return p.allows_decimal ? 0.25 : 1;
}

function roundCartQty(q: number, p: Product): number {
    if (!p.allows_decimal) {
        return Math.round(q);
    }
    return Math.round(q * 10000) / 10000;
}

function lteStock(qty: number, stock: number, decimal: boolean): boolean {
    const eps = decimal ? 1e-7 : 0;
    return qty <= stock + eps;
}

function formatCartQty(q: number, p: Product): string {
    if (!p.allows_decimal) {
        return String(Math.round(q));
    }
    const r = Math.round(q * 10000) / 10000;
    return String(r);
}

/** Badge stok: teks + warna + level. */
function stockDisplay(product: Product, variant: ProductVariant | null): { text: string; colorClass: string } {
    const stock = lineStock(product, variant);

    // Unlimited
    if (product.unlimited_stock) {
        return { text: 'Stok: Unlimited', colorClass: 'bg-emerald-100 text-emerald-700 border-emerald-200' };
    }

    // Produk tanpa track_stock (berbasis komponen)
    if (!product.track_stock && !product.is_bundle) {
        const rows = variant
            ? (product.sale_consumptions ?? []).filter((r) => r.product_variant_id === null || r.product_variant_id === variant.id)
            : (product.sale_consumptions ?? []).filter((r) => r.product_variant_id === null);
        const hasComponents = rows.some((r) => r.component && r.component.track_stock && !r.component.unlimited_stock);

        if (hasComponents) {
            if (stock <= 0) {
                return { text: 'Stok: Habis', colorClass: 'bg-red-100 text-red-700 border-red-200' };
            }
            if (stock <= 5) {
                return { text: `Sisa ${stock} porsi`, colorClass: 'bg-red-100 text-red-700 border-red-200' };
            }
            if (stock <= 20) {
                return { text: `Sisa ${stock} porsi`, colorClass: 'bg-amber-100 text-amber-700 border-amber-200' };
            }
            return { text: `Sisa ${stock} porsi`, colorClass: 'bg-emerald-100 text-emerald-700 border-emerald-200' };
        }
        return { text: 'Belum ada resep', colorClass: 'bg-slate-100 text-slate-500 border-slate-200' };
    }

    // Bundle
    if (product.is_bundle) {
        return {
            text: `Stok: ${formatCartQty(stock, product)}`,
            colorClass: stock > 0 ? 'bg-emerald-100 text-emerald-700 border-emerald-200' : 'bg-red-100 text-red-700 border-red-200',
        };
    }

    // Track stock biasa
    if (stock <= 0) {
        return { text: 'Stok: Habis', colorClass: 'bg-red-100 text-red-700 border-red-200' };
    }

    // Stok Minimum diatur pemilik → patokan menipis memakai angka itu, bukan ambang tetap.
    // Hanya untuk produk tanpa varian: stok varian dihitung sendiri-sendiri.
    const minLevel = variant ? 0 : Number(product.min_stock_level ?? 0);
    if (minLevel > 0) {
        const qty = `${formatCartQty(stock, product)}${product.unit ? ' ' + product.unit : ''}`;
        return stock <= minLevel
            ? { text: `Sisa ${qty}`, colorClass: 'bg-amber-100 text-amber-800 border-amber-300' }
            : { text: `Stok: ${qty}`, colorClass: 'bg-emerald-100 text-emerald-700 border-emerald-200' };
    }
    if (stock <= 5) {
        return {
            text: `Stok: ${formatCartQty(stock, product)}${product.unit ? ' ' + product.unit : ''}`,
            colorClass: 'bg-red-100 text-red-700 border-red-200',
        };
    }
    if (stock <= 20) {
        return {
            text: `Stok: ${formatCartQty(stock, product)}${product.unit ? ' ' + product.unit : ''}`,
            colorClass: 'bg-amber-100 text-amber-700 border-amber-200',
        };
    }
    return {
        text: `Stok: ${formatCartQty(stock, product)}${product.unit ? ' ' + product.unit : ''}`,
        colorClass: 'bg-emerald-100 text-emerald-700 border-emerald-200',
    };
}

/** Bagi total rupiah ke N bagian (sen bulat; jumlah = total). */
function splitTotalIntoRupiahShares(total: number, parts: number): number[] {
    if (parts < 2 || !Number.isFinite(total)) {
        return [];
    }
    const cents = Math.round(total * 100);
    const base = Math.floor(cents / parts);
    const rem = cents % parts;
    const out: number[] = [];
    for (let i = 0; i < parts; i++) {
        out.push((base + (i < rem ? 1 : 0)) / 100);
    }
    return out;
}

interface ActiveDiscount {
    id: number;
    name: string;
    code: string | null;
    type: string;
    value: string;
    buy_x?: number | null;
    get_y?: number | null;
    minimum_amount: string | null;
    applicable_products: number[] | null;
    applicable_categories: string[] | null;
}

interface CartItem {
    lineId: string;
    product: Product;
    variant: ProductVariant | null;
    quantity: number;
    subtotal: number;
    selectedModifiers: ProductModifierOption[];
    /** Catatan bebas kasir untuk item ini (mis. "es dipisah"). */
    note?: string;
    /** Diskon manual per baris (Rupiah), dibatasi maksimal sebesar subtotal baris. */
    lineDiscount?: number;
    /** Toko ikan: harga dasar per satuan hasil tawar (di bawah harga toko). */
    negoPrice?: number | null;
    /** Toko ikan: nominal yang diminta pembeli; berat mengikuti nominal ini. */
    targetAmount?: number | null;
}

interface PreOrderHydrationLine {
    product_id: number;
    product_variant_id: number | null;
    quantity: number;
    modifiers?: unknown;
}

interface PreOrderHydration {
    id: number;
    order_number: string;
    /** DP yang tercatat di pre-order; dipotong saat pelunasan di kasir. */
    deposit_received?: number;
    lines: PreOrderHydrationLine[];
}

interface CashShiftOpen {
    id: number;
    shift_number: string;
    opened_at: string | null;
    opening_cash: number;
    /** null untuk kasir (hitung buta). */
    expected_cash: number | null;
    expected_non_cash: number;
}

interface ProductCategory {
    id: number;
    name: string;
    sort_order: number;
}

interface Props {
    products: Product[];
    /** Bahan/komponen yang dipakai komponen menu, dikirim sekali lalu dipasangkan di klien. */
    saleComponents?: SaleConsumptionComponent[];
    popularProductIds: number[];
    /** Toko ikan: status kesegaran per id produk ('today' = jual hari ini, 'expired' = lewat). */
    freshness?: Record<string, 'today' | 'expired'>;
    /** F10: Pesanan Antar mandiri (kurir sendiri). */
    delivery?: { enabled: boolean; default_fee: number; /** Nama-nama kurir toko (tanpa akun). */ couriers: string[] };
    /** F8: produk pemicu → produk yang ditawarkan (kosong bila modul Saran Menu mati). */
    upsellMap?: Record<string, number[]> | number[];
    categories: ProductCategory[];
    store: {
        id: number;
        name: string;
        currency: string;
        tax_enabled: boolean;
        tax_rate: number;
        tax_name: string;
        business_type?: string;
        fnb_enabled?: boolean;
        fnb_order_types_enabled?: boolean;
        fnb_split_bill_enabled?: boolean;
        open_bill_enabled?: boolean;
        pharmacy_enabled?: boolean;
        barbershop_enabled?: boolean;
        barbers?: Array<{ id: number; name: string }>;
        default_service_charge_percent?: number;
        receipt?: ReceiptConfig;
        pos_show_barcode?: boolean;
        wholesale_enabled?: boolean;
        product_discount_enabled?: boolean;
        /** Kasir timbang: hanya toko berjenis usaha ikan. */
        fish_enabled?: boolean;
        online_sales_enabled?: boolean;
        online_price_enabled?: boolean;
        online_commission_gofood?: number;
        online_commission_grabfood?: number;
        online_commission_shopeefood?: number;
    };
    activeDiscounts?: ActiveDiscount[];
    businessTypeLabel?: string;
    preOrderHydration?: PreOrderHydration | null;
    cashShiftOpen?: CashShiftOpen | null;
    /** Toko belum pernah membuka shift: tawarkan buka shift langsung dari kasir. */
    firstShift?: boolean;
    /** Shift orang lain yang masih terbuka di outlet ini (menghalangi buka shift). */
    shiftHeldBy?: { user_name: string; opened_at: string | null; shift_number: string } | null;
    cashier_login_mode?: string;
    active_cashier?: { employee_id: number; employee_name: string; logged_in_at?: string } | null;
    cashiers?: Array<{ id: number; name: string; has_pin: boolean }>;
    accountingPeriodLock?: string | null;
}

const props = withDefaults(defineProps<Props>(), {
    popularProductIds: () => [],
    freshness: () => ({}),
    categories: () => [],
    activeDiscounts: () => [],
    businessTypeLabel: 'Umum',
    preOrderHydration: null,
    cashShiftOpen: null,
    shiftHeldBy: null,
    accountingPeriodLock: null,
});

/** "20 Nov, 09.19" untuk pesan shift yang masih dipegang orang lain. */
const shiftHeldSince = computed(() => {
    const iso = props.shiftHeldBy?.opened_at;
    return iso ? new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
});

/**
 * URL gambar produk yang gagal dimuat (file terhapus / rusak / 404).
 * Card produk & thumbnail keranjang lalu menampilkan ikon Package, bukan
 * ikon "gambar rusak" bawaan browser.
 */
const brokenImageUrls = ref<Set<string>>(new Set());
function hasProductImage(url?: string | null): url is string {
    return !!url && !brokenImageUrls.value.has(url);
}
function markImageBroken(url?: string | null): void {
    if (!url || brokenImageUrls.value.has(url)) return;
    // Set baru agar perubahan terdeteksi reaktif.
    brokenImageUrls.value = new Set(brokenImageUrls.value).add(url);
}

const allowsAdvancedRetail = useAllowsAdvancedRetail();
const page = usePage();
const scanMejaEnabled = computed(() => Boolean((page.props as { scan_meja_enabled?: boolean }).scan_meja_enabled));
const receivablesEnabled = computed(() => Boolean((page.props as { receivables_enabled?: boolean }).receivables_enabled));
/** Modul Open Bill: aktif untuk F&B atau toko yang mengaktifkannya di pengaturan. */
const openBillEnabled = computed(() => Boolean(props.store?.open_bill_enabled));
const pendingTableOrderCount = computed(() => Number((page.props as { pending_table_order_count?: number }).pending_table_order_count ?? 0));
/** Pesanan dari tautan pesan antar yang menunggu diterima (0 bila modulnya mati). */
const pendingDeliveryOrderCount = computed(() => Number((page.props as { pending_delivery_order_count?: number }).pending_delivery_order_count ?? 0));
/** Semua pesanan online yang menunggu ditanggapi kasir: scan meja + pesan antar. */
const pendingIncomingCount = computed(() => (scanMejaEnabled.value ? pendingTableOrderCount.value : 0) + pendingDeliveryOrderCount.value);
/** Lonceng membuka daftar yang punya pesanan menunggu; pesanan meja didahulukan. */
const incomingOrdersHref = computed(() => (scanMejaEnabled.value && pendingTableOrderCount.value > 0 ? '/table-orders' : '/deliveries?status=pending'));
/** Local reactive copy — diinisialisasi dari prop, bisa di-update via refreshCashShift(). */
const cashShiftOpen = ref(props.cashShiftOpen ?? null);

// PIN Login integration
const cashierLoginMode = computed(() => props.cashier_login_mode ?? 'email');
const activeCashier = computed(() => props.active_cashier ?? null);
const cashierList = computed(() => props.cashiers ?? []);

const showPinLogin = computed(() => {
    if (cashierLoginMode.value !== 'pin') return false;
    if (activeCashier.value) return false;
    return true;
});

function onPinLoginSuccess() {
    router.reload({
        only: ['active_cashier', 'cashiers', 'cashShiftOpen'],
        onFinish: () => {
            // Sync ref lokal dari props yang baru di-reload
            cashShiftOpen.value = props.cashShiftOpen ?? null;
            // Update cashierId untuk transaksi offline sesuai kasir yang baru login.
            setOfflineCashierId(activeCashier.value?.employee_id ?? 0);
            void requireOpenCashShift();
        },
    });
}

function onPinLoginClose() {
    // User batal login kasir → kembali ke dashboard.
    router.visit(dashboard());
}

async function requireOpenCashShift(): Promise<boolean> {
    if (!allowsAdvancedRetail.value || cashShiftOpen.value) {
        return true;
    }

    // Skip saat PIN login modal masih aktif
    if (showPinLogin.value) {
        return false;
    }

    const held = props.shiftHeldBy;

    // Shift pertama toko: buka langsung di sini (modal awal boleh 0), tanpa pindah ke halaman Shift.
    if (!held && props.firstShift) {
        const openingCash = await promptFirstShift();
        if (openingCash !== null) {
            router.post('/cash-shifts/open', { opening_cash: openingCash }, { preserveScroll: true });
        }
        return false;
    }

    const shouldOpenShift = held
        ? await confirmDialog(
              'Shift masih dipakai',
              `Shift ${held.shift_number} masih dibuka oleh ${held.user_name}${shiftHeldSince.value ? ' sejak ' + shiftHeldSince.value : ''}. ` +
                  `Minta ${held.user_name} atau admin menutup shift itu dulu, lalu Anda bisa membuka shift sendiri.`,
              { confirmText: 'Lihat shift', cancelText: 'Tutup', icon: 'info' },
          )
        : await confirmDialog('Shift kasir belum dibuka', 'Silakan buka shift kasir terlebih dahulu sebelum melakukan transaksi.', {
              confirmText: 'Buka Kasir',
              cancelText: 'Nanti',
              icon: 'warning',
          });
    if (shouldOpenShift) {
        router.visit('/cash-shifts');
    }

    return false;
}

async function requireOpenAccountingPeriod(): Promise<boolean> {
    if (!props.accountingPeriodLock) {
        return true;
    }
    await modalError('Periode akuntansi tertutup', props.accountingPeriodLock);
    return false;
}

onMounted(() => {
    void requireOpenCashShift();
});

// ─── Cash Shift Close ───
/** Navigasi langsung ke /cash-shifts di semua mode (landscape & potret). */
function closeShiftHandler() {
    router.visit('/cash-shifts', { replace: true });
}

// ─── Offline mode
const { isOnline, pendingCount, isSyncing, syncNow, refreshPendingCount } = useOfflineSync({
    storeId: props.store?.id ?? null,
    cashierId: activeCashier.value?.employee_id ?? 0,
});

// ─── Auto-refresh XSRF-TOKEN cookie setiap 30 menit untuk mencegah token kadaluarsa
// Menggunakan HEAD request ke root (/) — route web selalu ada dan secara otomatis
// mengirim ulang XSRF-TOKEN cookie (tanpa Sanctum).
let csrfRefreshInterval: ReturnType<typeof setInterval> | null = null;
onMounted(() => {
    csrfRefreshInterval = setInterval(
        () => {
            fetch('/', { method: 'HEAD', credentials: 'same-origin' })
                .then(() => {
                    if (import.meta.env.DEV) console.log('XSRF cookie refreshed');
                })
                .catch((e) => {
                    if (import.meta.env.DEV) console.warn('Failed to refresh XSRF cookie', e);
                });
        },
        30 * 60 * 1000,
    ); // 30 menit
});

onUnmounted(() => {
    if (csrfRefreshInterval) {
        clearInterval(csrfRefreshInterval);
    }
});

// ─── Printer Bluetooth (terpusat: Android SPP + browser BLE fallback)
const {
    isAvailable: canPrintBluetooth,
    isConnected: isPrinterConnected,
    isKitchenConnected: isKitchenPrinterConnected,
    isPrinting: isPrinterPrinting,
    initialize: initializePrinter,
    printEscPosBytes,
    kickDrawer,
} = usePrinter();

/** Printer untuk KOT: printer Dapur bila terhubung, kalau tidak printer Kasir. null = belum ada printer Bluetooth. */
const kotPrinterRole = (): PrinterRole | null => (isKitchenPrinterConnected.value ? 'kitchen' : isPrinterConnected.value ? 'cashier' : null);

/**
 * Komponen menu dikirim server sekali sebagai daftar terpisah (satu bahan dipakai
 * banyak menu). Di sini daftar itu dipasangkan kembali ke tiap baris konsumsi
 * supaya seluruh logika stok di halaman ini tetap membaca `consumption.component`.
 */
const saleComponentsById = computed(() => {
    const map = new Map<number, SaleConsumptionComponent>();
    for (const component of props.saleComponents ?? []) {
        map.set(component.id, component);
    }
    return map;
});

function hydrateSaleComponents<T extends { sale_consumptions?: SaleConsumption[] | null }>(list: T[]): T[] {
    const map = saleComponentsById.value;
    if (map.size === 0) return list;

    for (const product of list) {
        for (const consumption of product.sale_consumptions ?? []) {
            if (!consumption.component) {
                consumption.component = map.get(consumption.component_product_id) ?? null;
            }
        }
    }
    return list;
}

const localProducts = ref<any[]>(hydrateSaleComponents(props.products || []));
const { syncCatalog } = useProductCache();

// Sinkronisasi produk: gunakan data fresh dari server saat online,
// cache IndexedDB hanya sebagai fallback offline.
onMounted(async () => {
    void initializePrinter();

    // Muat jumlah open bills untuk badge topbar (hanya toko F&B)
    if (props.store?.fnb_enabled && isOnline.value) {
        void fetchOpenBills();
    }

    if (isOnline.value) {
        // Online: sync cache di background untuk mode offline nanti
        syncCatalog(props.store?.id).catch(() => {});

        // Tapi tampilkan data fresh dari server (props.products)
        // karena props punya field terbaru (unlimited_stock, dll)
        if (props.products && props.products.length > 0) {
            localProducts.value = hydrateSaleComponents(props.products);
        }
    } else {
        // Offline: gunakan cache IndexedDB
        const cached = await getCachedProducts(props.store?.id);
        if (cached && cached.length > 0) {
            localProducts.value = cached;
        } else if (props.products && props.products.length > 0) {
            localProducts.value = hydrateSaleComponents(props.products);
        }
    }
});

const cart = ref<CartItem[]>([]);
/** Keranjang sebagai bottom sheet di layar mobile (di desktop selalu tampil sebagai sidebar). */
const cartSheetOpen = ref(false);
/**
 * Alur checkout multi-step sebagai popup modal.
 * - false: modal checkout tertutup (tampil keranjang).
 * - true: modal checkout terbuka, gunakan `paymentStep` untuk step aktif.
 */
const checkoutOpen = ref(false);
/** Step aktif di dalam modal checkout: 'method' → 'pay'. */
const paymentStep = ref<'method' | 'pay'>('method');
const activePreOrderId = ref<number | null>(null);
const activePreOrderNumber = ref<string | null>(null);
/** Keranjang dimuat dari Open Bill (bukan pre-order): kotak keterangan pre-order tidak ditampilkan. */
const activeFromOpenBill = ref(false);
/** Nilai DP dari pre-order (raw); dipakai hitung sisa bayar. */
const preOrderDepositReceived = ref(0);

/**
 * Lepas keranjang dari open bill / pre-order yang sedang dimuat. Tanpa ini,
 * pembayaran berikutnya tetap diarahkan ke pesanan lama (mis. yang sudah
 * dibatalkan) dan ditolak server dengan "status: cancelled".
 */
function detachActiveOrder() {
    activePreOrderId.value = null;
    activePreOrderNumber.value = null;
    activeFromOpenBill.value = false;
    preOrderDepositReceived.value = 0;
}
const searchQuery = ref('');
// Versi debounced untuk filter grid — menghindari recompute + re-render tiap keystroke.
const searchQueryDebounced = ref('');
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null;
watch(searchQuery, (v) => {
    if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
    searchDebounceTimer = setTimeout(() => {
        searchQueryDebounced.value = v;
        searchDebounceTimer = null;
    }, 200);
});
/** Paksa nilai debounced menyamai input seketika (dipakai sebelum handleSearchEnter). */
function flushSearchDebounce() {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
        searchDebounceTimer = null;
    }
    searchQueryDebounced.value = searchQuery.value;
}

// ─── Fokus kolom isian ─────────────────────────────────────────────────────
// Kolom cari TIDAK difokuskan otomatis (saat halaman terbuka maupun setelah
// transaksi selesai); kasir memfokuskannya sendiri lewat klik atau F2. Scanner
// barcode tetap jalan tanpa fokus karena ditangkap BarcodeScanner mode keyboard.
// Kolom nominal tunai tetap siap diketik begitu langkah pembayaran terbuka.
const searchInputRef = ref<unknown>(null);
const cashInputRef = ref<unknown>(null);

/** Ambil elemen <input> asli dari template ref (komponen Input membungkus input). */
function resolveInputEl(candidate: unknown): HTMLInputElement | null {
    if (!candidate) return null;
    if (candidate instanceof HTMLInputElement) return candidate;
    const node = (candidate as { $el?: unknown }).$el ?? candidate;
    if (node instanceof HTMLInputElement) return node;
    if (node instanceof HTMLElement) return node.querySelector('input');
    return null;
}

/**
 * Perangkat berlayar sentuh (tablet/HP, juga laptop/PC kasir layar sentuh): fokus ke kolom isian
 * memunculkan keyboard layar. Sengaja tidak memakai `(pointer: coarse)` saja: tablet yang
 * disambungkan mouse/keyboard melaporkan penunjuk utama "fine" padahal keyboard layarnya tetap muncul.
 */
function isTouchScreen(): boolean {
    if (typeof window === 'undefined') return false;
    return (navigator.maxTouchPoints ?? 0) > 0 || window.matchMedia?.('(any-pointer: coarse)').matches === true;
}

/**
 * Hanya dipanggil dari pintasan keyboard fisik (F2/Esc) dengan `force`. Tanpa `force`,
 * layar sentuh dilewati supaya keyboard layar tidak muncul sendiri.
 */
function focusSearchInput(selectAll = false, force = false) {
    if (!force && isTouchScreen()) return;
    nextTick(() => {
        const el = resolveInputEl(searchInputRef.value);
        if (!el) return;
        el.focus();
        if (selectAll) el.select();
    });
}

/**
 * Di layar sentuh kolom nominal tidak difokuskan dan dibuat readonly: nominal diisi lewat numpad
 * di layar, jadi keyboard tablet/HP tidak muncul dan menutupi numpad. Keyboard fisik tetap bisa
 * dipakai lewat `handleCashKey`.
 */
function focusCashInput() {
    if (isTouchScreen()) return;
    nextTick(() => {
        const el = resolveInputEl(cashInputRef.value);
        if (!el) return;
        el.focus();
        el.select();
    });
}

// ─── Pintasan keyboard kasir ───────────────────────────────────────────────
// Pintasan hanya berlaku saat kursor tidak sedang berada di kolom isian, kecuali
// F2/F4/F8/Esc yang sengaja tetap aktif supaya kasir tidak perlu lepas keyboard.
// Scanner barcode tipe keyboard-wedge mengetik sangat cepat lalu menekan Enter;
// karena ia tidak memakai tombol fungsi, pintasan di sini tidak mengganggunya.
function isTypingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    if (target.isContentEditable) return true;
    const tag = target.tagName;
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
}

function anyOverlayOpen(): boolean {
    return (
        variantPickerOpen.value ||
        modifierPickerOpen.value ||
        weighSheetProduct.value !== null ||
        showInvoicePopup.value ||
        openBillsDrawerOpen.value ||
        saveOrderDrawerOpen.value
    );
}

function onPosKeydown(event: KeyboardEvent) {
    if (event.altKey || event.ctrlKey || event.metaKey) return;

    switch (event.key) {
        case 'F2':
            event.preventDefault();
            if (checkoutOpen.value) closeCheckout();
            focusSearchInput(true, true);
            return;

        case 'F4':
            event.preventDefault();
            if (checkoutOpen.value || anyOverlayOpen()) return;
            if (cart.value.length > 0) openCheckout();
            return;

        case 'F8':
            event.preventDefault();
            if (checkoutOpen.value || anyOverlayOpen()) return;
            if (cart.value.length > 0 && props.store?.open_bill_enabled) openSaveOrderDrawer();
            return;

        case 'Escape':
            if (checkoutOpen.value) {
                event.preventDefault();
                closeCheckout();
                focusSearchInput(false, true);
            }
            return;
    }

    // Langkah tunai: angka & Backspace dari keyboard fisik mengisi nominal tanpa perlu fokus ke
    // kolomnya (di layar sentuh kolom itu readonly supaya keyboard layar tidak muncul).
    if (checkoutOpen.value && paymentStep.value === 'pay' && !anyOverlayOpen()) {
        const cashEl = resolveInputEl(cashInputRef.value);
        const onReadonlyCash = cashEl !== null && event.target === cashEl && cashEl.readOnly;
        if ((onReadonlyCash || !isTypingTarget(event.target)) && handleCashKey(event)) return;
    }

    // Sisanya hanya saat kasir tidak sedang mengetik di kolom isian.
    if (isTypingTarget(event.target) || anyOverlayOpen()) return;

    if (checkoutOpen.value) {
        // Di langkah tunai, Enter = bayar dengan nominal saat ini.
        if (event.key === 'Enter' && paymentStep.value === 'pay') {
            event.preventDefault();
            submitFromCashInput();
        }
        return;
    }

    const lastLine = cart.value[cart.value.length - 1];
    if (!lastLine) return;

    if (event.key === '+') {
        event.preventDefault();
        updateQuantity(lastLine.lineId, lastLine.quantity + qtyStep(lastLine.product));
    } else if (event.key === '-') {
        event.preventDefault();
        updateQuantity(lastLine.lineId, lastLine.quantity - qtyStep(lastLine.product));
    } else if (event.key === 'Delete') {
        event.preventDefault();
        removeFromCart(lastLine.lineId);
    }
}

onMounted(() => {
    window.addEventListener('keydown', onPosKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', onPosKeydown);
});

/** Open Bills (Order Hold) state */
const openBillsDrawerOpen = ref(false);
const openBills = ref<OpenBill[]>([]);
const openBillsLoading = ref(false);
const openBillsSearch = ref('');
const openBillsSelectedId = ref<number | null>(null);

/** Pesanan meja (menu digital) yang sudah diterima tetapi belum dibayar — tampil di panel Open Bill. */
interface TableUnpaidOrder {
    id: number;
    transaction_number: string;
    table_reference: string | null;
    customer_name: string | null;
    payment_method: string | null;
    total_amount: number;
    items_count: number;
    items: { product_name: string; quantity: number }[];
    kitchen_status: string | null;
    elapsed_minutes: number;
}
const tableUnpaid = ref<TableUnpaidOrder[]>([]);
const tableUnpaidLoading = ref(false);
const unpaidTableOrderCount = computed(() => Number((page.props as { unpaid_table_order_count?: number }).unpaid_table_order_count ?? 0));
const tablePayTarget = ref<TableUnpaidOrder | null>(null);
const tablePayMethod = ref('cash');
const tablePayCash = ref('');
const tablePaySubmitting = ref(false);
// Sama dengan pilihan metode di layar bayar POS.
const tablePayMethods = [
    { value: 'cash', label: 'Tunai', icon: Banknote },
    { value: 'ewallet', label: 'E-Wallet', icon: Smartphone },
    { value: 'other', label: 'Lainnya', icon: CircleDollarSign },
];
interface OpenBill {
    id: number;
    transaction_number: string;
    table_reference: string | null;
    customer_name: string | null;
    order_type: string | null;
    items_count: number;
    total_amount: number;
    created_at: string;
    elapsed_minutes: number;
}
interface SaveOrderForm {
    items: Array<{
        product_id: number;
        product_variant_id: number | null;
        quantity: number;
        unit_price: number;
        modifiers: any[];
        notes?: string | null;
        /** Hanya untuk ringkasan di dialog (server memakai nama dari katalog). */
        product_name?: string;
        variant_label?: string | null;
    }>;
    order_type: 'dine_in' | 'takeaway' | 'delivery' | '';
    table_reference: string;
    customer_name: string;
    notes: string;
    print_kot: boolean;
}
const saveOrderDrawerOpen = ref(false);
const saveOrderForm = ref<SaveOrderForm>({
    items: [],
    order_type: '',
    table_reference: '',
    customer_name: '',
    notes: '',
    print_kot: true,
});
const saveOrderLoading = ref(false);

onUnmounted(() => {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
        searchDebounceTimer = null;
    }
});
const activeCategoryId = ref<number | null>(null);
const categoryScrollRef = ref<HTMLDivElement | null>(null);
const categoryCanScrollLeft = ref(false);
const categoryCanScrollRight = ref(false);

function checkCategoryScroll() {
    const el = categoryScrollRef.value;
    if (!el) return;
    categoryCanScrollLeft.value = el.scrollLeft > 2;
    categoryCanScrollRight.value = el.scrollLeft < el.scrollWidth - el.clientWidth - 2;
}
function scrollCategory(dir: 'left' | 'right') {
    const el = categoryScrollRef.value;
    if (!el) return;
    el.scrollBy({ left: dir === 'left' ? -200 : 200, behavior: 'smooth' });
    setTimeout(checkCategoryScroll, 350);
}

/** Ukuran potongan render grid produk — kasir menggulir, bukan berpindah halaman.
 *  Potongan dibuat kelipatan jumlah kolom supaya baris terakhir selalu rata.
 *  lg (≥1024px, 4 kolom): 24. 2xl (≥1536px, 5 kolom): 30. md ke bawah: 18. */
const isXlViewport = ref(false);
const is2XlViewport = ref(false);
const productChunkSize = computed(() => {
    if (is2XlViewport.value) return 30;
    if (isXlViewport.value) return 24;
    return 18;
});
let _xlMql: MediaQueryList | null = null;
let _2xlMql: MediaQueryList | null = null;
const _onXlChange = (e: MediaQueryListEvent) => {
    isXlViewport.value = e.matches;
    resetProductGridScroll();
};
const _on2XlChange = (e: MediaQueryListEvent) => {
    is2XlViewport.value = e.matches;
    resetProductGridScroll();
};
onMounted(() => {
    _xlMql = window.matchMedia('(min-width: 1024px)');
    isXlViewport.value = _xlMql.matches;
    _xlMql.addEventListener('change', _onXlChange);
    _2xlMql = window.matchMedia('(min-width: 1536px)');
    is2XlViewport.value = _2xlMql.matches;
    _2xlMql.addEventListener('change', _on2XlChange);
});
onUnmounted(() => {
    if (_xlMql) _xlMql.removeEventListener('change', _onXlChange);
    if (_2xlMql) _2xlMql.removeEventListener('change', _on2XlChange);
    if (productGridObserver) {
        productGridObserver.disconnect();
        productGridObserver = null;
    }
});

/** Berapa kartu yang sudah dirender; bertambah saat sentinel di bawah grid terlihat. */
const productVisibleCount = ref(24);
const productGridSentinel = ref<HTMLElement | null>(null);
let productGridObserver: IntersectionObserver | null = null;

/**
 * IntersectionObserver hanya memberi kabar saat keadaan BERUBAH. Bila sentinel masih terlihat
 * setelah satu potongan dimuat (layar besar, daftar pendek), tidak ada kabar lagi dan daftar
 * berhenti di tengah. Mengamati ulang memaksa pengecekan baru, sampai layar penuh atau produk habis.
 */
function recheckProductGridSentinel() {
    void nextTick(() => {
        const el = productGridSentinel.value;
        if (!el || !productGridObserver) return;
        productGridObserver.unobserve(el);
        productGridObserver.observe(el);
    });
}

function resetProductGridScroll() {
    productVisibleCount.value = productChunkSize.value;
    // Kategori/pencarian berganti saat daftar sudah digulir jauh: mulai lagi dari atas.
    const box = posProductScroller();
    if (box && box.scrollTop > 0) box.scrollTop = 0;
    recheckProductGridSentinel();
    // Posisi gulir diubah dari kode: perbarui tombol "ke atas" tanpa menunggu kejadian gulir.
    void nextTick(updateProductsBackToTop);
}

// ── Area gulir produk + tombol "ke atas" ──
/** Tablet/desktop: kartu produk bergulir sendiri. Ponsel: halamannya yang bergulir (null). */
function posProductScroller(): HTMLElement | null {
    const el = document.querySelector<HTMLElement>('[data-pos-product-scroll]');
    if (!el) return null;
    const overflow = getComputedStyle(el).overflowY;
    return overflow === 'auto' || overflow === 'scroll' ? el : null;
}
const showProductsBackToTop = ref(false);
const productsBackToTopStyle = ref<Record<string, string>>({});
let productScrollFrame = 0;
function updateProductsBackToTop() {
    productScrollFrame = 0;
    const box = posProductScroller();
    showProductsBackToTop.value = (box ? box.scrollTop : window.scrollY) > 500;
    posBarsStuck.value = !!box && box.scrollTop > 0;
    if (box) {
        // Di kiri bawah kartu produk: tombol "+" selalu ada di sisi kanan tiap kartu, jadi sisi kiri tidak
        // menghalangi apa pun. Tetap di dalam layar walau kartunya sedikit lebih tinggi daripada layar.
        const rect = box.getBoundingClientRect();
        const bottom = Math.min(rect.bottom, window.innerHeight);
        productsBackToTopStyle.value = { left: `${rect.left + 12}px`, top: `${bottom - 60}px` };
    } else {
        // Ponsel: kiri bawah, di atas bilah keranjang yang melayang.
        productsBackToTopStyle.value = { left: '12px', bottom: '168px' };
    }
}
function onAnyScrollForProducts() {
    if (!productScrollFrame) productScrollFrame = requestAnimationFrame(updateProductsBackToTop);
}
function scrollProductsToTop() {
    const box = posProductScroller();
    if (box) box.scrollTo({ top: 0, behavior: 'smooth' });
    else window.scrollTo({ top: 0, behavior: 'smooth' });
}
onMounted(() => {
    // capture: menangkap gulir dari kartu produk maupun halaman tanpa perlu ref ke komponennya.
    document.addEventListener('scroll', onAnyScrollForProducts, { capture: true, passive: true });
    window.addEventListener('resize', onAnyScrollForProducts, { passive: true });
});
onUnmounted(() => {
    document.removeEventListener('scroll', onAnyScrollForProducts, { capture: true });
    window.removeEventListener('resize', onAnyScrollForProducts);
    if (productScrollFrame) cancelAnimationFrame(productScrollFrame);
});
const paymentMethod = ref<string | null>(null);
const amountPaid = ref(0);
const customerName = ref('');
// Kartu stempel: pelanggan yang dipilih kasir lewat no. WA / QR (dikaitkan ke transaksi lewat ID).
const stampCardEnabled = computed(() => Boolean((page.props as { stamp_card_enabled?: boolean }).stamp_card_enabled));
const stampCustomer = ref<StampCardCustomer | null>(null);
watch(stampCustomer, (c, prev) => {
    if (c && (!customerName.value.trim() || customerName.value === prev?.name)) customerName.value = c.name;
    if (!c && prev && customerName.value === prev.name) customerName.value = '';
});
function notifyStamps(summary: StampReceiptSummary | null | undefined) {
    if (!summary || !summary.added) return;
    if (summary.new_rewards > 0) {
        void toastSuccess(`Kartu stempel penuh! Hadiah siap ditukar: ${summary.reward}`, 5000);
    } else {
        void toastSuccess(`+${summary.added} stempel (${summary.count}/${summary.target})`, 3500);
    }
}
const customerType = ref<'ecer' | 'grosir'>('ecer');

// ─── State kredit / piutang ───────────────────────────────────────────────
const isCredit = ref(false);
/** 'partial' = bayar sebagian, 'unpaid' = bayar nanti (selalu menghasilkan piutang) */
const settlementMode = ref<'partial' | 'unpaid'>('unpaid');
const creditCustomerId = ref<number | null>(null);
const creditCustomerName = ref('');
const creditCustomerSearch = ref('');
const creditCustomerResults = ref<Array<{ id: number; name: string; phone?: string }>>([]);
const creditCustomerLoading = ref(false);
const debtDueAt = ref('');

/**
 * Apakah metode yang dipilih memerlukan input nominal tunai (step 3)?
 * - Metode tunai non-kredit: input jumlah bayar di step 3.
 * - Kredit partial: input jumlah bayar parsial di step 3.
 * - Kredit unpaid & metode non-tunai: langsung proses pada step 2.
 */
const requiresCashInput = computed(
    () =>
        (!isCredit.value && paymentMethod.value === 'cash') ||
        (isSplitPayment.value && cashDue.value > 0) ||
        (isCredit.value && settlementMode.value === 'partial'),
);

// ─── Split tender (bagi pembayaran) ───────────────────────────────────────
/** Baris non-tunai; sisa tagihan dibayar tunai lewat numpad step 3. */
type SplitPaymentLine = { method: string; amount: number; reference: string };
const SPLIT_NON_CASH_METHODS = [
    { value: 'qris', label: 'QRIS' },
    { value: 'ewallet', label: 'E-Wallet' },
    { value: 'card', label: 'Kartu Debit/Kredit' },
    { value: 'bank_transfer', label: 'Transfer Bank' },
    { value: 'other', label: 'Lainnya' },
];
const SPLIT_MAX_NON_CASH_LINES = 4;
const splitNonCashLines = ref<SplitPaymentLine[]>([]);
const isSplitPayment = computed(() => !isCredit.value && paymentMethod.value === 'split');
const splitNonCashTotal = computed(() => splitNonCashLines.value.reduce((sum, line) => sum + (Number(line.amount) || 0), 0));
/** Porsi tagihan yang harus dibayar tunai (sama dengan sisa tagihan bila tidak split). */
const cashDue = computed(() => (isSplitPayment.value ? Math.max(0, balanceDue.value - splitNonCashTotal.value) : balanceDue.value));
const splitPaymentError = computed<string | null>(() => {
    if (!isSplitPayment.value) return null;
    if (splitNonCashLines.value.length === 0) return 'Tambahkan minimal satu pembayaran non-tunai.';
    if (splitNonCashLines.value.some((line) => !(Number(line.amount) > 0))) return 'Nominal setiap baris harus lebih dari nol.';
    if (splitNonCashTotal.value - balanceDue.value > 0.009) return 'Total non-tunai melebihi tagihan.';
    return null;
});

/** Metode di popup bayar: HP kisi 2×2, tablet/desktop satu baris. */
const checkoutPayMethods = [
    { value: 'cash', label: 'Tunai', icon: Banknote },
    { value: 'ewallet', label: 'E-Wallet', icon: Wallet },
    { value: 'other', label: 'Lainnya', icon: Coins },
    { value: 'split', label: 'Bagi Pembayaran', icon: Split },
] as const;
/** Tunai langsung lanjut ke input uang; bagi membuka rincian metode non-tunai. */
function pickCheckoutPayMethod(value: (typeof checkoutPayMethods)[number]['value']) {
    if (value === 'split') return startSplitPayment();
    paymentMethod.value = value;
    if (value === 'cash') confirmPaymentMethod();
}
function startSplitPayment() {
    paymentMethod.value = 'split';
    if (splitNonCashLines.value.length === 0) {
        splitNonCashLines.value = [{ method: 'qris', amount: 0, reference: '' }];
    }
}

function addSplitLine() {
    if (splitNonCashLines.value.length >= SPLIT_MAX_NON_CASH_LINES) return;
    const remaining = Math.max(0, balanceDue.value - splitNonCashTotal.value);
    splitNonCashLines.value.push({ method: 'ewallet', amount: remaining, reference: '' });
}

function removeSplitLine(index: number) {
    splitNonCashLines.value.splice(index, 1);
}

/** Nominal dengan pemisah ribuan (20000 → "20.000") agar kasir tidak salah baca jumlah nol. */
function formatNominalInput(value: number): string {
    return value > 0 ? Math.round(value).toLocaleString('id-ID') : '';
}

/** Ketikan nominal split: ambil digitnya saja, lalu tampilkan ulang berpemisah ribuan. */
function onSplitAmountInput(line: SplitPaymentLine, event: Event) {
    const el = event.target as HTMLInputElement;
    const digits = el.value.replace(/\D/g, '');
    line.amount = digits === '' ? 0 : Number(digits);
    // Tulis ulang langsung agar tetap berformat walau nilai reaktifnya tidak berubah (mis. ketik huruf).
    el.value = formatNominalInput(line.amount);
}

/** Field pembayaran untuk payload server: tunggal atau rincian split. */
function buildPaymentFields(): Record<string, unknown> {
    if (!isSplitPayment.value) {
        return { payment_method: paymentMethod.value, amount_paid: amountPaid.value };
    }
    const payments = splitNonCashLines.value.map((line) => ({
        method: line.method,
        amount: Number(line.amount),
        reference: line.reference.trim() || null,
    }));
    if (amountPaid.value > 0) {
        payments.push({ method: 'cash', amount: amountPaid.value, reference: null });
    }
    const dominant = payments.reduce((best, line) => (line.amount > best.amount ? line : best), payments[0]);
    return {
        payment_method: ['cash', 'card', 'ewallet', 'transfer', 'other'].includes(dominant.method) ? dominant.method : 'other',
        amount_paid: payments.reduce((sum, line) => sum + line.amount, 0),
        payments,
    };
}

/** Porsi tunai bersih (setelah kembalian) dari pembayaran yang sedang diproses. */
function currentCashPortion(): number {
    if (isCredit.value) return Math.min(amountPaid.value, balanceDue.value);
    if (isSplitPayment.value) return Math.min(amountPaid.value, cashDue.value);
    return paymentMethod.value === 'cash' ? balanceDue.value : 0;
}

/**
 * Dari step "method", lanjut ke step "pay" bila tunai, atau langsung proses
 * pembayaran untuk metode non-tunai / kredit.
 */
function confirmPaymentMethod() {
    if (!paymentMethod.value) return;
    if (splitPaymentError.value) return;
    if (isSplitPayment.value) {
        // Nominal tunai default = sisa tagihan setelah non-tunai.
        amountPaid.value = cashDue.value;
    }
    if (requiresCashInput.value) {
        paymentStep.value = 'pay';
        // Isi otomatis nominal pas saat pertama kali masuk step tunai.
        if (!amountPaid.value || amountPaid.value <= 0) {
            amountPaid.value = cashDue.value;
        }
        cashKeyReplaces.value = true;
        focusCashInput();
        return;
    }
    // Non-tunai / kredit: langsung proses tanpa step input nominal.
    processPayment();
}

/**
 * Buka popup modal checkout — mulai dari step metode pembayaran.
 */
function openCheckout() {
    if (cart.value.length === 0) return;
    checkoutOpen.value = true;
    paymentStep.value = 'method';
    paymentMethod.value = null;
    splitNonCashLines.value = [];
    amountPaid.value = 0;
    cartSheetOpen.value = false;
}

/**
 * Popup bayar dibuka tanpa memfokuskan kolom nama pelanggan: fokus otomatis ke kolom isian
 * memunculkan keyboard HP/tablet dan menutupi separuh popup. Fokus ditaruh di popupnya sendiri
 * supaya pintasan keyboard dan pembaca layar tetap bekerja.
 */
function onCheckoutAutoFocus(event: Event) {
    event.preventDefault();
    ((event.currentTarget ?? event.target) as HTMLElement | null)?.focus({ preventScroll: true });
}

/**
 * Tutup popup modal checkout dan kembali ke tampilan keranjang.
 */
function closeCheckout() {
    checkoutOpen.value = false;
    paymentStep.value = 'method';
}

// ─── State pendaftaran pelanggan baru dari POS ───────────────────────────
const creditCustomerCreating = ref(false);
const newCustomerName = ref('');
const newCustomerPhone = ref('');
const newCustomerCreating = ref(false);

/** Kembali ke mode lunas normal */
function resetCreditMode() {
    isCredit.value = false;
    settlementMode.value = 'unpaid';
    creditCustomerId.value = null;
    creditCustomerName.value = '';
    creditCustomerSearch.value = '';
    creditCustomerResults.value = [];
    debtDueAt.value = '';
    creditCustomerCreating.value = false;
    newCustomerName.value = '';
    newCustomerPhone.value = '';
    newCustomerCreating.value = false;
}

let _customerSearchTimer: ReturnType<typeof setTimeout> | null = null;
async function searchCreditCustomers(q: string) {
    if (_customerSearchTimer) clearTimeout(_customerSearchTimer);
    if (!q || q.length < 2) {
        creditCustomerResults.value = [];
        return;
    }
    _customerSearchTimer = setTimeout(async () => {
        creditCustomerLoading.value = true;
        try {
            const res = await fetch(`/customers/search?q=${encodeURIComponent(q)}&store_id=${props.store?.id ?? ''}`);
            if (res.ok) {
                const data = await res.json();
                creditCustomerResults.value = data.customers ?? data ?? [];
            }
        } catch {
            /* abaikan */
        } finally {
            creditCustomerLoading.value = false;
        }
    }, 300);
}

function selectCreditCustomer(c: { id: number; name: string; phone?: string }) {
    creditCustomerId.value = c.id;
    creditCustomerName.value = c.name;
    creditCustomerSearch.value = c.name;
    creditCustomerResults.value = [];
}

function closeCreditDropdown() {
    setTimeout(() => {
        creditCustomerResults.value = [];
    }, 200);
}

/** Buka form pendaftaran pelanggan baru, pre-fill nama dari pencarian */
function openNewCustomerForm() {
    newCustomerName.value = creditCustomerSearch.value.trim();
    newCustomerPhone.value = '';
    creditCustomerCreating.value = true;
    creditCustomerResults.value = [];
}

/** Daftarkan pelanggan baru via quick-store API lalu auto-select */
async function quickCreateCustomer() {
    const name = newCustomerName.value.trim();
    if (!name) return;
    newCustomerCreating.value = true;
    try {
        const res = await fetch('/customers/quick-store', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfTokenPos(),
                Accept: 'application/json',
            },
            body: JSON.stringify({
                name: name,
                phone: newCustomerPhone.value.trim() || null,
            }),
        });
        if (!res.ok) {
            const err = await res.json().catch(() => ({ message: 'Gagal mendaftarkan pelanggan.' }));
            throw new Error(err.message ?? 'Gagal mendaftarkan pelanggan.');
        }
        const data = await res.json();
        selectCreditCustomer(data.customer);
        creditCustomerCreating.value = false;
        newCustomerName.value = '';
        newCustomerPhone.value = '';
        toastSuccess('Pelanggan baru berhasil didaftarkan.', 3000);
    } catch (e: any) {
        await modalError('Gagal Mendaftarkan', e.message ?? 'Tidak dapat mendaftarkan pelanggan baru.');
    } finally {
        newCustomerCreating.value = false;
    }
}

// Saat mode kredit, amountPaid boleh 0 (bayar nanti) atau parsial
watch(settlementMode, (mode) => {
    if (mode === 'unpaid') {
        amountPaid.value = 0;
    }
    // 'partial' dibiarkan diisi manual
});

watch(isCredit, (val) => {
    if (!val) {
        resetCreditMode();
        amountPaid.value = balanceDue.value;
        paymentMethod.value = 'cash';
    } else {
        paymentMethod.value = 'credit';
        settlementMode.value = 'unpaid';
        amountPaid.value = 0;
    }
});

/** Apakah tombol Proses Pembayaran boleh ditekan saat kredit */
const creditReadyToProcess = computed(() => {
    if (!isCredit.value) return true;
    // Pelanggan belum dipilih BUKAN alasan untuk men-disable tombol:
    // kasir tetap bisa menekan tombol untuk dituntun memilih/mendaftarkan pelanggan.
    if (settlementMode.value === 'partial' && amountPaid.value <= 0) return false;
    return true;
});

/** Komentar: setter default tanggal jatuh tempo H+7 */
watch(
    isCredit,
    (val) => {
        if (val && !debtDueAt.value) {
            const d = new Date();
            d.setDate(d.getDate() + 7);
            debtDueAt.value = d.toISOString().slice(0, 10);
        }
    },
    { immediate: false },
);

/** Rujukan resep / catatan penjualan (Fase E — apotek). */
const pharmacySaleReference = ref('');
const prescription = ref({
    reference: '',
    number: '',
    patient_name: '',
    doctor_name: '',
    issued_at: '',
});
const isProcessingPayment = ref(false);

// Kunci idempotensi satu transaksi: dibuat sekali lalu dipakai ulang untuk setiap
// percobaan kirim. Kalau jaringan putus setelah server menyimpan, kiriman ulang
// mengembalikan transaksi yang sama alih-alih membuat transaksi kedua.
const posIdempotencyKey = ref<string | null>(null);

function currentIdempotencyKey(): string {
    if (!posIdempotencyKey.value) {
        posIdempotencyKey.value =
            typeof crypto !== 'undefined' && 'randomUUID' in crypto
                ? crypto.randomUUID()
                : `pos-${Date.now()}-${Math.random().toString(36).slice(2, 11)}`;
    }
    return posIdempotencyKey.value;
}
const discountCode = ref('');
const discountError = ref('');
const discountOpen = ref(false);
const voucherOpen = ref(false);
const appliedDiscount = ref<ActiveDiscount | null>(null);
const promoListOpen = ref(false);
const promoCoupons = computed(() => props.activeDiscounts.filter((d) => d.code && d.code.trim() !== ''));
const selectPromo = (d: ActiveDiscount) => {
    discountCode.value = d.code ?? '';
    promoListOpen.value = false;
    applyDiscountCode();
};

// ── Voucher loyalitas (ditukar dari poin, kode RWD-…)
const loyaltyVoucherCode = ref('');
const loyaltyVoucherError = ref('');
const appliedLoyaltyVoucher = ref<{ code: string; value: number; reward_name: string | null; customer_name: string | null } | null>(null);
const loyaltyVoucherValue = computed(() => appliedLoyaltyVoucher.value?.value ?? 0);

const applyLoyaltyVoucher = async () => {
    loyaltyVoucherError.value = '';
    const raw = loyaltyVoucherCode.value.trim();
    if (!raw) {
        appliedLoyaltyVoucher.value = null;
        return;
    }
    try {
        const res = await fetch('/pos/loyalty-voucher-preview', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
                Accept: 'application/json',
            },
            body: JSON.stringify({ code: raw }),
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            appliedLoyaltyVoucher.value = null;
            loyaltyVoucherError.value = data.message ?? 'Kode voucher tidak valid.';
            return;
        }
        appliedLoyaltyVoucher.value = {
            code: data.voucher.code,
            value: Number(data.voucher.value),
            reward_name: data.voucher.reward_name ?? null,
            customer_name: data.voucher.customer_name ?? null,
        };
    } catch {
        appliedLoyaltyVoucher.value = null;
        loyaltyVoucherError.value = 'Gagal memeriksa voucher. Coba lagi.';
    }
};

const removeLoyaltyVoucher = () => {
    loyaltyVoucherCode.value = '';
    appliedLoyaltyVoucher.value = null;
    loyaltyVoucherError.value = '';
};

const modifierPickerOpen = ref(false);
const modifierPickerProduct = ref<Product | null>(null);
const modifierPickerSelectedKeys = ref<string[]>([]);
const modifierPickerNote = ref('');
const pendingVariantForModifier = ref<ProductVariant | null>(null);

const variantPickerOpen = ref(false);
const variantPickerProduct = ref<Product | null>(null);

const serviceChargePercent = ref(0);
const tipAmount = ref(0);
// ── F10 Pesanan Antar mandiri ──
// Open bill / pre-order dibayar lewat jalur lain yang belum membawa data antar → panel disembunyikan.
const deliveryEnabled = computed(() => props.delivery?.enabled === true && activePreOrderId.value === null);
const deliveryOn = ref(false);
const deliveryForm = ref({ recipient_name: '', phone: '', address: '', fee: 0, courier_name: '', notes: '' });
const deliveryFee = computed(() => (deliveryEnabled.value && deliveryOn.value ? Math.max(0, Number(deliveryForm.value.fee) || 0) : 0));
/** Form antar sedang disembunyikan karena ojol dipilih — isiannya (termasuk ongkir) disimpan. */
const deliveryParkedByOjol = ref(false);
function toggleDelivery(on: boolean, keepFee = false) {
    deliveryOn.value = on;
    if (on) {
        if (!keepFee) deliveryForm.value.fee = Number(props.delivery?.default_fee) || 0;
        if (!deliveryForm.value.recipient_name && customerName.value) deliveryForm.value.recipient_name = customerName.value;
        if (props.store?.fnb_enabled) orderType.value = 'delivery';
    }
}
function resetDelivery() {
    deliveryOn.value = false;
    deliveryParkedByOjol.value = false;
    deliveryForm.value = { recipient_name: '', phone: '', address: '', fee: 0, courier_name: '', notes: '' };
}
/** Data antar untuk server (null bila tidak diantar). */
function deliveryPayload(): Record<string, unknown> | null {
    if (!deliveryEnabled.value || !deliveryOn.value) return null;
    const d = deliveryForm.value;
    return {
        recipient_name: d.recipient_name.trim() || null,
        phone: d.phone.trim() || null,
        address: d.address.trim(),
        fee: deliveryFee.value,
        courier_name: d.courier_name.trim() || null,
        notes: d.notes.trim() || null,
    };
}
const orderType = ref<'dine_in' | 'takeaway' | 'delivery'>('dine_in');
const tableReference = ref('');
/** Teknisi (barbershop) yang melayani transaksi ini. */
const selectedBarberId = ref<number | null>(null);
/** Lewat mana pesanan datang: langsung di toko, atau aplikasi ojol. */
type OrderSource = 'direct' | 'gofood' | 'grabfood' | 'shopeefood';
const orderSource = ref<OrderSource>('direct');
/** Komisi pesanan online (otomatis terisi saat pilih gofood/grabfood/shopeefood). */
const commissionPercent = ref(0);
/** Pilihan tipe pesanan mengikuti saklar "Tampilkan pilihan tipe pesanan" toko F&B. */
const orderTypeChoicesEnabled = computed(() => props.store?.fnb_enabled === true && props.store?.fnb_order_types_enabled !== false);
/** Sumber pesanan untuk server & laporan — diturunkan, bukan dipilih terpisah:
 *  ojol → nama aplikasinya; langsung → mengikuti tipe pesanan (walk_in / takeaway / delivery). */
const salesChannel = computed<'walk_in' | 'takeaway' | 'delivery' | 'gofood' | 'grabfood' | 'shopeefood'>(() => {
    if (orderSource.value !== 'direct') return orderSource.value;
    if (!orderTypeChoicesEnabled.value || orderType.value === 'dine_in') return 'walk_in';
    return orderType.value;
});
const orderTypeOptions: { value: 'dine_in' | 'takeaway' | 'delivery'; label: string }[] = [
    { value: 'dine_in', label: 'Makan di tempat' },
    { value: 'takeaway', label: 'Bungkus' },
    { value: 'delivery', label: 'Antar' },
];
/** Hanya aplikasi ojol — tidak ada yang dipilih berarti pesanan langsung. */
const orderSourceOptions: { value: OrderSource; label: string }[] = [
    { value: 'gofood', label: 'GoFood' },
    { value: 'grabfood', label: 'GrabFood' },
    { value: 'shopeefood', label: 'ShopeeFood' },
];
/** Pilihan ojol hanya tampil jika modul penjualan online aktif di pengaturan toko. */
const showOrderSourcePicker = computed(() => props.store?.online_sales_enabled === true);
/** Meja hanya relevan untuk makan di tempat (atau toko F&B tanpa pilihan tipe pesanan). */
const showTableField = computed(
    () => props.store?.fnb_enabled === true && (!orderTypeChoicesEnabled.value || orderType.value === 'dine_in'),
);
const showOrderPanel = computed(() => props.store?.fnb_enabled === true || showOrderSourcePicker.value || deliveryEnabled.value);
/** Komisi default per aggregator — diambil dari pengaturan toko, fallback ke nilai bawaan. */
const defaultCommissionByChannel = computed<Record<string, number>>(() => ({
    gofood: props.store?.online_commission_gofood ?? 20,
    grabfood: props.store?.online_commission_grabfood ?? 20,
    shopeefood: props.store?.online_commission_shopeefood ?? 15,
}));
function orderChipClass(active: boolean): string {
    return (
        'h-9 rounded-lg border px-2 text-xs font-medium whitespace-nowrap transition-colors ' +
        (active ? 'border-primary bg-primary text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-gray-400 hover:bg-gray-50')
    );
}
/** Form alamat mengikuti tipe "Antar" — kecuali pesanan ojol, yang diantar kurir aplikasinya. */
function syncDeliveryWithOrder() {
    if (!orderTypeChoicesEnabled.value || !deliveryEnabled.value) return;
    const isDelivery = orderType.value === 'delivery';
    const want = isDelivery && orderSource.value === 'direct';
    if (want && !deliveryOn.value) {
        toggleDelivery(true, deliveryParkedByOjol.value);
        deliveryParkedByOjol.value = false;
    } else if (!want && deliveryOn.value) {
        toggleDelivery(false);
        // Antar + ojol: form hanya "diparkir", kembali utuh saat ojol dibatalkan.
        deliveryParkedByOjol.value = isDelivery;
    } else if (!isDelivery) {
        deliveryParkedByOjol.value = false;
    }
}
/** Nama ojol bila pesanan bertipe Antar tapi masuk lewat ojol; kosong bila tidak. */
const ojolDeliveryNote = computed(() => {
    if (!orderTypeChoicesEnabled.value || orderType.value !== 'delivery' || orderSource.value === 'direct') return '';
    return orderSourceOptions.find((o) => o.value === orderSource.value)?.label ?? '';
});
function setOrderType(type: 'dine_in' | 'takeaway' | 'delivery') {
    orderType.value = type;
    syncDeliveryWithOrder();
}
/** Ketuk ojol yang sedang aktif = batal, kembali ke pesanan langsung. */
function toggleOrderSource(picked: OrderSource) {
    const source: OrderSource = orderSource.value === picked ? 'direct' : picked;
    orderSource.value = source;
    commissionPercent.value = source in defaultCommissionByChannel.value ? defaultCommissionByChannel.value[source] : 0;
    // Pesanan ojol tidak makan di tempat → langsung "Bungkus" supaya kasir tidak perlu ketuk dua kali.
    if (source !== 'direct' && orderTypeChoicesEnabled.value && orderType.value === 'dine_in') orderType.value = 'takeaway';
    syncDeliveryWithOrder();
}
/** Bagi total ke N bagian (merata, rupiah) — F&B. 1 = tidak dibagi. */
const splitBillCount = ref(1);

// Invoice popup state
const showInvoicePopup = ref(false);
const transactionData = ref<any>(null);

// Popup "Transaksi Berhasil" muncul saat popup bayar (Dialog reka-ui) masih menutup. Dialog itu
// mengunci gulir halaman; begitu kuncinya dilepas, scrollbar muncul lagi dan popup struk yang sudah
// tampil bergeser setengah lebar scrollbar (terlihat di desktop). Popup struk ikut memegang kunci
// yang sama, jadi kuncinya tidak pernah lepas di antara dua popup dan baru dilepas saat struk ditutup.
const invoiceScrollLock = useBodyScrollLock();
watch(
    showInvoicePopup,
    (open) => {
        invoiceScrollLock.value = open;
        // Lihat html.pos-invoice-open di app.css: popup ini bukan Dialog reka-ui, jadi klik harus tetap hidup.
        document.documentElement.classList.toggle('pos-invoice-open', open);
    },
    // sync: kunci harus sudah dipegang sebelum Dialog bayar dilepas pada render berikutnya.
    { flush: 'sync' },
);
onUnmounted(() => document.documentElement.classList.remove('pos-invoice-open'));

const filteredProducts = computed(() => {
    let result = localProducts.value;

    // Filter by category
    if (activeCategoryId.value === -1) {
        // Populer: urutkan berdasarkan frekuensi transaksi
        result = [...result].sort((a, b) => {
            const ai = props.popularProductIds.indexOf(a.id);
            const bi = props.popularProductIds.indexOf(b.id);
            const aRank = ai === -1 ? 999 : ai;
            const bRank = bi === -1 ? 999 : bi;
            return aRank - bRank;
        });
    } else if (activeCategoryId.value !== null) {
        result = result.filter((p) => p.product_category_id === activeCategoryId.value);
    }

    // Bahan produksi ditaruh paling depan agar kasir langsung melihat stok bahan
    // yang dipakai; urutan produk lain tidak berubah (sort stabil). Tab Populer
    // tetap murni menurut frekuensi transaksi.
    if (activeCategoryId.value !== -1) {
        result = [...result].sort(
            (a, b) => Number(b.inventory_type === 'production_output') - Number(a.inventory_type === 'production_output'),
        );
    }

    // Filter by search query
    if (!searchQueryDebounced.value) return result;

    const query = searchQueryDebounced.value.toLowerCase();
    return result.filter((product) => {
        if (
            product.name.toLowerCase().includes(query) ||
            (product.sku && product.sku.toLowerCase().includes(query)) ||
            (product.barcode && product.barcode.includes(query))
        ) {
            return true;
        }
        const vars = product.variants ?? [];
        return vars.some(
            (v) => v.name.toLowerCase().includes(query) || (v.sku && v.sku.toLowerCase().includes(query)) || (v.barcode && v.barcode.includes(query)),
        );
    });
});

/** Produk yang benar-benar dirender. Sisanya menyusul saat kasir menggulir. */
const visibleProducts = computed(() => filteredProducts.value.slice(0, productVisibleCount.value));

const hasMoreProducts = computed(() => productVisibleCount.value < filteredProducts.value.length);

function loadMoreProducts() {
    if (!hasMoreProducts.value) return;
    productVisibleCount.value = Math.min(productVisibleCount.value + productChunkSize.value, filteredProducts.value.length);
    // Masih ada sisa dan sentinel mungkin masih terlihat: cek lagi sampai layar terisi.
    if (hasMoreProducts.value) recheckProductGridSentinel();
}

// Filter berubah (kategori/pencarian) → kembali ke awal daftar.
watch([searchQueryDebounced, activeCategoryId], () => resetProductGridScroll());

onMounted(() => {
    productVisibleCount.value = productChunkSize.value;
    if (!('IntersectionObserver' in window)) {
        // Browser sangat lama: tampilkan semuanya sekaligus daripada berhenti di potongan pertama.
        productVisibleCount.value = Number.MAX_SAFE_INTEGER;
        return;
    }
    productGridObserver = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                loadMoreProducts();
            }
        },
        // Muat sebelum kasir sampai ke dasar. rootMargin berlaku saat halaman yang bergulir (ponsel),
        // scrollMargin saat kartu produk yang bergulir (tablet/desktop; diabaikan browser yang belum mendukung).
        { rootMargin: '600px', scrollMargin: '600px' } as IntersectionObserverInit,
    );
    watch(
        productGridSentinel,
        (el, _old, onCleanup) => {
            if (!productGridObserver || !el) return;
            productGridObserver.observe(el);
            onCleanup(() => productGridObserver?.unobserve(el));
        },
        { immediate: true },
    );
});

// Cache info stok per produk di halaman aktif: stockDisplay+lineStock dihitung
// sekali per produk saat halaman/filter berubah, bukan tiap re-render (mis. saat
// cart berubah). Menghindari loop sale_consumptions/bundle_items berulang.
const productStockInfo = computed(() => {
    const map = new Map<number, { text: string; colorClass: string; disabled: boolean }>();
    for (const product of visibleProducts.value) {
        const sd = stockDisplay(product, null);
        map.set(product.id, {
            text: sd.text,
            colorClass: sd.colorClass,
            disabled: lineStock(product, null) <= 0 && !product.allow_negative_stock,
        });
    }
    return map;
});

function stockInfo(product: Product): { text: string; colorClass: string; disabled: boolean } {
    return (
        productStockInfo.value.get(product.id) ?? {
            text: '',
            colorClass: '',
            disabled: false,
        }
    );
}

// --- Barcode scanner (POS) ---
const posBarcodeScanError = ref<string | null>(null);
const posBarcodeLookupLoading = ref(false);
const showBarcodeScannerPosCamera = ref(false);
const posCameraScannerRef = ref<InstanceType<typeof BarcodeScanner> | null>(null);
/** Jumlah produk yang masuk keranjang sejak kamera dibuka (pindai beruntun). */
const posCameraScanCount = ref(0);
type PosScanSource = 'camera' | 'keyboard';
// ─── Kamera tetap terlihat saat daftar produk digulir ────────────────────────
// Di tablet/desktop kolom produk punya gulirannya sendiri, jadi `sticky` CSS cukup.
// Di ponsel yang bergulir adalah halaman, dan wadah konten AdminLayout memakai
// `overflow-x-hidden` yang membuat `sticky` tidak pernah menempel. Maka di ponsel
// kamera dipindah ke posisi `fixed` begitu tempat asalnya tergulir keluar layar;
// tempat asalnya dipertahankan tingginya supaya daftar produk tidak melompat.
const posCameraSlotRef = ref<HTMLElement | null>(null);
/**
 * Kolom cari dan baris kategori menempel di atas saat daftar produk digulir (tablet/desktop),
 * sebagai SATU bilah utuh: dua bilah yang menempel sendiri-sendiri bisa menyisakan celah tipis
 * di antaranya sehingga kartu produk terlihat lewat di belakangnya.
 * Saat kamera pemindai terbuka, kameralah yang menempel, jadi bilah ini dilepas (`contents`).
 */
const posBarsSticky = computed(() => !showBarcodeScannerPosCamera.value);
/** Daftar sudah digulir: bilah diberi garis + bayangan supaya batasnya dengan produk jelas. */
const posBarsStuck = ref(false);
const posCameraPinned = ref<{ left: number; width: number; height: number } | null>(null);
let posCameraSlotHeight = 0;

function updatePosCameraPin() {
    const slot = posCameraSlotRef.value;
    if (!slot || !showBarcodeScannerPosCamera.value) {
        posCameraPinned.value = null;
        return;
    }
    if (!posCameraPinned.value) posCameraSlotHeight = slot.offsetHeight;
    const rect = slot.getBoundingClientRect();
    // window.scrollY > 0 hanya terjadi bila halamannya sendiri yang bergulir (ponsel).
    posCameraPinned.value =
        window.scrollY > 0 && rect.top < 0 ? { left: rect.left, width: rect.width, height: posCameraSlotHeight } : null;
}

function stopPosCameraPinTracking() {
    window.removeEventListener('scroll', updatePosCameraPin);
    window.removeEventListener('resize', updatePosCameraPin);
    posCameraPinned.value = null;
}

watch(showBarcodeScannerPosCamera, async (open) => {
    stopPosCameraPinTracking();
    if (!open) return;
    await nextTick();
    window.addEventListener('scroll', updatePosCameraPin, { passive: true });
    window.addEventListener('resize', updatePosCameraPin, { passive: true });
    updatePosCameraPin();
});

onUnmounted(stopPosCameraPinTracking);

/** Teks di bilah bawah tampilan kamera saat tidak ada hasil pindai yang sedang ditampilkan. */
const posCameraHint = computed(() => {
    if (posBarcodeLookupLoading.value) return 'Mencari…';
    if (posCameraScanCount.value > 0) return `${posCameraScanCount.value} produk masuk keranjang · arahkan ke barang berikutnya`;
    return '';
});

/** Baca XSRF-TOKEN dari cookie, fallback ke meta tag CSRF. */
function csrfTokenPos(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    if (match) return decodeURIComponent(match[1]);
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

/** Tampilkan kegagalan scan sebagai toast sekaligus banner inline. */
function reportPosScanFailure(msg: string) {
    posBarcodeScanError.value = msg;
    toastWarning(msg);
}

/** Buka/tutup kamera POS, sekaligus bersihkan pesan scan sebelumnya. */
function togglePosBarcodeCamera() {
    posBarcodeScanError.value = null;
    posCameraScanCount.value = 0;
    showBarcodeScannerPosCamera.value = !showBarcodeScannerPosCamera.value;
}

/**
 * Umpan balik kegagalan pindai kamera: bunyi/getar + tanda merah di tampilan kamera.
 * Bila kamera sudah/akan ditutup, bunyi tetap keluar lewat scanFeedback.
 */
function signalPosCameraFailure(text: string) {
    if (posCameraScannerRef.value && showBarcodeScannerPosCamera.value) {
        posCameraScannerRef.value.notify('error', text);
    } else {
        scanFeedback('error');
    }
}

/** Ada dialog pilihan (varian, tambahan, timbang) yang menunggu jawaban kasir. */
function posPickerOpen(): boolean {
    return variantPickerOpen.value || modifierPickerOpen.value || weighSheetProduct.value !== null;
}

/**
 * Tambahkan hasil scan ke keranjang, dengan alasan eksplisit bila ditolak.
 * Mengembalikan true jika produk masuk keranjang atau membuka picker varian.
 */
function addScannedToCart(product: Product, variant: ProductVariant | null): boolean {
    if (product.inventory_type === 'production_output') {
        reportPosScanFailure(`"${product.name}" adalah bahan produksi dan tidak bisa dijual di kasir.`);
        return false;
    }
    if (variant) {
        if (lineStock(product, variant) <= 0) {
            reportPosScanFailure(`Stok "${product.name} - ${variant.name}" habis.`);
            return false;
        }
        proceedToModifiersOrAdd(product, variant);
        return true;
    }

    const reason = addToCartBlockReason(product);
    if (reason) {
        reportPosScanFailure(reason);
        return false;
    }
    requestAddToCart(product);
    return true;
}

/**
 * Handler utama scan barcode di POS.
 * Didahulukan cari di props.products lokal (latensi nol),
 * fallback ke API jika tidak ketemu (mis. produk ditambah setelah halaman dibuka).
 */
async function handlePosBarcodeScan(code: string, source: PosScanSource = 'keyboard') {
    if (posBarcodeLookupLoading.value) return;
    const fromCamera = source === 'camera';
    posBarcodeScanError.value = null;

    // --- Cari di data lokal terlebih dahulu ---
    const exactMatches: { product: Product; variant: ProductVariant | null }[] = [];
    for (const p of localProducts.value) {
        if (p.barcode?.toLowerCase() === code.toLowerCase() || p.sku?.toLowerCase() === code.toLowerCase()) {
            exactMatches.push({ product: p, variant: null });
        }
        for (const v of p.variants ?? []) {
            if (v.barcode?.toLowerCase() === code.toLowerCase() || v.sku?.toLowerCase() === code.toLowerCase()) {
                exactMatches.push({ product: p, variant: v });
            }
        }
    }

    if (exactMatches.length === 1) {
        const { product, variant } = exactMatches[0];
        const label = `${product.name}${variant ? ' - ' + variant.name : ''}`;

        if (!addScannedToCart(product, variant)) {
            // Alasan penolakan (stok habis, harga kosong, dst.) sudah tampil di banner + toast.
            // Kamera dibiarkan menyala supaya kasir bisa langsung memindai barang berikutnya.
            if (fromCamera) signalPosCameraFailure(posBarcodeScanError.value ?? `${label} tidak bisa ditambahkan.`);
            return;
        }

        if (!fromCamera) {
            popupSuccessCenter(`${label} masuk keranjang.`, 1000);
            return;
        }

        if (posPickerOpen()) {
            // Produk butuh pilihan (varian/tambahan/timbang): tutup kamera supaya dialognya terlihat.
            scanFeedback('success');
            showBarcodeScannerPosCamera.value = false;
            return;
        }

        // Pindai beruntun: kamera tetap menyala, cukup arahkan ke barang berikutnya.
        posCameraScanCount.value += 1;
        posCameraScannerRef.value?.notify('success', `${label} masuk keranjang`);
        return;
    }

    if (exactMatches.length > 1) {
        // Barcode ambigu — tampilkan di search agar kasir pilih manual
        searchQuery.value = code;
        if (fromCamera) scanFeedback('error');
        showBarcodeScannerPosCamera.value = false;
        reportPosScanFailure(`Barcode "${code}" cocok dengan ${exactMatches.length} produk. Pilih manual dari daftar di bawah.`);
        return;
    }

    // --- Tidak ketemu lokal: fallback ke API ---
    posBarcodeLookupLoading.value = true;
    try {
        const res = await fetch(`/barcode/lookup?code=${encodeURIComponent(code)}&context=pos`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
        });
        const data = (await res.json()) as {
            found: boolean;
            barcode: string;
            product?: Product;
            matched_variant_id?: number;
        };

        if (!data.found) {
            posBarcodeScanError.value = `Barcode "${code}" tidak ditemukan di katalog produk.`;
            if (fromCamera) {
                // Kamera tetap menyala dan tidak ada dialog yang harus ditutup:
                // tanda merah + dengung sudah cukup, kasir langsung lanjut ke barang berikutnya.
                signalPosCameraFailure(`Kode "${code}" belum terdaftar`);
                return;
            }
            showBarcodeScannerPosCamera.value = false;
            await modalError('Produk tidak ditemukan', `Barcode "${code}" tidak ditemukan di katalog produk.`);
            return;
        }

        const product = data.product!;
        const variantId = data.matched_variant_id;
        const variant = variantId ? ((product.variants ?? []).find((v) => v.id === variantId) ?? null) : null;
        const stock = variant ? Number(variant.stock_quantity) : Number(product.stock_quantity);

        if (fromCamera) scanFeedback('error');
        showBarcodeScannerPosCamera.value = false;

        if (product.track_stock && !product.unlimited_stock && stock <= 0) {
            reportPosScanFailure(`Stok ${product.name}${variant ? ' - ' + variant.name : ''} habis.`);
            return;
        }

        // Produk hanya ada di API (tidak di props) — tampilkan di search
        searchQuery.value = code;
        reportPosScanFailure(`Produk ditemukan: "${product.name}". Muat ulang halaman untuk memperbaruinya atau ketuk produk di grid.`);
    } catch {
        if (fromCamera) scanFeedback('error');
        showBarcodeScannerPosCamera.value = false;
        reportPosScanFailure('Gagal menghubungi server. Periksa koneksi.');
    } finally {
        posBarcodeLookupLoading.value = false;
    }
}

function handlePosBarcodeError(msg: string) {
    posBarcodeScanError.value = msg;
}

function handleSearchEnter() {
    flushSearchDebounce();
    const query = searchQuery.value.trim().toLowerCase();
    if (!query) return;

    // Check exact matches for barcode or SKU
    const exactMatches: { product: Product; variant: ProductVariant | null }[] = [];
    for (const p of localProducts.value) {
        if (p.barcode?.toLowerCase() === query || p.sku?.toLowerCase() === query) {
            exactMatches.push({ product: p, variant: null });
        }
        const vars = p.variants ?? [];
        for (const v of vars) {
            if (v.barcode?.toLowerCase() === query || v.sku?.toLowerCase() === query) {
                exactMatches.push({ product: p, variant: v });
            }
        }
    }

    if (exactMatches.length === 1) {
        const { product, variant } = exactMatches[0];
        if (variant) {
            proceedToModifiersOrAdd(product, variant);
        } else {
            requestAddToCart(product);
        }
        searchQuery.value = '';
        return;
    }

    // If no exact match but only one item is visible in the filtered results, add it
    if (filteredProducts.value.length === 1) {
        requestAddToCart(filteredProducts.value[0]);
        searchQuery.value = '';
    }
}

/** Bagian pilihan produk: tiap grup yang ditempel + opsi khusus produk ("Tambahan"). */
function modifierPickerSections(product: Product): ModifierPickerSection[] {
    const sections: ModifierPickerSection[] = [];
    for (const g of Array.isArray(product.modifier_groups) ? product.modifier_groups : []) {
        const options = (Array.isArray(g.options) ? g.options : [])
            .filter((o) => o && typeof o.key === 'string' && o.key && o.label)
            .map((o) => ({
                // Kunci harus sama dengan ModifierGroup::optionKey() di server.
                key: `g${g.id}:${o.key}`,
                label: `${g.name}: ${o.label}`,
                optionLabel: String(o.label),
                price: Math.max(0, Number(o.price) || 0),
            }));
        if (options.length > 0) {
            sections.push({
                id: `g${g.id}`,
                name: g.name,
                single: g.selection === 'single',
                required: !!g.is_required,
                options,
            });
        }
    }
    const own = (Array.isArray(product.modifier_options) ? product.modifier_options : [])
        .filter((o) => o && typeof o.key === 'string' && o.key && o.label)
        .map((o) => ({
            key: String(o.key),
            label: String(o.label),
            optionLabel: String(o.label),
            price: Math.max(0, Number(o.price) || 0),
        }));
    if (own.length > 0) {
        sections.push({ id: 'own', name: 'Tambahan', single: false, required: false, options: own });
    }
    return sections;
}

function normalizedModifierOptions(product: Product): ProductModifierOption[] {
    return modifierPickerSections(product).flatMap((s) => s.options);
}

/** Ambil catatan item dari snapshot modifiers transaksi/open bill. */
function hydrationNote(raw: unknown): string {
    if (!Array.isArray(raw)) {
        return '';
    }
    const entry = raw.find((x) => x && typeof x === 'object' && (x as { key?: unknown }).key === ITEM_NOTE_KEY) as
        | { note?: unknown }
        | undefined;
    return entry && typeof entry.note === 'string' ? entry.note : '';
}

function cleanItemNote(raw: string | null | undefined): string {
    return String(raw ?? '')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, ITEM_NOTE_MAX);
}

function hydrationModifiersForProduct(product: Product, raw: unknown): ProductModifierOption[] {
    const opts = normalizedModifierOptions(product);
    if (!Array.isArray(raw) || raw.length === 0) {
        return [];
    }
    const keys = new Set(raw.filter((x) => x && typeof x === 'object' && x !== null && 'key' in x).map((x) => String((x as { key: string }).key)));
    return opts.filter((o) => keys.has(o.key));
}

function modifiersKey(mods: ProductModifierOption[]): string {
    return mods
        .map((m) => m.key)
        .sort()
        .join('|');
}

function variantScopeKey(v: ProductVariant | null): string {
    return v ? `v:${v.id}` : 'v:';
}

/** Harga khusus sumber pesanan yang sedang dipilih; null = pakai harga toko.
 *  Hanya berlaku bila "Harga khusus pesanan online" aktif di Pengaturan. */
function channelPrice(product: Product, variant: ProductVariant | null): number | null {
    if (props.store?.online_price_enabled !== true) return null;
    return resolveOnlinePrice(product, variant, salesChannel.value);
}

function lineUnitPrice(product: Product, variant: ProductVariant | null): number {
    // Sumber pesanan GoFood/GrabFood/ShopeeFood: harga toko online kanal itu didahulukan bila diisi.
    const online = channelPrice(product, variant);
    if (online !== null) return online;

    const retail = variant && variant.price != null && variant.price !== '' ? Math.max(0, Number(variant.price)) : Number(product.price) || 0;

    if (customerType.value === 'grosir') {
        const wholesale = variant ? (variant.wholesale_price ?? product.wholesale_price) : product.wholesale_price;
        const wholesaleNum = wholesale != null && wholesale !== '' ? Number(wholesale) : 0;
        if (wholesaleNum > 0) return Math.max(0, wholesaleNum);
    }

    return retail;
}

/** Harga tampilan kartu produk di POS.
 *  - Produk bervarian: harga terendah dari varian (null jika semua 0).
 *  - Produk biasa: harga produk (null jika 0).
 */
function productCardPrice(product: Product): { price: number; fromVariant: boolean } | null {
    if (product.has_variants && product.variants && product.variants.length > 0) {
        const prices = product.variants
            .map((v) => channelPrice(product, v) ?? (v.price != null && v.price !== '' ? Number(v.price) : 0))
            .filter((p) => p > 0);
        if (prices.length === 0) return null;
        return { price: Math.min(...prices), fromVariant: prices.length > 1 };
    }
    const online = channelPrice(product, null);
    if (online !== null) return { price: online, fromVariant: false };
    if (!product.price || product.price <= 0) return null;
    return { price: product.price, fromVariant: false };
}

function lineStock(product: Product, variant: ProductVariant | null): number {
    // Produk unlimited selalu tersedia
    if (product.unlimited_stock) {
        return 999999;
    }

    // Produk sellable tanpa track_stock — hitung dari stok bahan komponen
    if (!product.track_stock && !product.is_bundle) {
        const allRows = product.sale_consumptions;
        if (allRows && allRows.length > 0) {
            // Filter by variant: jika variant dipilih, ambil yang cocok + yang null (semua varian)
            const rows = variant
                ? allRows.filter((r) => r.product_variant_id === null || r.product_variant_id === variant.id)
                : allRows.filter((r) => r.product_variant_id === null);
            if (rows.length > 0) {
                let minUnits = Infinity;
                for (const row of rows) {
                    const c = row.component;
                    if (!c || c.unlimited_stock || !c.track_stock) continue;
                    const need = Number(row.quantity) || 0;
                    if (need <= 0) continue;
                    const st = Number(c.stock_quantity) || 0;
                    const units = Math.floor(st / need);
                    minUnits = Math.min(minUnits, units);
                }
                if (minUnits !== Infinity) {
                    return Math.max(0, minUnits);
                }
            }
        }
        // Tidak ada komponen — belum ada resep, anggap habis
        return 0;
    }

    if (product.is_bundle && (product.bundle_items?.length ?? 0) > 0) {
        let minUnits = Infinity;
        for (const row of product.bundle_items ?? []) {
            const c = row.component_product;
            if (!c?.track_stock || c.unlimited_stock) {
                continue;
            }
            const need = Math.max(0, Number(row.quantity) || 0);
            if (need <= 0) {
                continue;
            }
            const v = row.component_variant;
            const st = c.has_variants && v ? Number(v.stock_quantity) : Number(c.stock_quantity) || 0;
            const units = c.allows_decimal ? st / need : Math.floor(st / need);
            minUnits = Math.min(minUnits, units);
        }
        if (minUnits === Infinity) {
            return 999999;
        }
        if (product.allows_decimal) {
            return Math.max(0, Math.round(minUnits * 10000) / 10000);
        }
        return Math.max(0, Math.floor(minUnits));
    }

    if (product.has_variants && variant) {
        return Number(variant.stock_quantity);
    }
    return stockNum(product);
}

/** Harga dasar baris: harga tawar (toko ikan) bila ada, selain itu harga toko. */
function cartBasePrice(item: CartItem): number {
    return item.negoPrice != null ? item.negoPrice : lineUnitPrice(item.product, item.variant);
}

function recalcLine(item: CartItem) {
    const unit = cartBasePrice(item) + item.selectedModifiers.reduce((s, m) => s + m.price, 0);
    if (item.targetAmount != null && unit > 0) {
        // Jual senilai rupiah: total tetap, berat yang mengikuti harga.
        item.quantity = Math.round((item.targetAmount / unit) * 10000) / 10000;
        item.subtotal = item.targetAmount;
        return;
    }
    item.subtotal = Math.round(unit * item.quantity * 100) / 100;
}

// ── Kasir timbang (khusus toko ikan) ──
const fishEnabled = computed(() => props.store?.fish_enabled === true);
const weighSheetProduct = ref<Product | null>(null);
const weighSheetVariant = ref<ProductVariant | null>(null);

function confirmWeighSheet(result: WeighSheetResult) {
    const product = weighSheetProduct.value;
    if (!product) return;
    const variant = weighSheetVariant.value;
    const plain = result.negoPrice === null && result.targetAmount === null;
    const mk = modifiersKey(result.modifiers);
    // Baris polos yang sama digabung; baris tawar / senilai rupiah selalu berdiri sendiri.
    const existing = plain
        ? cart.value.find(
              (item) =>
                  item.product.id === product.id &&
                  variantScopeKey(item.variant) === variantScopeKey(variant) &&
                  modifiersKey(item.selectedModifiers) === mk &&
                  (item.note ?? '') === '' &&
                  item.negoPrice == null &&
                  item.targetAmount == null,
          )
        : undefined;
    if (existing) {
        existing.quantity = roundCartQty(existing.quantity + result.quantity, product);
        recalcLine(existing);
    } else {
        const item: CartItem = {
            lineId: crypto.randomUUID(),
            product,
            variant,
            quantity: roundCartQty(result.quantity, product),
            subtotal: 0,
            selectedModifiers: result.modifiers,
            note: '',
            negoPrice: result.negoPrice,
            targetAmount: result.targetAmount,
        };
        recalcLine(item);
        cart.value.push(item);
    }
    upsellTriggerId.value = product.id;
    cancelWeighSheet();
}

function cancelWeighSheet() {
    weighSheetProduct.value = null;
    weighSheetVariant.value = null;
}

const fishQtyFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 });

/** Lencana kesegaran di kartu produk (toko ikan); null bila produk masih segar / tidak dipantau. */
function freshBadge(product: Product): { text: string; colorClass: string } | null {
    const status = props.freshness?.[String(product.id)];
    if (status === 'expired') return { text: 'Lewat', colorClass: 'border-red-200 bg-red-600 text-white' };
    if (status === 'today') return { text: 'Jual hari ini', colorClass: 'border-amber-300 bg-amber-300 text-amber-950' };
    return null;
}

function hydrateFromPreOrder(h: PreOrderHydration) {
    cart.value = [];
    activePreOrderId.value = h.id;
    activePreOrderNumber.value = h.order_number;
    activeFromOpenBill.value = false;
    preOrderDepositReceived.value = Math.max(0, Number(h.deposit_received ?? 0) || 0);
    for (const line of h.lines) {
        const product = localProducts.value.find((p) => p.id === line.product_id);
        if (!product) {
            continue;
        }
        let variant: ProductVariant | null = null;
        if (product.has_variants) {
            variant = product.variants?.find((v) => v.id === line.product_variant_id) ?? null;
            if (!variant) {
                continue;
            }
        } else if (line.product_variant_id) {
            continue;
        }
        const qty = roundCartQty(Number(line.quantity), product);
        if (qty <= 0) {
            continue;
        }
        const selectedModifiers = hydrationModifiersForProduct(product, line.modifiers);
        const item: CartItem = {
            lineId: crypto.randomUUID(),
            product,
            variant,
            quantity: qty,
            subtotal: 0,
            selectedModifiers,
            note: hydrationNote(line.modifiers),
        };
        recalcLine(item);
        cart.value.push(item);
    }
    if (cart.value.length === 0) {
        activePreOrderId.value = null;
        activePreOrderNumber.value = null;
        activeFromOpenBill.value = false;
        preOrderDepositReceived.value = 0;
    } else {
        void nextTick(() => {
            amountPaid.value = balanceDue.value;
        });
    }
}

onMounted(() => {
    if (props.preOrderHydration) {
        hydrateFromPreOrder(props.preOrderHydration);
    }
    nextTick(checkCategoryScroll);
});

watch(
    () => props.categories.length,
    () => nextTick(checkCategoryScroll),
);

function proceedToModifiersOrAdd(product: Product, variant: ProductVariant | null) {
    // Toko ikan: produk timbangan membuka layar timbang (berat, senilai rupiah, tawar, jasa olah).
    if (fishEnabled.value && product.allows_decimal && !product.is_bundle) {
        weighSheetProduct.value = product;
        weighSheetVariant.value = variant;
        return;
    }
    pendingVariantForModifier.value = variant;
    const opts = normalizedModifierOptions(product);
    if (opts.length === 0) {
        addToCartInternal(product, variant, []);
        pendingVariantForModifier.value = null;
        return;
    }
    modifierPickerProduct.value = product;
    modifierPickerSelectedKeys.value = [];
    modifierPickerNote.value = '';
    modifierPickerOpen.value = true;
}

/**
 * Alasan produk gagal masuk keranjang, atau null jika lolos.
 * Dipakai agar scan barcode tidak pernah gagal secara senyap: kasir selalu
 * mendapat penjelasan kenapa barang tidak masuk ke keranjang.
 */
function addToCartBlockReason(product: Product): string | null {
    if (product.inventory_type === 'production_output') {
        return `"${product.name}" adalah bahan produksi dan tidak bisa dijual di kasir.`;
    }
    if (!product.has_variants) {
        const price = Number(product.price);
        if (product.price === null || product.price === undefined || isNaN(price)) {
            return `Harga "${product.name}" belum diatur. Lengkapi harga produk terlebih dahulu.`;
        }
    }
    if (product.is_bundle) {
        if (lineStock(product, null) <= 0 && !product.allow_negative_stock) {
            const issues = getComponentStockIssues(product, null);
            if (issues.length > 0) {
                const detail = issues.map((i) => `${i.componentName} (tersedia ${i.available}, dibutuhkan ${i.needed})`).join('; ');
                return `Stok paket "${product.name}" habis. Komponen kurang: ${detail}`;
            }
            return `Stok paket "${product.name}" habis.`;
        }
        return null;
    }
    if (stockNum(product) <= 0 && product.track_stock && !product.unlimited_stock && !product.allow_negative_stock) {
        return `Stok "${product.name}" habis.`;
    }
    if (product.has_variants) {
        const vars = product.variants ?? [];
        if (vars.length === 0) {
            return `"${product.name}" belum memiliki varian aktif.`;
        }
        if (vars.length === 1 && lineStock(product, vars[0]) <= 0 && !product.allow_negative_stock) {
            const issues = getComponentStockIssues(product, vars[0]);
            if (issues.length > 0) {
                const detail = issues.map((i) => `${i.componentName} (tersedia ${i.available}, dibutuhkan ${i.needed})`).join('; ');
                return `Stok "${product.name} — ${vars[0].name}" habis. Komponen kurang: ${detail}`;
            }
            return `Stok "${product.name} — ${vars[0].name}" habis.`;
        }
        return null;
    }
    if (!product.track_stock && lineStock(product, null) <= 0 && !product.allow_negative_stock) {
        const issues = getComponentStockIssues(product, null);
        if (issues.length > 0) {
            const detail = issues.map((i) => `${i.componentName} (tersedia ${i.available} ${i.unit}, dibutuhkan ${i.needed} ${i.unit})`).join('; ');
            return `Bahan untuk "${product.name}" tidak mencukupi: ${detail}`;
        }
        return `Bahan untuk "${product.name}" tidak mencukupi.`;
    }
    return null;
}

/** Detail masalah stok komponen untuk ditampilkan ke kasir. */
interface ComponentStockIssue {
    componentName: string;
    needed: number;
    available: number;
    unit: string;
}

/**
 * Periksa detail stok komponen produk.
 * Mengembalikan daftar komponen yang stoknya habis atau tidak mencukupi.
 */
function getComponentStockIssues(product: Product, variant: ProductVariant | null, saleQty: number = 1): ComponentStockIssue[] {
    const issues: ComponentStockIssue[] = [];

    if (product.is_bundle) {
        for (const row of product.bundle_items ?? []) {
            const c = row.component_product;
            if (!c || !c.track_stock || c.unlimited_stock) continue;
            const need = Math.max(0, (Number(row.quantity) || 0) * saleQty);
            if (need <= 0) continue;
            const v = row.component_variant;
            const available = c.has_variants && v ? Number(v.stock_quantity) : Number(c.stock_quantity) || 0;
            if (available < need) {
                issues.push({
                    componentName: c.name,
                    needed: need,
                    available,
                    unit: 'pcs',
                });
            }
        }
        return issues;
    }

    if (!product.track_stock && !product.is_bundle) {
        const allRows = product.sale_consumptions;
        if (!allRows || allRows.length === 0) return issues;
        const rows = variant
            ? allRows.filter((r) => r.product_variant_id === null || r.product_variant_id === variant.id)
            : allRows.filter((r) => r.product_variant_id === null);
        for (const row of rows) {
            const c = row.component;
            if (!c || !c.track_stock || c.unlimited_stock) continue;
            const need = (Number(row.quantity) || 0) * saleQty;
            if (need <= 0) continue;
            const available = Number(c.stock_quantity) || 0;
            if (available < need) {
                issues.push({
                    componentName: c.name,
                    needed: Math.round(need * 10000) / 10000,
                    available,
                    unit: c.base_unit || row.base_unit || 'pcs',
                });
            }
        }
    }

    return issues;
}

/**
 * Tampilkan modal detail komponen stok tidak mencukupi.
 * Mengembalikan true jika pengguna menekan "Oke, Saya Mengerti" (transaksi boleh dilanjutkan meskipun stok kurang — server tetap akan menolak).
 */
async function showComponentStockIssuesModal(product: Product, issues: ComponentStockIssue[]): Promise<boolean> {
    const rowsHtml = issues
        .map(
            (i) =>
                `<div class="flex justify-between items-center py-1.5 border-b border-slate-100 last:border-0">
                    <span class="font-medium text-slate-800">${i.componentName}</span>
                    <span class="text-red-600 font-semibold text-sm">${i.available} ${i.unit} / ${i.needed} ${i.unit}</span>
                </div>`,
        )
        .join('');

    const result = await Swal.fire({
        icon: 'warning',
        title: `Stok Komponen "${product.name}" Tidak Mencukupi`,
        html: `
            <div class="text-left mt-2">
                <p class="text-sm text-slate-600 mb-3">Komponen berikut tidak memiliki stok yang cukup:</p>
                <div class="bg-slate-50 rounded-lg p-3 border border-slate-200">${rowsHtml}</div>
                <p class="text-xs text-slate-500 mt-3 italic">Format: stok tersedia / stok dibutuhkan</p>
            </div>
        `,
        confirmButtonText: 'Oke, Saya Mengerti',
        confirmButtonColor: '#0891b2',
        customClass: {
            popup: 'rounded-2xl shadow-2xl font-sans',
            title: 'text-lg font-bold text-slate-900',
            htmlContainer: 'text-sm text-slate-600',
            confirmButton: 'px-6 py-2 rounded-xl font-semibold',
        },
    });
    return result.isConfirmed;
}

// ── F8 Saran tambahan menu ──
// Setelah produk pemicu masuk keranjang, tampilkan hingga 3 menu yang biasa dipesan bersamanya.
const upsellTriggerId = ref<number | null>(null);
const upsellSuggestions = computed<Product[]>(() => {
    const map = props.upsellMap;
    if (upsellTriggerId.value === null || !map || Array.isArray(map)) return [];
    const ids = map[String(upsellTriggerId.value)] ?? [];
    const inCart = new Set(cart.value.map((item) => item.product.id));
    return ids
        .map((id) => (localProducts.value as Product[]).find((p) => p.id === id))
        .filter((p): p is Product => !!p && !inCart.has(p.id) && addToCartBlockReason(p) === null);
});

function acceptUpsell(product: Product) {
    requestAddToCart(product);
}

function dismissUpsell() {
    upsellTriggerId.value = null;
}

function addToCartInternal(product: Product, variant: ProductVariant | null, selectedModifiers: ProductModifierOption[], note = '') {
    if (product.has_variants) {
        if (!variant) {
            return;
        }
    } else if (isNaN(product.price) || product.price === null || product.price === undefined) {
        return;
    }
    // Bahan produksi hanya info stok, tidak bisa dijual
    if (product.inventory_type === 'production_output') return;
    const mk = modifiersKey(selectedModifiers);
    const vk = variantScopeKey(variant);
    const existingItem = cart.value.find(
        (item) =>
            item.product.id === product.id &&
            variantScopeKey(item.variant) === vk &&
            modifiersKey(item.selectedModifiers) === mk &&
            (item.note ?? '') === note,
    );
    const step = qtyStep(product);
    const stk = lineStock(product, variant);

    if (existingItem) {
        const next = roundCartQty(existingItem.quantity + step, product);
        if (product.allow_negative_stock || lteStock(next, stk, !!product.allows_decimal)) {
            existingItem.quantity = next;
            recalcLine(existingItem);
            upsellTriggerId.value = product.id;
        }
    } else {
        const start = roundCartQty(1, product);
        if (!product.allow_negative_stock && !lteStock(start, stk, !!product.allows_decimal)) {
            return;
        }
        const item: CartItem = {
            lineId: crypto.randomUUID(),
            product,
            variant,
            quantity: start,
            subtotal: 0,
            selectedModifiers,
            note,
        };
        recalcLine(item);
        cart.value.push(item);
        upsellTriggerId.value = product.id;
    }
}

function requestAddToCart(product: Product) {
    if (product.is_bundle) {
        if (isNaN(product.price) || product.price === null || product.price === undefined) {
            return;
        }
        if (lineStock(product, null) <= 0 && !product.allow_negative_stock) {
            const issues = getComponentStockIssues(product, null);
            if (issues.length > 0) {
                void showComponentStockIssuesModal(product, issues);
            }
            return;
        }
        proceedToModifiersOrAdd(product, null);
        return;
    }
    if (!product.has_variants) {
        if (isNaN(product.price) || product.price === null || product.price === undefined) {
            return;
        }
    }
    if (stockNum(product) <= 0 && product.track_stock && !product.unlimited_stock && !product.allow_negative_stock) {
        return;
    }
    // Produk berbasis komponen (sale_consumptions): tampilkan detail stok komponen
    if (!product.track_stock && !product.is_bundle) {
        const stock = lineStock(product, null);
        if (stock <= 0 && !product.allow_negative_stock) {
            const issues = getComponentStockIssues(product, null);
            if (issues.length > 0) {
                void showComponentStockIssuesModal(product, issues);
            }
            return;
        }
    }
    if (product.has_variants) {
        const vars = product.variants ?? [];
        if (vars.length === 0) {
            return;
        }
        if (vars.length === 1) {
            if (lineStock(product, vars[0]) <= 0 && !product.allow_negative_stock) {
                const issues = getComponentStockIssues(product, vars[0]);
                if (issues.length > 0) {
                    void showComponentStockIssuesModal(product, issues);
                } else {
                    toastWarning(`Stok "${product.name} — ${vars[0].name}" habis.`);
                }
                return;
            }
            proceedToModifiersOrAdd(product, vars[0]);
            return;
        }
        variantPickerProduct.value = product;
        variantPickerOpen.value = true;
        return;
    }
    proceedToModifiersOrAdd(product, null);
}

function confirmVariantPick(variant: ProductVariant) {
    const p = variantPickerProduct.value;
    if (!p) return;
    if (lineStock(p, variant) <= 0) return;
    variantPickerOpen.value = false;
    variantPickerProduct.value = null;
    proceedToModifiersOrAdd(p, variant);
}

function cancelVariantPicker() {
    variantPickerOpen.value = false;
    variantPickerProduct.value = null;
}

function toggleModifierPickerKey(section: ModifierPickerSection, key: string) {
    const cur = modifierPickerSelectedKeys.value;
    if (section.single) {
        // Pilih satu: ganti pilihan lain di grup yang sama; klik ulang membatalkan bila tidak wajib.
        const others = cur.filter((k) => !section.options.some((o) => o.key === k));
        modifierPickerSelectedKeys.value = cur.includes(key) && !section.required ? others : [...others, key];
        return;
    }
    modifierPickerSelectedKeys.value = cur.includes(key) ? cur.filter((k) => k !== key) : [...cur, key];
}

/** Total tambahan harga dari pilihan yang sedang dicentang di popup. */
const modifierPickerExtra = computed(() => {
    const p = modifierPickerProduct.value;
    if (!p) return 0;
    return normalizedModifierOptions(p)
        .filter((o) => modifierPickerSelectedKeys.value.includes(o.key))
        .reduce((sum, o) => sum + o.price, 0);
});

/** Ubah catatan bebas pada baris keranjang (tersedia untuk semua produk). */
async function editCartItemNote(item: CartItem) {
    const result = await Swal.fire({
        title: 'Catatan item',
        text: item.product.name,
        input: 'text',
        inputValue: item.note ?? '',
        inputPlaceholder: 'Mis. es dipisah, jangan pakai sedotan',
        inputAttributes: { maxlength: String(ITEM_NOTE_MAX), autocapitalize: 'sentences' },
        showCancelButton: true,
        confirmButtonText: 'Simpan',
        cancelButtonText: 'Batal',
    });
    if (result.isConfirmed) {
        item.note = cleanItemNote(result.value as string);
    }
}

function confirmModifierPicker() {
    const p = modifierPickerProduct.value;
    if (!p) {
        return;
    }
    const sections = modifierPickerSections(p);
    const missing = sections.find(
        (s) => s.required && !s.options.some((o) => modifierPickerSelectedKeys.value.includes(o.key)),
    );
    if (missing) {
        toastWarning(`Pilih ${missing.name} dulu.`);
        return;
    }
    const selected = sections.flatMap((s) => s.options).filter((o) => modifierPickerSelectedKeys.value.includes(o.key));
    const v = pendingVariantForModifier.value;
    addToCartInternal(p, v, selected, cleanItemNote(modifierPickerNote.value));
    modifierPickerOpen.value = false;
    modifierPickerProduct.value = null;
    modifierPickerSelectedKeys.value = [];
    modifierPickerNote.value = '';
    pendingVariantForModifier.value = null;
}

function cancelModifierPicker() {
    modifierPickerOpen.value = false;
    modifierPickerProduct.value = null;
    modifierPickerSelectedKeys.value = [];
    modifierPickerNote.value = '';
    pendingVariantForModifier.value = null;
}

const removeFromCart = (lineId: string) => {
    const index = cart.value.findIndex((item) => item.lineId === lineId);
    if (index > -1) {
        cart.value.splice(index, 1);
    }
};

// Keranjang yang dikosongkan manual tidak lagi mewakili open bill / pre-order
// yang tadi dimuat; penjualan berikutnya harus menjadi transaksi baru.
watch(
    () => cart.value.length,
    (length) => {
        if (length === 0 && activePreOrderId.value !== null) detachActiveOrder();
    },
);

const updateQuantity = (lineId: string, newQuantity: number) => {
    const item = cart.value.find((item) => item.lineId === lineId);
    if (item) {
        const p = item.product;
        const rounded = roundCartQty(newQuantity, p);
        const stk = lineStock(p, item.variant);
        const dec = !!p.allows_decimal;
        if (rounded <= 0 || (dec && rounded < 0.0001)) {
            removeFromCart(lineId);
        } else if (p.allow_negative_stock || lteStock(rounded, stk, dec)) {
            item.quantity = dec ? rounded : Math.round(rounded);
            // Berat diubah manual: baris tidak lagi dijual senilai rupiah.
            item.targetAmount = null;
            recalcLine(item);
        }
    }
};

function onLineQtyChange(item: CartItem, raw: string) {
    const v = Number(String(raw).replace(',', '.'));
    if (!Number.isFinite(v)) {
        return;
    }
    updateQuantity(item.lineId, v);
}

watch(
    () => [props.store?.fnb_enabled, props.store?.default_service_charge_percent] as const,
    () => {
        const store = props.store;
        if (store?.fnb_enabled) {
            serviceChargePercent.value = Number(store.default_service_charge_percent) || 0;
        } else {
            serviceChargePercent.value = 0;
            tipAmount.value = 0;
            tableReference.value = '';
            orderType.value = 'dine_in';
            orderSource.value = 'direct';
            commissionPercent.value = 0;
        }
    },
    { immediate: true },
);

const subtotal = computed(() => {
    return cart.value.reduce((sum, item) => sum + Number(item.subtotal), 0);
});

/** Modul Diskon per Produk (pengaturan toko); default nonaktif bila flag tidak dikirim. */
const productDiscountEnabled = computed(() => props.store?.product_discount_enabled === true);

function effectiveLineDiscount(item: CartItem): number {
    if (!productDiscountEnabled.value) {
        return 0;
    }
    const raw = Math.max(0, Number(item.lineDiscount) || 0);
    return Math.min(Math.round(raw * 100) / 100, Number(item.subtotal));
}

const lineDiscountTotal = computed(() => Math.round(cart.value.reduce((sum, item) => sum + effectiveLineDiscount(item), 0) * 100) / 100);

const netSubtotal = computed(() => Math.max(0, Math.round((subtotal.value - lineDiscountTotal.value) * 100) / 100));

const discountEditingLineId = ref<string | null>(null);

function toggleLineDiscountEditor(item: CartItem) {
    discountEditingLineId.value = discountEditingLineId.value === item.lineId ? null : item.lineId;
}

function clearLineDiscount(item: CartItem) {
    item.lineDiscount = 0;
    discountEditingLineId.value = null;
}

function cartLineMatchesDiscountScope(d: ActiveDiscount, item: CartItem): boolean {
    const pIds = d.applicable_products;
    const cats = d.applicable_categories;
    const hasP = Array.isArray(pIds) && pIds.length > 0;
    const hasC = Array.isArray(cats) && cats.length > 0;
    if (!hasP && !hasC) {
        return true;
    }
    if (hasP && pIds!.includes(item.product.id)) {
        return true;
    }
    if (hasC && item.product.category && cats!.includes(item.product.category)) {
        return true;
    }
    return false;
}

function eligibleSubtotalForDiscount(d: ActiveDiscount): number {
    let el = 0;
    for (const item of cart.value) {
        if (cartLineMatchesDiscountScope(d, item)) {
            el += Number(item.subtotal) - effectiveLineDiscount(item);
        }
    }
    return el;
}

/** Selaras dengan server: per grup produk+varian, diskon = harga rata-rata × qty gratis. */
function buyXGetYDiscountAmount(d: ActiveDiscount): number {
    const buyX = d.buy_x != null ? Number(d.buy_x) : 0;
    const getY = d.get_y != null ? Number(d.get_y) : 0;
    if (!Number.isFinite(buyX) || !Number.isFinite(getY) || buyX < 1 || getY < 1) {
        return 0;
    }
    const den = buyX + getY;
    const groups = new Map<string, { qty: number; sub: number }>();
    for (const item of cart.value) {
        if (!cartLineMatchesDiscountScope(d, item)) {
            continue;
        }
        const key = `${item.product.id}_${item.variant?.id ?? 0}`;
        const cur = groups.get(key) ?? { qty: 0, sub: 0 };
        cur.qty += item.quantity;
        cur.sub += Number(item.subtotal);
        groups.set(key, cur);
    }
    let total = 0;
    for (const g of groups.values()) {
        if (g.qty <= 0 || g.sub <= 0) {
            continue;
        }
        const bundles = Math.floor(g.qty / den + 1e-9);
        if (bundles < 1) {
            continue;
        }
        const freeUnits = getY * bundles;
        const unitAvg = g.sub / g.qty;
        const disc = Math.min(Math.round(freeUnits * unitAvg * 100) / 100, g.sub);
        total += disc;
    }
    return Math.min(Math.round(total * 100) / 100, netSubtotal.value);
}

const applyDiscountCode = () => {
    discountError.value = '';
    const raw = discountCode.value.trim();
    if (!raw) {
        appliedDiscount.value = null;
        return;
    }
    const key = raw.toUpperCase();
    const d = props.activeDiscounts.find((x) => x.code && x.code.toUpperCase() === key);
    if (!d) {
        appliedDiscount.value = null;
        discountError.value = 'Kode tidak ditemukan atau tidak aktif.';
        return;
    }
    const elig = eligibleSubtotalForDiscount(d);
    if (d.minimum_amount && elig < Number(d.minimum_amount)) {
        appliedDiscount.value = null;
        discountError.value = 'Subtotal belum memenuhi minimum diskon.';
        return;
    }
    appliedDiscount.value = d;
};

const discountAmount = computed(() => {
    const d = appliedDiscount.value;
    if (!d) return 0;
    const elig = eligibleSubtotalForDiscount(d);
    if (d.minimum_amount && elig < Number(d.minimum_amount)) return 0;
    if (d.type === 'buy_x_get_y') {
        return buyXGetYDiscountAmount(d);
    }
    if (d.type === 'percentage') {
        return Math.round(elig * (Number(d.value) / 100) * 100) / 100;
    }
    return Math.min(Number(d.value), elig);
});

const afterDiscount = computed(() => Math.max(0, Math.round((netSubtotal.value - discountAmount.value) * 100) / 100));

/** Nilai voucher loyalitas yang benar-benar terpakai (dibatasi sisa tagihan setelah diskon). */
const appliedVoucherAmount = computed(() =>
    Math.min(Math.round(loyaltyVoucherValue.value * 100) / 100, afterDiscount.value),
);

/** Sisa tagihan setelah diskon promo & voucher loyalitas (basis pajak & service charge). */
const afterVoucher = computed(() => Math.max(0, Math.round((afterDiscount.value - appliedVoucherAmount.value) * 100) / 100));

const serviceChargeAmount = computed(() => {
    if (!props.store?.fnb_enabled) {
        return 0;
    }
    const pct = Number(serviceChargePercent.value) || 0;
    if (pct <= 0) {
        return 0;
    }
    return Math.round(afterVoucher.value * (pct / 100) * 100) / 100;
});

const taxAmount = computed(() => {
    if (!props.store || props.store?.tax_enabled === false || props.store?.tax_enabled === undefined) return 0;

    const taxRate = props.store?.tax_rate || 0;
    if (isNaN(taxRate)) {
        return 0;
    }

    const base = serviceChargeAmount.value > 0 ? afterVoucher.value + serviceChargeAmount.value : afterVoucher.value;

    return Math.round(base * (taxRate / 100) * 100) / 100;
});

const totalAmount = computed(() => {
    const tip = props.store?.fnb_enabled ? Math.max(0, Number(tipAmount.value) || 0) : 0;
    return Math.round((afterVoucher.value + serviceChargeAmount.value + taxAmount.value + tip + deliveryFee.value) * 100) / 100;
});

/** DP yang benar-benar mengurangi tagihan (tidak melebihi total). */
const preOrderDepositApplied = computed(() => {
    if (activePreOrderId.value === null) {
        return 0;
    }
    const dep = preOrderDepositReceived.value;
    return Math.min(Math.max(0, dep), totalAmount.value);
});

/** Sisa yang harus dibayar di kasir (setelah DP pre-order). */
const balanceDue = computed(() => Math.max(0, Math.round((totalAmount.value - preOrderDepositApplied.value) * 100) / 100));

const cartHasPrescriptionLine = computed(
    () => props.store?.pharmacy_enabled === true && cart.value.some((i) => i.product.pharmacy_sale_class === 'prescription'),
);

const cartHasLimitedLine = computed(
    () => props.store?.pharmacy_enabled === true && cart.value.some((i) => i.product.pharmacy_sale_class === 'limited'),
);

/** Jumlah orang yang sudah dirapikan ke rentang 1–20. */
const splitBillN = computed(() => Math.max(1, Math.min(20, Math.round(Number(splitBillCount.value) || 1))));
/** Ringkasan satu baris, mis. "2 × 8.067 + 1 × 8.066" (pembulatan rupiah bisa membuat bagian tak sama). */
const splitBillSummary = computed(() => {
    const preview = splitBillPreview.value;
    if (!preview) return '';
    // Dikelompokkan menurut nominal yang tampil, supaya selisih di bawah satu rupiah tidak memecah baris.
    const groups = new Map<string, number>();
    for (const a of preview.shares) {
        const shown = formatCurrency(a);
        groups.set(shown, (groups.get(shown) ?? 0) + 1);
    }
    return [...groups.entries()].map(([shown, count]) => `${count} × ${shown}`).join(' + ');
});
const splitBillPreview = computed(() => {
    if (!props.store?.fnb_enabled) {
        return null;
    }
    const n = Math.max(1, Math.min(20, Math.round(Number(splitBillCount.value) || 1)));
    if (n < 2) {
        return null;
    }
    const shares = splitTotalIntoRupiahShares(totalAmount.value, n);
    if (shares.length < 2) {
        return null;
    }
    return { count: n, shares };
});

watch([totalAmount, paymentMethod, balanceDue], () => {
    if (isCredit.value) return; // jangan timpa saat mode kredit
    if (paymentMethod.value && paymentMethod.value !== 'cash' && paymentMethod.value !== 'split') {
        amountPaid.value = balanceDue.value;
    }
});

watch(subtotal, () => {
    const d = appliedDiscount.value;
    if (!d) return;
    if (d.minimum_amount && eligibleSubtotalForDiscount(d) < Number(d.minimum_amount)) {
        appliedDiscount.value = null;
        discountError.value = 'Diskon dihapus: syarat minimum tidak terpenuhi.';
    }
});

watch(customerType, () => {
    for (const item of cart.value) recalcLine(item);
    if (!isCredit.value) amountPaid.value = balanceDue.value;
});

// Ganti sumber pesanan → harga tiap baris mengikuti harga kanal itu (kembali ke harga toko saat Walk In).
watch(salesChannel, () => {
    for (const item of cart.value) recalcLine(item);
    if (!isCredit.value) amountPaid.value = balanceDue.value;
});

watch(
    () => props.store?.wholesale_enabled,
    (enabled) => {
        if (enabled === false) customerType.value = 'ecer';
    },
    { immediate: true },
);

const changeAmount = computed(() => {
    return Math.max(0, amountPaid.value - cashDue.value);
});

// ─── Layar Pelanggan (layar kedua): kirim belanjaan, total, dan pembayaran ke layar depan
const CUSTOMER_DISPLAY_PAY_LABELS: Record<string, string> = {
    cash: 'Tunai',
    ewallet: 'E-Wallet / QRIS',
    qris: 'QRIS',
    card: 'Kartu',
    transfer: 'Transfer bank',
    bank_transfer: 'Transfer bank',
    split: 'Bagi pembayaran',
    credit: 'Bayar nanti',
    other: 'Non-tunai',
};
// Layar dibuka dari menu Layar Pelanggan; POS hanya mengirim keadaannya.
useCustomerDisplay(
    () => (props.store as { customer_display?: { url: string; channel: string } | null } | undefined)?.customer_display ?? null,
    () => {
        const method = isCredit.value ? 'credit' : (paymentMethod.value ?? '');
        const done = showInvoicePopup.value && transactionData.value ? transactionData.value : null;
        const doneMethod = String(done?.payment_method ?? '');
        return {
            lines: cart.value.map((item) => {
                const discount = effectiveLineDiscount(item);
                return {
                    name: item.product.name,
                    detail: [item.variant?.name, ...item.selectedModifiers.map((m) => m.label)].filter(Boolean).join(' · '),
                    qty: Number(item.quantity) || 0,
                    unit: Number.isInteger(Number(item.quantity)) ? '' : (item.product.unit ?? ''),
                    total: Math.max(0, Number(item.subtotal) - discount),
                    discount,
                };
            }),
            totals: {
                subtotal: subtotal.value,
                discount: lineDiscountTotal.value + discountAmount.value + appliedVoucherAmount.value,
                service: serviceChargeAmount.value,
                tax: taxAmount.value,
                tip: props.store?.fnb_enabled ? Math.max(0, Number(tipAmount.value) || 0) : 0,
                delivery: deliveryFee.value,
                deposit: preOrderDepositApplied.value,
                total: totalAmount.value,
                due: balanceDue.value,
            },
            taxName: props.store?.tax_name ?? '',
            paying: checkoutOpen.value,
            payment: {
                method,
                label: CUSTOMER_DISPLAY_PAY_LABELS[method] ?? '',
                paid: method === 'cash' ? Number(amountPaid.value) || 0 : 0,
                change: method === 'cash' ? changeAmount.value : 0,
            },
            paid: done
                ? {
                      total: Number(done.total_amount) || 0,
                      paid: Number(done.amount_paid) || 0,
                      change: Number(done.change_amount) || 0,
                      method: doneMethod,
                      label: CUSTOMER_DISPLAY_PAY_LABELS[doneMethod] ?? '',
                  }
                : null,
            customer: customerName.value.trim(),
            cashier: activeCashier.value?.employee_name ?? '',
        };
    },
);
/** Kekurangan uang tunai; kredit boleh bayar sebagian, jadi tidak dianggap kurang. */
const cashShortfall = computed(() => (isCredit.value ? 0 : Math.max(0, cashDue.value - amountPaid.value)));
/** Keterangan satu baris di bawah total pada layar input uang versi HP. */
const cashStepNotes = computed(() => {
    const parts: string[] = [];
    if (lineDiscountTotal.value > 0) parts.push(`diskon item −${formatCurrency(lineDiscountTotal.value)}`);
    if (discountAmount.value > 0) parts.push(`diskon −${formatCurrency(discountAmount.value)}`);
    if (props.store?.tax_enabled === true) parts.push(`termasuk ${props.store.tax_name} ${formatCurrency(taxAmount.value)}`);
    if (activePreOrderId.value !== null && preOrderDepositApplied.value > 0) {
        parts.push(`DP −${formatCurrency(preOrderDepositApplied.value)}`);
    }
    const text = parts.join(' · ');
    return text.charAt(0).toUpperCase() + text.slice(1);
});

/** Pecahan uang kertas yang beredar di Indonesia. */
const CASH_DENOMINATIONS = [1000, 2000, 5000, 10000, 20000, 50000, 100000];
/** Kelipatan pembulatan yang lazim dipakai kasir saat menerima gabungan beberapa lembar. */
const CASH_ROUNDING_STEPS = [5000, 10000, 25000, 50000, 100000];

/**
 * Saran nominal bayar yang menyesuaikan total belanja.
 * Hanya nominal di atas tagihan yang ditampilkan, supaya kasir tidak salah input.
 */
const cashSuggestions = computed<number[]>(() => {
    const due = cashDue.value;
    if (due <= 0) {
        return [];
    }

    const candidates = new Set<number>();
    for (const nominal of CASH_DENOMINATIONS) {
        if (nominal > due) {
            candidates.add(nominal);
        }
    }
    for (const step of CASH_ROUNDING_STEPS) {
        const rounded = Math.ceil(due / step) * step;
        if (rounded > due) {
            candidates.add(rounded);
        }
    }

    return [...candidates].sort((a, b) => a - b).slice(0, 5);
});

/** Isi jumlah bayar dari tombol saran; kembalian ikut terhitung otomatis. */
const applyCashSuggestion = (nominal: number) => {
    amountPaid.value = nominal;
    cashInputTyping.value = false;
};

/**
 * Batas nominal uang diterima (Rp 999 miliar, sama dengan batas server).
 * Mencegah angka kepanjangan — mis. barcode ter-scan ke kolom ini — terkirim.
 */
const MAX_CASH_DIGITS = 12;

const numpadInput = (digit: string): void => {
    cashKeyReplaces.value = false;
    const current = String(Math.round(amountPaid.value || 0));
    const next = current === '0' ? digit : current + digit;
    if (next.length > MAX_CASH_DIGITS) return;
    amountPaid.value = Number(next);
};

/**
 * Ketikan keyboard fisik di langkah tunai saat kolom nominal tidak bisa diketik langsung.
 * Angka pertama mengganti nominal pas yang terisi otomatis (setara "pilih semua" di kolom
 * yang terfokus); angka berikutnya menambah di belakang. Mengembalikan true bila tombol ditangani.
 */
const cashKeyReplaces = ref(false);
function handleCashKey(event: KeyboardEvent): boolean {
    if (/^[0-9]$/.test(event.key)) {
        event.preventDefault();
        if (cashKeyReplaces.value) {
            cashKeyReplaces.value = false;
            amountPaid.value = Number(event.key);
        } else {
            numpadInput(event.key);
        }
        return true;
    }
    if (event.key === 'Backspace') {
        event.preventDefault();
        numpadBackspace();
        return true;
    }
    return false;
}

/** Tampilan kolom tunai: diformat saat tidak diketik, angka mentah saat diketik. */
const cashInputTyping = ref(false);
const cashInputDisplay = computed(() => {
    if (cashInputTyping.value) {
        // Saat mengetik pun tampil berpemisah ribuan (20.000), bukan 20000.
        return amountPaid.value > 0 ? Math.round(amountPaid.value).toLocaleString('id-ID') : '';
    }
    return amountPaid.value > 0 ? formatCurrency(amountPaid.value) : '—';
});

/** Terima ketikan angka dari keyboard fisik; non-digit diabaikan. */
function onCashInput(input: HTMLInputElement) {
    cashInputTyping.value = true;
    const digits = input.value.replace(/\D/g, '').slice(0, MAX_CASH_DIGITS);
    amountPaid.value = digits === '' ? 0 : Number(digits);
    // Digit yang terpotong tidak mengubah amountPaid, jadi Vue tidak merender
    // ulang; samakan isi kolom secara manual supaya sisa ketikan tidak tertinggal.
    void nextTick(() => {
        if (input.value !== cashInputDisplay.value) input.value = cashInputDisplay.value;
    });
}

function submitFromCashInput() {
    cashInputTyping.value = false;
    if (!isProcessingPayment.value && amountPaid.value >= cashDue.value) {
        processPayment();
    }
}

const numpadBackspace = (): void => {
    cashKeyReplaces.value = false;
    const current = String(Math.round(amountPaid.value || 0));
    const next = current.length > 1 ? current.slice(0, -1) : '0';
    amountPaid.value = Number(next);
    cashInputTyping.value = false;
};

/** Reset keranjang dan state pembayaran setelah transaksi selesai */
function resetCartState() {
    cartSheetOpen.value = false;
    checkoutOpen.value = false;
    paymentStep.value = 'method';
    cart.value = [];
    amountPaid.value = 0;
    customerName.value = '';
    stampCustomer.value = null;
    customerType.value = 'ecer';
    customerPhone.value = '';
    pharmacySaleReference.value = '';
    prescription.value = { reference: '', number: '', patient_name: '', doctor_name: '', issued_at: '' };
    discountCode.value = '';
    appliedDiscount.value = null;
    discountError.value = '';
    removeLoyaltyVoucher();
    tipAmount.value = 0;
    resetDelivery();
    tableReference.value = '';
    orderType.value = 'dine_in';
    orderSource.value = 'direct';
    commissionPercent.value = 0;
    splitBillCount.value = 1;
    if (props.store?.fnb_enabled) {
        serviceChargePercent.value = Number(props.store?.default_service_charge_percent) || 0;
    }
    activePreOrderId.value = null;
    activePreOrderNumber.value = null;
    activeFromOpenBill.value = false;
    preOrderDepositReceived.value = 0;
    cashInputTyping.value = false;
    splitNonCashLines.value = [];
    // Transaksi berikutnya memakai kunci idempotensi baru.
    posIdempotencyKey.value = null;
    resetCreditMode();
}

/** Update saldo shift secara lokal (optimistic) agar UI langsung terasa. */
function applyOptimisticCashShiftUpdate(cashPortion: number, totalAmount: number) {
    const shift = cashShiftOpen.value;
    if (!shift) return;
    const cash = Math.max(0, Math.min(cashPortion, totalAmount));
    cashShiftOpen.value = {
        ...shift,
        expected_cash: shift.expected_cash === null ? null : shift.expected_cash + cash,
        expected_non_cash: (shift.expected_non_cash ?? 0) + (totalAmount - cash),
    };
}

/** Refresh data cash shift dari server (tanpa reload halaman). */
async function refreshCashShift() {
    if (!allowsAdvancedRetail.value) return;
    try {
        const res = await fetch('/pos/cash-shift-current', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
        });
        if (!res.ok) return;
        const data = (await res.json()) as { cashShiftOpen: CashShiftOpen | null };
        cashShiftOpen.value = data.cashShiftOpen ?? null;
    } catch {
        /* gagal fetch — biarkan data lama */
    }
}

/** ===== Pesanan meja belum bayar (Scan Meja) ===== */

async function fetchTableUnpaid() {
    if (!scanMejaEnabled.value) return;
    tableUnpaidLoading.value = true;
    try {
        const res = await fetch('/table-orders/unpaid', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
        });
        if (!res.ok) throw new Error('Gagal memuat pesanan meja');
        const data = await res.json();
        tableUnpaid.value = data.orders ?? [];
    } catch (e) {
        console.error('[pesanan-meja] fetch error', e);
    } finally {
        tableUnpaidLoading.value = false;
    }
}

function openTablePay(order: TableUnpaidOrder) {
    tablePayTarget.value = order;
    // Pilihan pelanggan di menu digital dipetakan ke metode POS.
    const m = order.payment_method ?? 'cash';
    tablePayMethod.value = m === 'cash' ? 'cash' : ['qris', 'ewallet'].includes(m) ? 'ewallet' : 'other';
    tablePayCash.value = '';
}

const tablePayChange = computed(() => {
    const paid = Number(tablePayCash.value.replace(/[^0-9]/g, '') || 0);
    return tablePayTarget.value && paid > 0 ? paid - tablePayTarget.value.total_amount : null;
});

async function submitTablePay() {
    const order = tablePayTarget.value;
    if (!order || tablePaySubmitting.value) return;
    tablePaySubmitting.value = true;
    try {
        const res = await fetch(`/table-orders/${order.id}/pay`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
            body: JSON.stringify({ payment_method: tablePayMethod.value }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message ?? 'Pembayaran gagal dicatat');
        }
        toastSuccess(data.message ?? 'Pembayaran pesanan meja dicatat.');
        tablePayTarget.value = null;
        await fetchTableUnpaid();
        router.reload({ only: ['unpaid_table_order_count'] });
    } catch (e: any) {
        toastError(e.message ?? 'Pembayaran gagal dicatat');
    } finally {
        tablePaySubmitting.value = false;
    }
}

/** ===== Open Bills (Order Hold) Handlers ===== */

async function fetchOpenBills() {
    if (!props.store?.open_bill_enabled) return;
    openBillsLoading.value = true;
    try {
        const params = new URLSearchParams();
        if (openBillsSearch.value.trim()) params.set('q', openBillsSearch.value.trim());
        const res = await fetch(`/pos/order-holds?${params}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
        });
        if (!res.ok) throw new Error('Gagal memuat open bills');
        const data = await res.json();
        if (data.success) {
            openBills.value = data.holds ?? [];
        }
    } catch (e) {
        console.error('[open-bills] fetch error', e);
        toastError('Gagal memuat daftar pesanan');
    } finally {
        openBillsLoading.value = false;
    }
}

function openOpenBillsDrawer() {
    openBillsDrawerOpen.value = true;
    openBillsSearch.value = '';
    fetchOpenBills();
    fetchTableUnpaid();
}

function closeOpenBillsDrawer() {
    openBillsDrawerOpen.value = false;
    openBillsSelectedId.value = null;
}

async function loadOpenBillToCart(bill: OpenBill) {
    try {
        const res = await fetch(`/pos/order-holds/${bill.id}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfTokenPos() },
        });
        if (!res.ok) throw new Error('Gagal memuat detail pesanan');
        const data = await res.json();
        if (!data.success) throw new Error(data.message ?? 'Gagal memuat pesanan');

        const hold = data.hold;
        // Populate cart dari hold items — resolve objek product/variant dari katalog
        // agar sama seperti CartItem hasil addToCart (template & payload butuh itu).
        const newCart: CartItem[] = [];
        for (const it of hold.items ?? []) {
            const product = localProducts.value.find((p) => p.id === it.product_id);
            if (!product) continue;
            let variant: ProductVariant | null = null;
            if (product.has_variants) {
                variant = product.variants?.find((v) => v.id === it.product_variant_id) ?? null;
                if (!variant) continue;
            }
            const item: CartItem = {
                lineId: crypto.randomUUID(),
                product,
                variant,
                quantity: roundCartQty(Number(it.quantity), product),
                subtotal: 0,
                selectedModifiers: hydrationModifiersForProduct(product, it.modifiers ?? []),
                note: hydrationNote(it.modifiers),
                negoPrice: it.negotiated_unit_price ?? null,
                targetAmount: it.target_amount ?? null,
            };
            recalcLine(item);
            newCart.push(item);
        }
        if (newCart.length === 0 && (hold.items ?? []).length > 0) {
            toastError('Produk pada pesanan tidak ditemukan di katalog saat ini');
            return;
        }
        cart.value = newCart;
        // Set referensi meja & tipe order
        tableReference.value = hold.table_reference ?? '';
        orderType.value = hold.order_type ?? 'dine_in';
        customerName.value = hold.customer_name ?? '';
        activePreOrderId.value = hold.id;
        activePreOrderNumber.value = hold.transaction_number;
        activeFromOpenBill.value = true;

        // Tutup drawer & buka keranjang (mobile)
        closeOpenBillsDrawer();
        cartSheetOpen.value = true;
        toastSuccess(`Memuat pesanan ${hold.transaction_number}`, 3000);
    } catch (e: any) {
        console.error('[open-bills] load error', e);
        toastError(e.message ?? 'Gagal memuat pesanan');
    }
}

async function saveOrderHold() {
    if (!saveOrderForm.value.items.length) {
        toastWarning('Keranjang kosong');
        return;
    }
    if (props.store?.fnb_enabled && !saveOrderForm.value.table_reference.trim()) {
        toastWarning('Nomor meja wajib diisi');
        return;
    }

    saveOrderLoading.value = true;
    try {
        const res = await fetch('/pos/order-hold', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': csrfTokenPos(),
            },
            body: JSON.stringify({
                items: saveOrderForm.value.items,
                order_type: saveOrderForm.value.order_type || null,
                table_reference: saveOrderForm.value.table_reference,
                customer_name: saveOrderForm.value.customer_name || null,
                notes: saveOrderForm.value.notes || null,
                hold_id: saveOrderUpdating.value ? activePreOrderId.value : null,
            }),
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            if (data.code === 'order_cancelled') {
                // Bill sudah dibatalkan di perangkat lain: lepaskan keranjang supaya bisa disimpan sebagai bill baru.
                detachActiveOrder();
                void fetchOpenBills();
            }
            throw new Error(data.message ?? 'Gagal menyimpan pesanan');
        }
        const savedTxNumber: string = data.transaction?.transaction_number ?? '';

        saveOrderDrawerOpen.value = false;
        resetCartState();
        void fetchOpenBills();
        toastSuccess(data.updated ? `Pesanan ${savedTxNumber} diperbarui` : `Pesanan ${savedTxNumber} tersimpan`, 3000);

        // Cetak KOT setelah simpan (berdasarkan pilihan pengguna di drawer).
        if (saveOrderForm.value.print_kot) {
            try {
                await printKotForTransaction({
                    transactionNumber: savedTxNumber,
                    tableReference: saveOrderForm.value.table_reference,
                    orderType: saveOrderForm.value.order_type,
                    customerName: saveOrderForm.value.customer_name || null,
                    items: data.transaction.items.map((it: any) => ({
                        product_name: it.product_name,
                        quantity: Number(it.quantity),
                        modifiers: it.modifiers ?? [],
                    })),
                });
            } catch (e) {
                console.warn('[open-bills] KOT print failed', e);
            }
        }

        // Reset form setelah selesai
        saveOrderForm.value.items = [];
        saveOrderForm.value.table_reference = '';
        saveOrderForm.value.customer_name = '';
        saveOrderForm.value.notes = '';
    } catch (e: any) {
        console.error('[open-bills] save error', e);
        toastError(e.message ?? 'Gagal menyimpan pesanan');
    } finally {
        saveOrderLoading.value = false;
    }
}

/** Cetak KOT via Bluetooth jika terhubung, fallback ke dialog cetak browser. */
async function printKotForTransaction(opts: {
    transactionNumber: string;
    tableReference: string | null;
    orderType?: string | null;
    customerName?: string | null;
    items: Array<{ product_name: string; quantity: number; modifiers?: Array<{ label?: string }> | null }>;
}) {
    const r = mergeReceiptConfig(null, (props.store?.receipt ?? defaultReceiptFallback()) as Partial<ReceiptConfig>);
    const paper: 58 | 80 = r.paper_width_mm === 58 ? 58 : 80;

    const kotRole = kotPrinterRole();
    if (kotRole) {
        try {
            const lines = buildKotPlainLines({
                storeName: String(props.store?.receipt?.header_name ?? props.store?.name ?? 'Toko'),
                transactionNumber: opts.transactionNumber,
                completedAt: new Date().toISOString(),
                orderType: opts.orderType ?? null,
                tableReference: opts.tableReference,
                customerName: opts.customerName,
                cashierName: null,
                items: opts.items,
                paperWidthMm: paper,
            });
            const bytes = receiptLinesToEscPos(lines);
            const printed = await printEscPosBytes(bytes, kotRole);
            if (printed.success) {
                void toastSuccess('KOT berhasil dicetak ke printer Bluetooth.', 3000);
                return;
            }
            console.warn('[kot] Bluetooth gagal, fallback browser:', printed.error);
        } catch (e) {
            const msg = e instanceof Error ? e.message : String(e);
            console.warn('[kot] Bluetooth gagal, fallback browser:', msg);
        }
    }
    // Fallback: cetak via browser
    printKitchenTicket({
        storeName: String(props.store?.receipt?.header_name ?? props.store?.name ?? 'Toko'),
        transactionNumber: opts.transactionNumber,
        completedAt: new Date().toISOString(),
        orderType: opts.orderType ?? null,
        tableReference: opts.tableReference,
        customerName: opts.customerName,
        items: opts.items,
        paperWidthMm: paper,
    });
}

/** Isi keranjang dalam bentuk baris open bill (harga final tetap dihitung server). */
function cartToHoldItems() {
    return cart.value.map((it) => ({
        product_id: it.product.id,
        product_variant_id: it.variant?.id ?? null,
        quantity: it.quantity,
        unit_price: it.subtotal / Math.max(it.quantity, 0.0001),
        modifiers: (it.selectedModifiers ?? []).map((m) => ({ key: m.key })),
        notes: it.note || null,
        product_name: it.product.name,
        variant_label: it.variant?.name ?? null,
        negotiated_unit_price: it.negoPrice ?? null,
        target_amount: it.targetAmount ?? null,
    }));
}

/** Keranjang dimuat dari open bill → Simpan Order memperbarui bill itu, bukan membuat bill baru. */
const saveOrderUpdating = computed(() => activeFromOpenBill.value && activePreOrderId.value !== null);

function openSaveOrderDrawer() {
    if (!cart.value.length) {
        toastWarning('Keranjang kosong');
        return;
    }
    saveOrderForm.value.items = cartToHoldItems();
    saveOrderForm.value.order_type = orderType.value || 'dine_in';
    saveOrderForm.value.table_reference = tableReference.value;
    saveOrderForm.value.customer_name = customerName.value;
    saveOrderForm.value.notes = '';
    saveOrderForm.value.print_kot = false;
    // Popup bayar adalah Dialog modal: selama terbuka, ketukan di luar isinya
    // dimatikan (pointer-events di <body>) sehingga ketukan pada popup ini tembus
    // ke tombol "Selesaikan" di bawahnya dan transaksi malah terbayar. Tutup dulu.
    if (checkoutOpen.value) closeCheckout();
    saveOrderDrawerOpen.value = true;
}

async function cancelOpenBill(bill: OpenBill) {
    // Nama pelanggan & meja diketik kasir → wajib di-escape sebelum masuk ke html dialog.
    const esc = (s: unknown) =>
        String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string);
    const who = [bill.customer_name, bill.table_reference ? `Meja ${bill.table_reference}` : null].filter(Boolean).join(' · ');

    const result = await Swal.fire({
        icon: 'warning',
        title: 'Batalkan pesanan ini?',
        html: `
            <div class="text-left">
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            ${who ? `<p class="truncate text-sm font-semibold text-slate-900">${esc(who)}</p>` : ''}
                            <p class="font-mono text-xs text-slate-500">${esc(bill.transaction_number)}</p>
                        </div>
                        <div class="flex-shrink-0 text-right">
                            <p class="text-sm font-bold text-slate-900">${esc(formatCurrency(bill.total_amount))}</p>
                            <p class="text-xs text-slate-500">${esc(bill.items_count)} item</p>
                        </div>
                    </div>
                </div>
                <p class="mt-3 text-sm text-slate-600">
                    Pesanan akan dihapus dari daftar <b>Pesanan Belum Bayar</b> dan tidak bisa dikembalikan.
                </p>
                <p class="mt-3 text-sm font-medium text-slate-700">
                    Alasan pembatalan <span class="font-normal text-slate-400">(opsional)</span>
                </p>
            </div>
        `,
        input: 'text',
        inputPlaceholder: 'Mis. pelanggan batal pesan, salah input',
        inputAttributes: { maxlength: '200', autocapitalize: 'sentences', 'aria-label': 'Alasan pembatalan' },
        showCancelButton: true,
        confirmButtonText: 'Ya, batalkan pesanan',
        cancelButtonText: 'Tidak jadi',
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#64748b',
        reverseButtons: true,
        focusCancel: false,
        customClass: {
            popup: 'rounded-2xl shadow-2xl font-sans',
            title: 'text-lg font-bold text-slate-900',
            htmlContainer: 'text-sm text-slate-600',
            input: 'mt-2 w-full px-4 py-2 text-sm border border-slate-300 rounded-xl focus:ring-2 focus:ring-red-500 focus:border-red-500',
            confirmButton: 'px-5 py-2 rounded-xl font-semibold',
            cancelButton: 'px-5 py-2 rounded-xl font-semibold',
        },
    });
    if (!result.isConfirmed) return;
    const reason = String(result.value ?? '');

    try {
        const res = await fetch(`/pos/order-holds/${bill.id}/cancel`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': csrfTokenPos(),
            },
            body: JSON.stringify({ reason: reason?.trim() ?? '' }),
        });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.message ?? 'Gagal membatalkan');
        // Open bill yang dibatalkan mungkin sedang dimuat di keranjang: lepaskan,
        // supaya isi keranjang dibayar sebagai transaksi baru, bukan ke pesanan batal.
        if (activeFromOpenBill.value && activePreOrderId.value === bill.id) detachActiveOrder();
        toastSuccess('Pesanan dibatalkan', 3000);
        fetchOpenBills();
    } catch (e: any) {
        toastError(e.message ?? 'Gagal membatalkan pesanan');
    }
}

// ─── Suara bel berhasil (Web Audio API — tanpa file eksternal)
function playSuccessSound() {
    try {
        const ctx = new (window.AudioContext || (window as any).webkitAudioContext)();

        // Autoplay policy: AudioContext mulai "suspended" sampai gesture user.
        // Setelah await fetch, browser bisa tidak anggap gesture lagi — resume eksplisit.
        if (ctx.state === 'suspended') {
            void ctx.resume();
        }

        // Fungsi bantu: buat satu nada bel dengan harmonik
        function playBell(freq: number, startTime: number, vol: number) {
            // Oscillator utama (fundamental)
            const osc1 = ctx.createOscillator();
            const osc2 = ctx.createOscillator();
            const gain = ctx.createGain();

            osc1.type = 'sine';
            osc1.frequency.value = freq;

            // Harmonik ke-2 (oktaf + sedikit detune) untuk karakter "bel"
            osc2.type = 'sine';
            osc2.frequency.value = freq * 2.756; // harmonik partial bel

            const gainMix = ctx.createGain();
            gainMix.gain.value = 0.3;

            osc1.connect(gain);
            osc2.connect(gainMix);
            gainMix.connect(gain);

            // Envelope: serangan cepat, peluruhan panjang seperti bel
            gain.gain.setValueAtTime(0, startTime);
            gain.gain.linearRampToValueAtTime(vol, startTime + 0.005);
            gain.gain.exponentialRampToValueAtTime(vol * 0.3, startTime + 0.1);
            gain.gain.exponentialRampToValueAtTime(0.0001, startTime + 1.2);

            gain.connect(ctx.destination);
            osc1.start(startTime);
            osc2.start(startTime);
            osc1.stop(startTime + 1.3);
            osc2.stop(startTime + 1.3);
        }

        const t = ctx.currentTime;
        // Tiga nada naik: E5 → G#5 → B5 (akord mayor — terdengar "berhasil/sukses")
        playBell(659.25, t, 0.5); // E5
        playBell(830.61, t + 0.18, 0.45); // G#5
        playBell(987.77, t + 0.36, 0.5); // B5

        setTimeout(() => ctx.close(), 2000);
    } catch {
        // Browser tidak mendukung Web Audio API — abaikan dengan senyap
    }
}

const processPayment = async () => {
    if (!(await requireOpenCashShift())) return;
    if (!(await requireOpenAccountingPeriod())) return;
    if (cart.value.length === 0) return;
    // Mode kredit: izinkan amountPaid < balanceDue asal pelanggan sudah dipilih
    if (!isCredit.value && amountPaid.value < cashDue.value) return;
    if (splitPaymentError.value) {
        await modalError('Pembayaran belum lengkap', splitPaymentError.value);
        return;
    }
    if (deliveryEnabled.value && deliveryOn.value && !deliveryForm.value.address.trim()) {
        await modalError('Alamat antar kosong', orderTypeChoicesEnabled.value
                ? 'Isi alamat pengantaran, atau ganti tipe pesanan selain "Antar".'
                : 'Isi alamat pengantaran, atau matikan pilihan "Antar ke alamat".');
        return;
    }
    if (isCredit.value && !creditCustomerId.value) {
        await modalError(
            'Pelanggan wajib dipilih',
            'Penjualan kredit memerlukan data pelanggan. Cari nama pelanggan di kolom pencarian. Jika pelanggan belum terdaftar, klik tombol "Daftarkan Pelanggan Baru" untuk mendaftarkan secara instan tanpa meninggalkan halaman ini.',
        );
        return;
    }
    if (
        cartHasPrescriptionLine.value &&
        !String(pharmacySaleReference.value).trim() &&
        !prescription.value.reference.trim() &&
        !prescription.value.number.trim()
    ) {
        await modalError('Rujukan resep wajib', 'Keranjang berisi obat resep. Isi nomor resep atau rujukan di kolom khusus apotek.');
        return;
    }

    // Pre-validasi stok komponen sebelum kirim ke server
    for (const item of cart.value) {
        const issues = getComponentStockIssues(item.product, item.variant, item.quantity);
        if (issues.length > 0) {
            await showComponentStockIssuesModal(item.product, issues);
            return;
        }
    }

    // Open bill aktif → bayar via endpoint khusus agar transaksi asli tertutup
    // (bukan membuat transaksi baru). Pre-order juga memakai activePreOrderId, tapi
    // dibayar lewat jalur biasa dengan pre_order_id (lihat paymentData di bawah).
    if (activePreOrderId.value !== null && activeFromOpenBill.value) {
        await payActiveOpenBill();
        return;
    }

    isProcessingPayment.value = true;

    const cashPortionForShift = currentCashPortion();
    const changeForReceipt = changeAmount.value;

    // ─── Bangun payload transaksi (sama untuk online & offline)
    const paymentData: Record<string, unknown> = {
        storeId: props.store?.id,
        items: cart.value.map((item) => ({
            product_id: item.product.id,
            product_variant_id: item.variant?.id ?? null,
            quantity: item.quantity,
            unit_price: lineUnitPrice(item.product, item.variant),
            subtotal: item.subtotal,
            line_discount: effectiveLineDiscount(item),
            modifiers: item.selectedModifiers.map((m) => ({ key: m.key })),
            notes: item.note || null,
            product_name: item.product.name,
            variant_name: item.variant?.name ?? null,
            negotiated_unit_price: item.negoPrice ?? null,
            target_amount: item.targetAmount ?? null,
        })),
        ...buildPaymentFields(),
        total_amount: totalAmount.value,
        discount_amount: Math.round((discountAmount.value + lineDiscountTotal.value) * 100) / 100,
        customer_name:
            customerName.value ||
            appliedLoyaltyVoucher.value?.customer_name ||
            (isCredit.value ? creditCustomerName.value : null) ||
            null,
        customer_type: customerType.value,
        discount_code: appliedDiscount.value?.code || null,
        loyalty_voucher_code: appliedLoyaltyVoucher.value?.code || null,
        created_at: new Date().toISOString(),
        // ── Kredit / piutang
        is_credit: isCredit.value || false,
        customer_id: isCredit.value ? creditCustomerId.value : (stampCustomer.value?.id ?? null),
        debt_due_at: isCredit.value && debtDueAt.value ? debtDueAt.value : null,
    };
    if (props.store?.fnb_enabled) {
        paymentData.order_type = orderType.value;
        paymentData.table_reference = showTableField.value ? tableReference.value.trim() || null : null;
        paymentData.service_charge_percent = serviceChargePercent.value;
        paymentData.tip_amount = tipAmount.value;
        const sb = Math.max(1, Math.min(20, Math.round(Number(splitBillCount.value) || 1)));
        if (sb >= 2) paymentData.split_bill_count = sb;
    }
    const delivery = deliveryPayload();
    if (delivery) {
        paymentData.delivery = delivery;
        paymentData.delivery_fee = deliveryFee.value; // untuk struk offline
    }
    // Sumber pesanan & komisi online berlaku untuk semua jenis toko.
    paymentData.sales_channel = salesChannel.value;
    if (salesChannel.value in defaultCommissionByChannel.value) {
        paymentData.commission_percent = commissionPercent.value;
    }
    if (activePreOrderId.value !== null) paymentData.pre_order_id = activePreOrderId.value;
    if (props.store?.barbershop_enabled && selectedBarberId.value) {
        paymentData.barber_user_id = selectedBarberId.value;
    }
    if (props.store?.pharmacy_enabled) {
        const pr = String(pharmacySaleReference.value).trim();
        const prescriptionPayload = Object.fromEntries(Object.entries(prescription.value).filter(([, value]) => String(value).trim()));
        if (cartHasPrescriptionLine.value) {
            prescriptionPayload.items = cart.value
                .filter((item) => item.product.pharmacy_sale_class === 'prescription')
                .map((item) => ({ product_id: item.product.id, quantity: item.quantity }));
        }
        if (pr) paymentData.pharmacy_sale_reference = pr;
        if (Object.keys(prescriptionPayload).length) paymentData.prescription = prescriptionPayload;
    }

    // ─── Mode OFFLINE: simpan ke IndexedDB dan tampilkan struk lokal
    if (!isOnline.value) {
        try {
            const localId = await queueOfflineSale({
                ...(paymentData as unknown as Parameters<typeof queueOfflineSale>[0]),
                storeId: props.store?.id,
                cashierId: 0,
            });
            void toastInfo(
                'Transaksi disimpan offline',
                `Transaksi disimpan lokal (${localId.slice(0, 8)}...). Akan otomatis sync saat koneksi pulih.`,
            );
            // Tampilkan struk lokal (tanpa data server)
            transactionData.value = {
                id: null,
                sale_number: `OFFLINE-${localId.slice(0, 8).toUpperCase()}`,
                items: paymentData.items,
                payment_method: paymentData.payment_method,
                amount_paid: paymentData.amount_paid,
                payments: paymentData.payments ?? null,
                total_amount: paymentData.total_amount,
                change_amount: changeForReceipt,
                customer_name: paymentData.customer_name,
                payment_details:
                    props.store?.pharmacy_enabled &&
                    (cartHasPrescriptionLine.value || cartHasLimitedLine.value || paymentData.prescription || paymentData.pharmacy_sale_reference)
                        ? {
                              pharmacy: {
                                  sale_reference:
                                      paymentData.pharmacy_sale_reference ||
                                      prescription.value.reference.trim() ||
                                      prescription.value.number.trim() ||
                                      null,
                                  prescription: paymentData.prescription ?? null,
                                  has_prescription_lines: cartHasPrescriptionLine.value,
                                  has_limited_lines: cartHasLimitedLine.value,
                              },
                          }
                        : null,
                created_at: paymentData.created_at,
            } as unknown as typeof transactionData.value;
            playSuccessSound();
            lastCustomerPhone.value = customerPhone.value;
            showInvoicePopup.value = true;
            applyOptimisticCashShiftUpdate(cashPortionForShift, paymentData.total_amount as number);
            resetCartState();
        } catch (e) {
            await modalError('Gagal Simpan Offline', e instanceof Error ? e.message : 'Tidak dapat menyimpan transaksi secara offline.');
        } finally {
            isProcessingPayment.value = false;
        }
        return;
    }

    // ─── Mode ONLINE: kirim ke server seperti biasa
    try {
        const sendPayment = () =>
            fetch('/pos/process-payment', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': csrfTokenPos(),
                    'X-Pos-Idempotency-Key': currentIdempotencyKey(),
                    Accept: 'application/json',
                },
                body: JSON.stringify(paymentData),
            });

        let response = await sendPayment();

        // Server bisa mengembalikan HTML (mis. 419 CSRF, 500, atau redirect ke login)
        // alih-alih JSON. Parse dengan aman agar pesan error asli tetap terbaca.
        let rawBody = await response.text();
        let result: Record<string, unknown> = {};

        // Diskon kasir di atas batas: minta PIN owner/supervisor lalu kirim ulang (maks. 3x).
        for (let attempt = 0; attempt < 3; attempt++) {
            let parsed: Record<string, unknown> = {};
            try {
                parsed = rawBody ? JSON.parse(rawBody) : {};
            } catch {
                break;
            }
            const pinError = (parsed.errors as Record<string, string[]> | undefined)?.approval_pin?.[0];
            if (response.status !== 422 || !pinError) break;
            if (/belum mengatur PIN/.test(pinError)) break;
            const pin = await promptApprovalPin('Perlu persetujuan', pinError);
            if (!pin) {
                isProcessingPayment.value = false;
                return;
            }
            (paymentData as Record<string, unknown>).approval_pin = pin;
            response = await sendPayment();
            rawBody = await response.text();
        }

        try {
            result = rawBody ? JSON.parse(rawBody) : {};
        } catch {
            // Bukan JSON — susun pesan berdasarkan status HTTP.
            if (response.status === 419) {
                // Auto-reload halaman untuk mendapatkan token baru
                await modalError('Sesi Berakhir', 'Token keamanan telah kedaluwarsa. Halaman akan dimuat ulang...');
                setTimeout(() => window.location.reload(), 2000);
            } else if (response.status === 401 || response.status === 403) {
                await modalError('Tidak Diizinkan', 'Sesi login berakhir. Silakan login kembali.');
            } else {
                await modalError('Transaksi Gagal!', `Server mengembalikan respons tidak valid (HTTP ${response.status}).`);
            }
            return;
        }

        if (result.success) {
            transactionData.value = result.transaction;
            notifyStamps((result.transaction as { stamp_card?: StampReceiptSummary } | undefined)?.stamp_card);
            playSuccessSound();
            lastCustomerPhone.value = customerPhone.value;
            showInvoicePopup.value = true;
            applyOptimisticCashShiftUpdate(cashPortionForShift, totalAmount.value);
            resetCartState();
            void refreshCashShift();
        } else {
            const errors = result.errors as Record<string, string[]> | undefined;
            const allErrors = errors
                ? Object.entries(errors)
                      .map(([field, msgs]) => `${field}: ${msgs[0]}`)
                      .join('\n')
                : '';
            const firstError = errors ? Object.values(errors)[0]?.[0] : undefined;
            await modalError('Transaksi Gagal!', (result.message as string) || firstError || 'Gagal memproses pembayaran');
            if (import.meta.env.DEV && allErrors) console.error('Validation errors:', allErrors);
        }
    } catch (error) {
        if (import.meta.env.DEV) console.error('Payment processing error:', error);
        // "Failed to fetch" (TypeError) = kegagalan jaringan. Di WebView Android
        // navigator.onLine sering keliru melaporkan true, jadi jangan bergantung
        // padanya — perlakukan setiap network error sebagai offline dan antrikan.
        const isNetworkError = error instanceof TypeError || !navigator.onLine;
        if (isNetworkError) {
            try {
                const localId = await queueOfflineSale({
                    ...(paymentData as unknown as Parameters<typeof queueOfflineSale>[0]),
                    storeId: props.store?.id,
                    cashierId: 0,
                });
                void toastInfo(
                    'Transaksi disimpan offline',
                    `Koneksi terputus. Transaksi disimpan lokal (${localId.slice(0, 8)}...). Akan otomatis sync saat koneksi pulih.`,
                );
                // Tampilkan struk lokal agar kasir bisa lanjut melayani.
                transactionData.value = {
                    id: null,
                    sale_number: `OFFLINE-${localId.slice(0, 8).toUpperCase()}`,
                    items: paymentData.items,
                    payment_method: paymentData.payment_method,
                    amount_paid: paymentData.amount_paid,
                    payments: paymentData.payments ?? null,
                    total_amount: paymentData.total_amount,
                    change_amount: changeForReceipt,
                    customer_name: paymentData.customer_name,
                    payment_details:
                        props.store?.pharmacy_enabled &&
                        (cartHasPrescriptionLine.value || cartHasLimitedLine.value || paymentData.prescription || paymentData.pharmacy_sale_reference)
                            ? {
                                  pharmacy: {
                                      sale_reference:
                                          paymentData.pharmacy_sale_reference ||
                                          prescription.value.reference.trim() ||
                                          prescription.value.number.trim() ||
                                          null,
                                      prescription: paymentData.prescription ?? null,
                                      has_prescription_lines: cartHasPrescriptionLine.value,
                                      has_limited_lines: cartHasLimitedLine.value,
                                  },
                              }
                            : null,
                    created_at: paymentData.created_at,
                } as unknown as typeof transactionData.value;
                playSuccessSound();
                lastCustomerPhone.value = customerPhone.value;
                showInvoicePopup.value = true;
                applyOptimisticCashShiftUpdate(cashPortionForShift, paymentData.total_amount as number);
                resetCartState();
            } catch {
                await modalError('Terjadi Kesalahan!', 'Gagal memproses pembayaran dan tidak dapat menyimpan offline.');
            }
        } else {
            const detail = error instanceof Error ? error.message : String(error);
            await modalError('Terjadi Kesalahan!', `Terjadi kesalahan saat memproses pembayaran: ${detail}`);
        }
    } finally {
        isProcessingPayment.value = false;
    }
};

/** Bayar open bill aktif via /pos/order-holds/{id}/pay — menutup transaksi asli. */
async function payActiveOpenBill() {
    if (activePreOrderId.value === null) return;
    if (isCredit.value) {
        // Endpoint bayar open bill hanya menerima pembayaran lunas.
        await modalError(
            'Open Bill Belum Bisa Dicatat Hutang',
            'Batalkan dulu open bill ini dari daftar Open Bill (isi keranjang tetap ada), lalu tekan Selesaikan lagi untuk mencatatnya sebagai hutang.',
        );
        return;
    }
    isProcessingPayment.value = true;
    const cashPortionForShift = currentCashPortion();
    try {
        const payload: Record<string, unknown> = {
            ...buildPaymentFields(),
            discount_code: appliedDiscount.value?.code || null,
            loyalty_voucher_code: appliedLoyaltyVoucher.value?.code || null,
            customer_id: stampCustomer.value?.id ?? null,
            // Isi keranjang terkini: menu yang ditambahkan setelah bill dibuka ikut tertagih,
            // beserta diskon manual per barang (urutan sama dengan keranjang).
            items: cartToHoldItems().map((line, i) => ({ ...line, line_discount: effectiveLineDiscount(cart.value[i]) })),
        };
        if (props.store?.fnb_enabled) {
            payload.service_charge_percent = serviceChargePercent.value;
            payload.tip_amount = tipAmount.value;
            const sb = Math.max(1, Math.min(20, Math.round(Number(splitBillCount.value) || 1)));
            if (sb >= 2) payload.split_bill_count = sb;
        }

        const sendPay = () =>
            fetch(`/pos/order-holds/${activePreOrderId.value}/pay`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': csrfTokenPos(),
                },
                body: JSON.stringify(payload),
            });
        let res = await sendPay();
        let rawBody = await res.text();
        // Diskon kasir di atas batas: minta PIN owner/supervisor lalu kirim ulang (maks. 3x).
        for (let attempt = 0; attempt < 3; attempt++) {
            let parsed: Record<string, unknown> = {};
            try {
                parsed = rawBody ? JSON.parse(rawBody) : {};
            } catch {
                break;
            }
            const pinError = (parsed.errors as Record<string, string[]> | undefined)?.approval_pin?.[0];
            if (res.status !== 422 || !pinError || /belum mengatur PIN/.test(pinError)) break;
            const pin = await promptApprovalPin('Perlu persetujuan', pinError);
            if (!pin) return;
            payload.approval_pin = pin;
            res = await sendPay();
            rawBody = await res.text();
        }
        let result: Record<string, unknown> = {};
        try {
            result = rawBody ? JSON.parse(rawBody) : {};
        } catch {
            if (res.status === 419) {
                await modalError('Sesi Berakhir', 'Token keamanan telah kedaluwarsa. Halaman akan dimuat ulang...');
                setTimeout(() => window.location.reload(), 2000);
            } else {
                await modalError('Transaksi Gagal!', `Server mengembalikan respons tidak valid (HTTP ${res.status}).`);
            }
            return;
        }
        if (!res.ok || !result.success) {
            if (result.code === 'order_cancelled') {
                // Open bill dibatalkan (mis. dari perangkat lain) saat masih dimuat di keranjang.
                detachActiveOrder();
                void fetchOpenBills();
                await modalError(
                    'Open Bill Sudah Dibatalkan',
                    'Pesanan ini sudah dibatalkan, jadi tidak bisa dibayar. Keranjang sudah dilepas dari open bill — tekan Selesaikan lagi untuk mencatatnya sebagai transaksi baru.',
                );
                return;
            }
            await modalError('Pembayaran Gagal!', String(result.message ?? 'Gagal memproses pembayaran pesanan'));
            return;
        }

        transactionData.value = result.transaction;
        notifyStamps((result.transaction as { stamp_card?: StampReceiptSummary } | undefined)?.stamp_card);
        playSuccessSound();
        showInvoicePopup.value = true;
        applyOptimisticCashShiftUpdate(cashPortionForShift, totalAmount.value);
        resetCartState();
        void refreshCashShift();
        void fetchOpenBills();
    } catch (error) {
        const detail = error instanceof Error ? error.message : String(error);
        await modalError('Terjadi Kesalahan!', `Gagal memproses pembayaran pesanan: ${detail}`);
    } finally {
        isProcessingPayment.value = false;
    }
}

const clearCart = async () => {
    if (cart.value.length > 0) {
        const ok = await confirmDialog(
            'Kosongkan Keranjang?',
            `${cart.value.length} item akan dibuang dari keranjang. Tindakan ini tidak bisa dibatalkan.`,
            { confirmText: 'Kosongkan', cancelText: 'Batal', icon: 'warning', confirmColor: '#dc2626' },
        );
        if (!ok) return;
    }
    cartSheetOpen.value = false;
    checkoutOpen.value = false;
    paymentStep.value = 'method';
    cart.value = [];
    amountPaid.value = 0;
    customerName.value = '';
    stampCustomer.value = null;
    customerType.value = 'ecer';
    customerPhone.value = '';
    pharmacySaleReference.value = '';
    prescription.value = { reference: '', number: '', patient_name: '', doctor_name: '', issued_at: '' };
    discountCode.value = '';
    appliedDiscount.value = null;
    discountError.value = '';
    removeLoyaltyVoucher();
    tipAmount.value = 0;
    resetDelivery();
    tableReference.value = '';
    orderType.value = 'dine_in';
    if (props.store?.fnb_enabled) {
        serviceChargePercent.value = Number(props.store?.default_service_charge_percent) || 0;
    }
    activePreOrderId.value = null;
    activePreOrderNumber.value = null;
    activeFromOpenBill.value = false;
    preOrderDepositReceived.value = 0;
    resetCreditMode();
};

// Format currency helper
// ponytail: formatter di-cache di level modul — cegah alokasi Intl.NumberFormat tiap render.
const idIDFormatter = new Intl.NumberFormat('id-ID', {
    style: 'decimal',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
});
// Variant default (0–3 fract) untuk baris struk yang perlu menampilkan sen.
const idIDDefaultFormatter = new Intl.NumberFormat('id-ID');
const formatCurrency = (amount: number) => {
    if (isNaN(amount) || amount === null || amount === undefined) {
        return '0';
    }
    return idIDFormatter.format(amount);
};

function pharmacySaleLabel(code: string | null | undefined): string {
    if (code === 'prescription') return 'Resep';
    if (code === 'limited') return 'Terbatas';
    if (code === 'otc') return 'Bebas';
    return '';
}

function showPharmacyBadge(product: Product): boolean {
    return props.store?.pharmacy_enabled === true && !!product.pharmacy_sale_class && product.pharmacy_sale_class !== 'otc';
}

function defaultReceiptFallback(): ReceiptConfig {
    const s = props.store;
    return {
        header_name: s?.name ?? 'Toko',
        subtitle: '',
        footer: 'Terima kasih atas kunjungan Anda.',
        footer_line2: '',
        watermark: [],
        show_address: true,
        show_phone: true,
        show_logo: true,
        logo_url: null,
        paper_width_mm: 80,
        address: '',
        phone: '',
    };
}

// Invoice popup functions
const closeInvoicePopup = () => {
    showInvoicePopup.value = false;
    transactionData.value = null;
    customerPhone.value = '';
    lastCustomerPhone.value = '';
};

/**
 * Siapkan logo struk sebagai perintah raster ESC/POS untuk cetak Bluetooth.
 * Printer thermal tidak mengerti HTML/img, jadi logo harus dikirim sebagai bitmap.
 */
const buildLogoRasterForBluetooth = async (tx: Record<string, unknown>): Promise<Uint8Array | null> => {
    const r = mergeReceiptConfig(
        (tx.receipt as Partial<ReceiptConfig> | undefined) ?? null,
        (props.store?.receipt ?? defaultReceiptFallback()) as Partial<ReceiptConfig>,
    );
    if (!r.show_logo || !r.logo_url) {
        if (import.meta.env.DEV) console.log('[POS] Logo dilewati: show_logo =', r.show_logo, ', logo_url =', r.logo_url);
        return null;
    }
    const logoSrc = r.logo_url.startsWith('http') ? r.logo_url : `${window.location.origin}${r.logo_url.startsWith('/') ? '' : '/'}${r.logo_url}`;
    const maxDots = printableDotsFor(r.paper_width_mm === 58 ? 58 : 80);
    // Batasi tinggi agar logo tidak menghabiskan kertas
    const raster = await imageUrlToEscPosRaster(logoSrc, Math.floor(maxDots * 0.7), 120);
    if (import.meta.env.DEV) console.log('[POS] Logo raster:', raster ? `${raster.length} byte dari ${logoSrc}` : `gagal dimuat: ${logoSrc}`);
    return raster;
};

const printInvoice = async () => {
    if (import.meta.env.DEV) console.log('[POS] printInvoice called');
    const tx = transactionData.value;
    if (!tx) {
        if (import.meta.env.DEV) console.warn('[POS] printInvoice: no transaction data');
        return;
    }

    const isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);

    // Jika printer terhubung ATAU user di perangkat mobile (kita asumsikan mobile butuh Bluetooth, bukan dialog PDF Chrome)
    if (isPrinterConnected.value || isMobile) {
        try {
            if (import.meta.env.DEV) console.log('[POS] Building receipt lines...');
            const logoRaster = await buildLogoRasterForBluetooth(tx as Record<string, unknown>);
            const lines = buildReceiptPlainLinesFromPosResponse(tx as Record<string, unknown>, props.store, logoRaster);
            const bytes = receiptLinesToEscPos(lines);
            if (import.meta.env.DEV) console.log('[POS] Sending', bytes.length, 'bytes to printer...');

            const result = await printEscPosBytes(bytes, 'cashier');
            if (import.meta.env.DEV) console.log('[POS] Print result:', result);
            if (result.success) {
                void toastSuccess('Struk berhasil dicetak ke printer Bluetooth.', 3000);
                kickDrawer();
                return;
            } else {
                // Jika gagal di mobile, tampilkan error (jangan fallback ke browser print yang useless)
                if (isMobile) {
                    await modalError(
                        'Gagal Cetak Bluetooth',
                        result.error ?? 'Pastikan printer menyala dan sudah dihubungkan di Pengaturan → Bluetooth.',
                    );
                    return;
                }
                // Di desktop, kita biarkan jatuh ke fallback
                if (import.meta.env.DEV) console.warn('Cetak Bluetooth gagal, fallback ke cetak browser:', result.error);
            }
        } catch (e) {
            const msg = e instanceof Error ? e.message : String(e);

            if (isMobile) {
                await modalError(
                    'Gagal Cetak Bluetooth',
                    msg.includes('belum dipasangkan')
                        ? msg
                        : `Koneksi ke printer gagal: ${msg}. Pastikan printer menyala lalu hubungkan ulang di Pengaturan → Bluetooth.`,
                );
                return;
            }
            if (import.meta.env.DEV) console.warn('Cetak Bluetooth error, fallback ke cetak browser:', msg);
        }
    }

    // Fallback: cetak via browser (PDF dialog)
    // Berguna untuk Desktop PC dengan printer USB biasa
    const r = mergeReceiptConfig(
        (tx.receipt as Partial<ReceiptConfig> | undefined) ?? null,
        (props.store?.receipt ?? defaultReceiptFallback()) as Partial<ReceiptConfig>,
    );
    printThermalReceipt(tx as Record<string, unknown>, r, {
        taxName: props.store?.tax_name || 'PPN',
        pharmacyEnabled: props.store?.pharmacy_enabled === true,
    });
};

const printKitchenTicketFromResponse = async () => {
    const tx = transactionData.value;
    if (!tx || !props.store?.fnb_enabled) {
        return;
    }
    const r = mergeReceiptConfig(
        (tx.receipt as Partial<ReceiptConfig> | undefined) ?? null,
        (props.store?.receipt ?? defaultReceiptFallback()) as Partial<ReceiptConfig>,
    );
    const paper: 58 | 80 = r.paper_width_mm === 58 ? 58 : 80;
    const rows = Array.isArray(tx.items) ? (tx.items as Array<Record<string, unknown>>) : [];
    const kotItems = rows.map((i) => ({
        product_name: String(i.product_name ?? ''),
        quantity: (i.quantity as number | string) ?? 0,
        modifiers: i.modifiers as Array<{ label?: string }> | null | undefined,
    }));

    // Jika printer terhubung (Android bridge atau Web BLE), cetak via Bluetooth:
    // printer Dapur bila ada, kalau tidak printer Kasir.
    const kotRole = kotPrinterRole();
    if (kotRole) {
        try {
            const lines = buildKotPlainLines({
                storeName: String(tx.store?.name ?? props.store?.name ?? 'Toko'),
                transactionNumber: String(tx.transaction_number ?? ''),
                completedAt: tx.completed_at ?? null,
                orderType: tx.order_type ?? null,
                tableReference: tx.table_reference ?? null,
                customerName: tx.customer?.name ?? null,
                cashierName: tx.user?.name ?? null,
                items: kotItems,
                paperWidthMm: paper,
            });
            const bytes = receiptLinesToEscPos(lines);
            const printed = await printEscPosBytes(bytes, kotRole);
            if (printed.success) {
                void toastSuccess('KOT berhasil dicetak ke printer Bluetooth.', 3000);
                return;
            }
            throw new Error(printed.error ?? 'Gagal mencetak KOT');
        } catch (e) {
            const msg = e instanceof Error ? e.message : String(e);
            const isPairingError =
                msg.includes('belum dipasangkan') || msg.includes('no longer in range') || msg.includes('GATT') || msg.includes('cancelled');
            if (isPairingError) {
                await modalError(
                    'Gagal Cetak KOT Bluetooth',
                    msg.includes('belum dipasangkan')
                        ? msg
                        : `Koneksi ke printer terputus: ${msg}. Pastikan printer menyala dan dalam jangkauan, lalu hubungkan ulang di Pengaturan → Bluetooth.`,
                );
                return;
            }
            if (import.meta.env.DEV) console.warn('Cetak KOT Bluetooth gagal, fallback ke cetak browser:', msg);
        }
    }

    // Fallback: cetak via browser
    printKitchenTicket({
        storeName: String(tx.store?.name ?? props.store?.name ?? 'Toko'),
        transactionNumber: String(tx.transaction_number ?? ''),
        completedAt: tx.completed_at ?? null,
        orderType: tx.order_type ?? null,
        tableReference: tx.table_reference ?? null,
        customerName: tx.customer?.name ?? null,
        cashierName: tx.user?.name ?? null,
        items: kotItems,
        paperWidthMm: paper,
    });
};

const printCupLabelsFromResponse = () => {
    const tx = transactionData.value;
    if (!tx || !props.store?.cup_label_enabled) {
        return;
    }
    const rows = Array.isArray(tx.items) ? (tx.items as Array<Record<string, unknown>>) : [];
    const cupItems = rows.map((i) => ({
        product_name: String(i.product_name ?? ''),
        quantity: (i.quantity as number | string) ?? 1,
        variant_label: i.variant_name ? String(i.variant_name) : null,
        modifiers: i.modifiers as Array<{ label?: string }> | null | undefined,
        notes: i.notes ? String(i.notes) : null,
    }));

    printCupLabels({
        storeName: String(tx.store?.name ?? props.store?.name ?? 'Toko'),
        transactionNumber: String(tx.transaction_number ?? tx.sale_number ?? ''),
        completedAt: (tx.completed_at as string) ?? (tx.created_at as string) ?? null,
        orderType: (tx.order_type as string) ?? null,
        tableReference: (tx.table_reference as string) ?? null,
        customerName: (tx.customer_name as string) ?? ((tx.customer as Record<string, unknown>)?.name as string) ?? null,
        items: cupItems,
    });
};

const customerPhone = ref('');
const lastCustomerPhone = ref('');
const showWhatsAppField = ref(false);

const sendWhatsAppInvoice = () => {
    const tx = transactionData.value;
    if (!tx) return;
    try {
        const storeName = String(props.store?.receipt?.header_name ?? props.store?.name ?? 'Toko');
        const txNum = String(tx.transaction_number ?? '');
        const date = new Date(String(tx.completed_at ?? tx.created_at ?? '')).toLocaleString('id-ID', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
        const cashier = String(tx.user?.name ?? tx.cashier_name ?? '');
        const custName = String(tx.customer?.name ?? tx.customer_name ?? '');
        const payLabel = String(tx.payment_method ?? '');
        // ponytail: formatter cached modul — tetap tampilkan sen di struk.
        const fmt = (n: number) => idIDDefaultFormatter.format(n);

        const r = mergeReceiptConfig(
            (tx.receipt as Partial<ReceiptConfig> | undefined) ?? null,
            (props.store?.receipt ?? defaultReceiptFallback()) as Partial<ReceiptConfig>,
        );

        const lines: string[] = [];

        const logoSrc = r.logo_url
            ? r.logo_url.startsWith('http')
                ? r.logo_url
                : `${window.location.origin}${r.logo_url.startsWith('/') ? '' : '/'}${r.logo_url}`
            : null;

        if (r.show_logo && logoSrc) {
            lines.push(logoSrc);
            lines.push('');
        }
        lines.push(`*${storeName.toUpperCase()}*`);
        if (r.subtitle) lines.push(String(r.subtitle));
        if (r.show_address && r.address) lines.push(String(r.address));
        if (r.show_phone && r.phone) lines.push(`Telp. ${String(r.phone)}`);
        lines.push('─'.repeat(28));
        lines.push(`No. Struk : ${txNum}`);
        lines.push(`Tgl/Jam   : ${date}`);
        lines.push(`Kasir     : ${cashier}`);
        if (custName && custName !== 'Umum') lines.push(`Pelanggan : ${custName}`);
        lines.push('─'.repeat(28));

        const items = Array.isArray(tx.items) ? tx.items : [];
        for (const [itemIndex, item] of items.entries()) {
            const name = String((item as Record<string, unknown>).product_name ?? '');
            const variant = String((item as Record<string, unknown>).variant_name ?? '');
            const qty = Number((item as Record<string, unknown>).quantity ?? 0);
            const price = Number((item as Record<string, unknown>).unit_price ?? 0);
            const total = Number((item as Record<string, unknown>).total_price ?? qty * price);
            const freeQty = Number((item as Record<string, unknown>).free_quantity ?? 0);

            // Nomor urut di depan tiap item, sama seperti struk cetak.
            let itemName = `${itemIndex + 1}. ${name}`;
            if (variant) itemName += ` (${variant})`;
            lines.push(itemName);
            lines.push(`  ${qty} x ${fmt(price)} = ${fmt(total)}`);

            if (freeQty > 0) {
                lines.push(`  *Gratis ${freeQty} unit*`);
            }
            const mods = (item as Record<string, unknown>).modifiers as Array<{ label?: string; price?: number }> | undefined;
            if (Array.isArray(mods) && mods.length > 0) {
                for (const m of mods) {
                    const mLabel = String(m.label ?? '');
                    const mPrice = Number(m.price ?? 0);
                    lines.push(`  + ${mLabel} ${mPrice > 0 ? fmt(mPrice) : ''}`);
                }
            }
        }

        const preOrderAudit =
            tx.payment_details && typeof tx.payment_details === 'object'
                ? ((tx.payment_details as Record<string, unknown>).pre_order as Record<string, unknown> | undefined)
                : undefined;

        if (preOrderAudit && preOrderAudit.order_number) {
            lines.push('─'.repeat(28));
            lines.push(`Pre-order : ${preOrderAudit.order_number}`);
            lines.push(`Deposit   : ${fmt(Number(preOrderAudit.deposit_applied ?? 0))}`);
            if (Number(preOrderAudit.balance_due) > 0) {
                lines.push(`Sisa Tag  : ${fmt(Number(preOrderAudit.balance_due))}`);
            }
        }

        lines.push('─'.repeat(28));
        lines.push(`Subtotal : *${fmt(Number(tx.subtotal ?? 0))}*`);

        if (Number(tx.discount_amount) > 0) {
            const discName =
                tx.discount && typeof tx.discount === 'object' && (tx.discount as { name?: string }).name
                    ? String((tx.discount as { name?: string }).name)
                    : 'Diskon';
            lines.push(`${discName}   : -${fmt(Number(tx.discount_amount))}`);
        }

        if (Number(tx.service_charge_amount) > 0) {
            lines.push(`Service  : ${fmt(Number(tx.service_charge_amount))}`);
        }

        if (Number(tx.tax_amount) > 0) {
            const taxLabel = String(
                (tx.store && typeof tx.store === 'object' && (tx.store as { tax_name?: string }).tax_name) || props.store?.tax_name || 'PPN',
            );
            lines.push(`${taxLabel}    : ${fmt(Number(tx.tax_amount))}`);
        }

        if (Number(tx.tip_amount) > 0) {
            lines.push(`Tip      : ${fmt(Number(tx.tip_amount))}`);
        }

        if (Number(tx.delivery_fee) > 0) {
            lines.push(`Ongkir   : ${fmt(Number(tx.delivery_fee))}`);
        }

        lines.push(`*TOTAL    : ${fmt(Number(tx.total_amount ?? 0))}*`);
        lines.push('─'.repeat(28));
        lines.push(`Bayar (${payLabel}) : ${fmt(Number(tx.amount_paid ?? 0))}`);
        if (Number(tx.change_amount) > 0) lines.push(`Kembali   : ${fmt(Number(tx.change_amount))}`);
        lines.push('─'.repeat(28));

        const footer = String(r.footer ?? 'Terima kasih telah berbelanja!');
        lines.push(footer);
        if (r.footer_line2) {
            lines.push(String(r.footer_line2));
        }
        // Tanda Kasir UMKM untuk toko paket Gratis.
        if (r.watermark.length) {
            lines.push('─'.repeat(28));
            lines.push(...r.watermark);
        }

        let text = lines.join('\n');

        if (tx.status_token) {
            const pdfUrl = `${window.location.origin}/i/pdf/${tx.status_token}`;
            text += `\n\nUnduh struk PDF:\n${pdfUrl}`;
        }

        let phone = lastCustomerPhone.value.replace(/[^0-9]/g, '');
        // Normalisasi ke format internasional: 08xxx → 628xxx, 8xxx → 628xxx
        if (phone.startsWith('0')) {
            phone = '62' + phone.substring(1);
        } else if (!phone.startsWith('62') && phone.length > 0) {
            phone = '62' + phone;
        }
        const waUrl = phone ? `https://wa.me/${phone}?text=${encodeURIComponent(text)}` : `https://wa.me/?text=${encodeURIComponent(text)}`;

        // WebView Android mem-blokir window.open, jadi biarkan navigasi utama dipancing ke wa.me.
        // Native (shouldOverrideUrlLoading) menangkap URL tersebut lalu membuka via Intent eksternal.
        const isNativeWebView = typeof (window as any)?.BluetoothPrint !== 'undefined';
        if (isNativeWebView) {
            window.location.href = waUrl;
        } else {
            window.open(waUrl, '_blank');
        }
    } catch (e) {
        if (import.meta.env.DEV) console.error('WhatsApp invoice error:', e);
        toastInfo('Gagal menyiapkan pesan WhatsApp.');
    }
};
</script>

<template>
    <AdminLayout title="Point of Sale" :fullscreen="true">
        <!-- ═══ Topbar POS (mode layar penuh) — menggantikan header & sidebar utama ═══ -->
        <div class="sticky top-0 z-30 mb-4 border-b border-slate-200 bg-white/95 px-4 shadow-sm backdrop-blur-md sm:px-6">
            <div class="relative flex h-16 items-center justify-between gap-3">
                <!-- Logo tengah — hanya mobile potret -->
                <img src="/logo-kasir-umkm.png?v=2" alt="Kasir UMKM by MaccaPOS" class="h-8 w-auto shrink-0 sm:hidden" />
                <div class="flex min-w-0 items-center gap-3">
                    <button
                        type="button"
                        class="hidden h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-600 shadow-sm transition-colors hover:bg-slate-50 hover:text-slate-900 tab:flex"
                        title="Kembali ke Dashboard"
                        @click="router.visit(dashboard().url)"
                    >
                        <ChevronLeft class="h-5 w-5" />
                    </button>
                    <img src="/logo-kasir-umkm.png?v=2" alt="Kasir UMKM by MaccaPOS" class="hidden h-11 w-auto sm:block" />
                </div>

                <div class="flex items-center gap-2">
                    <!-- Ringkasan shift + tombol Tutup (tablet/desktop landscape) -->
                    <div
                        v-if="allowsAdvancedRetail && cashShiftOpen"
                        class="relative mr-1 hidden items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-1.5 tab:flex"
                    >
                        <span class="relative flex h-2.5 w-2.5 shrink-0">
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" />
                            <span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-emerald-500"></span>
                        </span>
                        <div class="leading-tight">
                            <p class="text-[10px] font-semibold tracking-wide text-emerald-700 uppercase">Shift {{ cashShiftOpen?.shift_number }}</p>
                            <p v-if="cashShiftOpen?.expected_cash != null" class="text-xs font-bold text-emerald-900 tabular-nums">{{ formatCurrency(cashShiftOpen.expected_cash) }}</p>
                            <p v-else class="text-xs font-bold text-emerald-900">Aktif</p>
                        </div>
                        <!-- Tombol Tutup Shift -->
                        <button
                            type="button"
                            class="ml-1 rounded-full p-1 text-emerald-600 transition-colors hover:bg-emerald-100 hover:text-emerald-700"
                            @click="closeShiftHandler"
                            title="Tutup shift kasir"
                        >
                            <X class="h-4 w-4" />
                        </button>
                    </div>
                    <!-- Open Bills (Pesanan Belum Bayar): tombol + badge jumlah -->
                    <button
                        v-if="openBillEnabled || scanMejaEnabled"
                        type="button"
                        class="relative flex h-10 items-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3 text-sm font-semibold text-emerald-800 shadow-sm transition-colors hover:bg-emerald-100"
                        title="Pesanan Belum Bayar (Open Bills & pesanan meja)"
                        @click="openOpenBillsDrawer"
                    >
                        <ShoppingBag class="h-5 w-5" />
                        <span class="hidden sm:inline">Open Bills</span>
                        <span
                            v-if="openBills.length + unpaidTableOrderCount > 0"
                            class="absolute -top-1.5 -right-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] leading-none font-bold text-white"
                        >
                            {{ openBills.length + unpaidTableOrderCount > 99 ? '99+' : openBills.length + unpaidTableOrderCount }}
                        </span>
                    </button>
                    <!-- Pesanan online (scan meja + pesan antar): notif badge + banner notifikasi (potret/mobile) -->
                    <Link
                        v-if="pendingIncomingCount > 0"
                        :href="incomingOrdersHref"
                        class="relative flex h-10 w-10 items-center justify-center rounded-xl border border-orange-200 bg-orange-50 text-orange-600 transition-colors hover:bg-orange-100"
                        title="Pesanan masuk"
                    >
                        <Bell class="h-5 w-5" />
                        <span class="absolute -top-1 -right-1 min-w-5 rounded-full bg-red-600 px-1 text-[10px] leading-5 font-bold text-white">{{
                            pendingIncomingCount > 99 ? '99+' : pendingIncomingCount
                        }}</span>
                    </Link>
                    <Link
                        href="/pos/transactions"
                        class="hidden h-10 w-10 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-600 shadow-sm transition-colors hover:bg-slate-50 hover:text-slate-900 tab:flex"
                        title="Riwayat transaksi"
                    >
                        <ReceiptText class="h-5 w-5" />
                    </Link>
                    <Link
                        href="/dashboard"
                        class="flex h-10 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-sm font-medium text-slate-600 shadow-sm transition-colors hover:bg-slate-50 hover:text-slate-900"
                    >
                        Keluar POS
                    </Link>
                </div>
            </div>

            <Link
                v-if="pendingIncomingCount > 0"
                :href="incomingOrdersHref"
                class="-mx-4 flex items-center justify-between gap-2 border-t border-violet-100 bg-violet-50 px-4 py-2 transition-colors hover:bg-violet-100 sm:-mx-6 sm:px-6 tab:hidden"
            >
                <div class="flex min-w-0 items-center gap-2">
                    <span class="relative flex h-2 w-2 shrink-0">
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-violet-400 opacity-75" />
                        <span class="relative inline-flex h-2 w-2 rounded-full bg-violet-600" />
                    </span>
                    <p class="truncate text-xs font-bold text-violet-900">{{ pendingIncomingCount }} pesanan masuk menunggu konfirmasi</p>
                </div>
                <span class="shrink-0 text-[11px] font-bold text-violet-700">Lihat →</span>
            </Link>
        </div>
        <!-- Block POS access when PIN login required -->
        <template v-if="showPinLogin">
            <PinLoginModal
                :cashiers="cashierList"
                :store-name="store?.name ?? ''"
                :dismissible="true"
                @success="onPinLoginSuccess"
                @close="onPinLoginClose"
            />
        </template>

        <!-- POS Content - only shown after PIN login or when PIN mode disabled -->
        <template v-else>
            <!-- Banner offline/syncing (hanya tampil saat tidak online atau ada pending) -->
            <div
                v-if="!isOnline"
                class="mb-3 flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-700"
                role="alert"
                aria-live="assertive"
            >
                <WifiOff class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                Mode offline aktif - transaksi disimpan lokal
                <span v-if="pendingCount > 0" class="font-bold">({{ pendingCount }} pending)</span>
            </div>
            <div
                v-else-if="isSyncing"
                class="mb-3 flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-700"
                role="status"
            >
                <span class="h-2 w-2 shrink-0 animate-spin rounded-full border border-amber-500 border-t-transparent" />
                Menyinkronkan {{ pendingCount }} transaksi offline...
            </div>

            <div
                v-if="activePreOrderId !== null && activePreOrderNumber && !activeFromOpenBill"
                class="mx-4 mb-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950 sm:mx-6"
            >
                <p class="font-semibold">Pre-order {{ activePreOrderNumber }}</p>
                <p class="mt-1 text-xs leading-relaxed text-amber-800">
                    Keranjang diisi dari pesanan. Selesaikan pembayaran untuk menutup pre-order. Total mengikuti harga, pajak, dan promo
                    <strong>saat ini</strong> di kasir.
                </p>
                <p v-if="preOrderDepositReceived > 0" class="mt-2 text-xs font-medium text-amber-900 tabular-nums">
                    DP tercatat: {{ formatCurrency(preOrderDepositApplied) }} (maks. sampai total) · Sisa di kasir:
                    {{ formatCurrency(balanceDue) }}
                </p>
            </div>
            <div
                v-if="scanMejaEnabled && pendingTableOrderCount > 0"
                class="mb-4 rounded-lg border border-violet-200 bg-violet-50/80 px-4 py-3 shadow-none tab:hidden"
            >
                <div class="flex items-center justify-between gap-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <div class="rounded-xl bg-violet-600 p-2 text-white"><ShoppingCart class="h-4 w-4" /></div>
                        <div class="min-w-0">
                            <p class="font-bold text-violet-950">Pesanan Masuk Scan Meja</p>
                            <p class="text-xs text-violet-700">{{ pendingTableOrderCount }} pesanan menunggu konfirmasi</p>
                        </div>
                    </div>
                    <Link href="/table-orders" class="shrink-0 rounded-xl bg-violet-600 px-3 py-2 text-xs font-bold text-white hover:bg-violet-700"
                        >Lihat Pesanan</Link
                    >
                </div>
            </div>
            <div
                v-if="accountingPeriodLock"
                class="mx-4 mb-4 rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 sm:mx-6"
            >
                <p class="font-semibold">Periode akuntansi tertutup — jurnal belum bisa dicatat</p>
                <p class="mt-1 text-xs leading-relaxed text-amber-900">{{ accountingPeriodLock }}</p>
                <Link href="/financial/accounting-periods" class="mt-2 inline-flex text-xs font-bold text-primary hover:underline">
                    Buka pengaturan periode →
                </Link>
            </div>
            <div
                v-if="allowsAdvancedRetail && !cashShiftOpen"
                class="mx-4 mb-4 rounded-2xl border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-950 sm:mx-6"
            >
                <template v-if="shiftHeldBy">
                    <p class="font-semibold">Shift masih dipakai {{ shiftHeldBy.user_name }}</p>
                    <p class="mt-1 text-xs leading-relaxed text-orange-900">
                        Shift {{ shiftHeldBy.shift_number }} dibuka {{ shiftHeldSince }} dan belum ditutup. Minta
                        {{ shiftHeldBy.user_name }} atau admin menutupnya, lalu buka shift Anda sendiri.
                    </p>
                    <Link href="/cash-shifts" class="mt-2 inline-flex text-xs font-bold text-primary hover:underline">Lihat shift →</Link>
                </template>
                <template v-else>
                    <p class="font-semibold">Shift kasir belum dibuka</p>
                    <p class="mt-1 text-xs leading-relaxed text-orange-900">Transaksi tidak dapat diproses sampai Anda membuka shift kasir.</p>
                    <!-- Shift pertama: buka langsung di sini, bukan pindah ke halaman Shift. -->
                    <button
                        v-if="props.firstShift"
                        type="button"
                        class="mt-2 inline-flex text-xs font-bold text-primary hover:underline"
                        @click="requireOpenCashShift()"
                    >
                        Mulai jualan →
                    </button>
                    <Link v-else href="/cash-shifts" class="mt-2 inline-flex text-xs font-bold text-primary hover:underline">Buka Kasir →</Link>
                </template>
            </div>
            <div
                v-else-if="allowsAdvancedRetail && cashShiftOpen"
                class="mx-4 mb-4 rounded-2xl border border-emerald-300 bg-gradient-to-r from-emerald-50 to-teal-50 shadow-sm sm:mx-6 tab:hidden"
            >
                <div class="flex items-center justify-between px-4 py-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <!-- Indicator hijau berkedip -->
                        <span class="relative flex h-3 w-3 shrink-0">
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" />
                            <span class="relative inline-flex h-3 w-3 rounded-full bg-emerald-500" />
                        </span>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-bold text-emerald-900">Shift {{ cashShiftOpen.shift_number }}</p>
                            <p class="text-xs text-emerald-700">Kas awal {{ formatCurrency(cashShiftOpen.opening_cash) }}</p>
                        </div>
                    </div>
                    <Link
                        href="/cash-shifts"
                        class="ml-3 shrink-0 rounded-xl border border-emerald-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-700 shadow-sm transition-colors hover:bg-emerald-100"
                    >
                        Tutup Kasir
                    </Link>
                </div>
                <div class="flex items-center gap-3 border-t border-emerald-200/60 bg-emerald-100/40 px-4 py-2">
                    <div class="flex-1 text-center">
                        <p class="text-[10px] font-medium tracking-wider text-emerald-600 uppercase">Tunai</p>
                        <p v-if="cashShiftOpen.expected_cash != null" class="text-sm font-bold text-emerald-900 tabular-nums transition-all duration-300">
                            {{ formatCurrency(cashShiftOpen.expected_cash) }}
                        </p>
                        <p v-else class="text-xs font-semibold text-emerald-800">Dihitung saat tutup</p>
                    </div>
                    <div class="h-6 w-px bg-emerald-200" />
                    <div class="flex-1 text-center">
                        <p class="text-[10px] font-medium tracking-wider text-emerald-600 uppercase">Non-Tunai</p>
                        <p class="text-sm font-bold text-emerald-900 tabular-nums">{{ formatCurrency(cashShiftOpen.expected_non_cash ?? 0) }}</p>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 px-2 pb-16 sm:px-4 tab:h-[calc(100vh-4.5rem)] tab:grid-cols-10 tab:gap-5 tab:pb-4">
                <!-- Product Grid -->
                <div class="tab:h-full tab:min-h-0 tab:max-lg:col-span-6 lg:col-span-7">
                    <Card class="mb-4 border-0 shadow-lg tab:mb-0 tab:flex tab:h-full tab:flex-col">
                        <CardContent class="pt-4 tab:min-h-0 tab:flex-1 tab:overflow-y-auto" data-pos-product-scroll>
                            <!-- Scanner USB/keyboard wedge: SELALU dipasang agar alat scan fisik tetap
                                         berfungsi meski tombol Scan kamera disembunyikan
                                         (store.pos_show_barcode = false). Mode keyboard tidak menampilkan UI. -->
                            <BarcodeScanner mode="keyboard" :active="true" @scanned="(code) => handlePosBarcodeScan(code, 'keyboard')" @error="handlePosBarcodeError" />

                            <!-- Cari + Scan: satu baris untuk "mencari barang", diketik atau dipindai -->
                            <!-- Bilah cari + kategori: satu wadah yang menempel, latarnya penuh sampai tepi kartu
                                         (-mx-6/px-6 mengimbangi padding CardContent) supaya tidak ada celah di sisi mana pun. -->
                            <div
                                :class="
                                    posBarsSticky
                                        ? [
                                              'tab:sticky tab:-top-4 tab:z-20 tab:-mx-6 tab:-mt-4 tab:mb-3 tab:border-b tab:bg-card tab:px-6 tab:pt-4 tab:pb-2 tab:transition-shadow',
                                              posBarsStuck ? 'tab:border-slate-200 tab:shadow-[0_8px_12px_-10px_rgb(15_23_42/0.35)]' : 'tab:border-transparent',
                                          ]
                                        : 'contents'
                                "
                                data-testid="pos-sticky-bars"
                            >
                            <div
                                :class="[
                                    showBarcodeScannerPosCamera || posBarcodeScanError ? 'mb-3' : 'mb-6',
                                    posBarsSticky && !posBarcodeScanError ? 'tab:mb-3' : '',
                                ]"
                            >
                                <div class="flex gap-2">
                                    <div class="relative min-w-0 flex-1">
                                        <Search class="absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 transform text-gray-400" />
                                        <Input
                                            ref="searchInputRef"
                                            v-model="searchQuery"
                                            placeholder="Cari produk, SKU, atau barcode…  (F2)"
                                            :class="[
                                                'border-gray-300 pl-9 text-sm focus:border-primary/70 focus:ring-primary/70',
                                                store.pos_show_barcode === true ? 'h-11' : 'h-9',
                                            ]"
                                            @keyup.enter="handleSearchEnter"
                                        />
                                    </div>

                                    <!-- Satu ketukan: kamera langsung menyala dan tetap menyala antar-produk -->
                                    <button
                                        v-if="store.pos_show_barcode === true"
                                        type="button"
                                        :class="[
                                            'inline-flex h-11 shrink-0 items-center justify-center gap-1.5 rounded-md border px-3.5 text-sm font-semibold transition-colors',
                                            showBarcodeScannerPosCamera
                                                ? 'border-red-200 bg-red-50 text-red-700 hover:bg-red-100'
                                                : 'border-teal-600 bg-teal-600 text-white hover:bg-teal-700',
                                        ]"
                                        :aria-label="showBarcodeScannerPosCamera ? 'Tutup kamera pemindai' : 'Scan barcode produk dengan kamera'"
                                        :aria-pressed="showBarcodeScannerPosCamera"
                                        @click="togglePosBarcodeCamera"
                                    >
                                        <X v-if="showBarcodeScannerPosCamera" class="h-5 w-5" />
                                        <ScanLine v-else class="h-5 w-5" />
                                        <span>{{ showBarcodeScannerPosCamera ? 'Tutup' : 'Scan' }}</span>
                                    </button>
                                </div>
                                <p
                                    v-if="posBarcodeLookupLoading && !showBarcodeScannerPosCamera"
                                    class="mt-1 animate-pulse text-xs text-slate-400"
                                >
                                    Mencari produk…
                                </p>
                            </div>

                            <!-- Kamera tetap terlihat saat daftar produk digulir: `sticky` di tablet/desktop,
                                         `fixed` di ponsel (lihat updatePosCameraPin). -top-4 mengimbangi pt-4
                                         CardContent supaya tidak ada celah di atas kamera yang menempel. -->
                            <div
                                v-if="store.pos_show_barcode === true && showBarcodeScannerPosCamera"
                                ref="posCameraSlotRef"
                                class="mb-3 tab:sticky tab:-top-4 tab:z-20"
                                :style="posCameraPinned ? { height: `${posCameraPinned.height}px` } : undefined"
                            >
                                <div
                                    :class="[
                                        'bg-card py-2',
                                        posCameraPinned ? 'fixed top-0 z-40 pt-[calc(0.5rem+env(safe-area-inset-top))] shadow-md' : '',
                                    ]"
                                    :style="posCameraPinned ? { left: `${posCameraPinned.left}px`, width: `${posCameraPinned.width}px` } : undefined"
                                >
                                    <div class="mx-auto max-w-md">
                                        <BarcodeScanner
                                            ref="posCameraScannerRef"
                                            mode="camera"
                                            auto-start
                                            feedback="manual"
                                            :hint="posCameraHint"
                                            :active="showBarcodeScannerPosCamera"
                                            @scanned="(code) => handlePosBarcodeScan(code, 'camera')"
                                            @error="handlePosBarcodeError"
                                            @close="showBarcodeScannerPosCamera = false"
                                        />
                                    </div>
                                </div>
                            </div>

                            <!-- Di bawah kamera supaya bidikan tidak tergeser saat pesan muncul -->
                            <div
                                v-if="posBarcodeScanError"
                                class="mb-4 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                                role="alert"
                            >
                                <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
                                <span>{{ posBarcodeScanError }}</span>
                            </div>

                            <!-- Category Slider -->
                            <div
                                v-if="props.categories.length > 0"
                                :class="['relative mb-4', posBarsSticky ? 'tab:mb-0' : '']"
                                data-testid="pos-category-bar"
                            >
                                <!-- Left arrow -->
                                <button
                                    v-if="categoryCanScrollLeft"
                                    type="button"
                                    class="absolute top-1/2 left-0 z-10 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-full border border-gray-200 bg-white/90 text-gray-500 shadow-sm transition-colors hover:bg-gray-50 hover:text-gray-800"
                                    @click="scrollCategory('left')"
                                >
                                    <ChevronLeft class="h-4 w-4" />
                                </button>

                                <div ref="categoryScrollRef" class="scrollbar-hide -mx-1 overflow-x-auto px-1" @scroll="checkCategoryScroll">
                                    <div class="flex gap-2 pb-1">
                                        <button
                                            type="button"
                                            class="shrink-0 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors"
                                            :class="
                                                activeCategoryId === null
                                                    ? 'border-primary bg-primary text-white'
                                                    : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                                            "
                                            @click="
                                                activeCategoryId = null;
                                            "
                                        >
                                            Semua
                                        </button>
                                        <button
                                            type="button"
                                            class="shrink-0 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors"
                                            :class="
                                                activeCategoryId === -1
                                                    ? 'border-primary bg-primary text-white'
                                                    : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                                            "
                                            @click="
                                                activeCategoryId = -1;
                                            "
                                        >
                                            <span class="flex items-center gap-1"><Flame class="h-3.5 w-3.5 text-orange-500" /> Populer</span>
                                        </button>
                                        <button
                                            v-for="cat in props.categories"
                                            :key="cat.id"
                                            type="button"
                                            class="shrink-0 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors"
                                            :class="
                                                activeCategoryId === cat.id
                                                    ? 'border-primary bg-primary text-white'
                                                    : 'border-gray-200 bg-white text-gray-600 hover:border-gray-300'
                                            "
                                            @click="
                                                activeCategoryId = cat.id;
                                            "
                                        >
                                            {{ cat.name }}
                                        </button>
                                    </div>
                                </div>

                                <!-- Right arrow -->
                                <button
                                    v-if="categoryCanScrollRight"
                                    type="button"
                                    class="absolute top-1/2 right-0 z-10 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-full border border-gray-200 bg-white/90 text-gray-500 shadow-sm transition-colors hover:bg-gray-50 hover:text-gray-800"
                                    @click="scrollCategory('right')"
                                >
                                    <ChevronRight class="h-4 w-4" />
                                </button>
                            </div>
                            </div>

                            <!-- Product Grid/List: digulir ke bawah, potongan berikutnya dimuat otomatis -->
                            <div v-if="filteredProducts.length > 0" class="space-y-4">
                                <div class="grid grid-cols-1 gap-2 md:grid-cols-3 md:gap-3 tab:max-lg:grid-cols-[repeat(auto-fill,minmax(8rem,1fr))]! lg:grid-cols-4 2xl:grid-cols-5">
                                    <Card
                                        v-for="product in visibleProducts"
                                        :key="product.id"
                                        class="cursor-pointer rounded-[16px] border border-gray-200 py-0 shadow-none transition-all duration-200 hover:border-blue-300 hover:shadow-sm"
                                        @click="requestAddToCart(product)"
                                    >
                                        <CardContent class="p-2 md:p-2.5">
                                            <!-- Mobile List View -->
                                            <div class="flex items-center gap-2.5 md:hidden">
                                                <div
                                                    class="flex h-16 w-16 flex-shrink-0 items-center justify-center overflow-hidden rounded-xl bg-gray-100 sm:h-20 sm:w-20"
                                                >
                                                    <div v-if="hasProductImage(product.image_url)" class="h-full w-full">
                                                        <img
                                                            :src="product.image_url"
                                                            :alt="product.name"
                                                            loading="lazy"
                                                            decoding="async"
                                                            class="h-full w-full rounded-xl object-cover"
                                                            @error="markImageBroken(product.image_url)"
                                                        />
                                                    </div>
                                                    <div v-else>
                                                        <Package class="h-6 w-6 text-gray-400" />
                                                    </div>
                                                </div>

                                                <div class="min-w-0 flex-1">
                                                    <h3 class="mb-0.5 truncate text-lg font-semibold text-gray-900">
                                                        {{ product.name }}
                                                    </h3>
                                                    <Badge
                                                        v-if="product.inventory_type === 'production_output'"
                                                        class="mb-0.5 border-blue-200 bg-blue-50 px-1.5 py-0 text-[10px] text-blue-700"
                                                    >
                                                        Bahan Produksi
                                                    </Badge>
                                                    <div v-if="showPharmacyBadge(product)" class="mb-0.5 flex flex-wrap gap-1">
                                                        <Badge
                                                            :variant="product.pharmacy_sale_class === 'prescription' ? 'destructive' : 'secondary'"
                                                            class="px-1.5 py-0 text-[10px]"
                                                        >
                                                            {{ pharmacySaleLabel(product.pharmacy_sale_class) }}
                                                        </Badge>
                                                    </div>
                                                    <p v-if="product.inventory_type !== 'production_output' && productCardPrice(product)" class="text-lg font-bold text-primary">
                                                        <span v-if="productCardPrice(product)!.fromVariant" class="text-sm font-normal text-slate-400">Mulai </span>{{ formatCurrency(productCardPrice(product)!.price) }}
                                                    </p>
                                                    <p v-else-if="product.inventory_type !== 'production_output'" class="text-sm text-slate-400">Pilih varian</p>
                                                    <p v-else class="text-sm text-gray-400">Stok cair</p>
                                                    <Badge
                                                        v-if="product.unlimited_stock"
                                                        class="mt-0.5 border-emerald-200 bg-emerald-100 text-xs text-emerald-700"
                                                    >
                                                        Stok: Unlimited
                                                    </Badge>
                                                    <Badge v-else :class="stockInfo(product).colorClass" class="mt-0.5 border text-xs">
                                                        {{ stockInfo(product).text }}
                                                    </Badge>
                                                    <Badge
                                                        v-if="freshBadge(product)"
                                                        :class="freshBadge(product)!.colorClass"
                                                        class="mt-0.5 ml-1 border text-xs"
                                                    >
                                                        {{ freshBadge(product)!.text }}
                                                    </Badge>
                                                </div>

                                                <Button
                                                    v-if="product.inventory_type !== 'production_output'"
                                                    size="sm"
                                                    :disabled="stockInfo(product).disabled"
                                                    @click.stop="requestAddToCart(product)"
                                                    class="flex-shrink-0 self-center bg-primary text-white hover:bg-primary/90"
                                                >
                                                    <Plus class="h-4 w-4" />
                                                </Button>
                                            </div>

                                            <!-- Desktop Grid View -->
                                            <div class="hidden md:block">
                                                <div
                                                    class="relative mb-2 flex aspect-[4/3] items-center justify-center overflow-hidden rounded-lg bg-gray-100"
                                                >
                                                    <Badge
                                                        v-if="freshBadge(product)"
                                                        :class="freshBadge(product)!.colorClass"
                                                        class="absolute top-1.5 left-1.5 z-10 border px-1.5 py-0 text-[10px] shadow-sm"
                                                    >
                                                        {{ freshBadge(product)!.text }}
                                                    </Badge>
                                                    <div v-if="hasProductImage(product.image_url)" class="h-full w-full">
                                                        <img
                                                            :src="product.image_url"
                                                            :alt="product.name"
                                                            loading="lazy"
                                                            decoding="async"
                                                            class="h-full w-full object-cover"
                                                            @error="markImageBroken(product.image_url)"
                                                        />
                                                    </div>
                                                    <div v-else>
                                                        <Package class="h-6 w-6 text-gray-400" />
                                                    </div>
                                                </div>

                                                <h3 class="mb-0.5 line-clamp-2 min-h-[2em] text-lg leading-tight font-semibold text-gray-900">
                                                    {{ product.name }}
                                                </h3>

                                                <!-- Badge: Bahan Produksi (read-only) -->
                                                <Badge
                                                    v-if="product.inventory_type === 'production_output'"
                                                    class="mb-1 border-blue-200 bg-blue-50 px-1.5 py-0 text-[10px] text-blue-700"
                                                >
                                                    Bahan Produksi
                                                </Badge>
                                                <div v-if="showPharmacyBadge(product)" class="mb-1 flex flex-wrap gap-1">
                                                    <Badge
                                                        :variant="product.pharmacy_sale_class === 'prescription' ? 'destructive' : 'secondary'"
                                                        class="px-1.5 py-0 text-[10px]"
                                                    >
                                                        {{ pharmacySaleLabel(product.pharmacy_sale_class) }}
                                                    </Badge>
                                                </div>

                                                <p
                                                    v-if="product.inventory_type !== 'production_output' && productCardPrice(product)"
                                                    class="mb-1.5 text-sm font-bold text-primary"
                                                >
                                                    <span v-if="productCardPrice(product)!.fromVariant" class="font-normal text-slate-400">Mulai </span>{{ formatCurrency(productCardPrice(product)!.price) }}
                                                </p>
                                                <p v-else-if="product.inventory_type !== 'production_output'" class="mb-1.5 text-xs text-slate-400">Pilih varian</p>
                                                <p v-else class="mb-1.5 text-xs text-gray-400">Stok cair</p>

                                                <div class="flex items-center justify-between gap-1">
                                                    <Badge
                                                        v-if="product.unlimited_stock"
                                                        class="border-emerald-200 bg-emerald-100 px-1 py-0 text-[10px] text-emerald-700"
                                                    >
                                                        Stok: Unlimited
                                                    </Badge>
                                                    <Badge
                                                        v-else
                                                        :class="stockInfo(product).colorClass"
                                                        class="max-w-[calc(100%-2.25rem)] truncate border px-1 py-0 text-[10px]"
                                                    >
                                                        {{ stockInfo(product).text }}
                                                    </Badge>

                                                    <Button
                                                        v-if="product.inventory_type !== 'production_output'"
                                                        size="icon"
                                                        :disabled="stockInfo(product).disabled"
                                                        @click.stop="requestAddToCart(product)"
                                                        class="h-6 w-6 shrink-0 bg-primary text-white hover:bg-primary/90"
                                                    >
                                                        <Plus class="h-3 w-3" />
                                                    </Button>
                                                </div>
                                            </div>
                                        </CardContent>
                                    </Card>
                                </div>

                                <!-- Sentinel: begitu terlihat, potongan produk berikutnya dirender. -->
                                <div ref="productGridSentinel" class="h-1 w-full"></div>

                                <!-- Sisa produk menyusul sendiri saat digulir; tidak ada tombol yang perlu ditekan. -->
                                <p
                                    v-if="hasMoreProducts"
                                    class="flex items-center justify-center gap-2 py-2 text-xs text-gray-500 tabular-nums"
                                    data-testid="pos-products-loading"
                                >
                                    <span class="h-3 w-3 animate-spin rounded-full border-2 border-gray-300 border-t-primary" />
                                    Memuat produk lainnya… ({{ visibleProducts.length }} dari {{ filteredProducts.length }})
                                </p>
                                <p
                                    v-else-if="filteredProducts.length > productChunkSize"
                                    class="py-2 text-center text-xs text-gray-400 tabular-nums"
                                    data-testid="pos-products-end"
                                >
                                    Semua {{ filteredProducts.length }} produk sudah tampil
                                </p>
                            </div>

                            <!-- Empty State -->
                            <div v-if="filteredProducts.length === 0" class="py-12 text-center">
                                <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 p-4">
                                    <Package class="h-8 w-8 text-gray-400" />
                                </div>
                                <p class="text-lg text-gray-500">Tidak ada produk ditemukan</p>
                                <p class="mt-2 text-sm text-gray-400">Coba kata kunci pencarian yang berbeda</p>
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <!-- Cart Sidebar -->
                <div class="mb-4 tab:mb-0 tab:h-full tab:min-h-0 tab:max-lg:col-span-4 lg:col-span-3">
                    <Card
                        :class="
                            [
                                'border-0 shadow-lg',
                                /* desktop: full height sidebar */
                                'tab:flex tab:h-full tab:flex-col',
                                /* mobile: hidden unless sheet open */
                                cartSheetOpen
                                    ? 'fixed top-1/2 left-1/2 z-50 max-h-[80vh] w-[calc(100%-1.5rem)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-xl border border-gray-200 shadow-2xl tab:relative tab:inset-auto tab:top-auto tab:left-auto tab:z-auto tab:max-h-none tab:w-auto tab:translate-x-0 tab:translate-y-0 tab:rounded-none tab:border-t tab:border-gray-200 tab:shadow-lg'
                                    : 'hidden tab:flex tab:flex-col',
                            ].join(' ')
                        "
                    >
                        <CardHeader class="pb-2">
                            <div class="flex items-center justify-between">
                                <div>
                                    <CardTitle class="text-xl font-bold text-gray-900">Keranjang</CardTitle>
                                    <CardDescription class="text-gray-600">
                                        {{ cart.length }} item{{ cart.length !== 1 ? 's' : '' }}
                                    </CardDescription>
                                </div>
                                <div class="flex items-center gap-2">
                                    <div class="rounded-2xl bg-primary/10 p-2">
                                        <ShoppingCart class="h-5 w-5 text-primary" />
                                    </div>
                                    <!-- Tombol tutup: hanya tampil di mobile (sheet mode) -->
                                    <button
                                        type="button"
                                        class="rounded-full p-1.5 text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-600 tab:hidden"
                                        @click="cartSheetOpen = false"
                                    >
                                        <X class="h-5 w-5" />
                                    </button>
                                </div>
                            </div>
                        </CardHeader>

                        <CardContent class="flex-1 space-y-4 tab:flex tab:flex-col tab:overflow-hidden">
                            <!-- F8: saran tambahan menu -->
                            <div
                                v-if="upsellSuggestions.length > 0"
                                class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2"
                                data-testid="upsell-strip"
                            >
                                <div class="mb-1.5 flex items-center justify-between">
                                    <p class="text-xs font-semibold text-amber-900">Tawarkan juga:</p>
                                    <button type="button" class="rounded p-0.5 text-amber-700 hover:bg-amber-100" aria-label="Tutup saran" @click="dismissUpsell">
                                        <X class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <button
                                        v-for="s in upsellSuggestions"
                                        :key="s.id"
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-white px-3 py-1 text-xs font-semibold text-amber-900 hover:bg-amber-100"
                                        @click="acceptUpsell(s)"
                                    >
                                        + {{ s.name }}
                                        <span v-if="!s.has_variants" class="font-normal text-amber-700">{{ formatCurrency(Number(s.price)) }}</span>
                                    </button>
                                </div>
                            </div>

                            <!-- Cart Items -->
                            <div class="max-h-[28rem] space-y-3 tab:max-h-none tab:flex-1 tab:overflow-y-auto">
                                <div v-if="cart.length === 0" class="py-8 text-center text-gray-500">
                                    <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 p-4">
                                        <ShoppingCart class="h-8 w-8 text-gray-400" />
                                    </div>
                                    <p class="text-lg font-medium">Keranjang kosong</p>
                                    <p class="text-sm">Pilih produk untuk memulai</p>
                                </div>

                                <!-- Layout: Thumbnail | Nama+Harga+Qty (vertikal) -->
                                <div
                                    v-for="item in cart"
                                    :key="item.lineId"
                                    class="flex items-start gap-3 rounded-xl border border-gray-200 bg-white p-2.5"
                                >
                                    <!-- Thumbnail produk -->
                                    <div class="h-12 w-12 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-gray-100">
                                        <img
                                            v-if="hasProductImage(item.product.image_url)"
                                            :src="item.product.image_url"
                                            :alt="item.product.name"
                                            class="h-full w-full object-cover"
                                            @error="markImageBroken(item.product.image_url)"
                                        />
                                        <div
                                            v-else
                                            class="flex h-full w-full items-center justify-center bg-gradient-to-br from-gray-200 to-gray-100"
                                        >
                                            <ShoppingCart class="h-5 w-5 text-gray-400" />
                                        </div>
                                    </div>

                                    <!-- Nama produk + Harga + Qty (vertikal) -->
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-start justify-between gap-2">
                                            <h4 class="text-sm leading-tight font-semibold text-gray-900">{{ item.product.name }}</h4>
                                            <template v-if="activePreOrderId !== null">
                                                <span
                                                    class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-100 px-1.5 py-0.5 text-[9px] font-bold text-emerald-800"
                                                >
                                                    <Circle class="h-1.5 w-1.5" />
                                                    OPEN
                                                </span>
                                            </template>
                                        </div>
                                        <p v-if="item.variant" class="mt-0.5 truncate text-[10px] font-medium text-slate-500">
                                            {{ item.variant.name }}
                                        </p>
                                        <ul v-if="item.selectedModifiers.length > 0" class="mt-0.5 space-y-0.5 text-[10px] text-violet-600">
                                            <li v-for="m in item.selectedModifiers" :key="m.key">
                                                + {{ m.label }}<template v-if="m.price > 0"> (+{{ formatCurrency(m.price) }})</template>
                                            </li>
                                        </ul>
                                        <button
                                            type="button"
                                            class="mt-0.5 block max-w-full truncate text-left text-[10px] font-medium text-amber-700 hover:underline"
                                            @click="editCartItemNote(item)"
                                        >
                                            {{ item.note ? `Catatan: ${item.note}` : '+ Catatan' }}
                                        </button>
                                        <!-- Harga + Kontrol Qty sejajar di bawah -->
                                        <div class="mt-1 flex items-center justify-between gap-2">
                                            <p class="text-sm font-bold text-gray-900 tabular-nums">
                                                {{
                                                    formatCurrency(cartBasePrice(item) + item.selectedModifiers.reduce((s, m) => s + m.price, 0))
                                                }}<span v-if="fishEnabled && item.product.allows_decimal" class="text-[11px] font-normal text-gray-500"
                                                    >/{{ item.product.unit || 'kg' }}</span
                                                >
                                            </p>
                                            <!-- Kontrol Qty: - | angka | + -->
                                            <div class="flex shrink-0 items-center gap-1">
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    @click="updateQuantity(item.lineId, item.quantity - qtyStep(item.product))"
                                                    class="h-6 w-6 rounded-full border-gray-300 p-0 hover:border-gray-400 hover:bg-gray-100"
                                                >
                                                    <Minus class="h-3 w-3" />
                                                </Button>

                                                <span class="min-w-[1.5rem] text-center text-sm font-bold text-gray-900 tabular-nums">
                                                    <template v-if="fishEnabled && item.product.allows_decimal"
                                                        >{{ fishQtyFormatter.format(item.quantity) }} {{ item.product.unit || 'kg' }}</template
                                                    >
                                                    <template v-else>{{ formatCartQty(item.quantity, item.product) }}</template>
                                                </span>

                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    :disabled="
                                                        !item.product.allow_negative_stock &&
                                                        !lteStock(
                                                            roundCartQty(item.quantity + qtyStep(item.product), item.product),
                                                            lineStock(item.product, item.variant),
                                                            !!item.product.allows_decimal,
                                                        )
                                                    "
                                                    @click="updateQuantity(item.lineId, item.quantity + qtyStep(item.product))"
                                                    class="h-6 w-6 rounded-full border-gray-300 p-0 hover:border-primary hover:bg-primary hover:text-white disabled:opacity-40"
                                                >
                                                    <Plus class="h-3 w-3" />
                                                </Button>
                                            </div>
                                        </div>
                                        <!-- Diskon per baris -->
                                        <div v-if="productDiscountEnabled" class="mt-1 flex items-center justify-between gap-2 text-[11px]">
                                            <button
                                                type="button"
                                                class="font-medium text-emerald-700 hover:underline"
                                                @click="toggleLineDiscountEditor(item)"
                                            >
                                                {{ effectiveLineDiscount(item) > 0 ? 'Ubah diskon' : '+ Diskon' }}
                                            </button>
                                            <span v-if="effectiveLineDiscount(item) > 0" class="font-semibold text-emerald-700 tabular-nums">
                                                −{{ formatCurrency(effectiveLineDiscount(item)) }}
                                            </span>
                                        </div>
                                        <div
                                            v-if="productDiscountEnabled && discountEditingLineId === item.lineId"
                                            class="mt-1 flex items-center gap-1.5"
                                        >
                                            <Input
                                                v-model.number="item.lineDiscount"
                                                type="number"
                                                min="0"
                                                :max="item.subtotal"
                                                inputmode="numeric"
                                                placeholder="Nominal diskon (Rp)"
                                                class="h-7 text-xs"
                                            />
                                            <Button size="sm" variant="ghost" class="h-7 px-2 text-xs" @click="clearLineDiscount(item)">Hapus</Button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Tombol Lanjut Bayar → buka popup modal checkout -->
                            <div v-if="cart.length > 0 && !checkoutOpen" class="pt-2">
                                <Button
                                    @click="openCheckout"
                                    :disabled="cart.length === 0"
                                    class="h-12 w-full bg-primary font-medium text-white hover:bg-primary/90 disabled:opacity-50"
                                >
                                    <span class="truncate">Lanjut Bayar</span>
                                    <kbd class="ml-2 hidden rounded border border-white/40 px-1.5 py-0.5 text-[10px] font-semibold md:inline">F4</kbd>
                                    <ArrowRight class="ml-1.5 h-4 w-4 shrink-0" />
                                </Button>
                            </div>

                            <!-- ═══ Popup Modal Checkout (ala POS besar Indonesia) ═══ -->
                            <Dialog
                                :open="checkoutOpen"
                                @update:open="
                                    (v) => {
                                        if (!v) closeCheckout();
                                    }
                                "
                            >
                                <DialogContent
                                    class="pos-checkout-dialog flex max-h-[96dvh] max-w-[calc(100%-1rem)] flex-col gap-0 p-0 outline-none sm:max-h-[90vh] sm:max-w-2xl"
                                    @open-auto-focus="onCheckoutAutoFocus"
                                >
                                    <!-- Tombol X ditangani oleh DialogContent bawaan -->
                                    <DialogTitle class="sr-only">Pembayaran</DialogTitle>
                                    <DialogDescription class="sr-only">
                                        Selesaikan pembayaran transaksi, pilih metode, dan masukkan nominal uang diterima.
                                    </DialogDescription>

                                    <!-- ═══ Step 2: Pilih metode pembayaran ═══ -->
                                    <div
                                        v-if="paymentStep === 'method'"
                                        class="flex-1 space-y-3 overflow-y-auto px-4 pt-3 pb-3 sm:space-y-4 sm:px-5 sm:pt-12 sm:pb-4"
                                    >
                                        <!-- HP: judul mengisi baris tombol tutup, menggantikan ruang kosong di atas. -->
                                        <div class="flex h-8 items-baseline gap-2 pr-10 sm:hidden" aria-hidden="true">
                                            <p class="text-base leading-8 font-bold text-gray-900">Pembayaran</p>
                                            <span class="text-xs text-gray-500">{{ cart.length }} item</span>
                                        </div>
                                        <!-- Kartu stempel (modul opsional) -->
                                        <StampCardPicker v-if="stampCardEnabled && !isCredit" v-model="stampCustomer" :store-name="store?.name ?? ''" />

                                        <!-- Nama Pelanggan -->
                                        <div class="sm:space-y-3">
                                            <Label for="customer" class="hidden text-sm font-medium text-gray-700 sm:block"
                                                >Nama Pelanggan (Opsional)</Label
                                            >
                                            <Input
                                                id="customer"
                                                v-model="customerName"
                                                aria-label="Nama pelanggan (opsional)"
                                                placeholder="Nama pelanggan (opsional)"
                                                class="h-10 border-gray-300 focus:border-primary/70 focus:ring-primary/70"
                                            />
                                        </div>

                                        <!-- Toggle penjualan kredit -->
                                        <div v-if="receivablesEnabled" class="overflow-hidden rounded-xl border border-gray-200">
                                            <button
                                                type="button"
                                                class="flex w-full items-center justify-between px-3 py-2 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 sm:py-2.5"
                                                @click="isCredit = !isCredit"
                                            >
                                                <span class="flex items-center gap-2">
                                                    <span
                                                        :class="[
                                                            'inline-block h-4 w-4 flex-shrink-0 rounded border-2 transition-colors',
                                                            isCredit ? 'border-primary bg-primary' : 'border-gray-400',
                                                        ]"
                                                    >
                                                        <svg v-if="isCredit" viewBox="0 0 16 16" fill="none" class="h-full w-full text-white">
                                                            <path
                                                                d="M3 8l3.5 3.5 6.5-7"
                                                                stroke="currentColor"
                                                                stroke-width="2"
                                                                stroke-linecap="round"
                                                                stroke-linejoin="round"
                                                            />
                                                        </svg>
                                                    </span>
                                                    Penjualan Kredit / Piutang
                                                </span>
                                                <ChevronDown
                                                    :class="['h-4 w-4 text-gray-400 transition-transform duration-200', isCredit && 'rotate-180']"
                                                />
                                            </button>

                                            <div v-if="isCredit" class="space-y-3 border-t border-gray-100 bg-amber-50/40 px-3 pt-2 pb-3">
                                                <div class="space-y-1.5">
                                                    <Label class="text-sm font-medium text-gray-700">
                                                        Pelanggan <span class="text-red-500">*</span>
                                                    </Label>
                                                    <div class="relative">
                                                        <Input
                                                            v-model="creditCustomerSearch"
                                                            placeholder="Cari nama / nomor pelanggan..."
                                                            class="h-10 border-gray-300 pr-8"
                                                            @input="searchCreditCustomers(creditCustomerSearch)"
                                                            @blur="closeCreditDropdown"
                                                        />
                                                        <div v-if="creditCustomerLoading" class="absolute top-1/2 right-2 -translate-y-1/2">
                                                            <div
                                                                class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent"
                                                            ></div>
                                                        </div>
                                                        <div
                                                            v-if="creditCustomerResults.length > 0"
                                                            class="absolute top-full right-0 left-0 z-50 mt-1 max-h-48 overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg"
                                                        >
                                                            <button
                                                                v-for="c in creditCustomerResults"
                                                                :key="c.id"
                                                                type="button"
                                                                class="flex w-full flex-col px-3 py-2 text-left text-sm hover:bg-gray-50"
                                                                @mousedown.prevent="selectCreditCustomer(c)"
                                                            >
                                                                <span class="font-medium">{{ c.name }}</span>
                                                                <span v-if="c.phone" class="text-xs text-gray-500">{{ c.phone }}</span>
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <p v-if="creditCustomerId" class="flex items-center gap-1 text-xs text-green-700">
                                                        <svg viewBox="0 0 16 16" fill="none" class="h-3.5 w-3.5 flex-shrink-0">
                                                            <path
                                                                d="M3 8l3.5 3.5 6.5-7"
                                                                stroke="currentColor"
                                                                stroke-width="2"
                                                                stroke-linecap="round"
                                                                stroke-linejoin="round"
                                                            />
                                                        </svg>
                                                        {{ creditCustomerName }}
                                                    </p>
                                                    <p v-else class="text-xs text-amber-700">
                                                        Wajib dipilih untuk penjualan kredit. Jika pelanggan belum terdaftar, klik tombol di bawah
                                                        untuk mendaftarkan secara instan.
                                                    </p>

                                                    <button
                                                        v-if="!creditCustomerId && !creditCustomerCreating && creditCustomerSearch.trim().length >= 2"
                                                        type="button"
                                                        class="mt-1 flex w-full items-center justify-center gap-1.5 rounded-lg border border-dashed border-amber-400 bg-amber-50/60 px-3 py-2 text-sm font-medium text-amber-700 transition-colors hover:bg-amber-100"
                                                        @click="openNewCustomerForm"
                                                    >
                                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10" />
                                                            <path d="M12 8v8M8 12h8" />
                                                        </svg>
                                                        Daftarkan Pelanggan Baru
                                                    </button>

                                                    <div
                                                        v-if="creditCustomerCreating"
                                                        class="mt-2 space-y-2 rounded-lg border border-amber-300 bg-amber-50/70 p-3"
                                                    >
                                                        <p class="text-xs font-medium text-amber-800">Daftarkan Pelanggan Baru</p>
                                                        <div class="space-y-2">
                                                            <Input
                                                                v-model="newCustomerName"
                                                                placeholder="Nama pelanggan *"
                                                                class="h-9 border-amber-300 bg-white text-sm"
                                                            />
                                                            <Input
                                                                v-model="newCustomerPhone"
                                                                placeholder="Nomor telepon (opsional)"
                                                                class="h-9 border-amber-300 bg-white text-sm"
                                                            />
                                                        </div>
                                                        <div class="flex gap-2">
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                class="h-9 flex-1 bg-amber-600 text-sm text-white hover:bg-amber-700"
                                                                :disabled="!newCustomerName.trim() || newCustomerCreating"
                                                                @click="quickCreateCustomer"
                                                            >
                                                                <div
                                                                    v-if="newCustomerCreating"
                                                                    class="mr-1.5 h-3.5 w-3.5 animate-spin rounded-full border-2 border-white border-t-transparent"
                                                                ></div>
                                                                {{ newCustomerCreating ? 'Mendaftarkan...' : 'Daftarkan' }}
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                class="h-9 border-gray-300 text-sm text-gray-600"
                                                                :disabled="newCustomerCreating"
                                                                @click="
                                                                    creditCustomerCreating = false;
                                                                    newCustomerName = '';
                                                                    newCustomerPhone = '';
                                                                "
                                                            >
                                                                Batal
                                                            </Button>
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="space-y-1.5">
                                                    <Label class="text-sm font-medium text-gray-700">Mode Pembayaran</Label>
                                                    <div class="grid grid-cols-2 gap-1.5">
                                                        <button
                                                            v-for="m in [
                                                                { key: 'partial', label: 'Sebagian' },
                                                                { key: 'unpaid', label: 'Nanti' },
                                                            ]"
                                                            :key="m.key"
                                                            type="button"
                                                            :class="[
                                                                'h-9 rounded-lg border text-xs font-medium transition-colors',
                                                                settlementMode === m.key
                                                                    ? 'border-primary bg-primary text-white'
                                                                    : 'border-gray-300 text-gray-700 hover:bg-gray-50',
                                                            ]"
                                                            @click="settlementMode = m.key as 'partial' | 'unpaid'"
                                                        >
                                                            {{ m.label }}
                                                        </button>
                                                    </div>
                                                    <p class="text-xs text-gray-500">
                                                        <template v-if="settlementMode === 'partial'"
                                                            >Bayar sebagian — sisa menjadi piutang.</template
                                                        >
                                                        <template v-else>Tidak bayar sekarang — seluruh total menjadi piutang.</template>
                                                    </p>
                                                </div>

                                                <div class="space-y-1.5">
                                                    <Label class="text-sm font-medium text-gray-700">Jatuh Tempo</Label>
                                                    <Input v-model="debtDueAt" type="date" class="h-10 border-gray-300" />
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Tipe Pelanggan (wholesale) -->
                                        <div v-if="store.wholesale_enabled" class="space-y-3">
                                            <Label for="customer_type" class="text-sm font-medium text-gray-700">Tipe Pelanggan</Label>
                                            <select
                                                id="customer_type"
                                                v-model="customerType"
                                                class="flex h-10 w-full rounded-md border border-gray-300 bg-background px-3 py-2 text-sm focus:border-primary/70 focus:ring-primary/70"
                                            >
                                                <option value="ecer">Ecer</option>
                                                <option value="grosir">Grosir</option>
                                            </select>
                                            <p class="text-xs text-muted-foreground">Grosir memakai harga grosir produk/varian (bila diisi).</p>
                                        </div>

                                        <!-- WhatsApp -->
                                        <div class="overflow-hidden rounded-xl border border-gray-200">
                                            <button
                                                type="button"
                                                class="flex w-full items-center justify-between px-3 py-2 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 sm:py-2.5"
                                                @click="showWhatsAppField = !showWhatsAppField"
                                            >
                                                <span>No. WhatsApp <span class="font-normal text-gray-400">(Opsional)</span></span>
                                                <ChevronDown
                                                    :class="[
                                                        'h-4 w-4 text-gray-400 transition-transform duration-200',
                                                        showWhatsAppField && 'rotate-180',
                                                    ]"
                                                />
                                            </button>
                                            <div v-if="showWhatsAppField" class="border-t border-gray-100 px-3 pb-3">
                                                <Input
                                                    id="customer_phone"
                                                    v-model="customerPhone"
                                                    placeholder="Contoh: 081234567890"
                                                    class="mt-2 h-10 border-gray-300 focus:border-primary/70 focus:ring-primary/70"
                                                />
                                                <p class="mt-1 text-[11px] text-muted-foreground">Untuk mengirim struk via WhatsApp</p>
                                            </div>
                                        </div>

                                        <!-- Apotek -->
                                        <div
                                            v-if="store && store.pharmacy_enabled && (cartHasPrescriptionLine || cartHasLimitedLine)"
                                            class="space-y-2 rounded-xl border border-violet-200 bg-violet-50/70 p-4"
                                        >
                                            <p class="text-xs font-bold tracking-wide text-violet-950 uppercase">Apotek</p>
                                            <Label for="prescription_number" class="text-sm font-medium text-violet-950">
                                                Nomor resep
                                                <span v-if="cartHasPrescriptionLine" class="text-red-600"> (wajib)</span>
                                                <span v-else class="font-normal text-violet-700">(opsional, obat terbatas)</span>
                                            </Label>
                                            <Input
                                                id="prescription_number"
                                                v-model="prescription.number"
                                                class="border-violet-200 focus-visible:ring-violet-400"
                                                placeholder="Contoh: RX-2026-001"
                                            />
                                            <div class="grid gap-2 sm:grid-cols-2">
                                                <Input v-model="prescription.patient_name" placeholder="Nama pasien" />
                                                <Input v-model="prescription.doctor_name" placeholder="Nama dokter" />
                                                <Input v-model="prescription.issued_at" type="date" aria-label="Tanggal resep" />
                                                <Input v-model="prescription.reference" placeholder="Rujukan tambahan" />
                                            </div>
                                            <div class="space-y-1 border-t border-violet-200 pt-2">
                                                <Label for="pharmacy_ref" class="text-xs text-violet-950">Referensi penjualan lama</Label>
                                                <Input
                                                    id="pharmacy_ref"
                                                    v-model="pharmacySaleReference"
                                                    class="border-violet-200 focus-visible:ring-violet-400"
                                                    placeholder="Opsional; dipertahankan untuk kompatibilitas"
                                                />
                                            </div>
                                            <p class="text-[11px] leading-snug text-violet-900">
                                                Snapshot resep tercatat di transaksi untuk audit penjualan. Penjualan obat tetap mematuhi peraturan
                                                setempat; fitur ini tidak menggantikan kewajiban apoteker.
                                                <span v-if="cartHasPrescriptionLine" class="font-semibold">
                                                    Nomor atau rujukan resep wajib diisi.
                                                </span>
                                            </p>
                                        </div>

                                        <Separator />

                                        <!-- Diskon -->
                                        <Collapsible v-model:open="discountOpen">
                                            <CollapsibleTrigger
                                                class="group flex w-full items-center gap-2 text-sm font-medium text-gray-700 transition-colors hover:text-gray-900"
                                            >
                                                <Tag class="h-4 w-4 text-gray-400 group-hover:text-gray-600" />
                                                <span>Kode diskon</span>
                                                <ChevronDown
                                                    class="ml-auto h-3.5 w-3.5 text-gray-400 transition-transform duration-200 group-hover:text-gray-600"
                                                    :class="discountOpen ? 'rotate-180' : ''"
                                                />
                                            </CollapsibleTrigger>
                                            <CollapsibleContent class="pt-3">
                                                <div class="relative">
                                                    <div class="flex gap-2">
                                                        <Input
                                                            v-model="discountCode"
                                                            class="h-10 border-gray-300 font-mono uppercase"
                                                            placeholder="Contoh: HEMAT10"
                                                            @keyup.enter="applyDiscountCode"
                                                            @focus="promoListOpen = true"
                                                            @blur="promoListOpen = false"
                                                        />
                                                        <Button type="button" variant="outline" class="h-10 shrink-0" @click="applyDiscountCode">
                                                            Terapkan
                                                        </Button>
                                                    </div>
                                                    <div
                                                        v-if="promoListOpen && promoCoupons.length"
                                                        class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg"
                                                    >
                                                        <button
                                                            v-for="d in promoCoupons"
                                                            :key="d.id"
                                                            type="button"
                                                            class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-gray-50"
                                                            @mousedown.prevent="selectPromo(d)"
                                                        >
                                                            <span class="font-mono font-semibold text-gray-900">{{ d.code }}</span>
                                                            <span class="truncate text-xs text-gray-500">{{ d.name }}</span>
                                                        </button>
                                                    </div>
                                                </div>
                                                <p v-if="discountError" class="mt-2 text-xs text-red-600">{{ discountError }}</p>
                                                <p v-else-if="appliedDiscount" class="mt-2 text-xs text-emerald-700">
                                                    {{ appliedDiscount.name }} dipakai.
                                                </p>
                                            </CollapsibleContent>
                                        </Collapsible>

                                        <Separator />

                                        <!-- Voucher loyalitas -->
                                        <Collapsible v-model:open="voucherOpen">
                                            <CollapsibleTrigger
                                                class="group flex w-full items-center gap-2 text-sm font-medium text-gray-700 transition-colors hover:text-gray-900"
                                            >
                                                <Ticket class="h-4 w-4 text-gray-400 group-hover:text-gray-600" />
                                                <span>Voucher poin</span>
                                                <span
                                                    v-if="appliedLoyaltyVoucher"
                                                    class="ml-auto rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-700"
                                                >
                                                    -{{ formatCurrency(appliedVoucherAmount) }}
                                                </span>
                                                <ChevronDown
                                                    v-else
                                                    class="ml-auto h-3.5 w-3.5 text-gray-400 transition-transform duration-200 group-hover:text-gray-600"
                                                    :class="voucherOpen ? 'rotate-180' : ''"
                                                />
                                            </CollapsibleTrigger>
                                            <CollapsibleContent class="pt-3">
                                                <div class="flex gap-2">
                                                    <Input
                                                        v-model="loyaltyVoucherCode"
                                                        class="h-10 border-gray-300 font-mono uppercase"
                                                        placeholder="Contoh: RWD-A1B2C3D4"
                                                        @keyup.enter="applyLoyaltyVoucher"
                                                    />
                                                    <Button
                                                        v-if="!appliedLoyaltyVoucher"
                                                        type="button"
                                                        variant="outline"
                                                        class="h-10 shrink-0"
                                                        @click="applyLoyaltyVoucher"
                                                    >
                                                        Terapkan
                                                    </Button>
                                                    <Button v-else type="button" variant="outline" class="h-10 shrink-0" @click="removeLoyaltyVoucher">
                                                        Hapus
                                                    </Button>
                                                </div>
                                                <p v-if="loyaltyVoucherError" class="mt-2 text-xs text-red-600">{{ loyaltyVoucherError }}</p>
                                                <p v-else-if="appliedLoyaltyVoucher" class="mt-2 text-xs text-emerald-700">
                                                    {{ appliedLoyaltyVoucher.reward_name || 'Voucher' }} —
                                                    {{ appliedLoyaltyVoucher.customer_name ? 'pemilik: ' + appliedLoyaltyVoucher.customer_name : 'siapa saja' }}
                                                </p>
                                            </CollapsibleContent>
                                        </Collapsible>

                                        <Separator />

                                        <!-- Pesanan: tipe, sumber, dan antar dalam satu blok ringkas -->
                                        <div v-if="showOrderPanel" class="space-y-2.5" data-testid="order-panel">
                                            <div v-if="orderTypeChoicesEnabled" class="space-y-1">
                                                <p class="text-xs font-medium text-gray-500">Tipe pesanan</p>
                                                <div class="flex gap-1.5">
                                                    <button
                                                        v-for="opt in orderTypeOptions"
                                                        :key="opt.value"
                                                        type="button"
                                                        :aria-pressed="orderType === opt.value"
                                                        :class="[orderChipClass(orderType === opt.value), 'flex-auto']"
                                                        @click="setOrderType(opt.value)"
                                                    >
                                                        {{ opt.label }}
                                                    </button>
                                                </div>
                                            </div>
                                            <Input
                                                v-if="showTableField"
                                                id="table_ref"
                                                v-model="tableReference"
                                                class="h-9 text-sm"
                                                placeholder="Meja / nomor (opsional)"
                                                aria-label="Meja atau nomor"
                                            />
                                            <div v-if="showOrderSourcePicker" class="space-y-1">
                                                <p class="text-xs font-medium text-gray-500">Pesanan ojol <span class="font-normal text-gray-400">(opsional)</span></p>
                                                <div class="grid grid-cols-3 gap-1.5">
                                                    <button
                                                        v-for="opt in orderSourceOptions"
                                                        :key="opt.value"
                                                        type="button"
                                                        :aria-pressed="orderSource === opt.value"
                                                        :class="orderChipClass(orderSource === opt.value)"
                                                        @click="toggleOrderSource(opt.value)"
                                                    >
                                                        {{ opt.label }}
                                                    </button>
                                                </div>
                                                <p
                                                    v-if="salesChannel in defaultCommissionByChannel"
                                                    class="rounded-md bg-orange-50 px-3 py-1.5 text-xs text-orange-800"
                                                >
                                                    Komisi {{ commissionPercent }}%
                                                    <span class="text-orange-600"
                                                        >≈ Rp {{ formatCurrency((totalAmount * (commissionPercent || 0)) / 100) }}</span
                                                    >
                                                </p>
                                            </div>
                                            <!-- Toko tanpa pilihan tipe pesanan: antar dinyalakan lewat centang. -->
                                            <label
                                                v-if="deliveryEnabled && !orderTypeChoicesEnabled"
                                                class="flex items-center justify-between gap-3 rounded-lg border border-gray-200 px-3 py-2"
                                            >
                                                <span class="text-sm font-medium text-gray-700">Antar ke alamat</span>
                                                <input
                                                    type="checkbox"
                                                    class="h-5 w-5 rounded"
                                                    :checked="deliveryOn"
                                                    @change="toggleDelivery(($event.target as HTMLInputElement).checked)"
                                                />
                                            </label>
                                            <!-- Antar + ojol: jelaskan kenapa form penerima tidak tampil dan cara mengembalikannya. -->
                                            <div
                                                v-if="ojolDeliveryNote"
                                                class="flex items-start justify-between gap-2 rounded-lg border border-orange-200 bg-orange-50 px-3 py-2 text-xs text-orange-900"
                                                data-testid="ojol-delivery-note"
                                            >
                                                <p>
                                                    Diantar kurir <strong>{{ ojolDeliveryNote }}</strong> — penerima, alamat, dan ongkir tidak perlu
                                                    diisi.
                                                </p>
                                                <button
                                                    v-if="deliveryEnabled"
                                                    type="button"
                                                    class="shrink-0 font-semibold text-orange-900 underline"
                                                    @click="toggleOrderSource(orderSource)"
                                                >
                                                    Pakai kurir toko
                                                </button>
                                            </div>
                                            <!-- F10: Pesanan Antar mandiri -->
                                            <div
                                                v-if="deliveryEnabled && deliveryOn"
                                                class="space-y-2 rounded-lg border border-blue-200 bg-blue-50/50 p-3"
                                                data-testid="delivery-panel"
                                            >
                                                <div class="grid grid-cols-2 gap-2">
                                                    <Input v-model="deliveryForm.recipient_name" class="h-9 text-sm" placeholder="Nama penerima" aria-label="Nama penerima" />
                                                    <Input v-model="deliveryForm.phone" class="h-9 text-sm" inputmode="tel" placeholder="No. HP" aria-label="Nomor HP penerima" />
                                                </div>
                                                <textarea
                                                    v-model="deliveryForm.address"
                                                    rows="2"
                                                    maxlength="500"
                                                    class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                                    placeholder="Alamat lengkap (wajib)"
                                                    aria-label="Alamat antar"
                                                />
                                                <div class="grid grid-cols-2 gap-2">
                                                    <div class="space-y-1">
                                                        <Label class="text-xs">Ongkir (Rp)</Label>
                                                        <Input v-model.number="deliveryForm.fee" type="number" min="0" step="500" class="h-9 text-sm" />
                                                    </div>
                                                    <!-- Pilihan kurir hanya ada bila toko mengisi nama kurir; selain itu cukup "Kurir toko". -->
                                                    <div v-if="(delivery?.couriers ?? []).length" class="space-y-1">
                                                        <Label class="text-xs">Kurir</Label>
                                                        <select v-model="deliveryForm.courier_name" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm">
                                                            <option value="">Kurir toko</option>
                                                            <option v-for="name in delivery?.couriers ?? []" :key="name" :value="name">{{ name }}</option>
                                                        </select>
                                                    </div>
                                                    <div v-else class="space-y-1">
                                                        <Label class="text-xs">Kurir</Label>
                                                        <p class="flex h-9 items-center rounded-md border border-dashed border-blue-200 px-2 text-sm text-blue-900/80">Kurir toko</p>
                                                    </div>
                                                </div>
                                                <Input v-model="deliveryForm.notes" class="h-9 text-sm" placeholder="Catatan untuk kurir (opsional)" aria-label="Catatan kurir" />
                                                <p v-if="!deliveryForm.address.trim()" class="text-xs text-blue-900/80">Isi alamat sebelum membayar.</p>
                                            </div>
                                            <div v-if="store.fnb_split_bill_enabled" class="space-y-1 border-t border-gray-200 pt-2.5">
                                                <div class="flex items-center justify-between gap-3">
                                                    <Label for="split_n" class="text-xs font-medium whitespace-nowrap text-gray-500">Bagi tagihan</Label>
                                                    <div class="flex items-center gap-1">
                                                        <button
                                                            type="button"
                                                            class="h-8 w-8 rounded-lg border border-gray-300 bg-white text-base leading-none text-gray-700 disabled:opacity-40"
                                                            aria-label="Kurangi jumlah orang"
                                                            :disabled="splitBillN <= 1"
                                                            @click="splitBillCount = splitBillN - 1"
                                                        >
                                                            −
                                                        </button>
                                                        <Input
                                                            id="split_n"
                                                            v-model.number="splitBillCount"
                                                            type="number"
                                                            inputmode="numeric"
                                                            min="1"
                                                            max="20"
                                                            step="1"
                                                            class="h-8 w-12 px-1 text-center text-sm"
                                                        />
                                                        <button
                                                            type="button"
                                                            class="h-8 w-8 rounded-lg border border-gray-300 bg-white text-base leading-none text-gray-700 disabled:opacity-40"
                                                            aria-label="Tambah jumlah orang"
                                                            :disabled="splitBillN >= 20"
                                                            @click="splitBillCount = splitBillN + 1"
                                                        >
                                                            +
                                                        </button>
                                                        <span class="ml-1 text-xs text-gray-500">orang</span>
                                                    </div>
                                                </div>
                                                <p v-if="splitBillSummary" class="text-[11px] leading-snug text-emerald-900 tabular-nums" data-testid="split-bill-summary">
                                                    Patungan <strong>{{ splitBillSummary }}</strong> · tetap dibayar sekali di kasir.
                                                </p>
                                            </div>
                                        </div>

                                        <!-- Ringkasan Harga -->
                                        <div class="space-y-1.5 sm:space-y-3">
                                            <div class="flex justify-between text-sm">
                                                <span class="text-gray-600">Subtotal:</span>
                                                <span class="font-medium">{{ formatCurrency(subtotal) }}</span>
                                            </div>
                                            <div v-if="lineDiscountTotal > 0" class="flex justify-between text-sm text-emerald-700">
                                                <span>Diskon item:</span>
                                                <span class="font-medium">−{{ formatCurrency(lineDiscountTotal) }}</span>
                                            </div>
                                            <div v-if="discountAmount > 0" class="flex justify-between text-sm text-emerald-700">
                                                <span>Diskon:</span>
                                                <span class="font-medium">−{{ formatCurrency(discountAmount) }}</span>
                                            </div>
                                            <div v-if="store && store.fnb_enabled && serviceChargeAmount > 0" class="flex justify-between text-sm">
                                                <span class="text-gray-600">Biaya layanan:</span>
                                                <span class="font-medium">{{ formatCurrency(serviceChargeAmount) }}</span>
                                            </div>
                                            <div v-if="store && store.tax_enabled === true" class="flex justify-between text-sm">
                                                <span class="text-gray-600">{{ store.tax_name }} ({{ store.tax_rate }}%):</span>
                                                <span class="font-medium">{{ formatCurrency(taxAmount) }}</span>
                                            </div>
                                            <div v-if="store && store.fnb_enabled && tipAmount > 0" class="flex justify-between text-sm">
                                                <span class="text-gray-600">Tip:</span>
                                                <span class="font-medium">{{ formatCurrency(tipAmount) }}</span>
                                            </div>
                                            <div v-if="deliveryFee > 0" class="flex justify-between text-sm">
                                                <span class="text-gray-600">Ongkir:</span>
                                                <span class="font-medium">{{ formatCurrency(deliveryFee) }}</span>
                                            </div>
                                            <Separator />
                                            <div class="flex justify-between text-lg font-bold">
                                                <span class="text-gray-900">Total:</span>
                                                <span class="text-primary">{{ formatCurrency(totalAmount) }}</span>
                                            </div>
                                            <div
                                                v-if="activePreOrderId !== null && preOrderDepositApplied > 0"
                                                class="space-y-1 rounded-xl border border-amber-200/80 bg-amber-50/90 px-3 py-2 text-sm"
                                            >
                                                <div class="flex justify-between text-amber-950">
                                                    <span>DP pre-order</span>
                                                    <span class="font-medium tabular-nums">−{{ formatCurrency(preOrderDepositApplied) }}</span>
                                                </div>
                                                <div class="flex justify-between font-bold text-amber-950">
                                                    <span>Sisa bayar</span>
                                                    <span class="text-primary tabular-nums">{{ formatCurrency(balanceDue) }}</span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Teknisi (khusus barbershop) -->
                                        <div
                                            v-if="store?.barbershop_enabled && (store?.barbers?.length ?? 0) > 0"
                                            class="space-y-2"
                                        >
                                            <Label class="text-sm font-medium text-gray-700">Teknisi</Label>
                                            <select
                                                v-model="selectedBarberId"
                                                class="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500"
                                            >
                                                <option :value="null">— Pilih teknisi —</option>
                                                <option
                                                    v-for="barber in store?.barbers ?? []"
                                                    :key="barber.id"
                                                    :value="barber.id"
                                                >
                                                    {{ barber.name }}
                                                </option>
                                            </select>
                                        </div>

                                        <!-- Metode Pembayaran -->
                                        <div v-if="!isCredit" class="space-y-2 sm:space-y-3">
                                                <Label class="text-sm font-medium text-gray-700">Metode Pembayaran</Label>
                                                <!-- HP: kisi 2×2; tablet/desktop: satu baris. Ikon hitam dalam kotak abu di semua ukuran. -->
                                                <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-4 sm:gap-2" data-testid="payment-methods">
                                                    <button
                                                        v-for="m in checkoutPayMethods"
                                                        :key="m.value"
                                                        type="button"
                                                        :aria-pressed="paymentMethod === m.value"
                                                        :class="[
                                                            'flex h-11 items-center gap-2 rounded-xl border px-2 text-left transition-colors sm:h-14 sm:gap-2.5 sm:px-2.5',
                                                            paymentMethod === m.value
                                                                ? 'border-primary bg-primary/10 ring-1 ring-primary'
                                                                : 'border-gray-200 bg-white hover:border-gray-300 hover:bg-gray-50',
                                                        ]"
                                                        @click="pickCheckoutPayMethod(m.value)"
                                                    >
                                                        <span
                                                            :class="[
                                                                'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg sm:h-9 sm:w-9',
                                                                paymentMethod === m.value ? 'bg-primary text-white' : 'bg-gray-100 text-gray-900',
                                                            ]"
                                                        >
                                                            <component :is="m.icon" class="h-[18px] w-[18px] sm:h-5 sm:w-5" />
                                                        </span>
                                                        <span
                                                            :class="[
                                                                'min-w-0 text-[13px] leading-tight font-semibold sm:text-sm',
                                                                paymentMethod === m.value ? 'text-primary' : 'text-gray-800',
                                                            ]"
                                                        >
                                                            {{ m.label }}
                                                        </span>
                                                    </button>
                                                </div>

                                            <!-- Rincian split tender -->
                                            <div v-if="isSplitPayment" class="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
                                                <div
                                                    v-for="(line, index) in splitNonCashLines"
                                                    :key="index"
                                                    class="space-y-1.5 rounded-md border border-gray-200 bg-white p-2"
                                                >
                                                    <div class="flex items-center gap-2">
                                                        <select
                                                            v-model="line.method"
                                                            class="h-9 flex-1 rounded-md border border-gray-300 bg-white px-2 text-sm"
                                                            :aria-label="`Metode pembayaran ${index + 1}`"
                                                        >
                                                            <option v-for="method in SPLIT_NON_CASH_METHODS" :key="method.value" :value="method.value">
                                                                {{ method.label }}
                                                            </option>
                                                        </select>
                                                        <div class="relative w-36">
                                                            <span class="pointer-events-none absolute top-1/2 left-2 -translate-y-1/2 text-xs text-gray-400">Rp</span>
                                                            <input
                                                                :value="formatNominalInput(line.amount)"
                                                                type="text"
                                                                inputmode="numeric"
                                                                autocomplete="off"
                                                                placeholder="0"
                                                                class="h-9 w-full rounded-md border border-gray-300 pr-2 pl-8 text-right text-sm tabular-nums"
                                                                :aria-label="`Nominal pembayaran ${index + 1}`"
                                                                @input="onSplitAmountInput(line, $event)"
                                                            />
                                                        </div>
                                                        <button
                                                            type="button"
                                                            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md text-red-500 hover:bg-red-50"
                                                            :aria-label="`Hapus pembayaran ${index + 1}`"
                                                            @click="removeSplitLine(index)"
                                                        >
                                                            <Trash2 class="h-4 w-4" />
                                                        </button>
                                                    </div>
                                                    <input
                                                        v-model="line.reference"
                                                        type="text"
                                                        maxlength="100"
                                                        placeholder="No. referensi (opsional)"
                                                        class="h-8 w-full rounded-md border border-gray-300 px-2 text-xs"
                                                    />
                                                </div>
                                                <Button
                                                    v-if="splitNonCashLines.length < SPLIT_MAX_NON_CASH_LINES"
                                                    variant="outline"
                                                    size="sm"
                                                    class="h-8 w-full"
                                                    @click="addSplitLine()"
                                                >
                                                    <Plus class="mr-1 h-3.5 w-3.5" />
                                                    Tambah Metode Non-Tunai
                                                </Button>
                                                <div class="flex items-center justify-between text-sm">
                                                    <span class="text-gray-600">Total non-tunai</span>
                                                    <span class="font-semibold tabular-nums">{{ formatCurrency(splitNonCashTotal) }}</span>
                                                </div>
                                                <div class="flex items-center justify-between text-sm">
                                                    <span class="text-gray-600">Sisa dibayar tunai</span>
                                                    <span class="font-semibold text-primary tabular-nums">{{ formatCurrency(cashDue) }}</span>
                                                </div>
                                                <p v-if="splitPaymentError" class="text-xs text-red-600">{{ splitPaymentError }}</p>
                                            </div>
                                        </div>

                                        <!-- Tombol Konfirmasi -->
                                        <Button
                                            @click="confirmPaymentMethod"
                                            :disabled="
                                                !paymentMethod ||
                                                !!splitPaymentError ||
                                                !!accountingPeriodLock ||
                                                (allowsAdvancedRetail && !cashShiftOpen) ||
                                                (isCredit && !creditReadyToProcess) ||
                                                isProcessingPayment ||
                                                (cartHasPrescriptionLine &&
                                                    !String(pharmacySaleReference).trim() &&
                                                    !prescription.reference.trim() &&
                                                    !prescription.number.trim())
                                            "
                                            class="h-12 w-full bg-primary font-medium text-white hover:bg-primary/90 disabled:opacity-50"
                                        >
                                            <div
                                                v-if="isProcessingPayment"
                                                class="mr-1.5 h-4 w-4 shrink-0 animate-spin rounded-full border-2 border-white border-t-transparent"
                                            ></div>
                                            <span class="truncate">
                                                {{
                                                    isProcessingPayment
                                                        ? 'Memproses...'
                                                        : requiresCashInput
                                                          ? isCredit
                                                              ? 'Lanjut Bayar Parsial'
                                                              : 'Lanjut ke Pembayaran'
                                                          : isCredit
                                                            ? 'Proses Transaksi'
                                                            : 'Proses Pembayaran'
                                                }}
                                            </span>
                                            <ArrowRight v-if="!isProcessingPayment" class="ml-1.5 h-4 w-4 shrink-0" />
                                        </Button>
                                    </div>

                                    <!-- ═══ Step 3: Input nominal tunai & proses ═══ -->
                                    <div
                                        v-if="paymentStep === 'pay'"
                                        class="flex flex-1 flex-col overflow-y-auto px-4 pt-3 pb-3 sm:overflow-y-auto sm:px-5 sm:pt-12 sm:pb-4"
                                    >
                                        <!-- HP: judul + tombol kembali di baris tombol tutup (di tablet tombol kembali ada di numpad). -->
                                        <div class="mb-2 flex h-8 shrink-0 items-center gap-1 pr-10 sm:hidden">
                                            <button
                                                type="button"
                                                aria-label="Kembali ke pilihan metode"
                                                class="-ml-1.5 flex h-8 w-8 items-center justify-center rounded-full text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                                                :disabled="isProcessingPayment"
                                                @click="paymentStep = 'method'"
                                            >
                                                <ArrowLeft class="h-5 w-5" />
                                            </button>
                                            <p class="text-base font-bold text-gray-900" aria-hidden="true">
                                                {{ isCredit ? 'Bayar sebagian' : 'Bayar tunai' }}
                                            </p>
                                        </div>
                                        <div class="flex min-h-0 flex-1 flex-col gap-3 sm:flex-row sm:gap-4">
                                            <!-- Kolom kiri: Total + Quick Cash + Input + Kembalian -->
                                            <div class="flex min-w-0 flex-1 flex-col gap-2 sm:gap-4">
                                                <!-- Total tagihan -->
                                                <div
                                                    class="flex items-center justify-between rounded-lg bg-red-500 px-3.5 py-2 text-white sm:rounded-xl sm:px-5 sm:py-4"
                                                >
                                                    <span class="text-sm font-medium sm:text-base">{{
                                                        isSplitPayment ? 'Sisa dibayar tunai' : 'Total tagihan'
                                                    }}</span>
                                                    <span class="text-xl font-bold tabular-nums">{{ formatCurrency(cashDue) }}</span>
                                                </div>
                                                <p v-if="cashStepNotes" class="-mt-1 px-1 text-xs text-gray-500 sm:hidden">{{ cashStepNotes }}</p>
                                                <p v-if="isSplitPayment" class="text-xs text-gray-500">
                                                    Total {{ formatCurrency(balanceDue) }} · non-tunai {{ formatCurrency(splitNonCashTotal) }}
                                                </p>

                                                <!-- Quick cash buttons -->
                                                <div
                                                    class="order-1 flex gap-1.5 overflow-x-auto [scrollbar-width:none] sm:order-none sm:grid sm:grid-cols-2 sm:gap-2 sm:overflow-visible"
                                                    data-testid="cash-quick"
                                                >
                                                    <button
                                                        type="button"
                                                        @click="applyCashSuggestion(cashDue)"
                                                        :class="[
                                                            'h-9 flex-[1_0_auto] rounded-lg border px-3 text-xs font-medium whitespace-nowrap transition-colors sm:h-auto sm:px-4 sm:py-3 sm:text-base',
                                                            amountPaid === cashDue
                                                                ? 'border-primary bg-primary/10 text-primary'
                                                                : 'border-gray-200 text-gray-700 hover:bg-gray-50',
                                                        ]"
                                                    >
                                                        Uang Pas
                                                    </button>
                                                    <button
                                                        v-for="nominal in cashSuggestions"
                                                        :key="nominal"
                                                        type="button"
                                                        @click="applyCashSuggestion(nominal)"
                                                        :class="[
                                                            'h-9 flex-[1_0_auto] rounded-lg border px-3 text-xs font-medium whitespace-nowrap tabular-nums transition-colors sm:h-auto sm:px-4 sm:py-3 sm:text-base',
                                                            amountPaid === nominal
                                                                ? 'border-primary bg-primary/10 text-primary'
                                                                : 'border-gray-200 text-gray-700 hover:bg-gray-50',
                                                        ]"
                                                    >
                                                        <span class="hidden sm:inline">Rp </span>{{ formatCurrency(nominal) }}
                                                    </button>
                                                </div>

                                                <!-- Input Uang Diterima -->
                                                <div class="relative sm:space-y-1">
                                                    <label
                                                        class="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-xs font-medium text-gray-500 sm:pointer-events-auto sm:static sm:translate-y-0 sm:tracking-wider sm:uppercase"
                                                        for="pos-cash-input"
                                                    >
                                                        Uang diterima
                                                    </label>
                                                    <input
                                                        id="pos-cash-input"
                                                        ref="cashInputRef"
                                                        type="text"
                                                        :inputmode="isTouchScreen() ? 'none' : 'numeric'"
                                                        :readonly="isTouchScreen()"
                                                        autocomplete="off"
                                                        :value="cashInputDisplay"
                                                        @input="onCashInput($event.target as HTMLInputElement)"
                                                        @keyup.enter="submitFromCashInput"
                                                        :class="[
                                                            'w-full rounded-lg border-2 bg-white py-2.5 pr-3.5 pl-28 text-right text-2xl font-bold tabular-nums transition-colors sm:rounded-xl sm:px-5 sm:py-4',
                                                            amountPaid > 0 ? 'border-primary text-primary' : 'border-gray-300 text-gray-400',
                                                        ]"
                                                    />
                                                </div>

                                                <!-- Kembalian -->
                                                <div
                                                    :class="[
                                                        'flex items-baseline justify-between px-1 sm:items-center sm:rounded-xl sm:border sm:px-5 sm:py-4',
                                                        cashShortfall > 0 ? 'sm:border-red-200 sm:bg-red-50' : 'sm:border-green-200 sm:bg-green-50',
                                                    ]"
                                                    data-testid="cash-change"
                                                >
                                                    <span
                                                        :class="['text-sm font-medium sm:text-base', cashShortfall > 0 ? 'text-red-700' : 'text-green-700']"
                                                        >{{ cashShortfall > 0 ? 'Kurang' : 'Kembalian' }}</span
                                                    >
                                                    <span
                                                        :class="[
                                                            'text-lg font-bold tabular-nums sm:text-xl',
                                                            cashShortfall > 0 ? 'text-red-600' : 'text-green-600',
                                                        ]"
                                                        >{{ formatCurrency(cashShortfall > 0 ? cashShortfall : changeAmount) }}</span
                                                    >
                                                </div>
                                            </div>

                                            <!-- Kolom kanan: Numpad 3x4 Grid -->
                                            <div class="mx-auto flex w-full max-w-[22rem] shrink-0 flex-col gap-1.5 sm:mx-0 sm:w-72 sm:gap-2.5">
                                                <!-- Row 1-3: Angka 1-9 -->
                                                <template
                                                    v-for="row in [
                                                        [1, 2, 3],
                                                        [4, 5, 6],
                                                        [7, 8, 9],
                                                    ]"
                                                    :key="row[0]"
                                                >
                                                    <div class="grid grid-cols-3 gap-1.5 sm:gap-2.5">
                                                        <button
                                                            v-for="n in row"
                                                            :key="n"
                                                            type="button"
                                                            @click="numpadInput(String(n))"
                                                            class="h-12 rounded-lg border-2 border-gray-300 bg-white text-xl font-bold text-gray-800 transition-all hover:border-primary/30 hover:bg-gray-50 active:bg-gray-100 sm:h-14 sm:rounded-xl sm:text-2xl"
                                                        >
                                                            {{ n }}
                                                        </button>
                                                    </div>
                                                </template>

                                                <!-- Row 4: 000, 0, ⌫ -->
                                                <div class="grid grid-cols-3 gap-1.5 sm:gap-2.5">
                                                    <button
                                                        type="button"
                                                        @click="numpadInput('000')"
                                                        class="h-12 rounded-lg border-2 border-gray-300 bg-white text-base font-bold text-gray-800 transition-all hover:border-primary/30 hover:bg-gray-50 active:bg-gray-100 sm:h-14 sm:rounded-xl sm:text-lg"
                                                    >
                                                        000
                                                    </button>
                                                    <button
                                                        type="button"
                                                        @click="numpadInput('0')"
                                                        class="h-12 rounded-lg border-2 border-gray-300 bg-white text-xl font-bold text-gray-800 transition-all hover:border-primary/30 hover:bg-gray-50 active:bg-gray-100 sm:h-14 sm:rounded-xl sm:text-2xl"
                                                    >
                                                        0
                                                    </button>
                                                    <button
                                                        type="button"
                                                        @click="numpadBackspace()"
                                                        class="flex h-12 items-center justify-center rounded-lg border-2 border-gray-300 bg-white text-gray-800 transition-all hover:border-red-300 hover:bg-red-50 active:bg-red-100 sm:h-14 sm:rounded-xl"
                                                    >
                                                        <svg
                                                            class="mx-auto h-5 w-5 sm:h-6 sm:w-6"
                                                            viewBox="0 0 24 24"
                                                            fill="none"
                                                            stroke="currentColor"
                                                            stroke-width="2"
                                                            stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                        >
                                                            <path d="M21 4H8l-7 8 7 8h13a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2z" />
                                                            <line x1="18" y1="9" x2="12" y2="15" />
                                                            <line x1="12" y1="9" x2="18" y2="15" />
                                                        </svg>
                                                    </button>
                                                </div>

                                                <!-- Row 5: ← (kembali) + Selesaikan (span 2 cols) -->
                                                <div class="grid grid-cols-3 gap-1.5 sm:gap-2.5">
                                                    <button
                                                        type="button"
                                                        @click="paymentStep = 'method'"
                                                        :disabled="isProcessingPayment"
                                                        class="hidden h-11 items-center justify-center rounded-lg border-2 border-gray-300 bg-white text-gray-600 transition-all hover:border-gray-400 hover:bg-gray-50 active:bg-gray-100 disabled:opacity-50 sm:flex sm:h-14 sm:rounded-xl"
                                                    >
                                                        <ArrowLeft class="mx-auto h-5 w-5 sm:h-6 sm:w-6" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        @click="processPayment"
                                                        :disabled="
                                                            !!accountingPeriodLock ||
                                                            (allowsAdvancedRetail && !cashShiftOpen) ||
                                                            (!isCredit && amountPaid < cashDue) ||
                                                            !creditReadyToProcess ||
                                                            isProcessingPayment ||
                                                            (cartHasPrescriptionLine &&
                                                                !String(pharmacySaleReference).trim() &&
                                                                !prescription.reference.trim() &&
                                                                !prescription.number.trim())
                                                        "
                                                        class="col-span-3 flex h-12 items-center justify-center gap-2 rounded-lg bg-primary font-bold text-white transition-all hover:bg-primary/90 disabled:opacity-50 sm:col-span-2 sm:h-14 sm:rounded-xl"
                                                    >
                                                        <CheckCircle2 v-if="!isProcessingPayment" class="h-5 w-5 shrink-0 sm:h-6 sm:w-6" />
                                                        <div
                                                            v-else
                                                            class="h-5 w-5 shrink-0 animate-spin rounded-full border-2 border-white border-t-transparent"
                                                        ></div>
                                                        <span class="text-base sm:text-lg">{{
                                                            isProcessingPayment ? 'Memproses...' : 'Selesaikan'
                                                        }}</span>
                                                    </button>
                                                </div>

                                                <!-- Simpan Order (open bill) -->
                                                <button
                                                    v-if="openBillEnabled"
                                                    type="button"
                                                    @click="openSaveOrderDrawer"
                                                    :disabled="isProcessingPayment"
                                                    class="flex h-8 w-full items-center justify-center gap-1.5 rounded-lg text-sm font-semibold text-emerald-700 transition-all hover:underline disabled:opacity-50 sm:h-14 sm:rounded-xl sm:border-2 sm:border-emerald-400 sm:bg-emerald-50 sm:text-emerald-800 sm:hover:bg-emerald-100 sm:hover:no-underline"
                                                >
                                                    <Save class="h-4 w-4 shrink-0" />
                                                    Simpan Order
                                                    <kbd class="hidden rounded border border-emerald-400 px-1.5 py-0.5 text-[10px] font-semibold md:inline">F8</kbd>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Ringkas Harga di bawah numpad -->
                                        <div class="mt-3 hidden shrink-0 space-y-1 text-sm text-gray-600 sm:block">
                                            <div v-if="lineDiscountTotal > 0" class="flex justify-between text-emerald-700">
                                                <span>Diskon item:</span>
                                                <span class="tabular-nums">-{{ formatCurrency(lineDiscountTotal) }}</span>
                                            </div>
                                            <div v-if="discountAmount > 0" class="flex justify-between text-emerald-700">
                                                <span>Diskon:</span>
                                                <span class="tabular-nums">-{{ formatCurrency(discountAmount) }}</span>
                                            </div>
                                            <div v-if="store?.tax_enabled === true" class="flex justify-between">
                                                <span>{{ store.tax_name }} ({{ store.tax_rate }}%):</span>
                                                <span class="tabular-nums">{{ formatCurrency(taxAmount) }}</span>
                                            </div>
                                            <div
                                                v-if="activePreOrderId !== null && preOrderDepositApplied > 0"
                                                class="flex justify-between text-amber-700"
                                            >
                                                <span>DP pre-order:</span>
                                                <span class="tabular-nums">-{{ formatCurrency(preOrderDepositApplied) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </DialogContent>
                            </Dialog>
                        </CardContent>
                    </Card>
                </div>
            </div>

            <!-- Kembali ke awal daftar produk: muncul setelah menggulir jauh -->
            <Transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="translate-y-2 opacity-0"
                leave-active-class="transition duration-150 ease-in"
                leave-to-class="translate-y-2 opacity-0"
            >
                <button
                    v-if="showProductsBackToTop"
                    type="button"
                    class="fixed z-30 flex h-11 w-11 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-700 shadow-lg transition-colors hover:bg-slate-50 hover:text-primary"
                    :style="productsBackToTopStyle"
                    title="Kembali ke awal daftar produk"
                    aria-label="Kembali ke awal daftar produk"
                    data-testid="pos-products-top"
                    @click="scrollProductsToTop"
                >
                    <ArrowUp class="h-5 w-5" />
                </button>
            </Transition>

            <!-- ═══ Mobile: Floating Cart Popup ═══ -->
            <div
                v-if="cart.length > 0"
                class="fixed inset-x-0 bottom-24 z-40 px-3 tab:hidden"
                :style="{ paddingBottom: 'env(safe-area-inset-bottom)' }"
            >
                <button
                    type="button"
                    class="relative flex w-full items-center justify-between gap-3 rounded-2xl bg-violet-500 px-5 py-3.5 shadow-[0_-2px_24px_rgba(139,92,246,0.25)]"
                    @click="cartSheetOpen = true"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <div class="relative shrink-0">
                            <ShoppingCart class="h-6 w-6 text-white" />
                            <span
                                class="absolute -top-1.5 -right-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-white text-[10px] leading-none font-bold text-violet-600"
                            >
                                {{ cart.length }}
                            </span>
                        </div>
                        <span class="truncate text-base font-semibold text-white"> {{ cart.length }} item{{ cart.length !== 1 ? 's' : '' }} </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-lg font-bold text-white tabular-nums">
                            {{ formatCurrency(totalAmount) }}
                        </span>
                        <ChevronUp class="h-5 w-5 text-white/80" />
                    </div>
                </button>
            </div>

            <!-- ═══ Mobile: Cart Sheet Overlay ═══ -->
            <Teleport to="body">
                <div v-if="cartSheetOpen" class="fixed inset-0 z-40 bg-slate-900/25 backdrop-blur-md tab:hidden" @click="cartSheetOpen = false" />
            </Teleport>

            <!-- Pilih varian produk -->
            <Teleport to="body">
                <div
                    v-if="variantPickerOpen && variantPickerProduct"
                    class="fixed inset-0 z-[90] flex items-center justify-center bg-slate-900/50 p-4"
                    role="dialog"
                    aria-modal="true"
                    @click.self="cancelVariantPicker"
                >
                    <div class="w-full max-w-sm space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xl" @click.stop>
                        <div>
                            <h3 class="font-bold text-slate-900">{{ variantPickerProduct.name }}</h3>
                            <p class="mt-1 text-xs text-slate-500">Pilih salah satu varian.</p>
                        </div>
                        <div class="max-h-64 space-y-2 overflow-y-auto">
                            <button
                                v-for="v in variantPickerProduct.variants ?? []"
                                :key="v.id"
                                type="button"
                                class="flex w-full flex-col items-stretch gap-1 rounded-xl border border-slate-200 px-3 py-2.5 text-left text-sm transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="lineStock(variantPickerProduct, v) <= 0"
                                @click="confirmVariantPick(v)"
                            >
                                <span class="font-semibold text-slate-900">{{ v.name }}</span>
                                <span class="text-xs text-slate-600">
                                    {{ formatCurrency(lineUnitPrice(variantPickerProduct, v)) }}
                                    · {{ stockDisplay(variantPickerProduct, v).text }}
                                </span>
                            </button>
                        </div>
                        <Button variant="outline" class="w-full" type="button" @click="cancelVariantPicker"> Batal </Button>
                    </div>
                </div>
            </Teleport>

            <!-- Layar timbang (khusus toko ikan) -->
            <WeighSheet
                v-if="weighSheetProduct"
                :key="`${weighSheetProduct.id}:${weighSheetVariant?.id ?? ''}`"
                :name="weighSheetVariant ? `${weighSheetProduct.name} — ${weighSheetVariant.name}` : weighSheetProduct.name"
                :image="hasProductImage(weighSheetProduct.image_url) ? weighSheetProduct.image_url : null"
                :unit="weighSheetProduct.unit || 'kg'"
                :base-price="lineUnitPrice(weighSheetProduct, weighSheetVariant)"
                :stock="lineStock(weighSheetProduct, weighSheetVariant)"
                :ignore-stock="!!weighSheetProduct.allow_negative_stock || !!weighSheetProduct.unlimited_stock"
                :sections="modifierPickerSections(weighSheetProduct)"
                @confirm="confirmWeighSheet"
                @cancel="cancelWeighSheet"
            />

            <!-- Pilih modifier produk F&B -->
            <Teleport to="body">
                <div
                    v-if="modifierPickerOpen && modifierPickerProduct"
                    class="fixed inset-0 z-[90] flex items-center justify-center bg-slate-900/50 p-4"
                    role="dialog"
                    aria-modal="true"
                    @click.self="cancelModifierPicker"
                >
                    <div class="w-full max-w-sm space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xl" @click.stop>
                        <div>
                            <h3 class="font-bold text-slate-900">
                                {{ modifierPickerProduct.name }}{{ pendingVariantForModifier ? ` — ${pendingVariantForModifier.name}` : '' }}
                            </h3>
                            <p class="mt-1 text-xs text-slate-500">Pilih sesuai pesanan pelanggan.</p>
                        </div>
                        <div class="max-h-[55vh] space-y-4 overflow-y-auto pr-1">
                            <div v-for="section in modifierPickerSections(modifierPickerProduct)" :key="section.id" class="space-y-1.5">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-sm font-semibold text-slate-800">{{ section.name }}</p>
                                    <span
                                        class="rounded-full px-2 py-0.5 text-[10px] font-medium"
                                        :class="section.required ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600'"
                                    >
                                        {{ section.required ? 'Wajib' : 'Opsional' }} · {{ section.single ? 'pilih 1' : 'boleh banyak' }}
                                    </span>
                                </div>
                                <label
                                    v-for="opt in section.options"
                                    :key="opt.key"
                                    class="flex cursor-pointer items-center gap-2 rounded-lg border p-2 text-sm hover:bg-slate-50"
                                    :class="modifierPickerSelectedKeys.includes(opt.key) ? 'border-teal-500 bg-teal-50/60' : 'border-slate-100'"
                                >
                                    <input
                                        :type="section.single ? 'radio' : 'checkbox'"
                                        :name="`modifier-${section.id}`"
                                        class="border-gray-300"
                                        :class="section.single ? '' : 'rounded'"
                                        :checked="modifierPickerSelectedKeys.includes(opt.key)"
                                        @click="toggleModifierPickerKey(section, opt.key)"
                                    />
                                    <span class="flex-1">{{ opt.optionLabel ?? opt.label }}</span>
                                    <span v-if="opt.price > 0" class="font-medium text-emerald-700">+{{ formatCurrency(opt.price) }}</span>
                                </label>
                            </div>
                            <div class="space-y-1.5">
                                <label for="modifier-picker-note" class="text-sm font-semibold text-slate-800">Catatan</label>
                                <Input
                                    id="modifier-picker-note"
                                    v-model="modifierPickerNote"
                                    type="text"
                                    :maxlength="ITEM_NOTE_MAX"
                                    placeholder="Mis. es dipisah (opsional)"
                                    @keyup.enter="confirmModifierPicker"
                                />
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <Button variant="outline" class="flex-1" type="button" @click="cancelModifierPicker"> Batal </Button>
                            <Button class="flex-1" type="button" @click="confirmModifierPicker">
                                Tambah<template v-if="modifierPickerExtra > 0"> (+{{ formatCurrency(modifierPickerExtra) }})</template>
                            </Button>
                        </div>
                    </div>
                </div>
            </Teleport>

            <!-- Struk / ringkasan transaksi -->
            <Teleport to="body">
                <div
                    v-if="showInvoicePopup && transactionData"
                    class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-900/60 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="pos-invoice-title"
                    @click.self="closeInvoicePopup"
                >
                    <div class="pos-invoice-popup max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-[0_0_0_1px_rgb(15_23_42/0.04),0_4px_6px_-1px_rgb(15_23_42/0.08),0_32px_64px_-16px_rgb(15_23_42/0.45)]" @click.stop>
                        <div class="flex items-start justify-between gap-3 border-b border-slate-100 p-4">
                            <div class="flex items-center gap-2">
                                <CheckCircle2 class="h-6 w-6 shrink-0 text-emerald-500" aria-hidden="true" />
                                <h2 id="pos-invoice-title" class="text-lg font-black text-slate-900">Transaksi Berhasil</h2>
                            </div>
                            <Button variant="ghost" size="sm" class="shrink-0 rounded-xl" @click="closeInvoicePopup"> Tutup </Button>
                        </div>
                        <div class="px-4 pt-3 pb-2">
                            <ThermalReceiptStruk
                                :transaction="transactionData as unknown as Record<string, unknown>"
                                :store-receipt-fallback="store.receipt"
                                :tax-name-fallback="store.tax_name"
                                :pharmacy-enabled="store.pharmacy_enabled === true"
                            />
                        </div>
                        <div class="flex flex-col gap-2 p-4 pt-2">
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <Button class="flex-1 gap-2 rounded-xl" type="button" :disabled="isPrinterPrinting" @click="printInvoice">
                                    <Printer class="h-4 w-4" />
                                    {{ isPrinterPrinting ? 'Mencetak…' : 'Cetak struk' }}
                                </Button>
                                <Button class="flex-1 gap-2 rounded-xl" variant="outline" type="button" @click="sendWhatsAppInvoice">
                                    <MessageCircle class="h-4 w-4" />
                                    WhatsApp
                                </Button>
                                <Button
                                    v-if="store?.fnb_enabled"
                                    type="button"
                                    variant="secondary"
                                    class="flex-1 gap-2 rounded-xl"
                                    @click="printKitchenTicketFromResponse"
                                >
                                    <ChefHat class="h-4 w-4" />
                                    Cetak KOT
                                </Button>
                                <Button
                                    v-if="store?.cup_label_enabled"
                                    type="button"
                                    variant="secondary"
                                    class="flex-1 gap-2 rounded-xl"
                                    @click="printCupLabelsFromResponse"
                                >
                                    <Tag class="h-4 w-4" />
                                    Cetak Stiker Cup
                                </Button>
                            </div>
                            <Button variant="outline" class="w-full rounded-xl" @click="closeInvoicePopup"> Selesai </Button>
                        </div>
                    </div>
                </div>
            </Teleport>

            <!-- ═══ Open Bills Modal ═══ -->
            <Teleport to="body">
                <div
                    v-if="openBillsDrawerOpen"
                    class="fixed inset-0 z-[60] flex items-center justify-center p-4"
                    role="dialog"
                    aria-modal="true"
                    @click.self="closeOpenBillsDrawer"
                >
                    <div class="fixed inset-0 bg-slate-900/30 backdrop-blur-sm" @click="closeOpenBillsDrawer" />
                    <div
                        class="relative flex h-[calc(100vh-2rem)] max-h-[85vh] w-full max-w-lg flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xl lg:w-[36rem]"
                        @click.stop
                    >
                        <div
                            class="sticky top-0 z-10 flex items-center justify-between border-b border-slate-200 bg-white/95 px-4 py-3 backdrop-blur"
                        >
                            <div class="flex items-center gap-2">
                                <ShoppingBag class="h-5 w-5 text-emerald-600" />
                                <h3 class="font-bold text-slate-900">Pesanan Belum Bayar</h3>
                                <span
                                    class="flex h-5 min-w-5 items-center justify-center rounded-full bg-emerald-100 px-1.5 text-xs font-bold text-emerald-700"
                                >
                                    {{ openBills.length + tableUnpaid.length }}
                                </span>
                            </div>
                            <Button variant="ghost" size="icon" @click="closeOpenBillsDrawer" aria-label="Tutup">
                                <X class="h-5 w-5" />
                            </Button>
                        </div>

                        <div class="flex-1 space-y-2 overflow-y-auto p-3">
                            <div class="px-2">
                                <label for="ob-search" class="sr-only">Cari pesanan</label>
                                <Input
                                    id="ob-search"
                                    v-model="openBillsSearch"
                                    placeholder="Cari meja / nomor / pelanggan…"
                                    class="h-9 w-full text-sm"
                                    @keyup.enter="fetchOpenBills"
                                />
                            </div>

                            <!-- Pesanan meja (menu digital) yang sudah diterima tapi belum dibayar -->
                            <section v-if="scanMejaEnabled && (tableUnpaid.length || tableUnpaidLoading)" class="rounded-xl border border-orange-200 bg-orange-50/60 p-2">
                                <div class="flex items-center justify-between px-1 pb-1.5">
                                    <p class="flex items-center gap-1.5 text-xs font-bold text-orange-800"><Table2 class="h-3.5 w-3.5" /> Pesanan meja belum bayar</p>
                                    <Link href="/table-orders?status=accepted" class="text-[11px] font-semibold text-orange-700 hover:underline">Lihat semua</Link>
                                </div>
                                <div v-if="tableUnpaidLoading && !tableUnpaid.length" class="flex justify-center py-3">
                                    <Loader2 class="h-5 w-5 animate-spin text-orange-500" />
                                </div>
                                <ul v-else class="divide-y divide-orange-100" role="list">
                                    <li v-for="t in tableUnpaid" :key="t.id" class="rounded-xl bg-white px-2 py-3">
                                        <div class="flex items-start justify-between gap-2">
                                            <div class="min-w-0 flex-1">
                                                <span v-if="t.customer_name" class="block max-w-[14rem] truncate text-sm font-semibold text-emerald-700">
                                                    {{ t.customer_name }}
                                                </span>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="font-mono text-sm font-bold text-slate-900">{{ t.transaction_number }}</span>
                                                    <span
                                                        v-if="t.table_reference"
                                                        class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-800"
                                                    >
                                                        <Table2 class="h-3 w-3" />
                                                        {{ t.table_reference }}
                                                    </span>
                                                </div>
                                                <div class="mt-1 flex flex-wrap items-center gap-3 text-xs text-slate-500">
                                                    <span class="flex items-center gap-1"><Clock class="h-3 w-3" /> {{ t.elapsed_minutes }} menit lalu</span>
                                                </div>
                                            </div>
                                            <div class="ml-2 flex-shrink-0 text-right">
                                                <p class="font-bold text-slate-900 tabular-nums">{{ formatCurrency(t.total_amount) }}</p>
                                                <p class="text-[10px] text-slate-400">{{ Number(t.items_count) }} item</p>
                                            </div>
                                        </div>
                                        <div class="mt-2 flex items-center gap-2 border-t border-slate-100 pt-2">
                                            <Button size="sm" variant="outline" class="flex-1 gap-1.5" @click="openTablePay(t)">
                                                <ArrowRight class="h-3.5 w-3.5" />
                                                Lanjut Bayar
                                            </Button>
                                        </div>
                                    </li>
                                </ul>
                            </section>

                            <template v-if="!openBillEnabled"></template>
                            <template v-else-if="openBillsLoading">
                                <div class="flex items-center justify-center py-8">
                                    <Loader2 class="h-6 w-6 animate-spin text-emerald-600" />
                                </div>
                            </template>

                            <template v-else-if="openBills.length === 0 && !tableUnpaid.length">
                                <div class="flex flex-col items-center justify-center py-12 text-center text-slate-500">
                                    <ShoppingBag class="h-12 w-12 text-slate-300" />
                                    <p class="mt-3 font-medium">Belum ada pesanan terbuka</p>
                                    <p class="mt-1 text-xs">Pesanan akan muncul di sini setelah disimpan sebagai "Belum Bayar"</p>
                                </div>
                            </template>

                            <template v-else>
                                <ul class="divide-y divide-slate-100" role="list">
                                    <li
                                        v-for="bill in openBills"
                                        :key="bill.id"
                                        class="group relative rounded-xl px-2 py-3 transition-colors hover:bg-slate-50"
                                        :class="{ 'bg-emerald-50 ring-1 ring-emerald-200': openBillsSelectedId === bill.id }"
                                    >
                                        <div class="flex items-start justify-between gap-2">
                                            <div class="min-w-0 flex-1">
                                                <span
                                                    v-if="bill.customer_name"
                                                    class="block max-w-[14rem] truncate text-sm font-semibold text-emerald-700"
                                                >
                                                    {{ bill.customer_name }}
                                                </span>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="font-mono text-sm font-bold text-slate-900">
                                                        {{ bill.transaction_number }}
                                                    </span>
                                                    <template v-if="bill.table_reference">
                                                        <span
                                                            class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-800"
                                                        >
                                                            <Table2 class="h-3 w-3" />
                                                            Meja {{ bill.table_reference }}
                                                        </span>
                                                    </template>
                                                    <template v-if="bill.order_type">
                                                        <span class="text-[10px] font-medium tracking-wider text-slate-500 uppercase">
                                                            {{ bill.order_type.replace('_', ' ') }}
                                                        </span>
                                                    </template>
                                                </div>
                                                <div class="mt-1 flex flex-wrap items-center gap-3 text-xs text-slate-500">
                                                    <span class="flex items-center gap-1">
                                                        <Clock class="h-3 w-3" />
                                                        {{ bill.elapsed_minutes }} menit lalu
                                                    </span>
                                                </div>
                                            </div>
                                            <div class="ml-2 flex-shrink-0 text-right">
                                                <p class="font-bold text-slate-900 tabular-nums">
                                                    {{ formatCurrency(bill.total_amount) }}
                                                </p>
                                                <p class="text-[10px] text-slate-400">{{ bill.items_count }} item</p>
                                            </div>
                                        </div>

                                        <div class="mt-2 flex items-center gap-2 border-t border-slate-100 pt-2">
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                class="flex-1 gap-1.5"
                                                @click="loadOpenBillToCart(bill)"
                                                :disabled="openBillsLoading"
                                                title="Muat ke keranjang untuk menambah pesanan atau membayar"
                                            >
                                                <ArrowRight class="h-3.5 w-3.5" />
                                                Buka bill
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                class="text-red-600 hover:bg-red-50 hover:text-red-700"
                                                @click="cancelOpenBill(bill)"
                                                :disabled="openBillsLoading"
                                            >
                                                <Trash2 class="h-3.5 w-3.5" />
                                            </Button>
                                        </div>
                                    </li>
                                </ul>
                            </template>
                        </div>
                    </div>
                </div>
            </Teleport>

            <!-- ═══ Bayar pesanan meja (menu digital) ═══ -->
            <Teleport to="body">
                <div v-if="tablePayTarget" class="fixed inset-0 z-[70] flex items-center justify-center p-4" role="dialog" aria-modal="true">
                    <div class="fixed inset-0 bg-slate-900/40" @click="tablePayTarget = null" />
                    <div class="relative w-full max-w-sm rounded-xl border border-slate-200 bg-white p-4" @click.stop>
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <h3 class="font-bold text-slate-900">Bayar {{ tablePayTarget.table_reference || 'pesanan meja' }}</h3>
                                <p class="font-mono text-xs text-slate-500">{{ tablePayTarget.transaction_number }}</p>
                            </div>
                            <Button variant="ghost" size="icon" aria-label="Tutup" @click="tablePayTarget = null"><X class="h-5 w-5" /></Button>
                        </div>
                        <div class="mt-3 rounded-xl bg-slate-50 p-3 text-center">
                            <p class="text-xs text-slate-500">Total tagihan</p>
                            <p class="text-3xl font-black text-slate-900 tabular-nums">{{ formatCurrency(tablePayTarget.total_amount) }}</p>
                        </div>
                        <div class="mt-3 space-y-2">
                            <Label class="text-sm font-medium text-gray-700">Metode Pembayaran</Label>
                            <div class="grid grid-cols-2 gap-2">
                                <Button
                                    v-for="m in tablePayMethods"
                                    :key="m.value"
                                    :variant="tablePayMethod === m.value ? 'default' : 'outline'"
                                    size="sm"
                                    class="h-10"
                                    @click="tablePayMethod = m.value"
                                >
                                    <component :is="m.icon" class="mr-2 h-4 w-4" />
                                    {{ m.label }}
                                </Button>
                            </div>
                        </div>
                        <div v-if="tablePayMethod === 'cash'" class="mt-3 space-y-1">
                            <Label for="tp-cash" class="text-sm font-medium text-gray-700">Uang diterima</Label>
                            <Input id="tp-cash" v-model="tablePayCash" inputmode="numeric" placeholder="0" class="h-10" />
                            <p v-if="tablePayChange !== null" class="text-sm" :class="tablePayChange < 0 ? 'text-red-600' : 'text-emerald-700'">
                                {{ tablePayChange < 0 ? 'Kurang ' + formatCurrency(-tablePayChange) : 'Kembalian ' + formatCurrency(tablePayChange) }}
                            </p>
                        </div>
                        <div class="mt-4 flex gap-2">
                            <Button variant="outline" class="flex-1" @click="tablePayTarget = null">Batal</Button>
                            <Button
                                class="flex-1"
                                :disabled="tablePaySubmitting || (tablePayMethod === 'cash' && tablePayChange !== null && tablePayChange < 0)"
                                @click="submitTablePay"
                            >
                                <Loader2 v-if="tablePaySubmitting" class="mr-1 h-4 w-4 animate-spin" /> Konfirmasi lunas
                            </Button>
                        </div>
                    </div>
                </div>
            </Teleport>

            <!-- ═══ Save Order Drawer (Simpan & Cetak KOT) ═══ -->
            <Teleport to="body">
                <div
                    v-if="saveOrderDrawerOpen"
                    class="pointer-events-auto fixed inset-0 z-[60] flex items-center justify-center p-4"
                    role="dialog"
                    aria-modal="true"
                    @click.self="saveOrderDrawerOpen = false"
                >
                    <div class="fixed inset-0 bg-slate-900/30 backdrop-blur-sm" @click="saveOrderDrawerOpen = false" />
                    <div
                        class="relative flex max-h-[calc(100vh-2rem)] w-full max-w-md flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl lg:w-[28rem]"
                        @click.stop
                    >
                        <div
                            class="sticky top-0 z-10 flex items-center justify-between border-b border-slate-200 bg-white/95 px-4 py-3 backdrop-blur"
                        >
                            <div class="flex items-center gap-2">
                                <Printer class="h-5 w-5 text-emerald-600" />
                                <h3 class="font-bold text-slate-900">{{ saveOrderUpdating ? 'Perbarui Open Bill' : 'Simpan Order' }}</h3>
                            </div>
                            <Button variant="ghost" size="icon" @click="saveOrderDrawerOpen = false" aria-label="Tutup">
                                <X class="h-5 w-5" />
                            </Button>
                        </div>

                        <div class="flex-1 space-y-4 overflow-y-auto p-4">
                            <p v-if="saveOrderUpdating" class="rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-sm text-violet-800">
                                Bill <b>{{ activePreOrderNumber }}</b> akan diperbarui dengan isi keranjang ini — tidak membuat bill baru.
                            </p>
                            <!-- Ringkasan item -->
                            <div class="max-h-48 space-y-2 overflow-y-auto rounded-xl border border-slate-200 p-3">
                                <p class="text-xs font-medium text-slate-600">Ringkasan Pesanan ({{ saveOrderForm.items.length }} item)</p>
                                <ul class="space-y-1.5">
                                    <li v-for="(it, idx) in saveOrderForm.items" :key="idx" class="flex items-center justify-between gap-2 text-sm">
                                        <span class="truncate font-medium text-slate-900"
                                            >{{ it.quantity }}× {{ it.product_name }}{{ it.variant_label ? ` — ${it.variant_label}` : '' }}</span
                                        >
                                        <span class="text-slate-600 tabular-nums">{{ formatCurrency(it.unit_price * it.quantity) }}</span>
                                    </li>
                                </ul>
                                <Separator />
                                <div class="flex justify-between font-medium text-slate-900">
                                    <span>Total</span>
                                    <span>{{ formatCurrency(saveOrderForm.items.reduce((s, i) => s + i.unit_price * i.quantity, 0)) }}</span>
                                </div>
                            </div>

                            <!-- Form -->
                            <div class="space-y-3">
                                <div>
                                    <Label for="so-table" class="text-xs font-medium"
                                        >Nomor Meja <span v-if="store?.fnb_enabled" class="text-red-500">*</span></Label
                                    >
                                    <Input
                                        id="so-table"
                                        v-model="saveOrderForm.table_reference"
                                        type="text"
                                        :placeholder="store?.fnb_enabled ? 'Contoh: 4, A1, VIP-2' : 'Opsional — contoh: A1, Meja 4'"
                                        class="h-10 text-base"
                                        maxlength="64"
                                    />
                                </div>
                                <div>
                                    <Label for="so-customer" class="text-xs font-medium">Nama Pelanggan (opsional)</Label>
                                    <Input
                                        id="so-customer"
                                        v-model="saveOrderForm.customer_name"
                                        type="text"
                                        placeholder="Nama pelanggan / booking"
                                        class="h-10 text-sm"
                                        maxlength="255"
                                    />
                                </div>
                                <div v-if="orderTypeChoicesEnabled">
                                    <Label for="so-type" class="text-xs font-medium">Tipe Pesanan</Label>
                                    <select
                                        id="so-type"
                                        v-model="saveOrderForm.order_type"
                                        class="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500"
                                    >
                                        <option value="dine_in">Makan di tempat (Dine-in)</option>
                                        <option value="takeaway">Bawa pulang (Takeaway)</option>
                                        <option value="delivery">Antar (Delivery)</option>
                                    </select>
                                </div>
                                <div>
                                    <Label for="so-notes" class="text-xs font-medium">Catatan (opsional)</Label>
                                    <textarea
                                        id="so-notes"
                                        v-model="saveOrderForm.notes"
                                        rows="2"
                                        placeholder="Alergi, level pedas, permintaan khusus…"
                                        class="h-20 w-full resize-none rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500"
                                        maxlength="500"
                                    />
                                </div>
                                <Label v-if="store?.fnb_enabled" class="flex cursor-pointer items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        v-model="saveOrderForm.print_kot"
                                        class="h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500"
                                    />
                                    <span class="text-slate-700">Cetak KOT setelah pesanan disimpan</span>
                                </Label>
                            </div>
                        </div>

                        <div class="space-y-2 rounded-b-xl border-t border-slate-200 bg-slate-50/50 p-4">
                            <Button class="w-full gap-2 rounded-xl" :loading="saveOrderLoading" @click="saveOrderHold">
                                <Save class="h-4 w-4" />
                                {{ saveOrderUpdating ? 'Simpan Perubahan' : 'Simpan Order' }}
                            </Button>
                            <Button variant="secondary" class="w-full" :disabled="saveOrderLoading" @click="saveOrderDrawerOpen = false">
                                Batal
                            </Button>
                        </div>
                    </div>
                </div>
            </Teleport>
        </template>
        <!-- Pesanan siap dari Papan Dapur (hanya toko dengan Antrian Dapur) -->
        <KitchenReadyNotice />
    </AdminLayout>
</template>
