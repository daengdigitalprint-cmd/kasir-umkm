<script setup lang="ts">
/**
 * Ajakan produk pertama untuk toko baru (dashboard).
 *
 * Data produksi Des 2026: 34 dari 72 pemilik yang membuat toko tidak pernah menambah
 * produk. Formulir lengkap punya banyak isian wajib, jadi di sini cukup nama + harga,
 * atau satu ketukan untuk mengisi produk contoh. Keduanya langsung membuka kasir.
 */
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Link, useForm } from '@inertiajs/vue3';
import { Loader2, PackagePlus, Sparkles } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{
    /** Tampilkan kartu ajakan di dashboard (toko belum punya produk). */
    showCard: boolean;
    quickEnabled: boolean;
    samplesAvailable: boolean;
    unit: string;
}>();

const open = defineModel<boolean>('open', { default: false });

const quickForm = useForm({ name: '', price: '' as string | number });
const sampleForm = useForm({});

const busy = computed(() => quickForm.processing || sampleForm.processing);

function submitQuick() {
    quickForm.post('/products/quick', { preserveScroll: true });
}

function submitSamples() {
    sampleForm.post('/products/sample-starter', { preserveScroll: true });
}
</script>

<template>
    <div
        v-if="props.showCard"
        class="mb-4 flex flex-col gap-3 rounded-2xl border border-indigo-200 bg-indigo-50 p-4 sm:flex-row sm:items-center sm:justify-between"
    >
        <div class="flex items-start gap-3">
            <PackagePlus class="mt-0.5 h-6 w-6 shrink-0 text-indigo-600" />
            <div>
                <p class="font-semibold text-slate-900">Toko Anda belum punya produk</p>
                <p class="text-sm text-slate-600">Tambahkan satu produk, lalu coba transaksi pertama di kasir. Cukup nama dan harga.</p>
            </div>
        </div>
        <Button class="shrink-0" @click="open = true">Tambah produk pertama</Button>
    </div>

    <Dialog :open="open" @update:open="open = $event">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Tambah produk pertama</DialogTitle>
                <DialogDescription>
                    Cukup nama dan harga untuk mulai berjualan. Stok, modal, dan foto bisa dilengkapi nanti di menu Produk.
                </DialogDescription>
            </DialogHeader>

            <form v-if="props.quickEnabled" class="mt-2 space-y-4" @submit.prevent="submitQuick">
                <div class="space-y-1.5">
                    <Label for="first-product-name">Nama produk</Label>
                    <Input id="first-product-name" v-model="quickForm.name" placeholder="Contoh: Es Teh Manis" autocomplete="off" required />
                    <InputError :message="quickForm.errors.name" />
                </div>
                <div class="space-y-1.5">
                    <Label for="first-product-price">Harga jual (Rp per {{ props.unit }})</Label>
                    <Input
                        id="first-product-price"
                        v-model="quickForm.price"
                        type="number"
                        inputmode="numeric"
                        min="0"
                        step="any"
                        placeholder="Contoh: 5000"
                        required
                    />
                    <InputError :message="quickForm.errors.price" />
                </div>
                <Button type="submit" class="w-full" :disabled="busy">
                    <Loader2 v-if="quickForm.processing" class="mr-2 h-4 w-4 animate-spin" />
                    Simpan &amp; coba jual
                </Button>
            </form>

            <div v-if="props.samplesAvailable" class="space-y-2">
                <div v-if="props.quickEnabled" class="flex items-center gap-3 text-xs text-slate-400">
                    <span class="h-px flex-1 bg-slate-200" />atau<span class="h-px flex-1 bg-slate-200" />
                </div>
                <Button type="button" variant="outline" class="w-full" :disabled="busy" @click="submitSamples">
                    <Loader2 v-if="sampleForm.processing" class="mr-2 h-4 w-4 animate-spin" />
                    <Sparkles v-else class="mr-2 h-4 w-4" />
                    Isi contoh produk
                </Button>
                <p class="text-center text-xs text-slate-500">Menambah beberapa produk contoh yang bisa diubah atau dihapus kapan saja.</p>
            </div>

            <div class="mt-1 flex items-center justify-between text-sm">
                <Link href="/products/create" class="font-medium text-indigo-600 hover:underline">Pakai formulir lengkap</Link>
                <button type="button" class="text-slate-500 hover:text-slate-700" @click="open = false">Nanti saja</button>
            </div>
        </DialogContent>
    </Dialog>
</template>
