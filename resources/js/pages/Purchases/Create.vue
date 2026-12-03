<script setup lang="ts">
import { Head, useForm, Link } from '@inertiajs/vue3';
import AdminLayout from '@/layouts/AdminLayout.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    AlertCircle,
    ArrowLeft,
    CheckCircle2,
    ChevronDown,
    ClipboardList,
    Minus,
    Package,
    PackagePlus,
    Plus,
    Receipt,
    ScanLine,
    Search,
    Trash2,
    UserPlus,
} from 'lucide-vue-next';
import { computed, nextTick, ref } from 'vue';
import { modalError, toastSuccess } from '@/lib/swal';
import BarcodeScanner from '@/components/BarcodeScanner.vue';

interface SupplierOpt {
    id: number;
    name: string;
    phone: string | null;
}

interface ProductVariantOpt {
    id: number;
    name: string;
    stock_quantity: number;
}

interface ProductOpt {
    id: number;
    name: string;
    sku: string | null;
    barcode?: string | null;
    unit: string | null;
    base_unit: string;
    input_units: string[];
    /** Satuan beli produk (F3): nama → isi dalam satuan dasar. Kosong = tidak ada. */
    unit_factors?: Record<string, number> | [];
    default_input_unit?: string | null;
    stock_quantity: number;
    cost_price?: number | null;
    average_cost?: number | null;
    category?: string | null;
    product_category_id?: number | null;
    allows_decimal?: boolean;
    has_variants?: boolean;
    variants?: ProductVariantOpt[];
    inventory_type?: string;
}

// Satuan yang tersedia per satuan dasar (barang manual)
const BaseUnitOptions: Record<string, string[]> = {
    pcs: ['pcs'],
    gram: ['gram', 'kg'],
    kg: ['kg', 'gram'],
    ml: ['ml', 'liter'],
    liter: ['liter', 'ml'],
};

// Format stok: tampilkan desimal hanya jika diperlukan
function formatStock(qty: number | string): string {
    const num = Number(qty);
    if (Number.isInteger(num)) {
        return num.toString();
    }
    return num.toFixed(4).replace(/\.?0+$/, '');
}

// --- State barcode scanner ---
const barcodeActive = ref(true);
const barcodeNotFound = ref<string | null>(null);
const barcodeLookupLoading = ref(false);

// Form pendaftaran produk baru dari barcode
const newProductDialog = ref(false);
const scannedBarcode = ref('');
const newProductForm = ref({
    name: '',
    unit: 'pcs',
    inventory_type: 'raw_material' as string,
    cost_price: '' as number | '',
    price: '' as number | '',
    stock_quantity: 1,
    category: '',
});
const newProductSaving = ref(false);

function csrfTokenVal(): string {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

/** Fetch wrapper: ambil CSRF token fresh + auto-reload pada 419 (session expired di tablet). */
async function apiFetch(url: string, init?: RequestInit): Promise<Response> {
    const headers = new Headers(init?.headers);
    headers.set('X-CSRF-TOKEN', csrfTokenVal());
    headers.set('Accept', headers.get('Accept') || 'application/json');
    if (!headers.has('Content-Type') && init?.method && init.method !== 'GET') {
        headers.set('Content-Type', 'application/json');
    }
    const res = await fetch(url, { ...init, headers, credentials: 'same-origin' });
    if (res.status === 419) {
        window.location.reload();
        throw new Error('Session expired, memuat ulang...');
    }
    return res;
}

async function handleBarcodeScan(code: string) {
    if (barcodeLookupLoading.value) return;
    barcodeNotFound.value = null;
    barcodeLookupLoading.value = true;

    try {
        const res = await apiFetch(`/barcode/lookup?code=${encodeURIComponent(code)}&context=purchase`);
        const data = (await res.json()) as {
            found: boolean;
            barcode: string;
            product?: ProductOpt;
            matched_variant_id?: number;
        };

        if (!data.found) {
            // Produk tidak ditemukan — tampilkan form pendaftaran
            scannedBarcode.value = code;
            newProductForm.value = { name: '', unit: 'pcs', inventory_type: 'raw_material', cost_price: '', price: '', stock_quantity: 1, category: '' };
            newProductDialog.value = true;
            barcodeNotFound.value = `Barcode "${code}" belum terdaftar. Isi form di bawah untuk mendaftarkan produk baru.`;
            return;
        }

        const product = data.product!;
        // Cari apakah produk sudah ada di list (bisa jadi tidak ada karena track_stock=false)
        const existingInList = productList.value.find((p) => p.id === product.id);

        if (existingInList) {
            if (data.matched_variant_id) {
                lineDrafts.value.push(catalogLine(existingInList, data.matched_variant_id));
                void toastSuccess(`${product.name} ditambahkan ke daftar barang`);
            } else {
                addProductLine(existingInList);
            }
        } else {
            // Produk ada di DB tapi tidak tampil (mungkin track_stock=false)
            barcodeNotFound.value = `Produk "${product.name}" ditemukan tapi tidak melacak stok. Aktifkan pelacakan stok di halaman produk.`;
        }
    } catch {
        barcodeNotFound.value = 'Gagal menghubungi server. Periksa koneksi internet.';
    } finally {
        barcodeLookupLoading.value = false;
    }
}

async function saveNewProduct() {
    if (!newProductForm.value.name.trim()) {
        void modalError('Nama wajib', 'Isi nama produk terlebih dahulu.');
        return;
    }
    newProductSaving.value = true;
    try {
        const payload = {
            name: newProductForm.value.name.trim(),
            barcode: scannedBarcode.value,
            sku: null,
            unit: newProductForm.value.unit || 'pcs',
            base_unit: 'pcs',
            inventory_type: newProductForm.value.inventory_type,
            cost_price: Number(newProductForm.value.cost_price) || 0,
            price: Number(newProductForm.value.price) || 0,
            stock_quantity: 0,
            min_stock_level: 0,
            track_stock: true,
            allows_decimal: false,
            has_variants: false,
            is_bundle: false,
            category: newProductForm.value.category,
        };
        const res = await apiFetch('/products', {
            method: 'POST',
            body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (!res.ok) {
            const errMsg = data as { message?: string; errors?: Record<string, string[]> };
            const first = errMsg.errors ? Object.values(errMsg.errors).flat()[0] : errMsg.message;
            throw new Error(first || 'Gagal menyimpan produk');
        }
        newProductDialog.value = false;
        barcodeNotFound.value = null;
        // Tambahkan ke lineDrafts dengan id produk baru
        const newId = (data as { id?: number }).id ?? (data as { product?: { id: number } }).product?.id;
        if (newId) {
            const newProduct: ProductOpt = {
                id: newId,
                name: newProductForm.value.name.trim(),
                sku: null,
                barcode: scannedBarcode.value || null,
                unit: newProductForm.value.unit || 'pcs',
                base_unit: 'pcs',
                input_units: ['pcs'],
                stock_quantity: 0,
                cost_price: Number(newProductForm.value.cost_price) || 0,
                average_cost: Number(newProductForm.value.cost_price) || 0,
                allows_decimal: false,
                has_variants: false,
                inventory_type: newProductForm.value.inventory_type,
            };
            productList.value.push(newProduct);
            lineDrafts.value.push({
                ...catalogLine(newProduct),
                quantity: newProductForm.value.stock_quantity,
            });
        }
        void toastSuccess('Produk baru berhasil didaftarkan dan ditambahkan ke daftar barang');
    } catch (e) {
        void modalError('Gagal', e instanceof Error ? e.message : 'Tidak dapat menyimpan produk');
    } finally {
        newProductSaving.value = false;
    }
}

function closeNewProductDialog() {
    newProductDialog.value = false;
    barcodeNotFound.value = null;
}

function handleBarcodeError(msg: string) {
    barcodeNotFound.value = msg;
}

const props = defineProps<{
    suppliers: SupplierOpt[];
    products: ProductOpt[];
    chargeSuggestions: string[];
    batchTrackingEnabled: boolean;
    store: { id: number; name: string; currency: string };
    /** Isi awal dari Daftar Belanja ("Jadikan Pembelian"). */
    prefill?: {
        supplier_id: number | null;
        lines: { product_id: number; product_variant_id: number | null; quantity: number }[];
    } | null;
}>();

const supplierList = ref<SupplierOpt[]>([...props.suppliers]);
const productList = ref<ProductOpt[]>([...props.products]);

const showSupplierForm = ref(false);
const quickName = ref('');
const quickPhone = ref('');

interface NewProductDraft {
    name: string;
    sku: string;
    barcode: string;
    inventory_type: string;
    base_unit: string;
    allows_decimal: boolean;
}

interface LineDraft {
    // 'catalog' = produk yang sudah ada di database, 'manual' = barang baru yang akan didaftarkan.
    kind: 'catalog' | 'manual';
    product_id: number | '';
    product_variant_id: number | '';
    label: string;
    quantity: number;
    input_unit: string;
    unit_cost: number | '';
    /** Teks harga yang tampil di kolom (format 2.500). */
    cost_text: string;
    batch_expiry_date: string;
    batch_code: string;
    new_product: NewProductDraft;
    /** Barang baru: tampilkan kolom SKU/barcode. */
    show_codes: boolean;
}

interface ChargeDraft {
    name: string;
    amount: number | '';
    amount_text: string;
    notes: string;
}

function emptyNewProduct(): NewProductDraft {
    return { name: '', sku: '', barcode: '', inventory_type: 'raw_material', base_unit: 'pcs', allows_decimal: false };
}

/** Isi satu satuan beli dalam satuan dasar, atau null bila bukan satuan beli produk. */
function unitFactor(product: ProductOpt | undefined, unit: string): number | null {
    const factors = product?.unit_factors;
    if (!factors || Array.isArray(factors)) return null;
    const f = factors[unit];
    return f && f > 0 ? f : null;
}

function catalogLine(product: ProductOpt, variantId: number | '' = '', useDefaultUnit = true): LineDraft {
    // Satuan beli bawaan produk (mis. karton) dipakai sebagai pilihan awal; harga ikut dikali isinya.
    const defaultUnit = useDefaultUnit ? product.default_input_unit : null;
    const factor = defaultUnit ? unitFactor(product, defaultUnit) : null;
    const baseCost = cleanNumber(product.average_cost ?? product.cost_price ?? '');
    const unitCost: number | '' = factor && baseCost !== '' ? Math.round(Number(baseCost) * factor) : baseCost;
    return {
        kind: 'catalog',
        product_id: product.id,
        product_variant_id: variantId,
        label: product.name,
        quantity: 1,
        input_unit: factor && defaultUnit ? defaultUnit : product.base_unit ?? 'pcs',
        unit_cost: unitCost,
        cost_text: formatIDR(unitCost),
        batch_expiry_date: '',
        batch_code: '',
        new_product: emptyNewProduct(),
        show_codes: false,
    };
}

function manualLine(name: string): LineDraft {
    return {
        kind: 'manual',
        product_id: '',
        product_variant_id: '',
        label: name,
        quantity: 1,
        input_unit: 'pcs',
        unit_cost: '',
        cost_text: '',
        batch_expiry_date: '',
        batch_code: '',
        new_product: { ...emptyNewProduct(), name },
        show_codes: false,
    };
}

const lineDrafts = ref<LineDraft[]>([]);
const chargeDrafts = ref<ChargeDraft[]>([]);

const form = useForm({
    supplier_id: null as number | null,
    purchased_at: new Date().toISOString().slice(0, 10),
    notes: '',
    ppn_amount: 0,
    supplier_tax_invoice_no: '',
});

// ── Pembayaran: lunas sekarang atau bayar tempo (utang ke supplier) ─────
const PAY_MODES = [
    { key: 'paid', label: 'Lunas', desc: 'Dibayar penuh hari ini' },
    { key: 'credit', label: 'Tempo / utang', desc: 'Dibayar nanti' },
] as const;
const PURCHASE_PAY_METHODS = [
    { value: 'cash', label: 'Tunai' },
    { value: 'transfer', label: 'Transfer' },
    { value: 'ewallet', label: 'E-Wallet' },
] as const;
const plusDays = (days: number) => {
    const d = new Date();
    d.setDate(d.getDate() + days);
    return d.toISOString().slice(0, 10);
};
const payMode = ref<'paid' | 'credit'>('paid');
const payMethod = ref<'cash' | 'transfer' | 'ewallet'>('cash');
const dueDate = ref(plusDays(14));
const downPayment = ref<number | ''>('');
const downPaymentText = ref('');
const payError = ref('');

function onDownPaymentInput(e: Event) {
    const val = (e.target as HTMLInputElement).value;
    downPaymentText.value = val;
    downPayment.value = parseIDR(val);
}

// Info tambahan (PPN, faktur, catatan) dilipat agar halaman tidak penuh.
const showExtras = ref(false);

// Daftar Belanja → form terisi: tiap barang jadi satu baris dengan jumlah saran.
if (props.prefill) {
    for (const item of props.prefill.lines) {
        const product = props.products.find((p) => p.id === item.product_id);
        if (!product) continue;
        // Jumlah dari Daftar Belanja dalam satuan dasar, jadi baris memakai satuan dasar.
        lineDrafts.value.push({ ...catalogLine(product, item.product_variant_id ?? '', false), quantity: item.quantity });
    }
    if (props.prefill.supplier_id) {
        form.supplier_id = props.prefill.supplier_id;
    }
}

function onManualBaseUnitChange(row: LineDraft) {
    const bu = row.new_product.base_unit;
    if (bu === 'gram') {
        row.input_unit = 'kg';
    } else if (bu === 'ml') {
        row.input_unit = 'liter';
    } else {
        row.input_unit = 'pcs';
    }
}

function productById(id: number | ''): ProductOpt | undefined {
    if (id === '' || id === null) {
        return undefined;
    }
    return productList.value.find((p) => p.id === id);
}

function variantsForProduct(productId: number | ''): ProductVariantOpt[] {
    return productById(productId)?.variants ?? [];
}

/** Label tipe barang di saran pencarian (selaras InventoryType::LABELS di server). */
function inventoryTypeLabel(type: string | undefined): string {
    switch (type) {
        case 'raw_material':
            return 'Bahan mentah';
        case 'packaging':
            return 'Kemasan';
        case 'production_output':
            return 'Hasil produksi';
        default:
            return 'Produk jual';
    }
}

/** Teks konversi satuan beli, mis. "2 karton = 48 pcs". */
function purchaseUnitHint(row: LineDraft): string | null {
    if (row.kind !== 'catalog') return null;
    const product = productById(row.product_id);
    const factor = unitFactor(product, row.input_unit);
    if (!product || !factor) return null;
    const qty = Number(row.quantity) || 0;
    const fmt = (n: number) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }).format(n);
    return `${fmt(qty)} ${row.input_unit} = ${fmt(qty * factor)} ${product.base_unit}`;
}

function unitOptions(row: LineDraft): string[] {
    if (row.kind === 'manual') {
        return BaseUnitOptions[row.new_product.base_unit] ?? [row.new_product.base_unit];
    }
    return productById(row.product_id)?.input_units ?? [row.input_unit];
}

// --- Kotak cari barang ---
const search = ref('');
const searchFocused = ref(false);
const highlightIndex = ref(0);
const searchBox = ref<HTMLInputElement | null>(null);

// Pilihan yang dicatat: barang/produk (menambah stok) atau biaya (ongkir, kuli, dll.)
const SEARCH_MODES = [
    { key: 'product', label: 'Barang / Produk', desc: 'Menambah stok' },
    { key: 'charge', label: 'Biaya', desc: 'Tidak menambah stok' },
] as const;
const searchMode = ref<'product' | 'charge'>('product');

function setSearchMode(mode: 'product' | 'charge') {
    searchMode.value = mode;
    highlightIndex.value = 0;
    searchBox.value?.focus();
}

type Suggestion =
    | { type: 'product'; key: string; product: ProductOpt }
    | { type: 'charge'; key: string; name: string };

const suggestions = computed<Suggestion[]>(() => {
    const q = search.value.trim().toLowerCase();
    // Mode biaya: tanpa daftar pilihan, nama biaya diketik sendiri.
    if (searchMode.value === 'charge' || !q) return [];
    return productList.value
        .filter((p) => {
            if (props.batchTrackingEnabled && p.has_variants) return false;
            return (
                p.name.toLowerCase().includes(q) ||
                (p.sku ?? '').toLowerCase().includes(q) ||
                (p.barcode ?? '').toLowerCase().includes(q)
            );
        })
        .slice(0, 8)
        .map((p) => ({ type: 'product' as const, key: `p-${p.id}`, product: p }));
});

const showSuggestionList = computed(() => searchFocused.value && search.value.trim().length > 0);

// Apakah kata yang diketik persis sama dengan barang yang sudah ada
const exactMatch = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q || searchMode.value === 'charge') return false;
    return productList.value.some((p) => p.name.toLowerCase() === q);
});

function applySuggestion(s: Suggestion) {
    if (s.type === 'product') {
        addProductLine(s.product);
    } else {
        addChargeFromSearch(s.name);
    }
}

function addChargeFromSearch(name: string) {
    search.value = '';
    highlightIndex.value = 0;
    void addChargeLine(name);
}

function resetSearch() {
    search.value = '';
    highlightIndex.value = 0;
    searchBox.value?.focus();
}

function addProductLine(product: ProductOpt) {
    const existing = lineDrafts.value.find(
        (r) => r.kind === 'catalog' && r.product_id === product.id && !product.has_variants,
    );
    if (existing) {
        existing.quantity = Number(existing.quantity) + 1;
        void toastSuccess(`Jumlah «${product.name}» ditambah 1`);
    } else {
        lineDrafts.value.push(catalogLine(product));
    }
    resetSearch();
}

function addManualLine(name: string) {
    if (!name) return;
    lineDrafts.value.push(manualLine(name));
    resetSearch();
}

function onSearchEnter() {
    const list = suggestions.value;
    if (list.length > 0) {
        applySuggestion(list[Math.min(highlightIndex.value, list.length - 1)]);
        return;
    }
    // Tidak ada saran: langsung catat sesuai pilihan agar alur cepat tidak terputus.
    const name = search.value.trim();
    if (!name) return;
    if (searchMode.value === 'charge') {
        addChargeFromSearch(name);
    } else {
        addManualLine(name);
    }
}

function moveHighlight(delta: number) {
    const len = suggestions.value.length;
    if (len === 0) return;
    highlightIndex.value = (highlightIndex.value + delta + len) % len;
}

// --- Biaya tambahan (ongkir, kuli, dll.) ---
async function addChargeLine(name: string) {
    chargeDrafts.value.push({ name, amount: '', amount_text: '', notes: '' });
    const idx = chargeDrafts.value.length - 1;
    await nextTick();
    const target = name
        ? document.querySelector<HTMLInputElement>(`[data-charge-amount="${idx}"]`)
        : document.querySelector<HTMLInputElement>(`[data-charge-name="${idx}"]`);
    target?.focus();
}

function removeCharge(idx: number) {
    chargeDrafts.value.splice(idx, 1);
}

function onChargeAmountInput(c: ChargeDraft, e: Event) {
    const val = (e.target as HTMLInputElement).value;
    c.amount_text = val;
    c.amount = parseIDR(val);
}

// Format angka ke gaya Indonesia: 2500 → "2.500", 1500.5 → "1.500,5"
function formatIDR(n: number | ''): string {
    if (n === '' || n === null || n === undefined) return '';
    const num = Number(n);
    if (Number.isNaN(num)) return '';
    const parts = num.toFixed(2).split('.');
    const intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const decPart = parts[1].replace(/0+$/, '');
    return decPart ? `${intPart},${decPart}` : intPart;
}

function rupiah(n: number): string {
    return `Rp ${formatIDR(n) || '0'}`;
}

// Parse "2.500" atau "2.500,5" → number
function parseIDR(s: string): number | '' {
    const cleaned = s.replace(/[^\d,.]/g, '').replace(/\./g, '').replace(',', '.');
    if (cleaned === '' || cleaned === '.') return '';
    const n = Number(cleaned);
    return Number.isNaN(n) ? '' : n;
}

// Formatted PPN
const formattedPPN = ref(formatIDR(form.ppn_amount));

function onPPNInput(e: Event) {
    const val = (e.target as HTMLInputElement).value;
    formattedPPN.value = val;
    form.ppn_amount = Number(parseIDR(val)) || 0;
}

function onPPNBlur() {
    formattedPPN.value = form.ppn_amount ? formatIDR(form.ppn_amount) : '';
}

function onCostInput(row: LineDraft, e: Event) {
    const val = (e.target as HTMLInputElement).value;
    row.cost_text = val;
    row.unit_cost = parseIDR(val);
}

function onCostBlur(row: LineDraft) {
    row.cost_text = formatIDR(row.unit_cost);
}

function lineSubtotal(row: LineDraft): number {
    return (Number(row.quantity) || 0) * (Number(row.unit_cost) || 0);
}

// --- Ringkasan (subtotal barang, biaya, total) ---
const goodsSubtotal = computed(() => lineDrafts.value.reduce((sum, row) => sum + lineSubtotal(row), 0));

const chargesSubtotal = computed(() => chargeDrafts.value.reduce((sum, c) => sum + (Number(c.amount) || 0), 0));

const grandTotal = computed(() => goodsSubtotal.value + chargesSubtotal.value + (Number(form.ppn_amount) || 0));

const hasContent = computed(() => lineDrafts.value.length > 0 || chargeDrafts.value.length > 0);

const linesWithoutPrice = computed(() => lineDrafts.value.filter((r) => r.unit_cost === '' || Number(r.unit_cost) === 0).length);

const selectedSupplierName = computed(() => supplierList.value.find((s) => s.id === form.supplier_id)?.name ?? null);

// Bersihkan angka desimal: hilangkan trailing zeros, bulatkan ke integer jika habis dibagi
function cleanNumber(val: number | string | null | undefined): number | '' {
    if (val === null || val === undefined || val === '') return '';
    const n = Number(val);
    if (Number.isNaN(n)) return '';
    return n % 1 === 0 ? Math.round(n) : Math.round(n * 10000) / 10000;
}

function removeLine(idx: number) {
    lineDrafts.value.splice(idx, 1);
}

async function quickAddSupplier() {
    const name = quickName.value.trim();
    if (!name) {
        void modalError('Nama wajib', 'Isi nama supplier.');
        return;
    }
    try {
        const res = await apiFetch('/purchases/suppliers', {
            method: 'POST',
            body: JSON.stringify({ name, phone: quickPhone.value.trim() || null }),
        });
        const data = await res.json();
        if (!res.ok) {
            throw new Error((data as { message?: string }).message || 'Gagal menyimpan');
        }
        const s = data.supplier as SupplierOpt;
        supplierList.value = [...supplierList.value, s].sort((a, b) => a.name.localeCompare(b.name));
        form.supplier_id = s.id;
        quickName.value = '';
        quickPhone.value = '';
        showSupplierForm.value = false;
        void toastSuccess('Supplier ditambahkan');
    } catch (e) {
        void modalError('Gagal', e instanceof Error ? e.message : 'Tidak dapat menambah supplier');
    }
}

function buildServerLines():
    | Array<{
          product_id: number | null;
          product_variant_id?: number | null;
          new_product?: { name: string; sku?: string; barcode?: string; inventory_type?: string; base_unit?: string; unit?: string; allows_decimal?: boolean };
          quantity: number;
          input_unit: string;
          unit_cost?: number | null;
          batch_expiry_date?: string | null;
          batch_code?: string | null;
      }>
    | null {
    const out: Array<{
        product_id: number | null;
        product_variant_id?: number | null;
        new_product?: { name: string; sku?: string; barcode?: string; inventory_type?: string; base_unit?: string; unit?: string; allows_decimal?: boolean };
        quantity: number;
        input_unit: string;
        unit_cost?: number | null;
        batch_expiry_date?: string | null;
        batch_code?: string | null;
    }> = [];
    for (const row of lineDrafts.value) {
        // Barang manual: kirim new_product, product_id di-resolve server-side
        if (row.kind === 'manual') {
            if (!row.new_product.name.trim()) {
                void modalError('Nama wajib', 'Isi nama barang baru terlebih dahulu.');
                return null;
            }
            const rawQ = Number(row.quantity) || 0;
            const qty = Math.round(rawQ * 10000) / 10000;
            if (qty < 0.0001) {
                void modalError('Jumlah tidak valid', `Periksa jumlah untuk «${row.new_product.name.trim()}».`);
                return null;
            }
            if (!row.input_unit) {
                void modalError('Satuan tidak valid', `Pilih satuan untuk «${row.new_product.name.trim()}».`);
                return null;
            }
            const uc = row.unit_cost === '' || row.unit_cost === null ? null : Math.max(0, Number(row.unit_cost));
            out.push({
                product_id: null,
                new_product: {
                    name: row.new_product.name.trim(),
                    sku: row.new_product.sku.trim() || undefined,
                    barcode: row.new_product.barcode.trim() || undefined,
                    inventory_type: row.new_product.inventory_type,
                    base_unit: row.new_product.base_unit,
                    unit: row.new_product.base_unit,
                    allows_decimal: row.new_product.allows_decimal,
                },
                quantity: qty,
                input_unit: row.input_unit,
                unit_cost: uc,
                batch_expiry_date: row.batch_expiry_date?.trim() || null,
                batch_code: row.batch_code?.trim().slice(0, 120) || null,
            });
            continue;
        }

        // Mode catalog
        if (row.product_id === '' || row.product_id === null) {
            continue;
        }
        const pr = productById(row.product_id);
        if (!pr) {
            continue;
        }
        if (props.batchTrackingEnabled && pr.has_variants) {
            void modalError(
                'Tidak didukung',
                'Mode batch toko aktif: pembelian stok untuk produk ber-varian belum didukung. Nonaktifkan batch di pengaturan atau pilih produk tanpa varian.',
            );
            return null;
        }
        if (pr.has_variants && (row.product_variant_id === '' || row.product_variant_id === null)) {
            void modalError('Varian wajib', `Pilih varian untuk «${pr.name}».`);
            return null;
        }
        const rawQ = Number(row.quantity) || 0;
        const qty = Math.round(rawQ * 10000) / 10000;
        if (qty < 0.0001 || !row.input_unit) {
            void modalError('Jumlah atau satuan tidak valid', `Periksa jumlah dan satuan beli untuk «${pr.name}».`);
            return null;
        }
        const uc = row.unit_cost === '' || row.unit_cost === null ? null : Math.max(0, Number(row.unit_cost));
        const bed = row.batch_expiry_date?.trim() === '' ? null : row.batch_expiry_date.trim();
        const bc = row.batch_code?.trim() === '' ? null : row.batch_code.trim().slice(0, 120);
        const pvid =
            pr.has_variants && row.product_variant_id !== '' && row.product_variant_id != null
                ? Number(row.product_variant_id)
                : null;
        out.push({
            product_id: Number(row.product_id),
            product_variant_id: pvid,
            quantity: qty,
            input_unit: row.input_unit,
            unit_cost: uc,
            batch_expiry_date: bed,
            batch_code: bc,
        });
    }
    return out;
}

/**
 * Satuan beli besar yang dikonversi ke gram/ml. Belanja bahan seperti 0,5 kg cabai
 * atau 1,5 liter minyak tetap menghasilkan jumlah dasar bulat (500 gram, 1500 ml),
 * jadi boleh desimal hingga 3 angka walau produknya tidak diizinkan desimal.
 */
const WHOLE_BASE_DECIMAL_UNITS = new Set(['kg', 'kilogram', 'liter', 'l']);

function rowAllowsDecimal(row: LineDraft): boolean {
    if (row.kind === 'manual') return row.new_product.allows_decimal;
    return Boolean(productById(row.product_id)?.allows_decimal);
}

function lineQtyStep(row: LineDraft): string {
    if (rowAllowsDecimal(row)) return '0.0001';
    if (WHOLE_BASE_DECIMAL_UNITS.has(String(row.input_unit).toLowerCase())) return '0.001';
    return '1';
}

function lineQtyMin(row: LineDraft): number {
    if (rowAllowsDecimal(row)) return 0.0001;
    if (WHOLE_BASE_DECIMAL_UNITS.has(String(row.input_unit).toLowerCase())) return 0.001;
    return 1;
}

/** Tombol − / + di samping jumlah: naik/turun 1, tidak kurang dari minimum. */
function stepQty(row: LineDraft, delta: number) {
    const next = Math.round(((Number(row.quantity) || 0) + delta) * 10000) / 10000;
    row.quantity = Math.max(lineQtyMin(row), next);
}

function buildServerCharges(): Array<{ name: string; amount: number; notes: string | null }> | null {
    const out: Array<{ name: string; amount: number; notes: string | null }> = [];
    for (const c of chargeDrafts.value) {
        const name = c.name.trim();
        if (!name) {
            void modalError('Nama biaya wajib', 'Isi nama untuk setiap biaya tambahan.');
            return null;
        }
        const amount = Math.round((Number(c.amount) || 0) * 100) / 100;
        if (amount < 0.01) {
            void modalError('Nominal tidak valid', `Isi nominal untuk «${name}».`);
            return null;
        }
        out.push({ name, amount, notes: c.notes.trim() || null });
    }
    return out;
}

function submit() {
    const lines = buildServerLines();
    if (lines === null) {
        return;
    }
    const charges = buildServerCharges();
    if (charges === null) {
        return;
    }
    if (lines.length === 0 && charges.length === 0) {
        void modalError('Belum ada barang', 'Ketik nama barang di langkah 2, lalu pilih dari daftar yang muncul.');
        searchBox.value?.focus();
        return;
    }
    payError.value = '';
    const dp = payMode.value === 'credit' ? Math.max(0, Number(downPayment.value) || 0) : 0;
    if (payMode.value === 'credit') {
        if (!dueDate.value) {
            payError.value = 'Isi tanggal jatuh tempo pembayaran ke supplier.';
            return;
        }
        if (dp >= grandTotal.value && grandTotal.value > 0) {
            payError.value = 'Uang muka sama dengan total. Pilih "Lunas" saja.';
            return;
        }
    }
    form.transform(() => ({
        is_paid: payMode.value === 'paid',
        payment_method: payMethod.value,
        amount_paid: payMode.value === 'paid' ? undefined : dp,
        due_date: payMode.value === 'credit' ? dueDate.value : null,
        supplier_id: form.supplier_id,
        purchased_at: form.purchased_at,
        notes: form.notes,
        ppn_amount: Number(form.ppn_amount) || 0,
        supplier_tax_invoice_no: form.supplier_tax_invoice_no?.trim() || null,
        lines,
        charges,
    }));
    form.post('/purchases', {
        preserveScroll: true,
    });
}

const serverErrors = computed(() => {
    const errs = form.errors as Record<string, string>;
    return Object.entries(errs)
        .filter(([k]) => k === 'lines' || k.startsWith('lines.') || k.startsWith('charges') || ['due_date', 'amount_paid', 'payment_method', 'is_paid', 'store'].includes(k))
        .map(([, v]) => v);
});
</script>

<template>
    <Head title="Catat pembelian" />

    <AdminLayout title="Catat pembelian" hide-bottom-nav>
        <div class="mx-auto pb-28 lg:pb-8" style="max-width: 80rem">
            <!-- Judul -->
            <div class="mb-5 flex items-start gap-3">
                <Button variant="outline" size="sm" as-child class="mt-0.5 h-9 w-9 shrink-0 rounded-xl p-0">
                    <Link href="/purchases" aria-label="Kembali ke daftar pembelian">
                        <ArrowLeft class="h-4 w-4" />
                    </Link>
                </Button>
                <div class="min-w-0">
                    <h1 class="text-xl font-black text-slate-900 sm:text-2xl">Catat pembelian</h1>
                    <p class="text-sm text-slate-500">
                        Catat barang yang Anda beli dari supplier. Setelah disimpan, <b class="text-slate-700">stok bertambah otomatis</b>.
                    </p>
                </div>
            </div>

            <form class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_360px]" @submit.prevent="submit">
                <!-- Kolom kiri: langkah 1 & 2 -->
                <div class="min-w-0 space-y-5">
                    <!-- LANGKAH 1 -->
                    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-black text-white">1</span>
                            <div>
                                <h2 class="text-base font-bold leading-tight text-slate-900">Beli dari siapa, kapan?</h2>
                                <p class="text-xs text-slate-500">Supplier boleh dikosongkan bila beli di pasar/warung.</p>
                            </div>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="space-y-1.5">
                                <Label for="supplier_id">Supplier / toko</Label>
                                <select
                                    id="supplier_id"
                                    v-model="form.supplier_id"
                                    class="flex h-11 w-full rounded-xl border border-input bg-background px-3 text-sm"
                                >
                                    <option :value="null">Tanpa supplier</option>
                                    <option v-for="s in supplierList" :key="s.id" :value="s.id">
                                        {{ s.name }}{{ s.phone ? ` · ${s.phone}` : '' }}
                                    </option>
                                </select>
                                <button
                                    v-if="!showSupplierForm"
                                    type="button"
                                    class="inline-flex items-center gap-1 text-xs font-semibold text-primary hover:underline"
                                    @click="showSupplierForm = true"
                                >
                                    <UserPlus class="h-3.5 w-3.5" />
                                    Supplier belum ada? Tambah baru
                                </button>
                            </div>
                            <div class="space-y-1.5">
                                <Label for="purchased_at">Tanggal belanja</Label>
                                <Input id="purchased_at" v-model="form.purchased_at" type="date" class="h-11 rounded-xl" />
                            </div>
                        </div>

                        <div v-if="showSupplierForm" class="mt-3 space-y-2 rounded-xl border border-primary/30 bg-primary/5 p-3">
                            <p class="text-xs font-bold text-primary">Supplier baru</p>
                            <div class="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                <Input v-model="quickName" placeholder="Nama, mis. Toko Sumber Rejeki" class="h-10 bg-white" @keydown.enter.prevent="quickAddSupplier" />
                                <Input v-model="quickPhone" placeholder="No. HP (opsional)" inputmode="tel" class="h-10 bg-white" @keydown.enter.prevent="quickAddSupplier" />
                                <div class="flex gap-2">
                                    <Button type="button" class="h-10 flex-1 rounded-lg" @click="quickAddSupplier">Simpan</Button>
                                    <Button type="button" variant="ghost" class="h-10 rounded-lg" @click="showSupplierForm = false">Batal</Button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- LANGKAH 2 -->
                    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-black text-white">2</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-base font-bold leading-tight text-slate-900">Barang apa saja yang dibeli?</h2>
                                <p class="text-xs text-slate-500">Pilih dulu mau catat barang atau biaya, lalu ketik namanya. Harga terakhir terisi otomatis.</p>
                            </div>
                            <span v-if="lineDrafts.length" class="shrink-0 rounded-full bg-primary/10 px-2.5 py-1 text-xs font-bold text-primary">
                                {{ lineDrafts.length }} barang
                            </span>
                        </div>

                        <div
                            v-if="batchTrackingEnabled"
                            class="mb-3 rounded-lg border border-violet-100 bg-violet-50 p-3 text-xs text-violet-800"
                        >
                            Mode batch aktif: setiap barang dicatat sebagai <strong>batch baru</strong>. Isi tanggal kedaluwarsa (ED) bila ada.
                            Produk ber-varian tidak bisa dipilih saat mode ini.
                        </div>

                        <!-- Pilihan: barang/produk atau biaya -->
                        <div class="mb-2 grid grid-cols-2 gap-2" role="radiogroup" aria-label="Yang mau dicatat">
                            <button
                                v-for="m in SEARCH_MODES"
                                :key="m.key"
                                type="button"
                                role="radio"
                                :aria-checked="searchMode === m.key"
                                class="flex items-center gap-2 rounded-xl border-2 px-3 py-2 text-left transition"
                                :class="searchMode === m.key ? 'border-primary bg-primary/10' : 'border-slate-200 hover:border-slate-300'"
                                @click="setSearchMode(m.key)"
                            >
                                <component
                                    :is="m.key === 'product' ? Package : Receipt"
                                    class="h-5 w-5 shrink-0"
                                    :class="searchMode === m.key ? (m.key === 'product' ? 'text-primary' : 'text-amber-600') : 'text-slate-400'"
                                />
                                <span class="min-w-0">
                                    <span class="block text-sm font-bold" :class="searchMode === m.key ? 'text-primary' : 'text-slate-800'">{{ m.label }}</span>
                                    <span class="block text-xs text-slate-500">{{ m.desc }}</span>
                                </span>
                            </button>
                        </div>

                        <!-- Kotak cari barang / biaya -->
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-slate-400" />
                            <input
                                ref="searchBox"
                                v-model="search"
                                type="text"
                                role="combobox"
                                aria-controls="purchase-omnibox-list"
                                aria-autocomplete="list"
                                :aria-label="searchMode === 'charge' ? 'Nama biaya' : 'Cari barang'"
                                :aria-expanded="showSuggestionList"
                                autocomplete="off"
                                :placeholder="searchMode === 'charge' ? 'Ketik nama biaya, lalu Enter' : 'Cari barang… mis. Gula, Kopi, Cup 16oz'"
                                class="flex h-12 w-full rounded-xl border-2 border-primary/30 bg-white pl-11 pr-3 text-base outline-none transition focus:border-primary"
                                @focus="searchFocused = true"
                                @blur="searchFocused = false"
                                @input="highlightIndex = 0"
                                @keydown.down.prevent="moveHighlight(1)"
                                @keydown.up.prevent="moveHighlight(-1)"
                                @keydown.enter.prevent="onSearchEnter"
                                @keydown.esc="search = ''"
                            />

                            <ul
                                v-if="showSuggestionList"
                                id="purchase-omnibox-list"
                                role="listbox"
                                class="absolute z-20 mt-1 max-h-80 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-lg"
                            >
                                <li
                                    v-for="(s, i) in suggestions"
                                    :key="s.key"
                                    role="option"
                                    :aria-selected="i === highlightIndex"
                                    class="cursor-pointer px-3 py-2.5 text-sm"
                                    :class="i === highlightIndex ? 'bg-primary/10' : 'hover:bg-slate-50'"
                                    @mouseenter="highlightIndex = i"
                                    @mousedown.prevent="applySuggestion(s)"
                                >
                                    <template v-if="s.type === 'product'">
                                        <div class="flex items-center gap-2">
                                            <Package class="h-4 w-4 shrink-0 text-primary" />
                                            <span class="font-medium text-slate-900">{{ s.product.name }}</span>
                                            <span class="ml-auto shrink-0 text-xs text-slate-500">
                                                sisa {{ formatStock(s.product.stock_quantity) }} {{ s.product.unit || 'pcs' }}
                                            </span>
                                        </div>
                                        <div class="pl-6 text-xs text-slate-500">
                                            Barang · {{ inventoryTypeLabel(s.product.inventory_type) }}<span v-if="s.product.sku"> · {{ s.product.sku }}</span>
                                        </div>
                                    </template>
                                    <template v-else>
                                        <div class="flex items-center gap-2">
                                            <Receipt class="h-4 w-4 shrink-0 text-amber-600" />
                                            <span class="font-medium text-slate-900">{{ s.name }}</span>
                                        </div>
                                        <div class="pl-6 text-xs text-slate-500">Biaya · masuk laporan pengeluaran, tidak menambah stok</div>
                                    </template>
                                </li>

                                <li v-if="suggestions.length === 0 && searchMode === 'product'" class="px-3 py-2 text-xs text-slate-500">
                                    «{{ search.trim() }}» belum ada di daftar produk.
                                </li>
                                <li v-if="search.trim() && !exactMatch" :class="suggestions.length ? 'mt-1 border-t border-slate-100 pt-1' : ''">
                                    <button
                                        v-if="searchMode === 'product'"
                                        type="button"
                                        class="flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm hover:bg-slate-50"
                                        @mousedown.prevent="addManualLine(search.trim())"
                                    >
                                        <PackagePlus class="h-4 w-4 shrink-0 text-primary" />
                                        <span>
                                            Tambah «<strong>{{ search.trim() }}</strong>» sebagai barang baru
                                        </span>
                                    </button>
                                    <button
                                        v-else
                                        type="button"
                                        class="flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm hover:bg-slate-50"
                                        @mousedown.prevent="addChargeFromSearch(search.trim())"
                                    >
                                        <Receipt class="h-4 w-4 shrink-0 text-amber-600" />
                                        <span>
                                            Tambah biaya «<strong>{{ search.trim() }}</strong>»
                                        </span>
                                    </button>
                                </li>
                            </ul>
                        </div>

                        <!-- Scan barcode (ringkas) -->
                        <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                            <ScanLine class="h-4 w-4 text-slate-400" />
                            <span>Atau scan barcode:</span>
                            <BarcodeScanner
                                mode="both"
                                :active="barcodeActive && !newProductDialog"
                                @scanned="handleBarcodeScan"
                                @error="handleBarcodeError"
                            />
                            <span v-if="barcodeLookupLoading" class="animate-pulse text-slate-400">Mencari produk…</span>
                        </div>
                        <div
                            v-if="barcodeNotFound"
                            class="mt-2 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                            role="alert"
                        >
                            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
                            <span>{{ barcodeNotFound }}</span>
                        </div>

                        <!-- Form produk baru dari barcode -->
                        <div
                            v-if="newProductDialog"
                            class="mt-3 space-y-4 rounded-xl border border-primary/30 bg-white p-4 shadow-sm"
                            role="region"
                            aria-label="Form pendaftaran produk baru"
                        >
                            <div class="flex items-center gap-2">
                                <PackagePlus class="h-5 w-5 text-primary" />
                                <h3 class="font-bold text-slate-900">Daftarkan produk baru</h3>
                                <code class="ml-auto rounded bg-slate-100 px-2 py-0.5 font-mono text-xs">{{ scannedBarcode }}</code>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="space-y-1 sm:col-span-2">
                                    <Label class="text-xs">Nama produk <span class="text-red-500">*</span></Label>
                                    <Input v-model="newProductForm.name" placeholder="Contoh: Minyak Goreng 1L" class="h-10" />
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Jenis barang</Label>
                                    <select v-model="newProductForm.inventory_type" class="flex h-10 w-full rounded-md border border-input bg-background px-2 text-sm">
                                        <option value="raw_material">Bahan mentah</option>
                                        <option value="packaging">Kemasan</option>
                                    </select>
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Satuan</Label>
                                    <Input v-model="newProductForm.unit" placeholder="pcs / kg / ltr" class="h-10" />
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Harga beli / satuan</Label>
                                    <Input v-model.number="newProductForm.cost_price" type="number" min="0" step="1" placeholder="0" class="h-10" />
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Jumlah dibeli</Label>
                                    <Input v-model.number="newProductForm.stock_quantity" type="number" min="1" step="1" class="h-10" />
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Harga jual (opsional)</Label>
                                    <Input v-model.number="newProductForm.price" type="number" min="0" step="1" placeholder="0" class="h-10" />
                                </div>
                                <div class="space-y-1">
                                    <Label class="text-xs">Kategori (opsional)</Label>
                                    <Input v-model="newProductForm.category" placeholder="Makanan, Minuman…" class="h-10" />
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <Button type="button" class="flex-1 rounded-xl" :disabled="newProductSaving" @click="saveNewProduct">
                                    {{ newProductSaving ? 'Menyimpan…' : 'Simpan & tambahkan' }}
                                </Button>
                                <Button type="button" variant="outline" class="rounded-xl" @click="closeNewProductDialog">Batal</Button>
                            </div>
                        </div>

                        <!-- Daftar barang (kartu) -->
                        <div v-if="lineDrafts.length > 0" class="mt-4 space-y-3">
                            <div
                                v-for="(row, idx) in lineDrafts"
                                :key="idx"
                                class="rounded-xl border p-3"
                                :class="row.kind === 'manual' ? 'border-amber-200 bg-amber-50/30' : 'border-slate-200'"
                            >
                                <!-- Nama + hapus -->
                                <div class="flex items-start gap-2">
                                    <component
                                        :is="row.kind === 'manual' ? PackagePlus : Package"
                                        class="mt-0.5 h-5 w-5 shrink-0"
                                        :class="row.kind === 'manual' ? 'text-amber-600' : 'text-primary'"
                                    />
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words font-semibold text-slate-900">{{ row.label }}</p>
                                        <p v-if="row.kind === 'catalog'" class="text-xs text-slate-500">
                                            Stok sekarang {{ formatStock(productById(row.product_id)?.stock_quantity ?? 0) }}
                                            {{ productById(row.product_id)?.unit || 'pcs' }}
                                        </p>
                                        <p v-else class="text-xs font-medium text-amber-700">Barang baru — otomatis masuk ke daftar produk</p>
                                    </div>
                                    <button
                                        type="button"
                                        class="-mr-1 -mt-1 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-red-50 hover:text-red-600"
                                        :aria-label="`Hapus ${row.label}`"
                                        @click="removeLine(idx)"
                                    >
                                        <Trash2 class="h-4 w-4" />
                                    </button>
                                </div>

                                <!-- Varian -->
                                <div v-if="row.kind === 'catalog' && productById(row.product_id)?.has_variants" class="mt-3 space-y-1">
                                    <Label class="text-xs text-slate-600">Varian</Label>
                                    <select
                                        v-model="row.product_variant_id"
                                        class="flex h-10 w-full rounded-lg border bg-background px-2 text-sm"
                                        :class="row.product_variant_id === '' ? 'border-amber-300' : 'border-input'"
                                        aria-label="Varian produk"
                                    >
                                        <option disabled value="">Pilih varian…</option>
                                        <option v-for="v in variantsForProduct(row.product_id)" :key="v.id" :value="v.id">
                                            {{ v.name }} (stok {{ formatStock(v.stock_quantity) }})
                                        </option>
                                    </select>
                                </div>

                                <!-- Barang baru: jenis & satuan dasar -->
                                <div v-if="row.kind === 'manual'" class="mt-3 grid grid-cols-2 gap-2">
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Jenis barang</Label>
                                        <select
                                            v-model="row.new_product.inventory_type"
                                            class="flex h-10 w-full rounded-lg border border-input bg-background px-2 text-sm"
                                            aria-label="Jenis barang baru"
                                        >
                                            <option value="raw_material">Bahan mentah</option>
                                            <option value="packaging">Kemasan</option>
                                        </select>
                                    </div>
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Stok dihitung per</Label>
                                        <select
                                            v-model="row.new_product.base_unit"
                                            class="flex h-10 w-full rounded-lg border border-input bg-background px-2 text-sm"
                                            aria-label="Satuan dasar barang baru"
                                            @change="onManualBaseUnitChange(row)"
                                        >
                                            <option value="pcs">Pcs (buah)</option>
                                            <option value="gram">Gram (berat)</option>
                                            <option value="ml">Mililiter (cairan)</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Jumlah, satuan, harga -->
                                <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-[auto_minmax(0,0.8fr)_minmax(0,1.2fr)]">
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Jumlah</Label>
                                        <div class="flex h-10 items-stretch overflow-hidden rounded-lg border border-input bg-background">
                                            <button
                                                type="button"
                                                class="flex w-9 shrink-0 items-center justify-center text-slate-500 hover:bg-slate-50"
                                                aria-label="Kurangi jumlah"
                                                @click="stepQty(row, -1)"
                                            >
                                                <Minus class="h-4 w-4" />
                                            </button>
                                            <input
                                                v-model.number="row.quantity"
                                                type="number"
                                                inputmode="decimal"
                                                :min="lineQtyMin(row)"
                                                :step="lineQtyStep(row)"
                                                class="w-full min-w-0 border-x border-input bg-transparent text-center text-sm font-semibold outline-none sm:w-16"
                                                aria-label="Jumlah"
                                            />
                                            <button
                                                type="button"
                                                class="flex w-9 shrink-0 items-center justify-center text-slate-500 hover:bg-slate-50"
                                                aria-label="Tambah jumlah"
                                                @click="stepQty(row, 1)"
                                            >
                                                <Plus class="h-4 w-4" />
                                            </button>
                                        </div>
                                    </div>
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Satuan</Label>
                                        <select
                                            v-model="row.input_unit"
                                            class="flex h-10 w-full rounded-lg border border-input bg-background px-2 text-sm"
                                            aria-label="Satuan beli"
                                        >
                                            <option v-for="u in unitOptions(row)" :key="u" :value="u">{{ u }}</option>
                                        </select>
                                    </div>
                                    <div class="col-span-2 space-y-1 sm:col-span-1">
                                        <Label class="text-xs text-slate-600">Harga beli per {{ row.input_unit }}</Label>
                                        <div class="relative">
                                            <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400">Rp</span>
                                            <input
                                                type="text"
                                                inputmode="numeric"
                                                class="flex h-10 w-full rounded-lg border bg-background py-1 pl-10 pr-3 text-right font-mono text-sm"
                                                :class="row.cost_text === '' ? 'border-amber-300' : 'border-input'"
                                                :value="row.cost_text"
                                                placeholder="0"
                                                :aria-label="`Harga beli per ${row.input_unit}`"
                                                @input="onCostInput(row, $event)"
                                                @blur="onCostBlur(row)"
                                            />
                                        </div>
                                    </div>
                                </div>

                                <!-- Batch -->
                                <div v-if="batchTrackingEnabled" class="mt-2 grid grid-cols-2 gap-2">
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Kedaluwarsa (ED)</Label>
                                        <Input v-model="row.batch_expiry_date" type="date" class="h-10" />
                                    </div>
                                    <div class="space-y-1">
                                        <Label class="text-xs text-slate-600">Kode batch</Label>
                                        <Input v-model="row.batch_code" type="text" class="h-10" placeholder="Opsional" />
                                    </div>
                                </div>

                                <!-- Barang baru: SKU/barcode (dilipat) -->
                                <div v-if="row.kind === 'manual'" class="mt-2">
                                    <button
                                        v-if="!row.show_codes"
                                        type="button"
                                        class="text-xs font-semibold text-slate-500 hover:text-primary hover:underline"
                                        @click="row.show_codes = true"
                                    >
                                        + Isi SKU / barcode (opsional)
                                    </button>
                                    <div v-else class="grid grid-cols-2 gap-2">
                                        <Input v-model="row.new_product.sku" placeholder="SKU" class="h-9 text-xs" />
                                        <Input v-model="row.new_product.barcode" placeholder="Barcode" class="h-9 text-xs" />
                                    </div>
                                </div>

                                <!-- Konversi + subtotal baris -->
                                <div class="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-dashed border-slate-200 pt-2 text-xs">
                                    <span v-if="purchaseUnitHint(row)" class="text-primary">{{ purchaseUnitHint(row) }}</span>
                                    <span v-else-if="row.cost_text === ''" class="text-amber-700">Harga belum diisi</span>
                                    <span v-else />
                                    <span class="text-slate-500">
                                        Subtotal <b class="font-mono text-sm tabular-nums text-slate-900">{{ rupiah(lineSubtotal(row)) }}</b>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Kosong -->
                        <div
                            v-else-if="!newProductDialog && chargeDrafts.length === 0"
                            class="mt-4 rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-4 py-6 text-center"
                        >
                            <Package class="mx-auto h-8 w-8 text-slate-300" />
                            <p class="mt-2 text-sm font-semibold text-slate-700">Belum ada barang</p>
                            <p class="mt-1 text-xs text-slate-500">
                                Ketik nama barang di kotak pencarian di atas. Barang yang belum pernah dibeli bisa langsung ditambahkan sebagai barang baru.
                            </p>
                            <Link
                                href="/shopping-list"
                                class="mt-3 inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                <ClipboardList class="h-4 w-4" />
                                Ambil dari Daftar Belanja
                            </Link>
                        </div>

                        <!-- Biaya tambahan -->
                        <div v-if="chargeDrafts.length > 0" class="mt-5 border-t border-slate-100 pt-4">
                            <p class="text-sm font-semibold text-slate-800">Biaya tambahan</p>
                            <p class="text-xs text-slate-500">Masuk laporan pengeluaran, tidak menambah stok.</p>

                            <div class="mt-3 space-y-2">
                                <div
                                    v-for="(c, ci) in chargeDrafts"
                                    :key="`charge-${ci}`"
                                    class="grid grid-cols-[minmax(0,1fr)_auto] gap-2 rounded-xl border border-amber-200 bg-amber-50/30 p-2 sm:grid-cols-[minmax(0,1fr)_160px_minmax(0,1fr)_auto]"
                                >
                                    <div class="relative">
                                        <Receipt class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-amber-600" />
                                        <Input v-model="c.name" :data-charge-name="ci" class="h-10 bg-white pl-8" placeholder="Nama biaya" aria-label="Nama biaya" />
                                    </div>
                                    <button
                                        type="button"
                                        class="flex h-10 w-10 items-center justify-center rounded-lg text-slate-400 hover:bg-red-50 hover:text-red-600 sm:order-last"
                                        aria-label="Hapus biaya"
                                        @click="removeCharge(ci)"
                                    >
                                        <Trash2 class="h-4 w-4" />
                                    </button>
                                    <div class="relative col-span-2 sm:col-span-1">
                                        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400">Rp</span>
                                        <input
                                            type="text"
                                            inputmode="numeric"
                                            :data-charge-amount="ci"
                                            class="flex h-10 w-full rounded-md border bg-white py-1 pl-10 pr-3 text-right font-mono text-sm"
                                            :class="c.amount_text === '' ? 'border-amber-300' : 'border-input'"
                                            :value="c.amount_text"
                                            placeholder="0"
                                            aria-label="Nominal biaya"
                                            @input="onChargeAmountInput(c, $event)"
                                            @blur="c.amount_text = formatIDR(c.amount)"
                                        />
                                    </div>
                                    <Input v-model="c.notes" class="col-span-2 h-10 bg-white sm:col-span-1" placeholder="Keterangan (opsional)" aria-label="Keterangan biaya" />
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Kolom kanan: langkah 3 + ringkasan -->
                <aside class="space-y-5 xl:sticky xl:top-24">
                    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-black text-white">3</span>
                            <div>
                                <h2 class="text-base font-bold leading-tight text-slate-900">Bagaimana bayarnya?</h2>
                                <p class="text-xs text-slate-500">Pilih "Tempo" bila belum dibayar ke supplier.</p>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Cara bayar">
                            <button
                                v-for="m in PAY_MODES"
                                :key="m.key"
                                type="button"
                                role="radio"
                                :aria-checked="payMode === m.key"
                                class="rounded-xl border-2 px-3 py-2 text-left transition"
                                :class="payMode === m.key ? 'border-primary bg-primary/10' : 'border-slate-200 hover:border-slate-300'"
                                @click="payMode = m.key"
                            >
                                <span class="flex items-center gap-1 text-sm font-bold" :class="payMode === m.key ? 'text-primary' : 'text-slate-800'">
                                    <CheckCircle2 v-if="payMode === m.key" class="h-4 w-4" />
                                    {{ m.label }}
                                </span>
                                <span class="block text-xs text-slate-500">{{ m.desc }}</span>
                            </button>
                        </div>

                        <div v-if="payMode === 'credit'" class="mt-3 space-y-3">
                            <div class="space-y-1.5">
                                <Label for="due_date">Bayar paling lambat</Label>
                                <Input id="due_date" v-model="dueDate" type="date" :min="form.purchased_at" class="h-10" />
                                <div class="flex gap-1.5">
                                    <button
                                        v-for="d in [7, 14, 30]"
                                        :key="d"
                                        type="button"
                                        class="rounded-lg border px-2 py-0.5 text-xs font-semibold"
                                        :class="dueDate === plusDays(d) ? 'border-primary bg-primary/10 text-primary' : 'border-slate-200 text-slate-600 hover:bg-slate-50'"
                                        @click="dueDate = plusDays(d)"
                                    >
                                        {{ d }} hari
                                    </button>
                                </div>
                            </div>
                            <div class="space-y-1.5">
                                <Label for="down_payment">Uang muka / DP <span class="font-normal text-slate-400">(opsional)</span></Label>
                                <div class="relative">
                                    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400">Rp</span>
                                    <input
                                        id="down_payment"
                                        type="text"
                                        inputmode="numeric"
                                        class="flex h-10 w-full rounded-md border border-input bg-background py-1 pl-10 pr-3 text-right font-mono text-sm"
                                        :value="downPaymentText"
                                        placeholder="0"
                                        @input="onDownPaymentInput"
                                        @blur="downPaymentText = formatIDR(downPayment)"
                                    />
                                </div>
                            </div>
                        </div>

                        <div v-if="payMode === 'paid' || (Number(downPayment) || 0) > 0" class="mt-3 space-y-1.5">
                            <span class="text-xs font-semibold text-slate-600">{{ payMode === 'paid' ? 'Dibayar pakai' : 'DP dibayar pakai' }}</span>
                            <div class="grid grid-cols-3 gap-2" role="radiogroup" aria-label="Metode bayar">
                                <button
                                    v-for="m in PURCHASE_PAY_METHODS"
                                    :key="m.value"
                                    type="button"
                                    role="radio"
                                    :aria-checked="payMethod === m.value"
                                    class="rounded-xl border px-2 py-1.5 text-sm font-semibold transition"
                                    :class="payMethod === m.value ? 'border-primary bg-primary/10 text-primary' : 'border-slate-200 text-slate-600 hover:border-slate-300'"
                                    @click="payMethod = m.value"
                                >
                                    {{ m.label }}
                                </button>
                            </div>
                        </div>

                        <p v-if="payMode === 'credit'" class="mt-3 text-xs text-slate-500">
                            Sisa utang muncul di laporan Utang usaha. Cicilan dicatat lewat tombol "Catat Pembayaran" di detail pembelian.
                        </p>

                        <!-- Info tambahan (dilipat) -->
                        <div class="mt-4 border-t border-slate-100 pt-3">
                            <button
                                type="button"
                                class="flex w-full items-center justify-between text-left text-sm font-semibold text-slate-700"
                                :aria-expanded="showExtras"
                                @click="showExtras = !showExtras"
                            >
                                <span>
                                    Info tambahan
                                    <span class="font-normal text-slate-400">— catatan, no. nota, PPN</span>
                                </span>
                                <ChevronDown class="h-4 w-4 text-slate-400 transition" :class="showExtras ? 'rotate-180' : ''" />
                            </button>
                            <div v-if="showExtras" class="mt-3 space-y-3">
                                <div class="space-y-1.5">
                                    <Label for="notes" class="text-xs">Catatan</Label>
                                    <textarea
                                        id="notes"
                                        v-model="form.notes"
                                        rows="2"
                                        class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                        placeholder="Mis. titip barang via kurir"
                                    />
                                </div>
                                <div class="space-y-1.5">
                                    <Label for="supplier_tax_invoice_no" class="text-xs">No. nota / faktur supplier</Label>
                                    <Input
                                        id="supplier_tax_invoice_no"
                                        v-model="form.supplier_tax_invoice_no"
                                        maxlength="120"
                                        class="h-10"
                                        placeholder="Opsional"
                                    />
                                </div>
                                <div class="space-y-1.5">
                                    <Label for="ppn_amount" class="text-xs">PPN di nota</Label>
                                    <div class="relative">
                                        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400">Rp</span>
                                        <input
                                            id="ppn_amount"
                                            type="text"
                                            inputmode="numeric"
                                            class="flex h-10 w-full rounded-md border border-input bg-background py-2 pl-10 pr-3 text-right font-mono text-sm"
                                            :value="formattedPPN"
                                            placeholder="0"
                                            @input="onPPNInput"
                                            @blur="onPPNBlur"
                                        />
                                    </div>
                                    <p class="text-xs text-slate-500">Isi hanya bila nota supplier mencantumkan PPN. Harga beli tiap barang wajib diisi.</p>
                                    <p v-if="form.errors.ppn_amount" class="text-sm text-red-600">{{ form.errors.ppn_amount }}</p>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Ringkasan -->
                    <section class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm shadow-sm sm:p-5">
                        <p class="mb-2 font-bold text-slate-900">Ringkasan</p>
                        <div class="space-y-1.5">
                            <div class="flex justify-between gap-3 text-slate-600">
                                <span>Supplier</span>
                                <span class="truncate text-right font-medium text-slate-800">{{ selectedSupplierName ?? 'Tanpa supplier' }}</span>
                            </div>
                            <div class="flex justify-between text-slate-600">
                                <span>Barang ({{ lineDrafts.length }})</span>
                                <span class="font-mono tabular-nums">{{ rupiah(goodsSubtotal) }}</span>
                            </div>
                            <div v-if="chargesSubtotal > 0" class="flex justify-between text-slate-600">
                                <span>Biaya tambahan</span>
                                <span class="font-mono tabular-nums">{{ rupiah(chargesSubtotal) }}</span>
                            </div>
                            <div v-if="Number(form.ppn_amount) > 0" class="flex justify-between text-slate-600">
                                <span>PPN</span>
                                <span class="font-mono tabular-nums">{{ rupiah(Number(form.ppn_amount)) }}</span>
                            </div>
                            <div class="flex justify-between border-t border-slate-200 pt-2 text-base font-black text-slate-900">
                                <span>Total</span>
                                <span class="font-mono tabular-nums">{{ rupiah(grandTotal) }}</span>
                            </div>
                            <template v-if="payMode === 'credit'">
                                <div class="flex justify-between text-slate-600">
                                    <span>Dibayar sekarang</span>
                                    <span class="font-mono tabular-nums">{{ rupiah(Math.min(Number(downPayment) || 0, grandTotal)) }}</span>
                                </div>
                                <div class="flex justify-between font-bold text-amber-700">
                                    <span>Sisa utang</span>
                                    <span class="font-mono tabular-nums">{{ rupiah(Math.max(0, grandTotal - (Number(downPayment) || 0))) }}</span>
                                </div>
                            </template>
                        </div>

                        <p v-if="linesWithoutPrice > 0" class="mt-3 flex items-start gap-1.5 text-xs text-amber-700">
                            <AlertCircle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            {{ linesWithoutPrice }} barang belum ada harganya. Tetap bisa disimpan, tapi laporan modal jadi kurang tepat.
                        </p>

                        <div v-if="payError || serverErrors.length" class="mt-3 space-y-1" role="alert">
                            <p v-if="payError" class="text-sm text-red-600">{{ payError }}</p>
                            <p v-for="(err, i) in serverErrors" :key="i" class="text-sm text-red-600">{{ err }}</p>
                        </div>

                        <Button type="submit" class="mt-4 hidden h-11 w-full rounded-xl text-base lg:flex" :disabled="form.processing || !hasContent">
                            {{ form.processing ? 'Menyimpan…' : 'Simpan pembelian' }}
                        </Button>
                        <p v-if="!hasContent" class="mt-2 hidden text-center text-xs text-slate-500 lg:block">Tambahkan barang dulu di langkah 2.</p>
                    </section>
                </aside>

                <!-- Bilah bawah (HP/tablet) -->
                <div
                    class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(0,0,0,0.06)] backdrop-blur lg:hidden"
                >
                    <div class="mx-auto flex max-w-3xl items-center gap-3">
                        <div class="min-w-0 flex-1">
                            <p class="text-xs text-slate-500">{{ lineDrafts.length }} barang · Total</p>
                            <p class="truncate font-mono text-lg font-black tabular-nums text-slate-900">{{ rupiah(grandTotal) }}</p>
                        </div>
                        <Button type="submit" class="h-11 rounded-xl px-6 text-base" :disabled="form.processing || !hasContent">
                            {{ form.processing ? 'Menyimpan…' : 'Simpan' }}
                        </Button>
                    </div>
                </div>
            </form>
        </div>
    </AdminLayout>
</template>
