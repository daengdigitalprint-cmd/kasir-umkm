/**
 * Pembaca ZXing untuk browser tanpa `BarcodeDetector`.
 *
 * Diimpor dinamis dari barcodeDecoder.ts supaya pustaka ZXing (±400 kB) tidak ikut
 * terunduh di halaman yang hanya memakai pemindai USB atau di ponsel yang sudah
 * punya pembaca bawaan.
 */
import { BarcodeFormat, BinaryBitmap, DecodeHintType, HybridBinarizer, MultiFormatReader, RGBLuminanceSource } from '@zxing/library';
import type { DecodedCode, FrameDecoder, ScanFormat } from './barcodeDecoder';

const TO_ZXING: Record<ScanFormat, BarcodeFormat> = {
    qr_code: BarcodeFormat.QR_CODE,
    data_matrix: BarcodeFormat.DATA_MATRIX,
    ean_13: BarcodeFormat.EAN_13,
    upc_a: BarcodeFormat.UPC_A,
    code_128: BarcodeFormat.CODE_128,
    code_39: BarcodeFormat.CODE_39,
};

const FROM_ZXING = new Map<BarcodeFormat, ScanFormat>(
    (Object.entries(TO_ZXING) as [ScanFormat, BarcodeFormat][]).map(([name, format]) => [format, name]),
);

/** Jeda minimum antar-percobaan teliti, dan berapa kali lipat durasinya harus ditunggu. */
const THOROUGH_MIN_GAP_MS = 900;
const THOROUGH_GAP_FACTOR = 3;
/** Beri kesempatan percobaan cepat dulu selagi kamera masih mencari fokus. */
const THOROUGH_WARMUP_MS = 1200;

function reader(formats: BarcodeFormat[], tryHarder: boolean): MultiFormatReader | null {
    if (formats.length === 0) return null;
    const hints = new Map<DecodeHintType, unknown>();
    hints.set(DecodeHintType.POSSIBLE_FORMATS, formats);
    if (tryHarder) hints.set(DecodeHintType.TRY_HARDER, true);
    const r = new MultiFormatReader();
    r.setHints(hints);
    return r;
}

function attempt(r: MultiFormatReader | null, bitmap: BinaryBitmap): DecodedCode | null {
    if (!r) return null;
    try {
        const result = r.decodeWithState(bitmap);
        const format = FROM_ZXING.get(result.getBarcodeFormat());
        const text = result.getText();
        return format && text ? { text, format } : null;
    } catch {
        // NotFound/Checksum/Format: frame ini tidak berisi kode yang terbaca
        return null;
    }
}

/**
 * Strategi dua lapis.
 *
 * Opsi TRY_HARDER ZXing membuat satu frame TANPA kode memakan ±140–210 ms di PC
 * (0,5–1 detik di ponsel) karena setiap baris dipindai, gambar diputar 90°, lalu
 * diulang untuk tiap format 1D. Selama itu thread utama macet, sehingga pembacaan
 * hanya terjadi 1–2 kali per detik. Tanpa opsi itu frame yang sama selesai ±10 ms.
 *
 * Maka tiap frame hanya menjalankan percobaan cepat (QR dulu, lalu barcode garis
 * mendatar). Percobaan teliti — yang juga menangkap barcode tegak dan Data Matrix —
 * dijalankan sesekali saja, dengan jeda yang menyesuaikan lamanya di perangkat itu.
 */
export function createZxingFrameDecoder(formats: readonly ScanFormat[]): FrameDecoder {
    const zxingFormats = formats.map((f) => TO_ZXING[f]);
    const quick2d = reader(
        zxingFormats.filter((f) => f === BarcodeFormat.QR_CODE),
        false,
    );
    const quick1d = reader(
        zxingFormats.filter((f) => f !== BarcodeFormat.QR_CODE && f !== BarcodeFormat.DATA_MATRIX),
        false,
    );
    const thorough = reader(zxingFormats, true);

    const startedAt = performance.now();
    let nextThoroughAt = startedAt + THOROUGH_WARMUP_MS;
    let luminance = new Uint8ClampedArray(0);

    return {
        kind: 'zxing',
        async decode(frame) {
            const ctx = frame.getContext('2d', { willReadFrequently: true });
            if (!ctx || frame.width === 0 || frame.height === 0) return null;

            const { data } = ctx.getImageData(0, 0, frame.width, frame.height);
            const pixels = frame.width * frame.height;
            if (luminance.length !== pixels) luminance = new Uint8ClampedArray(pixels);
            for (let i = 0, p = 0; i < pixels; i++, p += 4) {
                luminance[i] = (data[p] + data[p + 1] * 2 + data[p + 2]) >> 2;
            }

            const bitmap = new BinaryBitmap(new HybridBinarizer(new RGBLuminanceSource(luminance, frame.width, frame.height)));

            const quick = attempt(quick2d, bitmap) ?? attempt(quick1d, bitmap);
            if (quick) return quick;

            const now = performance.now();
            if (now < nextThoroughAt) return null;

            const found = attempt(thorough, bitmap);
            const took = performance.now() - now;
            nextThoroughAt = performance.now() + Math.max(THOROUGH_MIN_GAP_MS, took * THOROUGH_GAP_FACTOR);
            return found;
        },
    };
}
