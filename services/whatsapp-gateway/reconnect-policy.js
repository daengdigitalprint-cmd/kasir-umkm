/**
 * Keputusan saat sambungan WhatsApp ditutup. Fungsi murni supaya bisa diuji
 * tanpa menyambung ke WhatsApp (lihat test/reconnect-policy.test.js).
 */

/** Kode penutupan dari Baileys (DisconnectReason). */
const CODES = {
    loggedOut: 401,
    forbidden: 403,
    multideviceMismatch: 411,
    connectionReplaced: 440,
    restartRequired: 515,
};

/**
 * @param {number|undefined} code  kode status dari lastDisconnect
 * @param {{ paired: boolean }} context  paired: nomor sudah pernah tertaut
 * @returns {'wipe'|'hold'|'restart'|'expire-qr'|'reconnect'}
 *   wipe       tautan dicabut dari HP: hapus kredensial, harus scan ulang
 *   hold       berhenti tanpa menghapus kredensial, tunggu admin
 *   restart    sambung lagi saat itu juga (normal setelah QR dipindai)
 *   expire-qr  QR tidak dipindai: bersihkan kredensial sementara
 *   reconnect  gangguan sementara: sambung ulang otomatis, kredensial dipertahankan
 */
function closeAction(code, { paired }) {
    // Hanya 401 yang berarti tautan benar-benar dicabut. Kode 500 ("bad session")
    // juga dipakai Baileys untuk galat stream biasa, jadi tidak boleh menghapus kredensial.
    if (code === CODES.loggedOut) return 'wipe';

    if (code === CODES.restartRequired) return 'restart';

    if (code === CODES.connectionReplaced || code === CODES.multideviceMismatch || code === CODES.forbidden) {
        return 'hold';
    }

    if (!paired) return 'expire-qr';

    return 'reconnect';
}

/** Percobaan cepat (jeda berlipat sampai 1 menit) sebelum beralih ke jeda panjang. */
const FAST_ATTEMPTS = 12;
const SLOW_DELAY_MS = 5 * 60_000;

/**
 * Jeda sebelum percobaan sambung ulang ke-n (mulai dari 1). Tidak pernah menyerah:
 * nomor yang sudah tertaut terus dicoba, hanya makin jarang.
 */
function reconnectDelay(attempt) {
    if (attempt > FAST_ATTEMPTS) return SLOW_DELAY_MS;

    return Math.min(60_000, 2_000 * 2 ** Math.min(Math.max(attempt, 1) - 1, 5));
}

module.exports = { closeAction, reconnectDelay, CODES };
