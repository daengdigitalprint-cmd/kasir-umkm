/**
 * Pembaca kode dari satu frame kamera.
 *
 * Dua mesin:
 * 1. `BarcodeDetector` bawaan browser (Chrome Android/ChromeOS/macOS) — dipercepat
 *    perangkat, tahan buram dan miring, tidak menambah ukuran unduhan.
 * 2. ZXing (JavaScript) sebagai cadangan — dimuat hanya bila mesin bawaan tidak ada
 *    (iOS Safari, Firefox, Chrome Windows), lewat chunk terpisah.
 */

/** Nama format mengikuti Shape Detection API supaya sama di kedua mesin. */
export type ScanFormat = 'qr_code' | 'data_matrix' | 'ean_13' | 'upc_a' | 'code_128' | 'code_39';

/**
 * Format yang benar-benar dipakai toko: QR, barcode pabrikan (EAN-13/UPC-A),
 * dan label buatan aplikasi (Code 128) atau label gudang (Code 39).
 *
 * Format numerik pendek (EAN-8, UPC-E) serta ITF/Codabar sengaja TIDAK diaktifkan
 * karena rawan salah-baca: pembaca bisa mengunci sebagian garis barcode Code 128/39
 * lalu menghasilkan kode pendek yang kebetulan lolos checksum.
 */
export const RETAIL_FORMATS: readonly ScanFormat[] = ['qr_code', 'ean_13', 'upc_a', 'code_128', 'code_39', 'data_matrix'];

/** Format dengan koreksi galat Reed-Solomon: salah-baca praktis mustahil. */
export const STRONG_ECC_FORMATS: ReadonlySet<ScanFormat> = new Set<ScanFormat>(['qr_code', 'data_matrix']);

export interface DecodedCode {
    text: string;
    format: ScanFormat;
}

export interface FrameDecoder {
    readonly kind: 'native' | 'zxing';
    /** Mengembalikan null bila tidak ada kode di frame. */
    decode(frame: HTMLCanvasElement): Promise<DecodedCode | null>;
}

interface NativeDetectedBarcode {
    rawValue: string;
    format: string;
    boundingBox?: { x: number; y: number; width: number; height: number };
}

interface NativeBarcodeDetector {
    detect(source: CanvasImageSource): Promise<NativeDetectedBarcode[]>;
}

interface NativeBarcodeDetectorCtor {
    new (options?: { formats?: string[] }): NativeBarcodeDetector;
    getSupportedFormats(): Promise<string[]>;
}

/**
 * Pembaca bawaan browser, atau null bila tidak tersedia/tidak lengkap.
 *
 * Dipakai hanya bila SEMUA format yang diminta didukung. Di sebagian ponsel Android
 * `BarcodeDetector` ada tetapi daftar formatnya kosong (modul Play Services belum
 * terunduh); memakainya di sana berarti kamera menyala tanpa pernah membaca apa pun.
 */
export async function createNativeDecoder(formats: readonly ScanFormat[] = RETAIL_FORMATS): Promise<FrameDecoder | null> {
    const Ctor = (globalThis as unknown as { BarcodeDetector?: NativeBarcodeDetectorCtor }).BarcodeDetector;
    if (!Ctor) return null;

    try {
        const supported = await Ctor.getSupportedFormats();
        if (!formats.every((f) => supported.includes(f))) return null;

        const detector = new Ctor({ formats: [...formats] });
        const wanted = new Set<string>(formats);

        return {
            kind: 'native',
            async decode(frame) {
                const found = (await detector.detect(frame)).filter((b) => b.rawValue && wanted.has(b.format));
                if (found.length === 0) return null;

                // Beberapa kode sekaligus (rak penuh label): ambil yang paling dekat ke tengah bidikan.
                const cx = frame.width / 2;
                const cy = frame.height / 2;
                const distance = (b: NativeDetectedBarcode) => {
                    if (!b.boundingBox) return 0;
                    const dx = b.boundingBox.x + b.boundingBox.width / 2 - cx;
                    const dy = b.boundingBox.y + b.boundingBox.height / 2 - cy;
                    return dx * dx + dy * dy;
                };
                const best = found.reduce((a, b) => (distance(b) < distance(a) ? b : a));
                return { text: best.rawValue, format: best.format as ScanFormat };
            },
        };
    } catch {
        return null;
    }
}

/** Pembaca ZXing — pustakanya baru diunduh saat fungsi ini dipanggil. */
export async function createZxingDecoder(formats: readonly ScanFormat[] = RETAIL_FORMATS): Promise<FrameDecoder> {
    const { createZxingFrameDecoder } = await import('./barcodeZxing');
    return createZxingFrameDecoder(formats);
}

/** Mesin tercepat yang tersedia di perangkat ini. */
export async function createFrameDecoder(formats: readonly ScanFormat[] = RETAIL_FORMATS): Promise<FrameDecoder> {
    return (await createNativeDecoder(formats)) ?? (await createZxingDecoder(formats));
}
