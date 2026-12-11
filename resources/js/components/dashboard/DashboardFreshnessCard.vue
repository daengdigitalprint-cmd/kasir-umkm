<script setup lang="ts">
/** Dasbor toko ikan: produk yang harus habis hari ini atau sudah lewat umur jualnya. */
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Fish } from 'lucide-vue-next';

defineProps<{
    items?: Array<{
        product_id: number;
        name: string;
        unit: string | null;
        stock: number;
        status: 'today' | 'expired';
        age_days: number;
        fresh_days: number;
    }>;
}>();

const fmtQty = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
</script>

<template>
    <Card v-if="(items ?? []).length > 0" class="rounded-[16px] border-0 shadow-lg">
        <CardHeader class="pb-3">
            <div class="flex items-center gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-amber-500/10">
                    <Fish class="h-5 w-5 text-amber-600" />
                </div>
                <div class="min-w-0 flex-1">
                    <CardTitle class="text-base font-bold text-gray-900">Kesegaran Stok</CardTitle>
                    <CardDescription class="text-xs text-gray-500">Harus habis hari ini atau sudah lewat umur jual</CardDescription>
                </div>
                <Badge variant="destructive" class="flex h-6 min-w-6 items-center justify-center rounded-full px-1.5 text-xs">
                    {{ (items ?? []).length }}
                </Badge>
            </div>
        </CardHeader>
        <CardContent class="space-y-1.5 pt-0">
            <div
                v-for="item in items"
                :key="item.product_id"
                class="flex items-center gap-3 rounded-xl border p-2.5"
                :class="item.status === 'expired' ? 'border-red-100 bg-red-50/70' : 'border-amber-100 bg-amber-50/70'"
            >
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm leading-snug font-medium text-gray-900">{{ item.name }}</p>
                    <p class="mt-0.5 text-xs text-gray-500">
                        Sisa {{ fmtQty(item.stock) }} {{ item.unit ?? '' }} · hari ke-{{ item.age_days + 1 }} dari {{ item.fresh_days }}
                    </p>
                </div>
                <span
                    class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold"
                    :class="item.status === 'expired' ? 'bg-red-600 text-white' : 'bg-amber-400 text-amber-950'"
                >
                    {{ item.status === 'expired' ? 'Lewat' : 'Jual hari ini' }}
                </span>
            </div>
        </CardContent>
    </Card>
</template>
