<script setup lang="ts">
/**
 * Layar timbang kasir (khusus toko berjenis usaha ikan / seafood).
 *
 * Satu layar untuk: berat cepat, jual senilai rupiah, tawar harga per satuan,
 * dan jasa olah (grup pilihan produk). Harga final tetap dihitung ulang server
 * (lihat App\Support\FishFeatures::priceLine).
 */
import { Button } from '@/components/ui/button';
import { Minus, Plus, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface SheetOption {
    key: string;
    label: string;
    price: number;
    optionLabel?: string;
}

interface SheetSection {
    id: string;
    name: string;
    single: boolean;
    required: boolean;
    options: SheetOption[];
}

export interface WeighSheetResult {
    quantity: number;
    modifiers: SheetOption[];
    /** Harga dasar per satuan hasil tawar; null = harga toko. */
    negoPrice: number | null;
    /** Nominal yang diminta pembeli (mode senilai rupiah); null = jual per berat. */
    targetAmount: number | null;
}

const props = defineProps<{
    name: string;
    image?: string | null;
    unit: string;
    /** Harga toko per satuan (sebelum jasa olah). */
    basePrice: number;
    stock: number;
    /** Stok tidak membatasi (stok tak terbatas / boleh minus). */
    ignoreStock: boolean;
    sections: SheetSection[];
}>();

const emit = defineEmits<{
    (e: 'confirm', result: WeighSheetResult): void;
    (e: 'cancel'): void;
}>();

const QUICK_QTY = [0.25, 0.5, 1, 2];
const QUICK_AMOUNT = [2000, 5000, 10000, 20000];
const QTY_STEP = 0.25;

const mode = ref<'qty' | 'amount'>('qty');
const qtyText = ref('1');
const amountText = ref('');
const priceText = ref(String(Math.round(props.basePrice)));
// Grup "pilih satu" yang wajib langsung memilih opsi pertama (mis. Tanpa olah).
const selectedKeys = ref<string[]>(props.sections.filter((s) => s.single && s.required && s.options.length > 0).map((s) => s.options[0].key));

const rupiah = new Intl.NumberFormat('id-ID');
const decimal3 = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 });

function parseNumber(raw: string): number {
    // Terima "1,2" maupun "1.2"; titik ribuan pada nominal dibuang oleh parseAmount.
    const v = Number(String(raw).trim().replace(',', '.'));
    return Number.isFinite(v) ? v : NaN;
}

function parseAmount(raw: string): number {
    const digits = String(raw).replace(/[^\d]/g, '');
    return digits === '' ? NaN : Number(digits);
}

function round4(n: number): number {
    return Math.round(n * 10000) / 10000;
}

function fmtAmountText(n: number): string {
    return rupiah.format(Math.round(n));
}

const typedPrice = computed(() => parseAmount(priceText.value));

const priceError = computed(() => {
    if (Number.isNaN(typedPrice.value) || typedPrice.value <= 0) return 'Isi harga per ' + props.unit + '.';
    if (typedPrice.value > props.basePrice) return 'Tidak boleh di atas harga toko (Rp' + rupiah.format(props.basePrice) + ').';
    return '';
});

/** Harga dasar yang dipakai; bila kolom harga tidak sah, pakai harga toko untuk pratinjau. */
const effectiveBase = computed(() => (priceError.value ? props.basePrice : typedPrice.value));

const extra = computed(() =>
    props.sections
        .flatMap((s) => s.options)
        .filter((o) => selectedKeys.value.includes(o.key))
        .reduce((sum, o) => sum + o.price, 0),
);

const unitPrice = computed(() => effectiveBase.value + extra.value);

const targetAmount = computed(() => (mode.value === 'amount' ? parseAmount(amountText.value) : NaN));

const quantity = computed(() => {
    if (mode.value === 'amount') {
        if (Number.isNaN(targetAmount.value) || unitPrice.value <= 0) return NaN;
        return round4(targetAmount.value / unitPrice.value);
    }
    const q = parseNumber(qtyText.value);
    return Number.isNaN(q) ? NaN : round4(q);
});

const subtotal = computed(() => {
    if (Number.isNaN(quantity.value)) return 0;
    if (mode.value === 'amount') return targetAmount.value;
    return Math.round(unitPrice.value * quantity.value * 100) / 100;
});

const missingSection = computed(() => props.sections.find((s) => s.required && !s.options.some((o) => selectedKeys.value.includes(o.key))));

const error = computed(() => {
    if (priceError.value) return priceError.value;
    if (Number.isNaN(quantity.value) || quantity.value < 0.0001) {
        return mode.value === 'amount' ? 'Isi nominal belanja.' : 'Isi berat.';
    }
    if (!props.ignoreStock && quantity.value > props.stock + 1e-7) {
        return 'Stok tinggal ' + decimal3.format(props.stock) + ' ' + props.unit + '.';
    }
    if (missingSection.value) return 'Pilih ' + missingSection.value.name + ' dulu.';
    return '';
});

function setQty(q: number) {
    qtyText.value = String(round4(Math.max(0, q))).replace('.', ',');
}

function stepQty(delta: number) {
    const cur = parseNumber(qtyText.value);
    setQty((Number.isNaN(cur) ? 0 : cur) + delta);
}

function setAmount(n: number) {
    amountText.value = fmtAmountText(Math.max(0, n));
}

function stepAmount(delta: number) {
    const cur = parseAmount(amountText.value);
    setAmount((Number.isNaN(cur) ? 0 : cur) + delta);
}

function onAmountInput(e: Event) {
    const n = parseAmount((e.target as HTMLInputElement).value);
    amountText.value = Number.isNaN(n) ? '' : fmtAmountText(n);
}

function onPriceInput(e: Event) {
    const n = parseAmount((e.target as HTMLInputElement).value);
    priceText.value = Number.isNaN(n) ? '' : String(n);
}

function toggleOption(section: SheetSection, key: string) {
    const cur = selectedKeys.value;
    if (section.single) {
        const others = cur.filter((k) => !section.options.some((o) => o.key === k));
        selectedKeys.value = cur.includes(key) && !section.required ? others : [...others, key];
        return;
    }
    selectedKeys.value = cur.includes(key) ? cur.filter((k) => k !== key) : [...cur, key];
}

function confirm() {
    if (error.value) return;
    emit('confirm', {
        quantity: quantity.value,
        modifiers: props.sections.flatMap((s) => s.options).filter((o) => selectedKeys.value.includes(o.key)),
        negoPrice: typedPrice.value < props.basePrice ? typedPrice.value : null,
        targetAmount: mode.value === 'amount' ? targetAmount.value : null,
    });
}
</script>

<template>
    <Teleport to="body">
        <div
            class="fixed inset-0 z-[90] flex items-end justify-center bg-slate-900/50 sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-label="Tambah ke keranjang"
            @click.self="emit('cancel')"
            @keydown.esc="emit('cancel')"
        >
            <div
                class="flex max-h-[92vh] w-full max-w-md flex-col rounded-t-2xl border border-slate-200 bg-white shadow-xl sm:rounded-2xl"
                @click.stop
            >
                <div class="flex items-center justify-between px-5 pt-4 pb-2">
                    <h3 class="text-base font-bold text-slate-900">Tambah ke keranjang</h3>
                    <button type="button" class="rounded-full p-1.5 text-slate-500 hover:bg-slate-100" aria-label="Tutup" @click="emit('cancel')">
                        <X class="h-4 w-4" />
                    </button>
                </div>

                <div class="space-y-4 overflow-y-auto px-5 pb-4">
                    <!-- Produk -->
                    <div class="flex items-center gap-3">
                        <img v-if="image" :src="image" alt="" class="h-12 w-12 rounded-lg object-cover" />
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-slate-900">{{ name }}</p>
                            <p class="text-sm font-bold text-teal-700">
                                Rp{{ rupiah.format(basePrice) }}<span class="text-xs font-normal text-slate-500">/{{ unit }}</span>
                            </p>
                            <p v-if="!ignoreStock" class="text-xs text-slate-500">Stok {{ decimal3.format(stock) }} {{ unit }}</p>
                        </div>
                    </div>

                    <!-- Mode -->
                    <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1 text-sm font-semibold">
                        <button
                            type="button"
                            class="rounded-lg py-2 transition"
                            :class="mode === 'qty' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500'"
                            @click="mode = 'qty'"
                        >
                            Jumlah ({{ unit }})
                        </button>
                        <button
                            type="button"
                            class="rounded-lg py-2 transition"
                            :class="mode === 'amount' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500'"
                            @click="mode = 'amount'"
                        >
                            Senilai rupiah
                        </button>
                    </div>

                    <!-- Jumlah -->
                    <div v-if="mode === 'qty'" class="space-y-3">
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="q in QUICK_QTY"
                                :key="q"
                                type="button"
                                class="rounded-lg border px-3 py-2 text-sm font-medium"
                                :class="
                                    quantity === q ? 'border-teal-500 bg-teal-50 text-teal-800' : 'border-slate-200 text-slate-700 hover:bg-slate-50'
                                "
                                @click="setQty(q)"
                            >
                                {{ decimal3.format(q) }} {{ unit }}
                            </button>
                        </div>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 hover:bg-slate-50"
                                aria-label="Kurangi berat"
                                @click="stepQty(-QTY_STEP)"
                            >
                                <Minus class="h-4 w-4" />
                            </button>
                            <div class="relative flex-1">
                                <input
                                    v-model="qtyText"
                                    type="text"
                                    inputmode="decimal"
                                    aria-label="Berat"
                                    class="h-11 w-full rounded-lg border border-slate-200 pr-10 pl-3 text-center text-lg font-bold tabular-nums focus:border-teal-500 focus:outline-none"
                                    @keyup.enter="confirm"
                                />
                                <span class="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-xs text-slate-500">{{ unit }}</span>
                            </div>
                            <button
                                type="button"
                                class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 hover:bg-slate-50"
                                aria-label="Tambah berat"
                                @click="stepQty(QTY_STEP)"
                            >
                                <Plus class="h-4 w-4" />
                            </button>
                        </div>
                    </div>

                    <!-- Senilai rupiah -->
                    <div v-else class="space-y-3">
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="a in QUICK_AMOUNT"
                                :key="a"
                                type="button"
                                class="rounded-lg border px-3 py-2 text-sm font-medium"
                                :class="
                                    targetAmount === a
                                        ? 'border-teal-500 bg-teal-50 text-teal-800'
                                        : 'border-slate-200 text-slate-700 hover:bg-slate-50'
                                "
                                @click="setAmount(a)"
                            >
                                Rp{{ rupiah.format(a) }}
                            </button>
                        </div>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 hover:bg-slate-50"
                                aria-label="Kurangi nominal"
                                @click="stepAmount(-1000)"
                            >
                                <Minus class="h-4 w-4" />
                            </button>
                            <div class="relative flex-1">
                                <input
                                    :value="amountText"
                                    type="text"
                                    inputmode="numeric"
                                    aria-label="Nominal belanja"
                                    placeholder="0"
                                    class="h-11 w-full rounded-lg border border-slate-200 pr-10 pl-3 text-center text-lg font-bold tabular-nums focus:border-teal-500 focus:outline-none"
                                    @input="onAmountInput"
                                    @keyup.enter="confirm"
                                />
                                <span class="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-xs text-slate-500">Rp</span>
                            </div>
                            <button
                                type="button"
                                class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 hover:bg-slate-50"
                                aria-label="Tambah nominal"
                                @click="stepAmount(1000)"
                            >
                                <Plus class="h-4 w-4" />
                            </button>
                        </div>
                    </div>

                    <!-- Harga per satuan (tawar) -->
                    <div class="space-y-1">
                        <label for="weigh-price" class="text-xs font-semibold text-slate-800">
                            Harga per {{ unit }} <span class="font-normal text-slate-500">(boleh diturunkan bila ditawar)</span>
                        </label>
                        <input
                            id="weigh-price"
                            :value="priceText"
                            type="text"
                            inputmode="numeric"
                            class="h-10 w-full rounded-lg border px-3 text-sm tabular-nums focus:outline-none"
                            :class="priceError ? 'border-red-400 focus:border-red-500' : 'border-slate-200 focus:border-teal-500'"
                            @input="onPriceInput"
                        />
                    </div>

                    <!-- Jasa olah / pilihan -->
                    <div v-for="section in sections" :key="section.id" class="space-y-1.5">
                        <p class="text-xs font-semibold text-slate-800">
                            {{ section.name }} <span class="font-normal text-slate-500">(biaya per {{ unit }}, masuk ke harga)</span>
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="opt in section.options"
                                :key="opt.key"
                                type="button"
                                class="rounded-lg border px-3 py-2 text-sm font-medium"
                                :class="
                                    selectedKeys.includes(opt.key)
                                        ? 'border-teal-600 bg-teal-600 text-white'
                                        : 'border-slate-200 text-slate-700 hover:bg-slate-50'
                                "
                                :aria-pressed="selectedKeys.includes(opt.key)"
                                @click="toggleOption(section, opt.key)"
                            >
                                {{ opt.optionLabel ?? opt.label }}
                                <span v-if="opt.price > 0" class="text-xs opacity-80">+Rp{{ rupiah.format(opt.price) }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Subtotal -->
                    <div class="flex items-center justify-between rounded-xl bg-teal-50 px-4 py-3">
                        <div>
                            <p class="text-[11px] text-slate-500">{{ mode === 'amount' ? 'Dapat' : 'Subtotal' }}</p>
                            <p class="text-lg font-bold text-teal-800 tabular-nums">
                                <template v-if="mode === 'amount'">
                                    {{ Number.isNaN(quantity) ? '0' : decimal3.format(quantity) }} {{ unit }}
                                </template>
                                <template v-else>Rp{{ rupiah.format(Math.round(subtotal)) }}</template>
                            </p>
                        </div>
                        <p class="text-xs text-slate-600 tabular-nums">
                            <template v-if="mode === 'amount'">Rp{{ rupiah.format(Number.isNaN(targetAmount) ? 0 : targetAmount) }}</template>
                            <template v-else>{{ Number.isNaN(quantity) ? '0' : decimal3.format(quantity) }} {{ unit }}</template>
                        </p>
                    </div>
                    <p v-if="error" class="text-xs text-red-600" role="alert">{{ error }}</p>
                </div>

                <div class="flex gap-2 border-t border-slate-100 px-5 py-3">
                    <Button variant="outline" class="flex-1" type="button" @click="emit('cancel')">Batal</Button>
                    <Button class="flex-1" type="button" :disabled="!!error" @click="confirm">
                        <Plus class="mr-1 h-4 w-4" />
                        Tambah
                    </Button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
