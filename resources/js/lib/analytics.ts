/**
 * Peristiwa analitik untuk Google Tag Manager.
 *
 * Server menandai kejadian penting lewat flash `analytics_event` (lihat
 * HandleInertiaRequests), lalu frontend mendorongnya ke `window.dataLayer`
 * satu kali. Di GTM, peristiwa ini dipakai sebagai pemicu Custom Event,
 * mis. tag konversi Google Ads "Daftar akun" pada peristiwa `sign_up`.
 */

/** Peristiwa yang boleh dikirim, beserta parameter tetapnya. */
const EVENTS: Record<string, Record<string, string>> = {
    // Nama dan parameter mengikuti peristiwa rekomendasi GA4.
    sign_up: { method: 'email' },
};

type DataLayerWindow = Window & { dataLayer?: unknown[] };

/**
 * Dorong peristiwa ke dataLayer bila namanya dikenal. Aman dipanggil saat GTM
 * tidak dimuat (lokal/uji): antreannya dibuat, tetapi tidak ada yang membacanya.
 */
export function pushAnalyticsEvent(name: unknown): boolean {
    // hasOwnProperty, bukan `in`: nama seperti "toString" ada di prototipe objek dan tidak boleh lolos.
    if (typeof window === 'undefined' || typeof name !== 'string' || !Object.prototype.hasOwnProperty.call(EVENTS, name)) {
        return false;
    }

    const w = window as DataLayerWindow;
    w.dataLayer = w.dataLayer || [];
    w.dataLayer.push({ event: name, ...EVENTS[name] });

    return true;
}
