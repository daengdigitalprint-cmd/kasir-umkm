/**
 * Gateway WhatsApp Kasir UMKM: satu nomor pusat, memakai Baileys (tanpa browser).
 *
 * Dipakai aplikasi Laravel untuk:
 *   - menautkan nomor lewat QR dari Super Admin > Bot WhatsApp,
 *   - mengirim pesan (bot CS/Sales dan peringatan toko),
 *   - meneruskan chat masuk ke webhook bot.
 *
 * API (semua kecuali /health butuh header "Authorization: Bearer <GATEWAY_API_KEY>"):
 *   GET  /health        cek proses hidup
 *   GET  /api/state     status sambungan + QR (data URL) bila sedang menunggu scan
 *   POST /api/connect   mulai menautkan; body opsional { webhook_url }
 *   POST /api/logout    putuskan tautan dan hapus kredensial
 *   POST /api/send      { to, message }  (alias: POST /send)
 */

require('dotenv').config({ path: require('path').join(__dirname, '.env') });

const crypto = require('crypto');
const express = require('express');
const fs = require('fs');
const path = require('path');
const pino = require('pino');
const QRCode = require('qrcode');
const NodeCache = require('node-cache');
const { closeAction, reconnectDelay } = require('./reconnect-policy');

const PORT = Number(process.env.PORT || 3000);
const HOST = process.env.HOST || '127.0.0.1';
const API_KEY = (process.env.GATEWAY_API_KEY || '').trim();
const DATA_DIR = path.join(__dirname, 'data');
const AUTH_DIR = path.join(DATA_DIR, 'auth');
const SETTINGS_FILE = path.join(DATA_DIR, 'settings.json');

/** QR yang tidak dipindai selama ini dianggap ditinggalkan; admin harus menekan "Sambungkan" lagi. */
const QR_GIVE_UP_MS = 3 * 60_000;

const logger = pino({ level: process.env.LOG_LEVEL || 'info' });
const baileysLogger = pino({ level: process.env.BAILEYS_LOG_LEVEL || 'warn' });

if (API_KEY.length < 16) {
    logger.error('GATEWAY_API_KEY belum diisi atau terlalu pendek (minimal 16 karakter). Isi di services/whatsapp-gateway/.env.');
    process.exit(1);
}

fs.mkdirSync(DATA_DIR, { recursive: true });

/* ============================== Pengaturan tersimpan ============================== */

function readSettings() {
    try {
        return JSON.parse(fs.readFileSync(SETTINGS_FILE, 'utf8'));
    } catch {
        return {};
    }
}

function writeSettings(settings) {
    fs.writeFileSync(SETTINGS_FILE, JSON.stringify(settings, null, 2));
}

/** Alamat webhook: yang dikirim aplikasi saat "Sambungkan" didahulukan, lalu WEBHOOK_URL di .env. */
function webhookUrl() {
    return (readSettings().webhook_url || process.env.WEBHOOK_URL || '').trim();
}

/* ============================== Keadaan sambungan ============================== */

const state = {
    status: 'disconnected', // disconnected | connecting | qr | connected
    qr: null,
    phone: null,
    name: null,
    last_error: null,
    connected_at: null,
};

let baileys = null;
let sock = null;
let starting = false;
let reconnectTimer = null;
let reconnectAttempts = 0;
let qrStartedAt = null;

const msgRetryCounterCache = new NodeCache();

/** Sudah pernah tertaut ke sebuah nomor (bukan sekadar kredensial sementara saat menunggu QR). */
function isPaired() {
    try {
        return Boolean(JSON.parse(fs.readFileSync(path.join(AUTH_DIR, 'creds.json'), 'utf8')).me?.id);
    } catch {
        return false;
    }
}

/** 628xx:12@s.whatsapp.net -> 628xx */
const jidToDigits = (jid) => String(jid || '').split('@')[0].split(':')[0].replace(/\D/g, '');

function setDisconnected(reason) {
    state.status = 'disconnected';
    state.qr = null;
    state.phone = null;
    state.name = null;
    state.connected_at = null;
    state.last_error = reason || null;
    qrStartedAt = null;
}

function closeSocket() {
    if (reconnectTimer) {
        clearTimeout(reconnectTimer);
        reconnectTimer = null;
    }

    if (sock) {
        try {
            sock.ev.removeAllListeners('connection.update');
            sock.ev.removeAllListeners('messages.upsert');
            sock.end(undefined);
        } catch {
            /* abaikan */
        }
        sock = null;
    }
}

function wipeCredentials() {
    fs.rmSync(AUTH_DIR, { recursive: true, force: true });
}

async function loadBaileys() {
    if (baileys) return baileys;

    const mod = await import('@whiskeysockets/baileys');
    const pick = (name) => mod[name] || mod.default?.[name];

    baileys = {
        makeWASocket: (typeof mod.makeWASocket === 'function' && mod.makeWASocket) || (typeof mod.default === 'function' && mod.default) || mod.default?.makeWASocket,
        DisconnectReason: pick('DisconnectReason') || {},
        useMultiFileAuthState: pick('useMultiFileAuthState'),
        fetchLatestBaileysVersion: pick('fetchLatestBaileysVersion'),
        makeCacheableSignalKeyStore: pick('makeCacheableSignalKeyStore'),
        Browsers: pick('Browsers'),
    };

    return baileys;
}

/** Mulai (atau sambung ulang) sesi. Aman dipanggil berulang: hanya satu yang berjalan. */
async function start() {
    if (starting || state.status === 'connected') return;
    starting = true;

    try {
        const b = await loadBaileys();

        closeSocket();
        fs.mkdirSync(AUTH_DIR, { recursive: true });

        const { state: authState, saveCreds } = await b.useMultiFileAuthState(AUTH_DIR);

        let version;
        try {
            ({ version } = await b.fetchLatestBaileysVersion());
        } catch (error) {
            logger.warn({ err: error.message }, 'Gagal mengambil versi WhatsApp terbaru, memakai bawaan pustaka');
        }

        state.status = 'connecting';
        state.last_error = null;

        sock = b.makeWASocket({
            version,
            logger: baileysLogger,
            auth: {
                creds: authState.creds,
                keys: b.makeCacheableSignalKeyStore(authState.keys, baileysLogger),
            },
            msgRetryCounterCache,
            browser: b.Browsers?.macOS ? b.Browsers.macOS('Desktop') : ['Mac OS', 'Safari', '16.5'],
            connectTimeoutMs: 60_000,
            keepAliveIntervalMs: 25_000,
            // Batas waktu berhingga membuat kueri awal gagal 408 sesaat setelah tersambung.
            defaultQueryTimeoutMs: undefined,
            syncFullHistory: false,
            // Jangan tampil "online", supaya notifikasi di HP admin tetap berbunyi.
            markOnlineOnConnect: false,
            generateHighQualityLinkPreview: false,
        });

        const current = sock;

        current.ev.on('creds.update', saveCreds);
        current.ev.on('connection.update', (update) => onConnectionUpdate(current, update).catch((error) => logger.error({ err: error.message }, 'connection.update gagal')));
        current.ev.on('messages.upsert', (event) => onMessages(current, event).catch((error) => logger.error({ err: error.message }, 'messages.upsert gagal')));
    } catch (error) {
        logger.error({ err: error.message }, 'Gagal memulai sesi WhatsApp');

        if (isPaired()) {
            // Nomor sudah tertaut: jangan berhenti hanya karena satu percobaan gagal.
            scheduleReconnect('gagal memulai sesi: ' + error.message);
        } else {
            setDisconnected('Gagal memulai sesi: ' + error.message);
        }
    } finally {
        starting = false;
    }
}

/**
 * Sambung ulang otomatis untuk nomor yang sudah tertaut. Tidak pernah menyerah:
 * setelah beberapa percobaan cepat, terus mencoba tiap beberapa menit.
 */
function scheduleReconnect(reason) {
    reconnectAttempts += 1;

    const delay = reconnectDelay(reconnectAttempts);
    logger.warn({ attempt: reconnectAttempts, delay, reason }, 'Menyambung ulang');
    state.status = 'connecting';
    state.qr = null;
    state.connected_at = null;
    state.last_error = 'Sambungan terputus (' + reason + '), menyambung ulang.';

    if (reconnectTimer) clearTimeout(reconnectTimer);
    reconnectTimer = setTimeout(() => {
        reconnectTimer = null;
        start();
    }, delay);
}

async function onConnectionUpdate(current, update) {
    if (current !== sock) return; // event dari soket lama

    const { connection, lastDisconnect, qr } = update;

    if (qr) {
        qrStartedAt = qrStartedAt || Date.now();

        if (Date.now() - qrStartedAt > QR_GIVE_UP_MS) {
            // Terus-menerus membuat QR tanpa dipindai bisa membuat nomor dibatasi WhatsApp.
            logger.warn('QR tidak dipindai, berhenti menunggu');
            closeSocket();
            wipeCredentials();
            setDisconnected('QR tidak dipindai. Tekan "Sambungkan" untuk mencoba lagi.');

            return;
        }

        state.qr = await QRCode.toDataURL(qr, { errorCorrectionLevel: 'M', margin: 1, width: 320 });
        state.status = 'qr';
    }

    if (connection === 'open') {
        reconnectAttempts = 0;
        qrStartedAt = null;
        state.status = 'connected';
        state.qr = null;
        state.last_error = null;
        state.phone = jidToDigits(current.user?.id);
        state.name = current.user?.name || current.user?.verifiedName || null;
        state.connected_at = new Date().toISOString();
        logger.info({ phone: state.phone }, 'WhatsApp tersambung');

        return;
    }

    if (connection !== 'close') return;

    const code = lastDisconnect?.error?.output?.statusCode;
    const reason = lastDisconnect?.error?.message || 'sambungan ditutup';
    logger.warn({ code, reason }, 'Sambungan WhatsApp ditutup');

    switch (closeAction(code, { paired: isPaired() })) {
        case 'wipe':
            // Tautan dicabut dari HP: harus scan ulang.
            closeSocket();
            wipeCredentials();
            setDisconnected('Tautan WhatsApp dicabut. Scan ulang untuk menyambungkan.');
            break;

        case 'hold':
            // Jangan saling menendang dengan sesi lain: tunggu admin. Kredensial dipertahankan.
            closeSocket();
            setDisconnected('Sambungan digantikan sesi lain atau ditolak WhatsApp (' + reason + ').');
            break;

        case 'restart':
            // Normal terjadi tepat setelah QR dipindai.
            state.status = 'connecting';
            state.qr = null;
            start();
            break;

        case 'expire-qr':
            // Belum pernah tertaut (QR kedaluwarsa): jangan membuat QR baru tanpa diminta.
            closeSocket();
            wipeCredentials();
            setDisconnected('QR kedaluwarsa. Tekan "Sambungkan" untuk mencoba lagi.');
            break;

        default:
            // Gangguan sementara (termasuk galat stream berkode 500): kredensial tetap, sambung ulang.
            scheduleReconnect(reason);
    }
}

/* ============================== Chat masuk -> webhook ============================== */

/** Isi teks dan jenis pesan; null untuk pesan protokol yang tidak perlu diteruskan. */
function describeMessage(message) {
    let content = message.message;

    if (!content) return null;

    // Buka pembungkus (pesan sementara, sekali lihat, hasil edit perangkat lain).
    content = content.ephemeralMessage?.message || content.viewOnceMessage?.message || content.viewOnceMessageV2?.message || content.documentWithCaptionMessage?.message || content;

    if (content.conversation) return { type: 'text', text: content.conversation };
    if (content.extendedTextMessage?.text) return { type: 'text', text: content.extendedTextMessage.text };
    if (content.imageMessage) return { type: 'image', text: content.imageMessage.caption || '' };
    if (content.videoMessage) return { type: 'video', text: content.videoMessage.caption || '' };
    if (content.documentMessage) return { type: 'document', text: content.documentMessage.caption || '' };
    if (content.audioMessage) return { type: 'audio', text: '' };
    if (content.stickerMessage) return { type: 'sticker', text: '' };
    if (content.buttonsResponseMessage?.selectedDisplayText) return { type: 'text', text: content.buttonsResponseMessage.selectedDisplayText };
    if (content.listResponseMessage?.title) return { type: 'text', text: content.listResponseMessage.title };

    return null; // reaksi, protokol, panggilan, dsb.
}

/**
 * JID bernomor telepon untuk lawan bicara. WhatsApp kini sering memakai alamat
 * "@lid" (tanpa nomor); nomor aslinya dicari dari data pendamping pesan.
 */
async function resolvePhoneJid(current, message) {
    const jid = message.key.remoteJid;

    if (jid.endsWith('@s.whatsapp.net')) return jidToDigits(jid) + '@s.whatsapp.net';

    const candidates = [message.key.remoteJidAlt, message.key.senderPn, message.senderPn, message.key.participantPn];

    for (const candidate of candidates) {
        const digits = jidToDigits(candidate);

        if (candidate && String(candidate).includes('@s.whatsapp.net') && /^\d{8,15}$/.test(digits)) {
            return digits + '@s.whatsapp.net';
        }
    }

    try {
        const mapped = await current.signalRepository?.lidMapping?.getPNForLID?.(jid);

        if (mapped && /^\d{8,15}$/.test(jidToDigits(mapped))) {
            return jidToDigits(mapped) + '@s.whatsapp.net';
        }
    } catch {
        /* abaikan */
    }

    return null;
}

async function onMessages(current, event) {
    if (current !== sock || event.type !== 'notify') return;

    for (const message of event.messages) {
        const jid = message.key?.remoteJid || '';

        // Hanya chat pribadi. Grup, status, saluran, dan siaran dilewati.
        if (!jid.endsWith('@s.whatsapp.net') && !jid.endsWith('@lid')) continue;

        const described = describeMessage(message);

        if (!described) continue;

        // Sengaja tidak mengirim tanda dibaca: tanda dibaca otomatis berisiko membuat nomor diblokir.
        const phoneJid = await resolvePhoneJid(current, message);

        await forward({
            id: message.key.id,
            fromMe: Boolean(message.key.fromMe),
            isGroup: false,
            // Alamat untuk membalas: nomor telepon bila diketahui, kalau tidak alamat aslinya.
            chat: phoneJid || jid,
            phone: phoneJid ? jidToDigits(phoneJid) : null,
            pushName: message.key.fromMe ? null : message.pushName || null,
            type: described.type,
            message: described.text,
            timestamp: Number(message.messageTimestamp) || Math.floor(Date.now() / 1000),
        });
    }
}

async function forward(payload) {
    const url = webhookUrl();

    if (!url) {
        logger.warn('Chat masuk tidak diteruskan: alamat webhook belum diatur');

        return;
    }

    for (let attempt = 1; attempt <= 2; attempt += 1) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify(payload),
                signal: AbortSignal.timeout(15_000),
            });

            if (response.ok) return;

            logger.warn({ status: response.status, attempt }, 'Webhook menolak chat masuk');
        } catch (error) {
            logger.warn({ err: error.message, attempt }, 'Webhook tidak terjangkau');
        }

        await new Promise((resolve) => setTimeout(resolve, 2_000));
    }
}

/* ============================== HTTP API ============================== */

const app = express();
app.use(express.json({ limit: '1mb' }));

app.get('/health', (req, res) => res.json({ ok: true }));

app.use((req, res, next) => {
    const header = req.get('authorization') || '';
    const token = header.toLowerCase().startsWith('bearer ') ? header.slice(7).trim() : (req.get('x-api-key') || '').trim();

    const given = Buffer.from(token);
    const expected = Buffer.from(API_KEY);

    if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) {
        return res.status(401).json({ ok: false, error: 'Kunci API salah.' });
    }

    next();
});

const publicState = () => ({
    ok: true,
    status: state.status,
    qr: state.status === 'qr' ? state.qr : null,
    phone: state.phone,
    name: state.name,
    connected_at: state.connected_at,
    last_error: state.last_error,
    webhook_set: webhookUrl() !== '',
});

app.get('/api/state', (req, res) => res.json(publicState()));

app.post('/api/connect', async (req, res) => {
    const url = typeof req.body?.webhook_url === 'string' ? req.body.webhook_url.trim() : '';

    if (/^https?:\/\//i.test(url)) {
        writeSettings({ ...readSettings(), webhook_url: url });
    }

    if (state.status === 'disconnected') {
        reconnectAttempts = 0;
        qrStartedAt = null;
        await start();

        // Beri waktu sebentar supaya QR pertama ikut dalam jawaban ini.
        for (let i = 0; i < 16 && state.status === 'connecting'; i += 1) {
            await new Promise((resolve) => setTimeout(resolve, 250));
        }
    }

    res.json(publicState());
});

app.post('/api/logout', async (req, res) => {
    try {
        if (sock && state.status === 'connected') {
            await sock.logout(); // mencabut tautan di HP juga
        }
    } catch (error) {
        logger.warn({ err: error.message }, 'Logout ke WhatsApp gagal, kredensial tetap dihapus');
    }

    closeSocket();
    wipeCredentials();
    setDisconnected(null);
    res.json(publicState());
});

async function send(req, res) {
    const to = String(req.body?.to || '').trim();
    const text = String(req.body?.message ?? req.body?.text ?? '');

    if (!to || !text.trim()) {
        return res.status(422).json({ ok: false, error: 'Isi "to" dan "message".' });
    }

    if (state.status !== 'connected' || !sock) {
        return res.status(503).json({ ok: false, error: 'WhatsApp belum tersambung.' });
    }

    let jid = to;

    if (!jid.includes('@')) {
        let digits = jid.replace(/\D/g, '');

        if (digits.startsWith('0')) digits = '62' + digits.slice(1);
        if (!/^\d{8,15}$/.test(digits)) {
            return res.status(422).json({ ok: false, error: 'Nomor tujuan tidak valid.' });
        }

        jid = digits + '@s.whatsapp.net';
    } else if (!/^[\d:\-]+@(s\.whatsapp\.net|lid|g\.us)$/.test(jid)) {
        return res.status(422).json({ ok: false, error: 'Alamat tujuan tidak valid.' });
    }

    try {
        const sent = await sock.sendMessage(jid, { text });

        res.json({ ok: true, id: sent?.key?.id || null });
    } catch (error) {
        logger.warn({ err: error.message, to: jid }, 'Gagal mengirim pesan');
        res.status(502).json({ ok: false, error: 'Gagal mengirim: ' + error.message });
    }
}

app.post('/api/send', send);
app.post('/send', send);

app.use((req, res) => res.status(404).json({ ok: false, error: 'Tidak ditemukan.' }));

const server = app.listen(PORT, HOST, () => {
    logger.info(`Gateway WhatsApp Kasir UMKM berjalan di http://${HOST}:${PORT}`);

    // Sudah pernah tertaut: sambung sendiri tanpa menunggu admin.
    if (isPaired()) start();
});

function shutdown() {
    closeSocket();
    server.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 3_000).unref();
}

process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
process.on('unhandledRejection', (error) => logger.error({ err: error?.message || String(error) }, 'unhandledRejection'));
