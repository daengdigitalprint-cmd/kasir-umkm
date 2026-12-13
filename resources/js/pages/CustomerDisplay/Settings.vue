<script setup lang="ts">
/**
 * Layar Pelanggan — halaman pengaturan tampilan dan cara pasang.
 * Fiturnya dinyalakan di Pengaturan → Fitur; di sini hanya tampilan dan tautannya.
 * Kasir bisa membuka layar & menyalin tautan; mengubah pengaturan hanya untuk pemilik/admin.
 */
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AdminLayout from '@/layouts/AdminLayout.vue';
import { ACCENT_PRESETS, DEFAULT_ACCENT } from '@/lib/accentPalette';
import { confirmDialog, toastSuccess, toastWarning } from '@/lib/swal';
import { Link, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, ExternalLink, ImagePlus, Monitor, MonitorSmartphone, RefreshCw, Settings2, Tablet, Trash2 } from 'lucide-vue-next';
import QRCode from 'qrcode';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

interface DisplaySettings {
    enabled: boolean;
    url: string;
    welcome: string;
    tagline: string;
    thanks: string;
    default_welcome: string;
    default_thanks: string;
    banners: { id: string; url: string }[];
    banner_seconds: number;
    layout: string;
    accent_color: string | null;
    show_qris: boolean;
    has_qris_image: boolean;
    banner_limits: { max: number; width: number; height: number; max_mb: number };
}

const props = defineProps<{
    display: DisplaySettings;
    registerId: number;
    canManage: boolean;
}>();

const form = useForm({
    welcome: props.display.welcome,
    tagline: props.display.tagline,
    thanks: props.display.thanks,
    banner_seconds: props.display.banner_seconds,
    layout: props.display.layout,
    accent_color: props.display.accent_color ?? '',
    show_qris: props.display.show_qris,
    banners: [] as File[],
    remove_banners: [] as string[],
});

// ── Tata letak saat ada belanjaan ──
const LAYOUTS = [
    { key: 'minimarket', name: 'Minimarket', hint: 'Promo besar di kiri, belanjaan dan total di kanan.' },
    { key: 'minimarket2', name: 'Minimarket · 2 gambar', hint: 'Dua gambar promo sekaligus di kiri, belanjaan di kanan.' },
    { key: 'klasik', name: 'Klasik', hint: 'Belanjaan di kiri, total besar dan banner kecil di kanan.' },
    { key: 'fokus', name: 'Fokus belanja', hint: 'Belanjaan dan total saja, tanpa gambar promo.' },
] as const;
const layoutNote = computed(() => {
    if (form.layout === 'minimarket') return 'Gambar ditampilkan utuh di bidang kiri. Gambar mendatar, persegi, maupun tegak semuanya cocok.';
    if (form.layout === 'minimarket2')
        return 'Butuh minimal 2 banner; gambar mendatar paling pas. Dengan 1 banner, tampil sebagai satu gambar besar.';
    if (form.layout === 'klasik') return 'Banner mendatar tampil kecil di bawah total.';
    return 'Banner hanya tampil layar penuh saat kasir sedang kosong.';
});

// ── Banner ──
const limits = computed(() => props.display.banner_limits);
const previews = ref<string[]>([]);
const bannerNotice = ref('');
const savedBanners = computed(() => props.display.banners.filter((b) => !form.remove_banners.includes(b.id)));
const bannerCount = computed(() => savedBanners.value.length + form.banners.length);
const slotsLeft = computed(() => Math.max(0, limits.value.max - bannerCount.value));

function clearPreviews() {
    previews.value.forEach((url) => URL.revokeObjectURL(url));
    previews.value = [];
}

function onPickBanners(event: Event) {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);
    input.value = '';
    bannerNotice.value = '';

    const maxBytes = limits.value.max_mb * 1024 * 1024;
    const ok = picked.filter((file) => file.size <= maxBytes);
    const skippedSize = picked.length - ok.length;
    const accepted = ok.slice(0, slotsLeft.value);
    const skippedSlot = ok.length - accepted.length;

    for (const file of accepted) {
        form.banners.push(file);
        previews.value.push(URL.createObjectURL(file));
    }

    const notes: string[] = [];
    if (skippedSize > 0) notes.push(`${skippedSize} gambar dilewati karena lebih besar dari ${limits.value.max_mb} MB`);
    if (skippedSlot > 0) notes.push(`${skippedSlot} gambar dilewati karena banner paling banyak ${limits.value.max}`);
    bannerNotice.value = notes.join('; ');
}

function removeNewBanner(index: number) {
    URL.revokeObjectURL(previews.value[index]);
    previews.value.splice(index, 1);
    form.banners.splice(index, 1);
}

onBeforeUnmount(clearPreviews);

// ── Simpan ──
const dirty = computed(() => form.isDirty);

function save() {
    form.post('/pos/customer-display', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            clearPreviews();
            form.banners = [];
            form.remove_banners = [];
            form.defaults();
            previewKey.value += 1;
        },
    });
}

// ── Tautan + QR ──
const registerUrl = computed(() => `${props.display.url}?k=${props.registerId}`);
const qr = ref('');
watch(
    () => props.display.url,
    async (url) => {
        try {
            qr.value = await QRCode.toDataURL(url, { margin: 1, width: 360, errorCorrectionLevel: 'M' });
        } catch {
            qr.value = '';
        }
    },
    { immediate: true },
);

async function copyLink() {
    try {
        await navigator.clipboard.writeText(props.display.url);
        toastSuccess('Tautan disalin');
    } catch {
        toastWarning('Tautan tidak bisa disalin otomatis. Salin manual dari kotak tautan.');
    }
}

function openDisplay() {
    const win = window.open(registerUrl.value, 'kasir-layar-pelanggan', 'popup,width=1280,height=720');
    if (!win) toastWarning('Jendela diblokir browser. Izinkan pop-up untuk situs ini, lalu coba lagi.', 6000);
}

async function regenerate() {
    const yes = await confirmDialog(
        'Ganti tautan layar?',
        'Layar yang sedang terbuka dengan tautan lama akan berhenti menampilkan belanjaan. Buka ulang dengan tautan baru setelah ini.',
        { confirmText: 'Ya, ganti tautan' },
    );
    if (yes) router.post('/pos/customer-display/regenerate', {}, { preserveScroll: true });
}

// ── Pratinjau ──
const previewKey = ref(0);
/** Tata letak yang sedang dipilih langsung dicoba di pratinjau, sebelum disimpan. */
const previewUrl = computed(() => `${props.display.url}?demo=1&layout=${form.layout}&v=${previewKey.value}`);
const accent = computed(() => form.accent_color || DEFAULT_ACCENT);
</script>

<template>
    <AdminLayout title="Layar Pelanggan">
        <div class="space-y-6" data-testid="customer-display-settings">
            <!-- Status -->
            <div class="flex flex-col gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:flex-row sm:items-center">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-violet-100 text-violet-700">
                    <MonitorSmartphone class="h-6 w-6" />
                </div>
                <div class="min-w-0 flex-1">
                    <h2 class="text-lg font-black text-slate-900">Layar Pelanggan</h2>
                    <p class="mt-0.5 text-sm text-slate-600">
                        Layar kedua yang menghadap pembeli: belanjaan dan total tampil saat kasir memasukkan barang, kembalian tampil saat membayar,
                        dan banner promo berputar saat kasir sedang kosong.
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-3">
                    <span
                        class="rounded-full px-3 py-1 text-xs font-bold"
                        :class="display.enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'"
                        data-testid="cd-status"
                    >
                        {{ display.enabled ? 'Aktif' : 'Belum aktif' }}
                    </span>
                </div>
            </div>

            <!-- Belum aktif: saklarnya ada di Pengaturan → Fitur -->
            <div
                v-if="!display.enabled"
                class="flex flex-col gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-5 sm:flex-row sm:items-center"
                data-testid="cd-inactive"
            >
                <div class="min-w-0 flex-1">
                    <p class="font-bold text-amber-950">Aktifkan dulu di Pengaturan → Fitur</p>
                    <p class="mt-1 text-sm text-amber-900">
                        <template v-if="canManage">
                            Nyalakan saklar <strong>Layar Pelanggan</strong> pada kelompok "Pelanggan &amp; promo". Setelah itu halaman ini
                            menampilkan tautan layar, banner, dan pengaturan tampilannya.
                        </template>
                        <template v-else
                            >Minta pemilik atau admin toko menyalakan saklar <strong>Layar Pelanggan</strong> di Pengaturan → Fitur.</template
                        >
                    </p>
                </div>
                <Button v-if="canManage" class="shrink-0 rounded-xl" as-child data-testid="cd-go-features">
                    <Link href="/settings/store/fitur"><Settings2 class="mr-1.5 h-4 w-4" /> Buka Pengaturan Fitur</Link>
                </Button>
            </div>

            <!-- Cara pasang -->
            <div v-if="display.enabled" class="grid gap-4 lg:grid-cols-2">
                <div class="flex flex-col rounded-2xl border border-slate-200 bg-white p-5">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-700">
                            <Monitor class="h-5 w-5" />
                        </div>
                        <div>
                            <h3 class="font-bold text-slate-900">Monitor kedua di komputer kasir</h3>
                            <p class="text-xs text-slate-500">Tersambung langsung, tetap jalan walau internet putus</p>
                        </div>
                    </div>
                    <ol class="mt-4 list-decimal space-y-1.5 pl-5 text-sm text-slate-700">
                        <li>Colok monitor kedua ke komputer kasir (mode "Extend/Perluas").</li>
                        <li>Tekan tombol di bawah, atau ikon layar di pojok kanan atas halaman POS.</li>
                        <li>Geser jendelanya ke monitor kedua, lalu tekan <strong>Layar penuh</strong>.</li>
                    </ol>
                    <div class="mt-auto pt-4">
                        <Button class="w-full rounded-xl sm:w-auto" data-testid="cd-open" @click="openDisplay">
                            <ExternalLink class="mr-1.5 h-4 w-4" /> Buka layar pelanggan
                        </Button>
                    </div>
                </div>

                <div class="flex flex-col rounded-2xl border border-slate-200 bg-white p-5">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-700">
                            <Tablet class="h-5 w-5" />
                        </div>
                        <div>
                            <h3 class="font-bold text-slate-900">Tablet atau HP terpisah</h3>
                            <p class="text-xs text-slate-500">Tanpa login, cukup buka tautan. Butuh internet di kedua perangkat</p>
                        </div>
                    </div>
                    <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-start">
                        <img
                            v-if="qr"
                            :src="qr"
                            alt="Kode QR tautan layar pelanggan"
                            class="h-32 w-32 shrink-0 self-center rounded-xl border border-slate-200 sm:self-start"
                        />
                        <div class="min-w-0 flex-1 space-y-3">
                            <p class="text-sm text-slate-700">Pindai kode QR dengan tablet, atau ketik tautan ini di browsernya:</p>
                            <p class="rounded-lg bg-slate-50 px-3 py-2 font-mono text-xs break-all text-slate-700" data-testid="cd-url">
                                {{ display.url }}
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <Button size="sm" variant="outline" class="rounded-lg" @click="copyLink"><Copy class="mr-1 h-4 w-4" /> Salin</Button>
                                <Button
                                    v-if="canManage"
                                    size="sm"
                                    variant="outline"
                                    class="rounded-lg"
                                    data-testid="cd-regenerate"
                                    @click="regenerate"
                                >
                                    <RefreshCw class="mr-1 h-4 w-4" /> Ganti tautan
                                </Button>
                            </div>
                        </div>
                    </div>
                    <p class="mt-4 text-xs text-slate-500">
                        Layar mengikuti kasir yang terakhir aktif. Toko dengan beberapa kasir: buka halaman ini dari akun tiap kasir dan pakai tombol
                        "Buka layar pelanggan" supaya tiap layar mengikuti kasirnya sendiri.
                    </p>
                </div>
            </div>

            <!-- Tampilan -->
            <form
                v-if="canManage && display.enabled"
                class="grid gap-6 rounded-2xl border border-slate-200 bg-white p-5 lg:grid-cols-2"
                @submit.prevent="save"
            >
                <!-- Tata letak -->
                <div class="space-y-3 lg:col-span-2">
                    <div>
                        <h3 class="font-bold text-slate-900">Tata letak saat ada belanjaan</h3>
                        <p class="text-sm text-slate-600">
                            Saat kasir kosong, banner selalu tampil layar penuh. Pilihan ini mengatur susunan layar begitu barang mulai dimasukkan.
                        </p>
                    </div>
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" role="radiogroup" aria-label="Tata letak layar pelanggan">
                        <button
                            v-for="option in LAYOUTS"
                            :key="option.key"
                            type="button"
                            role="radio"
                            :aria-checked="form.layout === option.key"
                            class="rounded-2xl border-2 p-3 text-left transition-colors"
                            :class="
                                form.layout === option.key ? 'border-violet-600 bg-violet-50' : 'border-slate-200 bg-white hover:border-slate-300'
                            "
                            :data-testid="`cd-layout-${option.key}`"
                            @click="form.layout = option.key"
                        >
                            <!-- Skema kecil susunan layar -->
                            <span
                                class="flex aspect-video w-full gap-1 overflow-hidden rounded-lg border border-slate-200 bg-slate-50 p-1"
                                aria-hidden="true"
                            >
                                <template v-if="option.key === 'minimarket' || option.key === 'minimarket2'">
                                    <span class="flex flex-[3] flex-col gap-1">
                                        <span class="flex flex-1 items-center justify-center rounded bg-amber-400/90"
                                            ><ImagePlus class="h-4 w-4 text-white"
                                        /></span>
                                        <span
                                            v-if="option.key === 'minimarket2'"
                                            class="flex flex-1 items-center justify-center rounded bg-teal-500/90"
                                            ><ImagePlus class="h-4 w-4 text-white"
                                        /></span>
                                    </span>
                                    <span class="flex flex-[2] flex-col gap-1">
                                        <span class="flex flex-1 flex-col justify-start gap-1 rounded bg-white p-1">
                                            <span class="h-1 w-full rounded bg-slate-300" /><span class="h-1 w-4/5 rounded bg-slate-300" /><span
                                                class="h-1 w-full rounded bg-slate-300"
                                            />
                                        </span>
                                        <span class="h-1/3 rounded" :style="{ backgroundColor: accent }" />
                                    </span>
                                </template>
                                <template v-else>
                                    <span class="flex flex-[3] flex-col justify-start gap-1 rounded bg-white p-1">
                                        <span class="h-1 w-full rounded bg-slate-300" /><span class="h-1 w-4/5 rounded bg-slate-300" /><span
                                            class="h-1 w-full rounded bg-slate-300"
                                        /><span class="h-1 w-3/5 rounded bg-slate-300" />
                                    </span>
                                    <span class="flex flex-[2] flex-col justify-between gap-1 rounded p-1" :style="{ backgroundColor: accent }">
                                        <span class="h-1.5 w-4/5 rounded bg-white/90" />
                                        <span v-if="option.key === 'klasik'" class="flex h-1/2 items-center justify-center rounded bg-amber-400/90"
                                            ><ImagePlus class="h-3 w-3 text-white"
                                        /></span>
                                    </span>
                                </template>
                            </span>
                            <span class="mt-2 flex items-center gap-1.5 text-sm font-bold text-slate-900">
                                <Check v-if="form.layout === option.key" class="h-4 w-4 shrink-0 text-violet-700" />{{ option.name }}
                            </span>
                            <span class="mt-0.5 block text-xs leading-snug text-slate-500">{{ option.hint }}</span>
                        </button>
                    </div>
                    <p class="text-xs text-slate-500">{{ layoutNote }}</p>
                    <p v-if="form.errors.layout" class="text-xs text-red-600">{{ form.errors.layout }}</p>
                </div>

                <div class="space-y-5">
                    <h3 class="font-bold text-slate-900">Tampilan layar</h3>

                    <div class="space-y-1.5">
                        <Label for="cd-welcome">Sambutan</Label>
                        <Input id="cd-welcome" v-model="form.welcome" maxlength="60" :placeholder="display.default_welcome" />
                        <p v-if="form.errors.welcome" class="text-xs text-red-600">{{ form.errors.welcome }}</p>
                    </div>
                    <div class="space-y-1.5">
                        <Label for="cd-tagline">Kalimat di bawah sambutan</Label>
                        <Input id="cd-tagline" v-model="form.tagline" maxlength="90" placeholder="Mis. Promo beli 2 gratis 1 tiap Jumat" />
                        <p v-if="form.errors.tagline" class="text-xs text-red-600">{{ form.errors.tagline }}</p>
                    </div>
                    <div class="space-y-1.5">
                        <Label for="cd-thanks">Ucapan setelah bayar</Label>
                        <Input id="cd-thanks" v-model="form.thanks" maxlength="60" :placeholder="display.default_thanks" />
                        <p v-if="form.errors.thanks" class="text-xs text-red-600">{{ form.errors.thanks }}</p>
                    </div>

                    <div class="space-y-2">
                        <Label>Warna utama</Label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="preset in ACCENT_PRESETS"
                                :key="preset.hex"
                                type="button"
                                class="flex h-9 w-9 items-center justify-center rounded-full border-2 border-white shadow ring-1 ring-slate-200"
                                :style="{ backgroundColor: preset.hex }"
                                :title="preset.name"
                                @click="form.accent_color = preset.hex === DEFAULT_ACCENT ? '' : preset.hex"
                            >
                                <Check v-if="accent === preset.hex" class="h-4 w-4 text-white" />
                            </button>
                        </div>
                        <p v-if="form.errors.accent_color" class="text-xs text-red-600">{{ form.errors.accent_color }}</p>
                    </div>

                    <label class="flex items-start gap-3 text-sm text-slate-700">
                        <input
                            v-model="form.show_qris"
                            type="checkbox"
                            class="mt-0.5 h-4 w-4 rounded border-slate-300"
                            :disabled="!display.has_qris_image"
                        />
                        <span>
                            <span class="font-semibold text-slate-900">Tampilkan kode QRIS saat bayar non-tunai</span>
                            <span class="block text-xs text-slate-500">
                                {{
                                    display.has_qris_image
                                        ? 'Memakai gambar QRIS toko yang sudah diunggah di pengaturan pembayaran menu digital.'
                                        : 'Belum ada gambar QRIS toko. Unggah di Pengaturan → pembayaran menu digital agar bisa ditampilkan.'
                                }}
                            </span>
                        </span>
                    </label>
                </div>

                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="font-bold text-slate-900">Banner promo</h3>
                        <span class="text-xs font-semibold text-slate-500">{{ bannerCount }} / {{ limits.max }}</span>
                    </div>
                    <p class="text-sm text-slate-600">
                        Tampil layar penuh saat kasir kosong; saat ada belanjaan posisinya mengikuti tata letak di atas. Ukuran terbaik
                        {{ limits.width }} × {{ limits.height }} px (mendatar 16:9), paling besar {{ limits.max_mb }} MB per gambar.
                    </p>

                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <div
                            v-for="banner in savedBanners"
                            :key="banner.id"
                            class="group relative aspect-video overflow-hidden rounded-xl border border-slate-200 bg-slate-100"
                        >
                            <img :src="banner.url" alt="" class="h-full w-full object-cover" />
                            <button
                                type="button"
                                class="absolute top-1.5 right-1.5 flex h-7 w-7 items-center justify-center rounded-full bg-white/95 text-red-600 shadow"
                                title="Hapus banner"
                                @click="form.remove_banners.push(banner.id)"
                            >
                                <Trash2 class="h-3.5 w-3.5" />
                            </button>
                        </div>
                        <div
                            v-for="(url, i) in previews"
                            :key="url"
                            class="relative aspect-video overflow-hidden rounded-xl border-2 border-dashed border-violet-300 bg-slate-100"
                        >
                            <img :src="url" alt="" class="h-full w-full object-cover" />
                            <span class="absolute bottom-1.5 left-1.5 rounded-full bg-violet-600 px-2 py-0.5 text-[10px] font-bold text-white"
                                >Baru</span
                            >
                            <button
                                type="button"
                                class="absolute top-1.5 right-1.5 flex h-7 w-7 items-center justify-center rounded-full bg-white/95 text-red-600 shadow"
                                title="Batalkan"
                                @click="removeNewBanner(i)"
                            >
                                <Trash2 class="h-3.5 w-3.5" />
                            </button>
                        </div>
                        <label
                            v-if="slotsLeft > 0"
                            class="flex aspect-video cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-slate-300 text-slate-500 hover:border-violet-400 hover:text-violet-700"
                        >
                            <ImagePlus class="h-5 w-5" />
                            <span class="text-xs font-semibold">Tambah banner</span>
                            <input
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                multiple
                                class="hidden"
                                data-testid="cd-banner-input"
                                @change="onPickBanners"
                            />
                        </label>
                    </div>
                    <p v-if="bannerNotice" class="text-xs text-amber-700">{{ bannerNotice }}</p>
                    <p v-if="form.errors.banners" class="text-xs text-red-600">{{ form.errors.banners }}</p>

                    <div class="flex items-center gap-3">
                        <Label for="cd-seconds" class="shrink-0">Ganti banner tiap</Label>
                        <Input id="cd-seconds" v-model.number="form.banner_seconds" type="number" min="3" max="60" class="w-20" />
                        <span class="text-sm text-slate-600">detik</span>
                    </div>
                    <p v-if="form.errors.banner_seconds" class="text-xs text-red-600">{{ form.errors.banner_seconds }}</p>
                </div>

                <div class="flex items-center justify-end gap-3 border-t border-slate-100 pt-4 lg:col-span-2">
                    <span v-if="dirty" class="text-xs text-amber-700">Ada perubahan yang belum disimpan</span>
                    <Button type="submit" class="rounded-xl" :disabled="form.processing" data-testid="cd-save">
                        {{ form.processing ? 'Menyimpan…' : 'Simpan tampilan' }}
                    </Button>
                </div>
            </form>

            <!-- Pratinjau -->
            <div v-if="display.enabled" class="rounded-2xl border border-slate-200 bg-white p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-bold text-slate-900">Pratinjau</h3>
                    <p class="text-xs text-slate-500">
                        Contoh berjalan otomatis: banner → belanja → bayar → terima kasih. Tata letak yang dipilih langsung dicoba di sini.
                    </p>
                </div>
                <div class="mx-auto mt-4 aspect-video w-full max-w-3xl overflow-hidden rounded-xl border-4 border-slate-900 bg-slate-900 shadow-lg">
                    <iframe :key="previewUrl" :src="previewUrl" title="Pratinjau layar pelanggan" class="h-full w-full" data-testid="cd-preview" />
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
