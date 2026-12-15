<script setup lang="ts">
/**
 * BarcodeScanner.vue
 *
 * Komponen pemindaian barcode dua mode:
 * 1. Kamera — `BarcodeDetector` bawaan browser bila ada, ZXing sebagai cadangan.
 *    Membaca QR, EAN-13, UPC-A, Code 128, Code 39, Data Matrix.
 * 2. USB Scanner / keyboard wedge — menangkap input keyboard cepat
 *
 * Props:
 *   mode: 'camera' | 'keyboard' | 'both'
 *   active: boolean — aktifkan/nonaktifkan pemindaian
 *   autoStart: boolean — kamera langsung menyala saat komponen dipasang (tanpa
 *       tombol "Scan kamera" di dalam komponen); induk yang memegang buka/tutup.
 *   feedback: 'auto' | 'manual' — 'auto': bunyi/getar/tanda hijau begitu kode
 *       terbaca. 'manual': induk memanggil notify() setelah tahu hasilnya
 *       (mis. produk ditemukan atau tidak).
 *   hint: string — teks bilah bawah tampilan kamera saat menunggu kode
 *       (bawaan: "Arahkan barcode / QR ke dalam kotak").
 *
 * Emits:
 *   scanned(barcode: string) — barcode berhasil terbaca
 *   error(msg: string)       — error kamera atau baca
 *   close()                  — pengguna menutup kamera dari tombol di dalam tampilan
 *
 * Kamera tetap menyala setelah satu kode terbaca (pindai beruntun). Kode yang sama
 * baru diterima lagi setelah keluar dari bidikan, supaya tidak terhitung dobel.
 */
import { createNativeDecoder, createZxingDecoder, STRONG_ECC_FORMATS, type DecodedCode, type FrameDecoder } from '@/lib/barcodeDecoder';
import { primeScanFeedback, scanFeedback, type ScanFeedbackKind } from '@/lib/scanFeedback';
import { Camera, CameraOff, CheckCircle2, Flashlight, FlashlightOff, Keyboard, X, XCircle } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        mode?: 'camera' | 'keyboard' | 'both';
        active?: boolean;
        autoStart?: boolean;
        feedback?: 'auto' | 'manual';
        hint?: string;
    }>(),
    {
        mode: 'both',
        active: true,
        autoStart: false,
        feedback: 'auto',
        hint: '',
    },
);

const emit = defineEmits<{
    scanned: [barcode: string];
    error: [msg: string];
    close: [];
}>();

// ─── State ────────────────────────────────────────────────────────────────────
const showCamera = ref(false);
const cameraLoading = ref(false);
const cameraError = ref('');
const videoRef = ref<HTMLVideoElement | null>(null);
const lastScanned = ref('');
const lastScannedAt = ref(0);

// Keyboard-wedge state
const kwBuffer = ref('');
const kwLastKeyAt = ref(0);
const KW_TIMEOUT_MS = 150; // karakter masuk < 150ms = scanner fisik (diperbesar untuk scanner USB yang lebih lambat)
const KW_MIN_LEN = 4; // panjang minimum barcode valid

// Log audit pemindaian (disimpan di memory, bisa dikirim ke server)
export interface ScanLog {
    timestamp: string;
    barcode: string;
    mode: 'camera' | 'keyboard';
    success: boolean;
    note?: string;
}
const scanLogs = ref<ScanLog[]>([]);

function addLog(barcode: string, mode: 'camera' | 'keyboard', success: boolean, note?: string) {
    scanLogs.value.push({
        timestamp: new Date().toISOString(),
        barcode,
        mode,
        success,
        note,
    });
    // Batasi log di memory: simpan 500 terakhir
    if (scanLogs.value.length > 500) {
        scanLogs.value.splice(0, scanLogs.value.length - 500);
    }
}

/** Ekspor log untuk komponen induk (opsional). */
function getLogs(): ScanLog[] {
    return scanLogs.value;
}

// ─── Anti-duplikat — abaikan barcode sama dalam 1,5 detik ────────────────────
function isDuplicate(barcode: string): boolean {
    const now = Date.now();
    if (barcode === lastScanned.value && now - lastScannedAt.value < 1500) {
        return true;
    }
    lastScanned.value = barcode;
    lastScannedAt.value = now;
    return false;
}

// ─── Validasi format barcode ──────────────────────────────────────────────────
const BARCODE_PATTERN = /^[\x21-\x7E]{4,100}$/; // ASCII printable, 4–100 karakter

function isValidBarcode(raw: string): boolean {
    return BARCODE_PATTERN.test(raw.trim());
}

// ─── Mode Kamera ─────────────────────────────────────────────────────────────
let stream: MediaStream | null = null;
let decoder: FrameDecoder | null = null;
/** Bertambah tiap kamera dibuka/ditutup; putaran pindai lama berhenti sendiri. */
let scanSession = 0;
let frameCanvas: HTMLCanvasElement | null = null;
const cameraReady = ref(false); // true setelah video stream aktif menampilkan frame
/** Mesin pembaca yang sedang dipakai; kosong selagi kamera belum siap. */
const decoderKind = ref<'' | 'native' | 'zxing'>('');

// Bidang pindai = bagian tengah gambar yang terlihat. Lebih sedikit piksel per
// frame (lebih cepat) dan label di tepi/rak sebelah tidak ikut terbaca.
// Nilainya harus sama dengan bingkai bidik di template (inset 7% / 14%).
const SCAN_AREA_WIDTH = 0.86;
const SCAN_AREA_HEIGHT = 0.72;
/** Sisi terpanjang frame yang dikirim ke pembaca; kamera 1080p ke atas dikecilkan. */
const SCAN_MAX_SIDE = 1024;
/** Jeda antar-frame: pembaca bawaan ringan, ZXing butuh napas untuk thread utama. */
const SCAN_GAP_MS = { native: 40, zxing: 30 } as const;
/**
 * Kemiringan frame (radian) yang digilir khusus untuk ZXing.
 *
 * Pencari pola sudut QR di ZXing gagal pada ±1,5% kode untuk satu posisi tertentu
 * (terukur pada 2.800 QR sintetis, dengan atau tanpa TRY_HARDER), dan baru berhasil
 * setelah posisinya sedikit berubah. Kode yang dipegang diam bisa "tidak terbaca"
 * sampai tangan bergeser. Memutar frame beberapa derajat secara bergilir memberi
 * posisi baru tiap frame tanpa menunggu tangan kasir. Frame lurus tetap paling sering.
 */
const ZXING_FRAME_TILTS = [0, 0.06, 0, -0.1, 0, 0.16] as const;

// Senter (hanya bila kamera melaporkan kemampuan torch — umumnya Chrome Android)
const torchSupported = ref(false);
const torchOn = ref(false);

// Tanda visual hasil pindai (hijau/merah) di atas video
const flash = ref<{ kind: ScanFeedbackKind; text: string } | null>(null);
let flashTimer: ReturnType<typeof setTimeout> | null = null;

/** Statistik pemindaian, untuk diagnosis dan pengukuran kecepatan. */
const scanStats = {
    decoder: '' as '' | 'native' | 'zxing',
    frames: 0,
    decodeMsTotal: 0,
    decodeMsMax: 0,
    readyAt: 0,
    firstReadMs: null as number | null,
    width: 0,
    height: 0,
};

/**
 * Tampilkan hasil pindai ke kasir: tanda hijau/merah di atas video + bunyi + getar.
 * Dipanggil induk pada feedback="manual", atau otomatis pada feedback="auto".
 */
function notify(kind: ScanFeedbackKind, text = '') {
    scanFeedback(kind);
    flash.value = { kind, text };
    if (flashTimer) clearTimeout(flashTimer);
    flashTimer = setTimeout(
        () => {
            flash.value = null;
        },
        kind === 'success' ? 1400 : 2600,
    );
}

function getStats() {
    return {
        ...scanStats,
        decodeMsAvg: scanStats.frames ? scanStats.decodeMsTotal / scanStats.frames : 0,
    };
}

defineExpose({ getLogs, notify, getStats });

// ─── Anti-dobel kamera ────────────────────────────────────────────────────────
// Kamera membaca belasan frame per detik, jadi kode yang masih di depan lensa
// akan terbaca terus. Kode yang sama baru diterima lagi bila sempat hilang dari
// bidikan (kasir mengangkat lalu mengarahkan lagi untuk barang kedua).
const SAME_CODE_MIN_GAP_MS = 2500;
const SAME_CODE_GONE_MS = 1200;
let cameraLastCode = '';
let cameraLastAcceptedAt = 0;
let cameraLastSeenAt = 0;

function isCameraRepeat(code: string): boolean {
    const now = Date.now();
    if (code !== cameraLastCode) {
        cameraLastCode = code;
        cameraLastAcceptedAt = now;
        cameraLastSeenAt = now;
        return false;
    }
    const goneFor = now - cameraLastSeenAt;
    cameraLastSeenAt = now;
    if (now - cameraLastAcceptedAt < SAME_CODE_MIN_GAP_MS || goneFor < SAME_CODE_GONE_MS) {
        return true;
    }
    cameraLastAcceptedAt = now;
    return false;
}

// ─── Konfirmasi multi-baca ────────────────────────────────────────────────────
// Barcode garis harus terbaca identik dua kali berturut-turut sebelum diterima.
// Salah-baca bersifat tidak stabil antar-frame, sehingga syarat ini menyaringnya
// tanpa memengaruhi barcode asli. QR Code dan Data Matrix memakai koreksi galat
// Reed-Solomon yang membuat salah-baca praktis mustahil, jadi cukup satu kali baca.
let confirmCandidate = '';
let confirmCount = 0;

function handleDecoded(result: DecodedCode) {
    const code = result.text.trim();
    if (!isValidBarcode(code)) {
        addLog(code, 'camera', false, 'Format tidak valid');
        return;
    }

    const needed = STRONG_ECC_FORMATS.has(result.format) ? 1 : 2;
    if (code === confirmCandidate) {
        confirmCount += 1;
    } else {
        confirmCandidate = code;
        confirmCount = 1;
    }
    if (confirmCount < needed) return;
    confirmCandidate = '';
    confirmCount = 0;

    if (isCameraRepeat(code)) return;

    if (scanStats.firstReadMs === null && scanStats.readyAt) {
        scanStats.firstReadMs = performance.now() - scanStats.readyAt;
    }
    addLog(code, 'camera', true);
    if (props.feedback === 'auto') notify('success', code);
    emit('scanned', code);
}

/** Tunggu hingga videoRef tersedia di DOM. */
function waitForVideoRef(timeoutMs = 2000): Promise<HTMLVideoElement> {
    return new Promise((resolve, reject) => {
        const start = Date.now();
        const check = () => {
            if (videoRef.value) return resolve(videoRef.value);
            if (Date.now() - start > timeoutMs) return reject(new Error('Video element tidak tersedia'));
            requestAnimationFrame(check);
        };
        check();
    });
}

/**
 * Kamera belakang 720p. Resolusi lebih tinggi tidak membuat kode lebih terbaca,
 * hanya menambah piksel yang harus diproses tiap frame.
 */
async function openCameraStream(): Promise<MediaStream> {
    try {
        return await navigator.mediaDevices.getUserMedia({
            audio: false,
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
                height: { ideal: 720 },
            },
        });
    } catch (e) {
        // Izin ditolak: memilih kamera lain tidak akan menolong.
        if ((e as { name?: string })?.name === 'NotAllowedError') throw e;

        const devices = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
        if (!devices.length) {
            throw new Error('Tidak ada kamera yang terdeteksi di perangkat ini.');
        }
        const preferred =
            devices.find((d) => /back|rear|environment|belakang/i.test(d.label ?? '')) ??
            (devices.length > 1 ? devices[devices.length - 1] : devices[0]);

        return navigator.mediaDevices.getUserMedia({
            audio: false,
            video: preferred.deviceId ? { deviceId: { exact: preferred.deviceId } } : true,
        });
    }
}

/** Fokus terus-menerus + cek senter. Keduanya opsional; kegagalan diabaikan. */
function tuneCameraTrack(track: MediaStreamTrack | undefined) {
    torchSupported.value = false;
    torchOn.value = false;
    if (!track?.getCapabilities) return;
    try {
        const caps = track.getCapabilities() as MediaTrackCapabilities & { torch?: boolean; focusMode?: string[] };
        torchSupported.value = caps.torch === true;
        if (caps.focusMode?.includes('continuous')) {
            void track.applyConstraints({ advanced: [{ focusMode: 'continuous' } as MediaTrackConstraintSet] }).catch(() => {});
        }
    } catch {
        // kemampuan kamera tidak bisa dibaca — lanjut tanpa senter
    }
}

async function toggleTorch() {
    const track = stream?.getVideoTracks()[0];
    if (!track) return;
    const next = !torchOn.value;
    try {
        await track.applyConstraints({ advanced: [{ torch: next } as MediaTrackConstraintSet] });
        torchOn.value = next;
    } catch {
        torchSupported.value = false;
    }
}

/** Salin bidang pindai (tengah gambar yang terlihat) ke kanvas kerja, opsional dimiringkan. */
function grabScanArea(video: HTMLVideoElement, tilt = 0): HTMLCanvasElement | null {
    const vw = video.videoWidth;
    const vh = video.videoHeight;
    if (!vw || !vh) return null;

    // Video ditampilkan object-cover: sebagian gambar terpotong di luar kotak.
    const boxRatio = video.clientWidth && video.clientHeight ? video.clientWidth / video.clientHeight : vw / vh;
    let visibleW = vw;
    let visibleH = vh;
    if (vw / vh > boxRatio) visibleW = vh * boxRatio;
    else visibleH = vw / boxRatio;

    const sw = Math.round(visibleW * SCAN_AREA_WIDTH);
    const sh = Math.round(visibleH * SCAN_AREA_HEIGHT);
    const sx = Math.round((vw - sw) / 2);
    const sy = Math.round((vh - sh) / 2);
    const scale = Math.min(1, SCAN_MAX_SIDE / Math.max(sw, sh));
    const dw = Math.max(1, Math.round(sw * scale));
    const dh = Math.max(1, Math.round(sh * scale));

    frameCanvas ??= document.createElement('canvas');
    if (frameCanvas.width !== dw || frameCanvas.height !== dh) {
        frameCanvas.width = dw;
        frameCanvas.height = dh;
    }
    const ctx = frameCanvas.getContext('2d', { willReadFrequently: true });
    if (!ctx) return null;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    if (tilt) {
        // Sudut kanvas yang kosong setelah diputar diisi abu-abu netral.
        ctx.fillStyle = '#808080';
        ctx.fillRect(0, 0, dw, dh);
        ctx.translate(dw / 2, dh / 2);
        ctx.rotate(tilt);
        ctx.translate(-dw / 2, -dh / 2);
    }
    ctx.drawImage(video, sx, sy, sw, sh, 0, 0, dw, dh);
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    scanStats.width = dw;
    scanStats.height = dh;
    return frameCanvas;
}

/** Putaran pindai: ambil frame → baca → tunggu sebentar → ulangi. */
async function scanLoop(session: number) {
    let nativeFailures = 0;
    let frameIndex = 0;

    while (session === scanSession) {
        const video = videoRef.value;
        const current = decoder;
        if (!video || !current) return;

        if (!document.hidden && video.readyState >= 2) {
            const tilt = current.kind === 'zxing' ? ZXING_FRAME_TILTS[frameIndex++ % ZXING_FRAME_TILTS.length] : 0;
            const frame = grabScanArea(video, tilt);
            if (frame) {
                const startedAt = performance.now();
                try {
                    const result = await current.decode(frame);
                    if (session !== scanSession) return;
                    const took = performance.now() - startedAt;
                    scanStats.frames += 1;
                    scanStats.decodeMsTotal += took;
                    scanStats.decodeMsMax = Math.max(scanStats.decodeMsMax, took);
                    nativeFailures = 0;
                    if (result) handleDecoded(result);
                } catch (e) {
                    if (session !== scanSession) return;
                    // Pembaca bawaan bisa gagal saat layanannya tidak siap: pindah ke ZXing.
                    if (current.kind === 'native' && ++nativeFailures >= 3) {
                        decoder = await createZxingDecoder();
                        if (session !== scanSession) return;
                        scanStats.decoder = decoder.kind;
                        decoderKind.value = decoder.kind;
                        addLog('', 'camera', false, 'Pembaca bawaan gagal, beralih ke ZXing');
                    } else if (current.kind === 'zxing') {
                        addLog('', 'camera', false, e instanceof Error ? e.message : String(e));
                    }
                }
            }
        }

        await new Promise<void>((r) => setTimeout(r, SCAN_GAP_MS[decoder?.kind ?? 'zxing']));
    }
}

async function startCamera() {
    const session = ++scanSession;
    cameraLoading.value = true;
    cameraError.value = '';
    cameraReady.value = false;
    flash.value = null;
    // Dipanggil dari ketukan tombol: siapkan audio selagi masih dianggap gesture.
    primeScanFeedback();

    try {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error('Browser tidak mendukung akses kamera (getUserMedia).');
        }

        // Kamera dan pembaca disiapkan bersamaan supaya kamera cepat siap pakai.
        const decoderPromise = createNativeDecoder().then((native) => native ?? createZxingDecoder());
        decoderPromise.catch(() => {}); // ditangani lewat await di bawah

        const videoEl = await waitForVideoRef();
        const opened = await openCameraStream();

        // Kamera ditutup (atau dibuka ulang) selagi menunggu izin: buang stream ini.
        if (session !== scanSession || !videoRef.value) {
            opened.getTracks().forEach((t) => t.stop());
            return;
        }

        stream = opened;
        videoEl.srcObject = opened;
        tuneCameraTrack(opened.getVideoTracks()[0]);

        try {
            await videoEl.play();
        } catch {
            // autoplay biasanya sudah cukup, abaikan error
        }

        const ready = await decoderPromise;
        if (session !== scanSession) return;

        decoder = ready;
        decoderKind.value = ready.kind;
        scanStats.decoder = ready.kind;
        scanStats.frames = 0;
        scanStats.decodeMsTotal = 0;
        scanStats.decodeMsMax = 0;
        scanStats.firstReadMs = null;
        scanStats.readyAt = performance.now();
        cameraLastCode = '';
        confirmCandidate = '';
        confirmCount = 0;

        cameraReady.value = true;
        cameraLoading.value = false;
        void scanLoop(session);
    } catch (e) {
        if (session !== scanSession) return;
        const rawMsg = e instanceof Error ? e.message : String(e);
        const errName = e instanceof Error ? (e as unknown as { name?: string }).name : undefined;
        const isInsecureContext = typeof window !== 'undefined' && !window.isSecureContext;

        const msg = (() => {
            if (errName === 'NotAllowedError') {
                return isInsecureContext
                    ? 'Izin kamera ditolak atau diblokir. Di HP, kamera biasanya wajib HTTPS. Buka aplikasi via HTTPS lalu izinkan kamera.'
                    : 'Izin kamera ditolak atau diblokir. Silakan izinkan akses kamera di pengaturan browser.';
            }
            if (errName === 'NotFoundError') {
                return 'Kamera tidak ditemukan di perangkat ini.';
            }
            if (errName === 'NotReadableError') {
                return 'Kamera sedang dipakai aplikasi lain atau tidak dapat dibuka. Tutup aplikasi kamera lain lalu coba lagi.';
            }
            return rawMsg || 'Gagal mengakses kamera. Pastikan izin kamera sudah diberikan.';
        })();
        releaseCamera();
        cameraError.value = msg;
        emit('error', msg);
        addLog('', 'camera', false, msg);
        cameraLoading.value = false;
    }
}

/** Matikan stream dan putaran pindai tanpa menyentuh tampilan. */
function releaseCamera() {
    scanSession += 1;
    stream?.getTracks().forEach((t) => t.stop());
    stream = null;
    decoder = null;
    decoderKind.value = '';
    if (videoRef.value) videoRef.value.srcObject = null;
    torchSupported.value = false;
    torchOn.value = false;
    cameraReady.value = false;
}

function stopCamera() {
    releaseCamera();
    if (flashTimer) clearTimeout(flashTimer);
    flash.value = null;
    showCamera.value = false;
    cameraLoading.value = false;
    cameraError.value = '';
}

/** Tombol tutup di dalam tampilan kamera: beri tahu induk agar statusnya ikut berubah. */
function closeCamera() {
    stopCamera();
    emit('close');
}

async function openCamera() {
    showCamera.value = true;
    // Dua rAF memastikan elemen <video> sudah ter-render sebelum stream dipasang.
    await new Promise<void>((r) => {
        requestAnimationFrame(() => {
            requestAnimationFrame(() => r());
        });
    });
    await startCamera();
}

async function toggleCamera() {
    if (showCamera.value) {
        closeCamera();
    } else {
        await openCamera();
    }
}

// ─── Mode Keyboard Wedge ─────────────────────────────────────────────────────
// Threshold kecepatan ketuk: karakter dari scanner USB masuk < 100ms,
// manusia mengetik biasanya > 150ms.
const KW_SCANNER_SPEED_MS = 100;

// Log debug (nonaktif)
// biome-ignore lint/correctness/noUnusedVariables: kept for re-enabling during debug sessions
function dbg(..._args: unknown[]) {}

function handleKeydown(e: KeyboardEvent) {
    if (!props.active) {
        dbg('handleKeydown: SKIP — scanner tidak aktif');
        return;
    }
    if (!['both', 'keyboard'].includes(props.mode)) {
        dbg('handleKeydown: SKIP — mode tidak mendukung keyboard:', props.mode);
        return;
    }

    const now = Date.now();
    const tag = (e.target as HTMLElement)?.tagName?.toLowerCase();
    const isInputEl = tag === 'input' || tag === 'textarea' || tag === 'select';
    const isBarcodeinput = (e.target as HTMLElement)?.dataset?.barcodeInput === 'true';

    const timeSinceLast = now - kwLastKeyAt.value;
    const bufferHasChars = kwBuffer.value.length > 0;
    const isScanner = bufferHasChars && timeSinceLast < KW_SCANNER_SPEED_MS;

    dbg(
        `key="${e.key}" target=${tag} isInput=${isInputEl} isBarcodeInput=${isBarcodeinput}`,
        `timeSinceLast=${timeSinceLast}ms isScanner=${isScanner} buffer="${kwBuffer.value}"`
    );

    // Jika fokus di elemen form biasa dan ini bukan scanner → abaikan
    if (isInputEl && !isBarcodeinput && !isScanner) {
        dbg('SKIP — fokus di input biasa dan bukan scanner');
        return;
    }

    // Karakter Enter/Tab = terminasi barcode dari scanner
    if (e.key === 'Enter' || e.key === 'Tab') {
        dbg(`ENTER/TAB — buffer length=${kwBuffer.value.length}`);
        if (kwBuffer.value.length >= KW_MIN_LEN) {
            const code = kwBuffer.value.trim();
            kwBuffer.value = '';
            kwLastKeyAt.value = 0;
            dbg('EMIT scanned:', code);
            if (!isValidBarcode(code)) {
                addLog(code, 'keyboard', false, 'Format tidak valid');
                dbg('INVALID barcode format:', code);
                emit('error', `Barcode tidak valid: ${code}`);
                return;
            }
            if (isDuplicate(code)) {
                dbg('DUPLICATE barcode, diabaikan');
                return;
            }
            addLog(code, 'keyboard', true);
            emit('scanned', code);
            if (!isInputEl || isBarcodeinput) e.preventDefault();
        } else {
            dbg('Buffer terlalu pendek untuk dianggap barcode, diabaikan');
        }
        kwBuffer.value = '';
        kwLastKeyAt.value = 0;
        return;
    }

    // Hanya karakter tunggal yang bisa jadi barcode
    if (e.key.length !== 1) {
        dbg('SKIP — bukan karakter tunggal:', e.key);
        return;
    }

    // Jika jeda terlalu lama → reset buffer
    if (timeSinceLast > KW_TIMEOUT_MS && bufferHasChars) {
        dbg(`RESET buffer — jeda ${timeSinceLast}ms > ${KW_TIMEOUT_MS}ms`);
        kwBuffer.value = '';
    }

    kwLastKeyAt.value = now;
    kwBuffer.value += e.key;
    dbg('Buffer sekarang:', kwBuffer.value);

    // Batasi buffer
    if (kwBuffer.value.length > 100) kwBuffer.value = '';
}

// ─── Lifecycle ────────────────────────────────────────────────────────────────
const supportsCamera = () => ['both', 'camera'].includes(props.mode);

onMounted(() => {
    if (['both', 'keyboard'].includes(props.mode)) {
        window.addEventListener('keydown', handleKeydown, true);
    }
    if (props.autoStart && props.active && supportsCamera()) {
        void openCamera();
    }
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown, true);
    stopCamera();
});

watch(
    () => props.active,
    (val) => {
        if (!val) {
            stopCamera();
            kwBuffer.value = '';
        } else if (props.autoStart && supportsCamera() && !showCamera.value) {
            void openCamera();
        }
    },
);
</script>

<template>
    <div class="barcode-scanner">
        <!-- Tombol aktifkan kamera (hanya jika mode mendukung dan induk tidak membukanya sendiri) -->
        <div v-if="['both', 'camera'].includes(mode) && !autoStart" class="flex items-center gap-2">
            <button
                type="button"
                :class="[
                    'inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm font-medium transition-colors',
                    showCamera
                        ? 'border-red-200 bg-red-50 text-red-700 hover:bg-red-100'
                        : 'border-primary/30 bg-primary/10 text-primary hover:bg-primary/15',
                ]"
                :disabled="!active"
                :aria-label="showCamera ? 'Matikan kamera pemindai' : 'Aktifkan kamera pemindai'"
                @click="toggleCamera"
            >
                <Camera class="h-4 w-4" />
                <span>{{ showCamera ? 'Matikan kamera' : 'Scan kamera' }}</span>
            </button>

            <span
                v-if="['both', 'keyboard'].includes(mode)"
                class="inline-flex items-center gap-1 text-xs text-slate-400"
                title="Scanner USB/keyboard wedge aktif secara otomatis"
            >
                <Keyboard class="h-3.5 w-3.5" />
                USB aktif
            </span>
        </div>

        <!-- Tampilan kamera -->
        <transition name="scanner-slide">
            <div
                v-if="showCamera"
                :class="['w-full max-w-md overflow-hidden rounded-xl border border-primary/30 bg-black shadow-lg', autoStart ? '' : 'mt-3']"
                role="region"
                aria-label="Tampilan kamera pemindai barcode"
                :data-decoder="decoderKind"
            >
                <!-- Video feed — SELALU di DOM agar stream bisa dipasang -->
                <div class="relative">
                    <video
                        ref="videoRef"
                        class="h-56 w-full object-cover sm:h-64"
                        autoplay
                        playsinline
                        muted
                        disablePictureInPicture
                        controlsList="nodownload nofullscreen noremoteplayback"
                        :controls="false"
                        aria-label="Umpan kamera untuk pemindaian barcode"
                    />

                    <!-- Bingkai bidik = bidang yang benar-benar dipindai (lihat SCAN_AREA_*) -->
                    <div
                        v-if="cameraReady && !cameraError"
                        :class="[
                            'pointer-events-none absolute inset-x-[7%] inset-y-[14%] rounded-xl border-2 transition-colors duration-150',
                            flash?.kind === 'success'
                                ? 'border-emerald-400 bg-emerald-400/20'
                                : flash?.kind === 'error'
                                  ? 'border-red-400 bg-red-400/20'
                                  : 'border-white/80',
                        ]"
                        aria-hidden="true"
                    >
                        <div v-if="!flash" class="scanner-line absolute inset-x-3 h-0.5 rounded-full bg-emerald-300/90" />
                    </div>

                    <!-- Hasil pindai / petunjuk -->
                    <div
                        v-if="cameraReady && !cameraError"
                        :class="[
                            'absolute inset-x-0 bottom-0 flex items-center justify-center gap-1.5 px-3 py-1.5 text-center text-sm font-semibold text-white',
                            flash?.kind === 'success' ? 'bg-emerald-600/95' : flash?.kind === 'error' ? 'bg-red-600/95' : 'bg-black/55 font-normal',
                        ]"
                        role="status"
                        aria-live="polite"
                    >
                        <template v-if="flash">
                            <CheckCircle2 v-if="flash.kind === 'success'" class="h-4 w-4 shrink-0" />
                            <XCircle v-else class="h-4 w-4 shrink-0" />
                            <span class="line-clamp-2">{{ flash.text || (flash.kind === 'success' ? 'Terbaca' : 'Gagal') }}</span>
                        </template>
                        <span v-else class="text-xs">{{ hint || 'Arahkan barcode / QR ke dalam kotak' }}</span>
                    </div>

                    <!-- Loading overlay (di atas video, bukan menggantikan) -->
                    <div
                        v-if="cameraLoading"
                        class="absolute inset-0 flex items-center justify-center bg-slate-900/90 text-sm text-slate-400"
                    >
                        <span class="animate-pulse">Menghubungkan kamera…</span>
                    </div>

                    <!-- Error overlay (di atas video) -->
                    <div
                        v-else-if="cameraError"
                        class="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-slate-900/95 px-4 text-center"
                    >
                        <CameraOff class="h-8 w-8 text-red-400" />
                        <p class="text-sm text-red-300">{{ cameraError }}</p>
                        <button
                            type="button"
                            class="mt-1 min-h-11 rounded-lg bg-primary px-4 text-sm font-medium text-white hover:bg-primary/90"
                            @click="startCamera"
                        >
                            Coba lagi
                        </button>
                    </div>

                    <!-- Senter (hanya bila kamera mendukung) -->
                    <button
                        v-if="torchSupported && cameraReady && !cameraError"
                        type="button"
                        :class="[
                            'absolute top-2 left-2 flex h-11 w-11 items-center justify-center rounded-full text-white',
                            torchOn ? 'bg-amber-500 hover:bg-amber-600' : 'bg-black/50 hover:bg-black/80',
                        ]"
                        :aria-label="torchOn ? 'Matikan senter' : 'Nyalakan senter'"
                        :aria-pressed="torchOn"
                        @click="toggleTorch"
                    >
                        <Flashlight v-if="torchOn" class="h-5 w-5" />
                        <FlashlightOff v-else class="h-5 w-5" />
                    </button>

                    <!-- Tombol tutup -->
                    <button
                        type="button"
                        class="absolute top-2 right-2 flex h-11 w-11 items-center justify-center rounded-full bg-black/50 text-white hover:bg-black/80"
                        aria-label="Tutup kamera"
                        @click="closeCamera"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>
            </div>
        </transition>
    </div>
</template>

<style scoped>
.scanner-slide-enter-active,
.scanner-slide-leave-active {
    transition:
        opacity 0.2s ease,
        transform 0.2s ease;
}
.scanner-slide-enter-from,
.scanner-slide-leave-to {
    opacity: 0;
    transform: translateY(-6px);
}

.scanner-line {
    top: 12%;
    animation: scanner-sweep 1.8s ease-in-out infinite alternate;
}
@keyframes scanner-sweep {
    from {
        top: 12%;
    }
    to {
        top: 88%;
    }
}
@media (prefers-reduced-motion: reduce) {
    .scanner-line {
        top: 50%;
        animation: none;
    }
}
</style>
