<script setup lang="ts">
/**
 * Pemilih titik alamat di peta (Leaflet + OpenStreetMap) untuk form pesan antar.
 * Pin diam di tengah layar dan petanya yang digeser, seperti aplikasi ojek online:
 * lebih mudah di ponsel daripada menyeret penanda kecil.
 *
 * Komponen ini dimuat malas oleh pemakainya (defineAsyncComponent) supaya pustaka peta
 * tidak ikut memberatkan halaman menu bagi pembeli yang tidak membukanya.
 */
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { LocateFixed, MapPin, X } from 'lucide-vue-next';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

type Point = { lat: number; lng: number };

const props = defineProps<{ initial?: Point | null }>();
const emit = defineEmits<{ close: []; confirm: [point: Point] }>();

/** Di bawah tingkat ini satu layar memuat beberapa blok rumah: titiknya belum cukup tepat untuk kurir. */
const MIN_ZOOM_TO_CONFIRM = 16;
const INDONESIA = { lat: -2.5, lng: 118, zoom: 5 };

const mapEl = ref<HTMLDivElement | null>(null);
const zoom = ref(INDONESIA.zoom);
const locating = ref(false);
const locateMessage = ref('');
let map: L.Map | null = null;

const canConfirm = () => zoom.value >= MIN_ZOOM_TO_CONFIRM;

function locate() {
    if (!map) return;
    if (!navigator.geolocation) {
        locateMessage.value = 'Perangkat ini tidak mendukung deteksi lokasi. Geser peta ke alamat Anda.';
        return;
    }
    locating.value = true;
    locateMessage.value = '';
    navigator.geolocation.getCurrentPosition(
        (position) => {
            locating.value = false;
            map?.setView([position.coords.latitude, position.coords.longitude], 18);
        },
        (error) => {
            locating.value = false;
            locateMessage.value =
                error.code === error.PERMISSION_DENIED
                    ? 'Izin lokasi ditolak. Geser dan perbesar peta sampai ke alamat Anda.'
                    : 'Lokasi tidak terdeteksi. Geser dan perbesar peta sampai ke alamat Anda.';
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 },
    );
}

function confirm() {
    if (!map || !canConfirm()) return;
    const center = map.getCenter().wrap();
    emit('confirm', { lat: Number(center.lat.toFixed(7)), lng: Number(center.lng.toFixed(7)) });
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') emit('close');
}

onMounted(async () => {
    await nextTick();
    if (!mapEl.value) return;

    const start = props.initial ? { ...props.initial, zoom: 18 } : INDONESIA;
    map = L.map(mapEl.value, { zoomControl: true }).setView([start.lat, start.lng], start.zoom);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    }).addTo(map);
    zoom.value = map.getZoom();
    map.on('zoomend', () => {
        zoom.value = map?.getZoom() ?? zoom.value;
    });
    // Lembar dialog baru selesai tampil: ukur ulang supaya ubin peta mengisi seluruh area.
    setTimeout(() => map?.invalidateSize(), 150);

    if (!props.initial) locate();
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    map?.remove();
    map = null;
});
</script>

<template>
    <div class="fixed inset-0 z-50 bg-black/50" role="dialog" aria-modal="true" aria-labelledby="map-picker-title" @click.self="emit('close')">
        <div class="absolute inset-x-0 bottom-0 mx-auto flex h-[92dvh] w-full max-w-3xl flex-col overflow-hidden rounded-t-3xl bg-white">
            <div class="flex items-center justify-between gap-3 border-b border-slate-100 p-4">
                <div class="min-w-0">
                    <h2 id="map-picker-title" class="text-base font-black text-slate-900">Pilih titik alamat</h2>
                    <p class="text-xs text-slate-500">Geser peta sampai pin tepat di lokasi pengantaran.</p>
                </div>
                <button type="button" aria-label="Tutup peta" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl hover:bg-slate-100" @click="emit('close')">
                    <X class="h-5 w-5 text-slate-500" />
                </button>
            </div>

            <!-- isolate: lapisan Leaflet (z-index sampai 1000) tidak menimpa pin dan tombol di atasnya. -->
            <div class="relative isolate min-h-0 flex-1">
                <div ref="mapEl" class="z-0 h-full w-full" aria-label="Peta untuk memilih titik alamat"></div>
                <div class="pointer-events-none absolute left-1/2 top-1/2 z-10 -translate-x-1/2 -translate-y-full">
                    <MapPin class="h-10 w-10 fill-violet-600 text-white drop-shadow-md" stroke-width="1.5" />
                </div>
                <button
                    type="button"
                    :disabled="locating"
                    class="absolute bottom-4 right-3 z-10 flex items-center gap-2 rounded-full bg-white px-4 py-2.5 text-sm font-bold text-slate-800 shadow-lg ring-1 ring-slate-200 disabled:opacity-60"
                    @click="locate"
                >
                    <LocateFixed class="h-4 w-4 text-violet-600" />
                    {{ locating ? 'Mencari lokasi…' : 'Lokasi saya' }}
                </button>
            </div>

            <div class="space-y-2 border-t border-slate-100 p-4">
                <p v-if="locateMessage" role="status" class="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ locateMessage }}</p>
                <p v-else-if="!canConfirm()" role="status" class="text-xs text-slate-500">Perbesar peta sampai bangunan tujuan terlihat, lalu letakkan pin di atasnya.</p>
                <button
                    type="button"
                    :disabled="!canConfirm()"
                    class="w-full rounded-2xl bg-violet-600 px-5 py-3.5 text-sm font-bold text-white disabled:opacity-40"
                    @click="confirm"
                >
                    Pakai titik ini
                </button>
            </div>
        </div>
    </div>
</template>
