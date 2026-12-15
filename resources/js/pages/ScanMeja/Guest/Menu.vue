<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import BannerSlider from '@/components/BannerSlider.vue';
import { accentStyle } from '@/lib/accentPalette';
import { ref, computed, defineAsyncComponent, onBeforeUnmount, onMounted } from 'vue';
import { ShoppingCart, Plus, Minus, X, Check, Utensils, MapPin, Clock, Banknote, QrCode, Building, Flame, ExternalLink, Search, Phone, MessageCircle, Bike, Home } from 'lucide-vue-next';

interface Product {
    id: number;
    name: string;
    price: number;
    description: string | null;
    image: string | null;
    has_variants: boolean;
    modifier_options: any[];
}

interface Category {
    id: number;
    name: string;
    products: Product[];
}

interface CartItem {
    product: Product;
    quantity: number;
    notes: string;
}

interface PaymentMethod {
    type: string;
    label: string;
    instructions: string | null;
    image_url: string | null;
    bank_name: string | null;
    account_number: string | null;
    account_name: string | null;
}

const props = defineProps<{
    /** Meja asal pesanan (Scan Meja). Null pada mode pesan antar. */
    table: { id: number; name: string; slug: string; capacity: number | null } | null;
    /** Mode pesan antar (kurir toko): halaman dibuka dari tautan toko, bukan QR meja. */
    delivery?: { slug: string; fee: number } | null;
    store: { id: number; name: string; currency: string; address?: string | null; phone?: string | null; logo_url?: string | null; cover_url?: string | null; banner_urls?: string[]; accent_color?: string | null };
    categories: Category[];
    bestSelling?: Product[];
    paymentMethods?: PaymentMethod[];
    /** F8: produk pemicu → produk yang ditawarkan (kosong bila modul Saran Menu mati). */
    upsellMap?: Record<string, number[]> | number[];
}>();

// ── F8 Saran tambahan menu ──
const upsellTriggerId = ref<number | null>(null);
const allProducts = computed(() => {
    const byId = new Map<number, Product>();
    for (const category of props.categories) {
        for (const product of category.products) byId.set(product.id, product);
    }
    return byId;
});
const upsellSuggestions = computed<Product[]>(() => {
    const map = props.upsellMap;
    if (upsellTriggerId.value === null || !map || Array.isArray(map)) return [];
    const inCart = new Set(cart.value.map((item) => item.product.id));
    return (map[String(upsellTriggerId.value)] ?? [])
        .map((id) => allProducts.value.get(id))
        .filter((p): p is Product => !!p && !inCart.has(p.id) && !p.has_variants);
});
const acceptUpsell = (product: Product) => {
    cart.value.push({ product, quantity: 1, notes: '' });
    upsellTriggerId.value = product.id;
};

const cart = ref<CartItem[]>([]);
const cartOpen = ref(false);
const selectedProduct = ref<Product | null>(null);
const selectedNotes = ref('');
const ordered = ref(false);
const orderNumber = ref('');
const orderTotal = ref('');
const statusToken = ref('');
const customerName = ref('');
const selectedPaymentMethod = ref('');

// ── Mode pesan antar ──
const isDelivery = computed(() => !!props.delivery);
const deliveryFee = computed(() => (props.delivery ? Math.max(0, Number(props.delivery.fee) || 0) : 0));
const recipientPhone = ref('');
const deliveryAddress = ref('');
const deliveryNotes = ref('');
const formError = ref('');

// Titik peta alamat (opsional). Pustaka peta baru diunduh saat pembeli membukanya.
const AddressMapPicker = defineAsyncComponent(() => import('@/components/AddressMapPicker.vue'));
const mapOpen = ref(false);
const deliveryPoint = ref<{ lat: number; lng: number } | null>(null);
const addressLookup = ref<'idle' | 'loading' | 'not_found'>('idle');
/** Alamat dari peta yang belum dipakai karena pembeli sudah mengetik alamatnya sendiri. */
const suggestedAddress = ref('');
/** Alamat terakhir yang diisi otomatis; hanya teks ini yang boleh ditimpa pilihan titik berikutnya. */
let autoFilledAddress = '';
/** Nomor urut pencarian alamat: jawaban untuk titik yang sudah diganti/dihapus diabaikan. */
let addressLookupSeq = 0;

const csrfToken = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

const applySuggestedAddress = () => {
    deliveryAddress.value = suggestedAddress.value;
    autoFilledAddress = suggestedAddress.value;
    suggestedAddress.value = '';
};

const clearDeliveryPoint = () => {
    addressLookupSeq++;
    deliveryPoint.value = null;
    suggestedAddress.value = '';
    addressLookup.value = 'idle';
};

/** Titik dipilih: simpan koordinatnya, lalu minta teks alamatnya ke server. Gagal = pembeli mengetik sendiri. */
const onPointConfirmed = async (point: { lat: number; lng: number }) => {
    const seq = ++addressLookupSeq;
    deliveryPoint.value = point;
    mapOpen.value = false;
    suggestedAddress.value = '';
    addressLookup.value = 'loading';
    try {
        const response = await fetch('/api/guest/geocode/reverse', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify({ store_slug: props.delivery!.slug, lat: point.lat, lng: point.lng }),
        });
        const data = response.ok ? await response.json() : null;
        const address = typeof data?.address === 'string' ? data.address.trim() : '';
        // Titik sudah berganti selagi menunggu: abaikan jawaban yang lama.
        if (seq !== addressLookupSeq) return;
        if (!address) {
            addressLookup.value = 'not_found';
            return;
        }
        addressLookup.value = 'idle';
        const typed = deliveryAddress.value.trim();
        if (typed === '' || typed === autoFilledAddress) {
            deliveryAddress.value = address;
            autoFilledAddress = address;
        } else if (typed !== address) {
            suggestedAddress.value = address;
        }
    } catch {
        if (seq === addressLookupSeq) addressLookup.value = 'not_found';
    }
};

// Set default ke metode pertama yang aktif setelah props tersedia
const initPaymentMethod = () => {
    if (!selectedPaymentMethod.value && props.paymentMethods?.length) {
        selectedPaymentMethod.value = props.paymentMethods[0].type;
    } else if (!selectedPaymentMethod.value) {
        selectedPaymentMethod.value = 'cash';
    }
};
onMounted(initPaymentMethod);
const submitting = ref(false);

// Gunakan metode pembayaran dari toko, fallback ke default tunai
const availablePaymentMethods = computed(() => {
    if (props.paymentMethods && props.paymentMethods.length > 0) {
        return props.paymentMethods;
    }
    return [
        { type: 'cash', label: 'Tunai', instructions: 'Bayar langsung di kasir', image_url: null, bank_name: null, account_number: null, account_name: null },
    ];
});

const selectedMethod = computed(() =>
    availablePaymentMethods.value.find(m => m.type === selectedPaymentMethod.value) ?? availablePaymentMethods.value[0]
);

const formatPrice = (price: number) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: props.store.currency === 'IDR' ? 'IDR' : props.store.currency,
        minimumFractionDigits: 0,
    }).format(price);
};

// ── Kepala halaman: inisial toko & kontak ──
const storeInitials = computed(() =>
    props.store.name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase())
        .join(''),
);
const phoneDigits = computed(() => (props.store.phone ?? '').replace(/\D/g, ''));
const waNumber = computed(() => (phoneDigits.value.startsWith('0') ? `62${phoneDigits.value.slice(1)}` : phoneDigits.value));

// Foto sampul: dari pengaturan Tampilan menu digital; bila kosong pakai foto menu pertama.
const coverImage = computed(
    () =>
        props.store.cover_url ??
        [...(props.bestSelling ?? []), ...props.categories.flatMap((c) => c.products)].find((p) => p.image)?.image ??
        null,
);
const paymentSummary = computed(() => availablePaymentMethods.value.map((m) => m.label).join(' · '));
const qtyInCart = (productId: number) => cart.value.find((i) => i.product.id === productId)?.quantity ?? 0;

// Kolom cari muncul saat tombol "Cari menu" ditekan.
const searchOpen = ref(false);
const searchInput = ref<HTMLInputElement | null>(null);
const openSearch = () => {
    searchOpen.value = true;
    setTimeout(() => searchInput.value?.focus(), 50);
};
const closeSearch = () => {
    search.value = '';
    searchOpen.value = false;
};

// ── Cari menu ──
const search = ref('');
const searching = computed(() => search.value.trim().length > 0);
const visibleCategories = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.categories;
    return props.categories
        .map((c) => ({ ...c, products: c.products.filter((p) => p.name.toLowerCase().includes(q) || p.description?.toLowerCase().includes(q)) }))
        .filter((c) => c.products.length > 0);
});

const activeCategory = ref<number | null>(null);
const categoryRefs = new Map<number, HTMLElement>();

const scrollToCategory = (categoryId: number) => {
    activeCategory.value = categoryId;
    // Saat sedang mencari, kosongkan pencarian dulu agar semua kategori tampil kembali.
    const go = () => categoryRefs.get(categoryId)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    if (searching.value) {
        search.value = '';
        setTimeout(go, 50);
    } else {
        go();
    }
};

// ── Menu bawah (khusus ponsel) ──
const stickyBar = ref<HTMLElement | null>(null);
/** true bila bilah kategori sudah menempel di atas, artinya pelanggan sedang melihat daftar menu. */
const pastHeader = ref(false);
const onPageScroll = () => {
    const el = stickyBar.value;
    pastHeader.value = !!el && el.getBoundingClientRect().top <= 1;
};
onMounted(() => {
    window.addEventListener('scroll', onPageScroll, { passive: true });
    onPageScroll();
});
onBeforeUnmount(() => window.removeEventListener('scroll', onPageScroll));
const scrollToMenuBar = () => stickyBar.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
const goHome = () => {
    if (searchOpen.value && !searching.value) closeSearch();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const goMenu = () => {
    ordered.value = false;
    if (searchOpen.value) closeSearch();
    setTimeout(scrollToMenuBar, 30);
};
const goSearch = () => {
    ordered.value = false;
    openSearch();
    scrollToMenuBar();
};
const bottomNavActive = computed(() => (searchOpen.value ? 'cari' : pastHeader.value ? 'menu' : 'beranda'));

const cartCount = computed(() => cart.value.reduce((sum, item) => sum + item.quantity, 0));
const cartSubtotal = computed(() => cart.value.reduce((sum, item) => sum + item.product.price * item.quantity, 0));
/** Total yang dibayar: pesan antar ditambah ongkir. */
const cartTotal = computed(() => cartSubtotal.value + deliveryFee.value);

const addToCart = (product: Product) => {
    const existing = cart.value.find((item) => item.product.id === product.id);
    if (existing) {
        existing.quantity += 1;
    } else {
        cart.value.push({ product, quantity: 1, notes: '' });
    }
    upsellTriggerId.value = product.id;
};

const removeFromCart = (productId: number) => {
    cart.value = cart.value.filter((item) => item.product.id !== productId);
};

const decrement = (productId: number) => {
    const index = cart.value.findIndex((item) => item.product.id === productId);
    if (index === -1) return;
    if (cart.value[index].quantity > 1) {
        cart.value[index].quantity -= 1;
    } else {
        cart.value.splice(index, 1);
    }
};

const increment = (productId: number) => {
    const item = cart.value.find((i) => i.product.id === productId);
    if (item) item.quantity += 1;
};

const openProduct = (product: Product) => {
    selectedProduct.value = product;
    selectedNotes.value = '';
};

const closeProduct = () => {
    selectedProduct.value = null;
    selectedNotes.value = '';
};

const confirmAddFromDetail = () => {
    if (!selectedProduct.value) return;
    const existing = cart.value.find((item) => item.product.id === selectedProduct.value!.id);
    if (existing) {
        existing.quantity += 1;
        if (selectedNotes.value) existing.notes = selectedNotes.value;
    } else {
        cart.value.push({
            product: selectedProduct.value,
            quantity: 1,
            notes: selectedNotes.value,
        });
    }
    upsellTriggerId.value = selectedProduct.value.id;
    closeProduct();
};

/** Pesan antar: nama, nomor HP, dan alamat wajib diisi sebelum dikirim. */
const deliveryFormProblem = (): string => {
    if (customerName.value.trim().length < 2) return 'Isi nama penerima.';
    if (recipientPhone.value.replace(/\D/g, '').length < 8) return 'Isi nomor HP yang bisa dihubungi kurir.';
    if (deliveryAddress.value.trim().length < 10) return 'Isi alamat pengantaran lengkap dengan patokan.';
    return '';
};

const submitOrder = async () => {
    if (cart.value.length === 0) return;
    formError.value = isDelivery.value ? deliveryFormProblem() : '';
    if (formError.value) return;
    submitting.value = true;

    const items = cart.value.map((item) => ({
        product_id: item.product.id,
        quantity: item.quantity,
        notes: item.notes || undefined,
    }));

    try {
        const response = await fetch(isDelivery.value ? '/api/guest/delivery-order' : '/api/guest/order', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
            },
            body: JSON.stringify(
                isDelivery.value
                    ? {
                          store_slug: props.delivery!.slug,
                          recipient_name: customerName.value.trim(),
                          phone: recipientPhone.value.trim(),
                          address: deliveryAddress.value.trim(),
                          latitude: deliveryPoint.value?.lat,
                          longitude: deliveryPoint.value?.lng,
                          notes: deliveryNotes.value.trim() || undefined,
                          payment_method: selectedPaymentMethod.value,
                          items,
                      }
                    : {
                          table_slug: props.table!.slug,
                          customer_name: customerName.value || undefined,
                          payment_method: selectedPaymentMethod.value,
                          items,
                      },
            ),
        });

        const data = await response.json();

        if (!response.ok) {
            // 422 validasi Laravel mengirim { message, errors }; yang lain { error }.
            const firstError = data.errors ? (Object.values(data.errors)[0] as string[] | undefined)?.[0] : undefined;
            const message =
                response.status === 429
                    ? 'Terlalu banyak pesanan dalam waktu singkat. Coba lagi sebentar lagi.'
                    : data.error || firstError || data.message || 'Gagal membuat pesanan.';
            throw new Error(message);
        }

        orderNumber.value = data.transaction?.number || 'Terima kasih';
        orderTotal.value = formatPrice(parseFloat(data.transaction?.total || '0'));
        statusToken.value = data.transaction?.status_token || '';
        cart.value = [];
        cartOpen.value = false;

        // Arahkan ke halaman status pesanan
        if (statusToken.value) {
            window.location.href = isDelivery.value
                ? `/antar/${props.delivery!.slug}/status/${statusToken.value}`
                : `/m/${props.table!.slug}/status/${statusToken.value}`;
            return;
        }

        ordered.value = true;
    } catch (error: any) {
        if (isDelivery.value) {
            formError.value = error.message || 'Gagal membuat pesanan. Silakan coba lagi.';
        } else {
            alert(error.message || 'Gagal membuat pesanan. Silakan coba lagi.');
        }
    } finally {
        submitting.value = false;
    }
};
</script>

<template>
    <Head :title="`${store.name} - ${isDelivery ? 'Pesan Antar' : 'Menu Digital'}`" />

    <!-- Warna utama mengikuti pilihan toko (Atur tampilan); tanpa pilihan = ungu bawaan -->
    <div class="min-h-screen bg-white flex flex-col" :style="accentStyle(store.accent_color)">
        <!-- Sampul + kartu toko -->
        <div class="relative">
            <div class="h-40 w-full overflow-hidden bg-violet-100 sm:h-52">
                <img v-if="coverImage" :src="coverImage" alt="" class="h-full w-full object-cover" />
                <div v-else class="flex h-full w-full items-center justify-center"><Utensils class="h-12 w-12 text-violet-200" /></div>
                <div class="absolute inset-0 bg-gradient-to-b from-black/30 via-transparent to-transparent" />
            </div>
            <span class="absolute top-3 right-4 inline-flex items-center gap-1.5 rounded-full bg-white/95 px-3 py-1.5 text-xs font-bold text-slate-800">
                <template v-if="isDelivery"><Bike class="h-3.5 w-3.5 text-violet-600" /> Pesan antar</template>
                <template v-else><MapPin class="h-3.5 w-3.5 text-violet-600" /> {{ table?.name }}</template>
            </span>
        </div>

        <header class="relative z-10 mx-auto -mt-12 w-full max-w-3xl px-4">
            <div class="flex gap-3 rounded-2xl border border-slate-200 bg-white p-3">
                <div class="flex h-20 w-20 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-violet-50 text-xl font-black text-violet-700">
                    <img v-if="store.logo_url" :src="store.logo_url" :alt="store.name" class="h-full w-full object-cover" />
                    <span v-else>{{ storeInitials }}</span>
                </div>
                <div class="min-w-0 flex-1 py-0.5">
                    <span class="inline-flex items-center gap-1 rounded-md bg-violet-50 px-1.5 py-0.5 text-[11px] font-bold text-violet-700">
                        <Check class="h-3 w-3" /> {{ isDelivery ? 'Pesan antar' : 'Pesan dari meja' }}
                    </span>
                    <h1 class="mt-1 truncate text-lg leading-tight font-black text-slate-900">{{ store.name }}</h1>
                    <p v-if="store.address" class="truncate text-xs text-slate-500">{{ store.address }}</p>
                    <p v-if="isDelivery" class="mt-1 text-xs text-slate-600">
                        Diantar kurir toko · Ongkir {{ deliveryFee > 0 ? formatPrice(deliveryFee) : 'gratis' }}
                    </p>
                    <p v-else-if="table" class="mt-1 text-xs text-slate-600">
                        {{ table.name }}<template v-if="table.capacity"> · {{ table.capacity }} orang</template>
                    </p>
                </div>
            </div>

            <!-- Tombol aksi -->
            <div class="mt-3 flex gap-2 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <button type="button" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-violet-300 bg-white px-3.5 py-2 text-sm font-semibold text-violet-700" @click="openSearch">
                    <Search class="h-4 w-4" /> Cari menu
                </button>
                <a v-if="phoneDigits" :href="`https://wa.me/${waNumber}`" target="_blank" rel="noopener noreferrer" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-slate-700">
                    <MessageCircle class="h-4 w-4" /> Hubungi toko
                </a>
                <a v-if="phoneDigits" :href="`tel:${phoneDigits}`" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-slate-700">
                    <Phone class="h-4 w-4" /> Telepon
                </a>
            </div>

            <!-- Banner promo geser (diunggah toko di Atur tampilan) -->
            <BannerSlider v-if="store.banner_urls?.length" :images="store.banner_urls" class="mt-3" />

            <!-- Info singkat -->
            <div class="mt-3 grid grid-cols-2 gap-2">
                <div class="flex items-center gap-2.5 rounded-xl border border-slate-200 bg-white p-2.5">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-violet-50 text-violet-600">
                        <Bike v-if="isDelivery" class="h-4 w-4" />
                        <Clock v-else class="h-4 w-4" />
                    </div>
                    <div v-if="isDelivery" class="min-w-0">
                        <p class="text-xs font-bold text-slate-800">Diantar ke alamat</p>
                        <p class="truncate text-[11px] text-slate-500">Ongkir {{ deliveryFee > 0 ? formatPrice(deliveryFee) : 'gratis' }}</p>
                    </div>
                    <div v-else class="min-w-0">
                        <p class="text-xs font-bold text-slate-800">Langsung ke kasir</p>
                        <p class="truncate text-[11px] text-slate-500">Tanpa antre</p>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 rounded-xl border border-slate-200 bg-white p-2.5">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600"><Banknote class="h-4 w-4" /></div>
                    <div class="min-w-0">
                        <p class="text-xs font-bold text-slate-800">Pembayaran</p>
                        <p class="truncate text-[11px] text-slate-500">{{ paymentSummary }}</p>
                    </div>
                </div>
            </div>
        </header>

        <!-- Bilah lengket: cari / kategori -->
        <div ref="stickyBar" class="sticky top-0 z-30 mt-4 border-b border-slate-200 bg-white">
            <div class="mx-auto max-w-3xl px-4">
                <div v-if="searchOpen" class="flex items-center gap-2 py-2">
                    <label class="flex flex-1 items-center gap-2 rounded-xl border border-violet-300 bg-white px-3 py-2">
                        <Search class="h-4 w-4 shrink-0 text-slate-400" />
                        <input ref="searchInput" v-model="search" type="text" inputmode="search" enterkeyhint="search" placeholder="Cari menu" class="w-full bg-transparent text-sm outline-none placeholder:text-slate-400" />
                    </label>
                    <button type="button" class="px-1 text-sm font-semibold text-violet-700" @click="closeSearch">Batal</button>
                </div>
                <div v-else class="flex items-center gap-1 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    <button type="button" class="shrink-0 py-3 pr-2 text-slate-500" aria-label="Cari menu" @click="openSearch"><Search class="h-4 w-4" /></button>
                    <button
                        v-for="category in props.categories"
                        :key="category.id"
                        type="button"
                        class="shrink-0 border-b-2 px-3 py-3 text-sm font-bold whitespace-nowrap transition"
                        :class="activeCategory === category.id ? 'border-violet-600 text-violet-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
                        @click="scrollToCategory(category.id)"
                    >
                        {{ category.name }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Main Content -->
        <main class="flex-1 max-w-3xl mx-auto w-full px-4 pb-10 pt-5">
            <!-- Success state -->
            <div v-if="ordered" class="text-center py-16">
                <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-emerald-50">
                    <Check class="h-8 w-8 text-emerald-500" />
                </div>
                <h2 class="text-lg font-black text-slate-900">Pesanan Diterima!</h2>
                <p class="text-sm text-slate-500 mt-1">{{ orderNumber }}</p>
                <p class="text-sm text-slate-500">Total: {{ orderTotal }}</p>
                <p class="text-xs text-slate-400 mt-3 flex items-center justify-center gap-1">
                    <Clock class="h-3 w-3" />
                    Mohon tunggu, pesanan Anda sedang diproses
                </p>
                <button
                    @click="ordered = false"
                    class="mt-6 px-6 py-2.5 rounded-xl bg-violet-600 text-white text-sm font-bold"
                >
                    Pesan Lagi
                </button>
            </div>

            <!-- Menu List -->
            <div v-else>
                <p v-if="searching" class="mb-4 text-sm text-slate-500">
                    Hasil pencarian <b class="text-slate-800">"{{ search.trim() }}"</b>
                </p>

                <!-- Terlaris: kartu geser -->
                <section v-if="props.bestSelling?.length && !searching" class="mb-7">
                    <h2 class="mb-3 flex items-center gap-2 text-lg font-black text-slate-900">
                        <Flame class="h-5 w-5 text-orange-500" /> Terlaris
                    </h2>
                    <div class="-mx-4 flex gap-3 overflow-x-auto px-4 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        <div v-for="product in props.bestSelling" :key="product.id" class="w-36 shrink-0">
                            <button type="button" class="relative block aspect-square w-full overflow-hidden rounded-2xl bg-slate-100" @click="openProduct(product)">
                                <img v-if="product.image" :src="product.image" :alt="product.name" class="h-full w-full object-cover" />
                                <div v-else class="flex h-full w-full items-center justify-center"><Utensils class="h-8 w-8 text-slate-300" /></div>
                                <span v-if="qtyInCart(product.id)" class="absolute top-2 right-2 flex h-7 min-w-7 items-center justify-center rounded-full border-2 border-white bg-violet-600 px-1 text-xs font-black text-white">
                                    {{ qtyInCart(product.id) }}
                                </span>
                            </button>
                            <div class="mt-2 flex items-start justify-between gap-1">
                                <button type="button" class="min-w-0 text-left" @click="openProduct(product)">
                                    <p class="line-clamp-2 text-sm leading-snug font-semibold text-slate-800">{{ product.name }}</p>
                                    <p class="mt-0.5 text-sm font-bold text-violet-700">{{ formatPrice(product.price) }}</p>
                                </button>
                                <button type="button" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-violet-300 text-violet-700" :aria-label="`Tambah ${product.name}`" @click="addToCart(product)">
                                    <Plus class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Daftar per kategori: baris foto + teks + tombol tambah -->
                <section v-for="category in visibleCategories" :key="category.id" :ref="(element) => element && categoryRefs.set(category.id, element as HTMLElement)" class="mb-6 scroll-mt-16">
                    <h2 class="mb-1 text-lg font-black text-slate-900">{{ category.name }}</h2>
                    <div class="divide-y divide-slate-100">
                        <div v-for="product in category.products" :key="product.id" class="flex gap-3 py-3">
                            <button type="button" class="relative h-24 w-24 shrink-0 overflow-hidden rounded-xl bg-slate-100" @click="openProduct(product)">
                                <img v-if="product.image" :src="product.image" :alt="product.name" class="h-full w-full object-cover" />
                                <div v-else class="flex h-full w-full items-center justify-center"><Utensils class="h-7 w-7 text-slate-300" /></div>
                            </button>
                            <!-- Nama, keterangan, dan harga berdekatan; dipusatkan terhadap foto. -->
                            <div class="flex min-w-0 flex-1 flex-col justify-center">
                                <button type="button" class="text-left" @click="openProduct(product)">
                                    <h3 class="line-clamp-2 text-[15px] leading-snug font-semibold text-slate-800">{{ product.name }}</h3>
                                    <p v-if="product.description" class="mt-0.5 line-clamp-2 text-xs leading-snug text-slate-500">{{ product.description }}</p>
                                </button>
                                <div class="mt-1.5 flex items-center justify-between gap-2">
                                    <p class="text-[15px] font-bold text-violet-700">{{ formatPrice(product.price) }}</p>
                                    <div v-if="qtyInCart(product.id)" class="flex items-center gap-2">
                                        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-full border border-slate-300 text-slate-600" :aria-label="`Kurangi ${product.name}`" @click="decrement(product.id)">
                                            <Minus class="h-3.5 w-3.5" />
                                        </button>
                                        <span class="w-4 text-center text-sm font-bold">{{ qtyInCart(product.id) }}</span>
                                        <button type="button" class="flex h-7 w-7 items-center justify-center rounded-full bg-violet-600 text-white" :aria-label="`Tambah ${product.name}`" @click="addToCart(product)">
                                            <Plus class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                    <button v-else type="button" class="flex h-7 w-7 items-center justify-center rounded-full border border-violet-300 text-violet-700" :aria-label="`Tambah ${product.name}`" @click="addToCart(product)">
                                        <Plus class="h-4 w-4" />
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <div v-if="searching && visibleCategories.length === 0" class="py-16 text-center">
                    <Search class="mx-auto mb-3 h-10 w-10 text-slate-200" />
                    <p class="text-sm font-bold text-slate-500">Menu tidak ditemukan</p>
                    <button type="button" class="mt-3 text-sm font-semibold text-violet-600" @click="search = ''">Lihat semua menu</button>
                </div>

                <div v-if="props.categories.length === 0" class="text-center py-16">
                    <Utensils class="mx-auto h-12 w-12 text-slate-200 mb-3" />
                    <p class="text-sm font-bold text-slate-500">Menu belum tersedia</p>
                    <p class="text-xs text-slate-400 mt-1">Silakan hubungi staf</p>
                </div>
            </div>
        </main>

        <!-- Ruang bawah menyesuaikan bilah keranjang dan menu bawah ponsel agar isi footer tidak tertutup -->
        <footer class="border-t border-slate-200 bg-white px-4 pt-6 text-center" :class="cartCount > 0 && !cartOpen && !ordered ? 'pb-48 md:pb-32' : 'pb-24 md:pb-6'">
            <div class="mx-auto max-w-3xl">
                <p class="text-sm font-bold text-slate-800">{{ store.name }}</p>
                <p v-if="store.address" class="mt-0.5 text-xs text-slate-500">{{ store.address }}</p>
                <div v-if="phoneDigits" class="mt-3 flex items-center justify-center gap-4 text-xs font-semibold">
                    <a :href="`tel:${phoneDigits}`" class="inline-flex items-center gap-1.5 text-slate-600 hover:text-violet-700">
                        <Phone class="h-3.5 w-3.5" /> Telepon
                    </a>
                    <span class="text-slate-300">·</span>
                    <a :href="`https://wa.me/${waNumber}`" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 text-slate-600 hover:text-violet-700">
                        <MessageCircle class="h-3.5 w-3.5" /> WhatsApp
                    </a>
                </div>
                <a
                    href="https://play.google.com/store/apps/details?id=com.kasirumkm.idea&hl=id"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="mt-4 inline-flex items-center gap-1 text-[11px] font-medium text-slate-400 transition hover:text-violet-600"
                >
                    Powered by Kasir UMKM by MaccaPOS
                    <ExternalLink class="h-3 w-3" />
                </a>
            </div>
        </footer>

        <!-- Area bawah yang menempel: bilah keranjang, lalu menu bawah khusus ponsel -->
        <div class="fixed inset-x-0 bottom-0 z-30">
        <!-- Cart Bar (bottom) -->
        <div
            v-if="cartCount > 0 && !cartOpen && !ordered"
            class="rounded-t-3xl border-t border-slate-200 bg-white px-4 pt-3 pb-3 md:pb-4"
        >
            <div class="max-w-3xl mx-auto">
                <!-- F8: saran tambahan menu -->
                <div v-if="upsellSuggestions.length > 0" class="mb-3 rounded-2xl border border-amber-200 bg-amber-50 p-3">
                    <div class="mb-2 flex items-center justify-between">
                        <p class="text-xs font-bold text-amber-900">Biasanya dipesan bersama</p>
                        <button type="button" class="text-amber-700" aria-label="Tutup saran" @click="upsellTriggerId = null">
                            <X class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="flex gap-2 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        <button
                            v-for="s in upsellSuggestions"
                            :key="s.id"
                            type="button"
                            class="flex shrink-0 items-center gap-2 rounded-xl border border-amber-300 bg-white px-3 py-2 text-left"
                            @click="acceptUpsell(s)"
                        >
                            <span>
                                <span class="block text-sm font-semibold text-slate-900">{{ s.name }}</span>
                                <span class="block text-xs text-slate-500">{{ formatPrice(s.price) }}</span>
                            </span>
                            <Plus class="h-4 w-4 text-violet-600" />
                        </button>
                    </div>
                </div>
                <button
                    @click="cartOpen = true"
                    class="flex w-full items-center justify-between rounded-full bg-violet-600 px-6 py-4 font-bold text-white"
                >
                    <span class="flex items-center gap-2 text-sm">
                        <ShoppingCart class="h-5 w-5" />
                        Keranjang · {{ cartCount }} item
                    </span>
                    <span class="text-base">{{ formatPrice(cartSubtotal) }}</span>
                </button>
            </div>
        </div>

        <!-- Menu bawah (ponsel): pintasan ke beranda, daftar menu, pencarian, keranjang, dan WhatsApp toko -->
        <nav class="border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)] md:hidden" aria-label="Menu bawah" data-testid="menu-bawah">
            <ul class="mx-auto grid max-w-3xl" :class="phoneDigits ? 'grid-cols-5' : 'grid-cols-4'">
                <li>
                    <button
                        type="button"
                        class="flex min-h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] font-semibold focus:outline-none focus-visible:bg-violet-50"
                        :class="bottomNavActive === 'beranda' ? 'text-violet-700' : 'text-slate-500'"
                        :aria-current="bottomNavActive === 'beranda' ? 'page' : undefined"
                        @click="goHome"
                    >
                        <Home class="h-5 w-5" /> Beranda
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        class="flex min-h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] font-semibold focus:outline-none focus-visible:bg-violet-50"
                        :class="bottomNavActive === 'menu' ? 'text-violet-700' : 'text-slate-500'"
                        :aria-current="bottomNavActive === 'menu' ? 'page' : undefined"
                        @click="goMenu"
                    >
                        <Utensils class="h-5 w-5" /> Menu
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        class="flex min-h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] font-semibold focus:outline-none focus-visible:bg-violet-50"
                        :class="bottomNavActive === 'cari' ? 'text-violet-700' : 'text-slate-500'"
                        :aria-current="bottomNavActive === 'cari' ? 'page' : undefined"
                        @click="goSearch"
                    >
                        <Search class="h-5 w-5" /> Cari
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        class="flex min-h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] font-semibold focus:outline-none focus-visible:bg-violet-50 text-slate-500"
                        :aria-label="cartCount > 0 ? `Keranjang, ${cartCount} item` : 'Keranjang, kosong'"
                        @click="cartOpen = true"
                    >
                        <span class="relative">
                            <ShoppingCart class="h-5 w-5" :class="cartCount > 0 ? 'text-violet-700' : ''" />
                            <span
                                v-if="cartCount > 0"
                                class="absolute -top-1.5 -right-2.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-violet-600 px-1 text-[10px] leading-none font-bold text-white"
                                aria-hidden="true"
                                >{{ cartCount > 99 ? '99+' : cartCount }}</span
                            >
                        </span>
                        Keranjang
                    </button>
                </li>
                <li v-if="phoneDigits">
                    <a
                        :href="`https://wa.me/${waNumber}`"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="flex min-h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] font-semibold focus:outline-none focus-visible:bg-violet-50 text-slate-500"
                    >
                        <MessageCircle class="h-5 w-5" /> Hubungi
                    </a>
                </li>
            </ul>
        </nav>
        </div>

        <!-- Cart Drawer -->
        <div
            v-if="cartOpen"
            class="fixed inset-0 z-40 bg-black/40"
            @click.self="cartOpen = false"
        >
            <div class="absolute bottom-0 inset-x-0 bg-white rounded-t-3xl max-h-[85vh] flex flex-col">
                <div class="p-4 border-b border-slate-100 flex items-center justify-between">
                    <h2 class="font-black text-slate-900 text-base">Pesanan Anda</h2>
                    <button @click="cartOpen = false" class="flex h-9 w-9 items-center justify-center rounded-xl hover:bg-slate-100">
                        <X class="h-5 w-5 text-slate-500" />
                    </button>
                </div>

                <div :class="isDelivery ? 'min-h-0 flex-1 overflow-y-auto' : 'contents'">
                <div :class="isDelivery ? 'space-y-3 p-4' : 'flex-1 overflow-y-auto p-4 space-y-3'">
                    <div v-if="cart.length === 0" class="text-center py-10">
                        <p class="text-sm text-slate-400">Keranjang kosong</p>
                    </div>
                    <div
                        v-for="item in cart"
                        :key="item.product.id"
                        class="flex items-center gap-3 rounded-2xl border border-slate-100 p-3"
                    >
                        <div class="h-14 w-14 rounded-xl bg-slate-50 overflow-hidden shrink-0">
                            <img v-if="item.product.image" :src="item.product.image" class="h-full w-full object-cover" />
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="font-bold text-slate-900 text-sm truncate">{{ item.product.name }}</p>
                            <p class="text-xs text-slate-400">{{ formatPrice(item.product.price) }}</p>
                            <div class="flex items-center gap-2 mt-1">
                                <button @click="decrement(item.product.id)" class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 hover:bg-slate-200">
                                    <Minus class="h-3.5 w-3.5" />
                                </button>
                                <span class="text-sm font-bold text-slate-900 w-6 text-center">{{ item.quantity }}</span>
                                <button @click="increment(item.product.id)" class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 hover:bg-slate-200">
                                    <Plus class="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </div>
                        <p class="font-black text-violet-700 text-sm shrink-0">{{ formatPrice(item.product.price * item.quantity) }}</p>
                    </div>
                </div>

                <div v-if="cart.length > 0" class="p-4 border-t border-slate-100 space-y-3">
                    <!-- Pesan antar: data penerima dan alamat wajib diisi -->
                    <template v-if="isDelivery">
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label for="delivery_name" class="text-xs font-bold text-slate-600">Nama penerima</label>
                                <input
                                    id="delivery_name"
                                    v-model="customerName"
                                    type="text"
                                    autocomplete="name"
                                    placeholder="Nama Anda"
                                    class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                                />
                            </div>
                            <div>
                                <label for="delivery_phone" class="text-xs font-bold text-slate-600">Nomor HP</label>
                                <input
                                    id="delivery_phone"
                                    v-model="recipientPhone"
                                    type="tel"
                                    inputmode="tel"
                                    autocomplete="tel"
                                    placeholder="08xxxxxxxxxx"
                                    class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                                />
                            </div>
                        </div>
                        <div>
                            <div class="flex items-center justify-between gap-2">
                                <label for="delivery_address" class="text-xs font-bold text-slate-600">Alamat pengantaran</label>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-bold text-violet-700 hover:bg-violet-50"
                                    @click="mapOpen = true"
                                >
                                    <MapPin class="h-3.5 w-3.5" /> {{ deliveryPoint ? 'Ubah titik peta' : 'Pilih di peta' }}
                                </button>
                            </div>
                            <textarea
                                id="delivery_address"
                                v-model="deliveryAddress"
                                rows="2"
                                maxlength="500"
                                autocomplete="street-address"
                                placeholder="Jalan, nomor rumah, dan patokan"
                                class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                            />
                            <div v-if="deliveryPoint" class="mt-1.5 space-y-1.5" aria-live="polite">
                                <p class="flex items-center gap-1.5 text-xs text-emerald-700">
                                    <Check class="h-3.5 w-3.5 shrink-0" />
                                    <span class="min-w-0 flex-1">
                                        <template v-if="addressLookup === 'loading'">Titik peta tersimpan. Mencari alamatnya…</template>
                                        <template v-else-if="addressLookup === 'not_found'">Titik peta tersimpan. Alamatnya tidak ditemukan otomatis, tulis sendiri di atas.</template>
                                        <template v-else>Titik peta tersimpan. Lengkapi nomor rumah dan patokan bila belum ada.</template>
                                    </span>
                                    <button type="button" class="shrink-0 font-bold text-slate-500 hover:text-slate-700" @click="clearDeliveryPoint">Hapus titik</button>
                                </p>
                                <div v-if="suggestedAddress" class="rounded-xl bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                    <p>Alamat menurut peta: <span class="font-semibold text-slate-800">{{ suggestedAddress }}</span></p>
                                    <button type="button" class="mt-1 font-bold text-violet-700 hover:underline" @click="applySuggestedAddress">Pakai alamat ini</button>
                                </div>
                            </div>
                        </div>
                        <div>
                            <label for="delivery_notes" class="text-xs font-bold text-slate-600">Catatan untuk toko (opsional)</label>
                            <input
                                id="delivery_notes"
                                v-model="deliveryNotes"
                                type="text"
                                maxlength="500"
                                placeholder="Contoh: titip di pos satpam"
                                class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                            />
                        </div>
                    </template>
                    <div v-else>
                        <label class="text-xs font-bold text-slate-600">Nama Pemesan (opsional)</label>
                        <input
                            v-model="customerName"
                            type="text"
                            placeholder="Nama Anda"
                            class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                        />
                    </div>

                    <div>
                        <label class="text-xs font-bold text-slate-600">Metode Pembayaran</label>
                        <div class="mt-1 grid grid-cols-2 gap-2">
                            <button
                                v-for="method in availablePaymentMethods"
                                :key="method.type"
                                type="button"
                                @click="selectedPaymentMethod = method.type"
                                :class="[
                                    'flex items-center justify-center gap-1.5 rounded-xl border px-3 py-2.5 text-sm font-semibold transition',
                                    selectedPaymentMethod === method.type
                                        ? 'border-violet-600 bg-violet-50 text-violet-700'
                                        : 'border-slate-200 text-slate-600 hover:bg-slate-50',
                                ]"
                            >
                                <Banknote v-if="method.type === 'cash'" class="h-4 w-4" />
                                <QrCode v-else-if="method.type === 'qris'" class="h-4 w-4" />
                                <Building v-else class="h-4 w-4" />
                                {{ method.label }}
                            </button>
                        </div>

                        <!-- Detail metode yang dipilih -->
                        <div v-if="selectedMethod" class="mt-2 rounded-xl bg-slate-50 border border-slate-100 p-3 space-y-2">
                            <!-- QRIS: tampilkan gambar -->
                            <div v-if="selectedMethod.type === 'qris' && selectedMethod.image_url" class="flex justify-center">
                                <img :src="selectedMethod.image_url" alt="QRIS" class="h-40 w-40 object-contain rounded-lg border border-slate-200 bg-white p-1" />
                            </div>
                            <!-- Transfer Bank: tampilkan info rekening -->
                            <div v-if="selectedMethod.type === 'bank_transfer' && selectedMethod.bank_name" class="space-y-0.5">
                                <p class="text-xs text-slate-500">Transfer ke:</p>
                                <p class="text-sm font-bold text-slate-800">{{ selectedMethod.bank_name }}</p>
                                <p class="text-sm font-mono font-bold text-violet-700">{{ selectedMethod.account_number }}</p>
                                <p class="text-xs text-slate-500">a.n. {{ selectedMethod.account_name }}</p>
                            </div>
                            <!-- Instruksi -->
                            <p v-if="selectedMethod.instructions" class="text-xs text-slate-500">{{ selectedMethod.instructions }}</p>
                        </div>
                    </div>

                    <div v-if="isDelivery" class="space-y-1 text-sm text-slate-500">
                        <div class="flex items-center justify-between">
                            <span>Subtotal</span>
                            <span class="text-slate-700">{{ formatPrice(cartSubtotal) }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Ongkir</span>
                            <span class="text-slate-700">{{ deliveryFee > 0 ? formatPrice(deliveryFee) : 'Gratis' }}</span>
                        </div>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-sm font-bold text-slate-500">Total</span>
                        <span class="font-black text-slate-900 text-lg">{{ formatPrice(cartTotal) }}</span>
                    </div>
                    <p v-if="formError" role="alert" class="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700">{{ formError }}</p>
                    <button
                        @click="submitOrder"
                        :disabled="submitting"
                        class="w-full rounded-2xl bg-violet-600 px-5 py-4 text-white font-bold text-sm disabled:opacity-50"
                    >
                        {{ submitting ? 'Memproses...' : 'Konfirmasi Pesanan' }}
                    </button>
                </div>
                </div>
            </div>
        </div>

        <AddressMapPicker v-if="mapOpen" :initial="deliveryPoint" @close="mapOpen = false" @confirm="onPointConfirmed" />

        <!-- Product Detail Bottom Sheet -->
        <div
            v-if="selectedProduct"
            class="fixed inset-0 z-40 bg-black/40"
            @click.self="closeProduct"
        >
            <div class="absolute bottom-0 inset-x-0 bg-white rounded-t-3xl max-h-[85vh] overflow-y-auto">
                <div class="aspect-video w-full bg-slate-50 overflow-hidden">
                    <img
                        v-if="selectedProduct.image"
                        :src="selectedProduct.image"
                        class="h-full w-full object-cover"
                    />
                    <div v-else class="h-full w-full flex items-center justify-center">
                        <Utensils class="h-16 w-16 text-slate-200" />
                    </div>
                </div>
                <div class="p-5">
                    <h2 class="font-black text-slate-900 text-lg">{{ selectedProduct.name }}</h2>
                    <p class="text-xs text-slate-400 mt-1">{{ selectedProduct.description || 'Tidak ada deskripsi' }}</p>
                    <p class="font-black text-violet-700 text-xl mt-3">{{ formatPrice(selectedProduct.price) }}</p>

                    <div class="mt-4">
                        <label class="text-xs font-bold text-slate-600">Catatan (opsional)</label>
                        <input
                            v-model="selectedNotes"
                            type="text"
                            placeholder="Contoh: tidak pedas, tanpa bawang"
                            class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-violet-300"
                        />
                    </div>

                    <button
                        @click="confirmAddFromDetail"
                        class="mt-5 w-full rounded-2xl bg-violet-600 px-5 py-4 text-white font-bold text-sm flex items-center justify-center gap-2"
                    >
                        <Plus class="h-4 w-4" />
                        Tambah ke Pesanan · {{ formatPrice(selectedProduct.price) }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>