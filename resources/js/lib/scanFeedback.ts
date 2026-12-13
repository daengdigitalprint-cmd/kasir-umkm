/**
 * Umpan balik pemindaian (bunyi + getar) tanpa berkas audio.
 *
 * Dipisah dari BarcodeScanner.vue supaya halaman induk tetap bisa membunyikannya
 * setelah komponen kamera ditutup (mis. saat kode ambigu dan kasir harus memilih manual).
 */
export type ScanFeedbackKind = 'success' | 'error';

type AudioContextCtor = typeof AudioContext;

let ctx: AudioContext | null = null;

function audioContext(): AudioContext | null {
    if (typeof window === 'undefined') return null;
    try {
        if (!ctx) {
            const Ctor: AudioContextCtor | undefined =
                window.AudioContext ?? (window as unknown as { webkitAudioContext?: AudioContextCtor }).webkitAudioContext;
            if (!Ctor) return null;
            ctx = new Ctor();
        }
        // Kebijakan autoplay: konteks mulai "suspended" sampai ada gesture pengguna.
        if (ctx.state === 'suspended') void ctx.resume();
        return ctx;
    } catch {
        return null;
    }
}

/**
 * Panggil dari gesture pengguna (ketukan tombol kamera) agar bunyi berikutnya,
 * yang dipicu hasil baca kamera dan bukan gesture, tidak diblokir browser.
 */
export function primeScanFeedback(): void {
    audioContext();
}

function tone(audio: AudioContext, freq: number, startAt: number, duration: number, type: OscillatorType, volume: number) {
    const osc = audio.createOscillator();
    const gain = audio.createGain();
    osc.type = type;
    osc.frequency.value = freq;
    gain.gain.setValueAtTime(0.0001, startAt);
    gain.gain.exponentialRampToValueAtTime(volume, startAt + 0.01);
    gain.gain.exponentialRampToValueAtTime(0.0001, startAt + duration);
    osc.connect(gain).connect(audio.destination);
    osc.start(startAt);
    osc.stop(startAt + duration + 0.02);
}

/** Bunyi + getar: satu "bip" tinggi saat berhasil, dua dengung rendah saat gagal. */
export function scanFeedback(kind: ScanFeedbackKind): void {
    try {
        navigator.vibrate?.(kind === 'success' ? 60 : [90, 60, 90]);
    } catch {
        // getar tidak didukung (mis. iOS Safari) — abaikan
    }

    const audio = audioContext();
    if (!audio) return;
    try {
        const now = audio.currentTime;
        if (kind === 'success') {
            tone(audio, 1320, now, 0.11, 'sine', 0.25);
        } else {
            tone(audio, 200, now, 0.14, 'square', 0.12);
            tone(audio, 200, now + 0.2, 0.14, 'square', 0.12);
        }
    } catch {
        // audio gagal diputar — abaikan, getar/tanda visual tetap ada
    }
}
