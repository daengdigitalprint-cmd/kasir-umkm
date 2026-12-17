const test = require('node:test');
const assert = require('node:assert/strict');
const { closeAction, reconnectDelay } = require('../reconnect-policy');

test('galat stream berkode 500 tidak menghapus kredensial', () => {
    // Kejadian nyata di produksi: "Stream Errored (ack)" berkode 500 membuat nomor harus scan ulang.
    assert.equal(closeAction(500, { paired: true }), 'reconnect');
});

test('gangguan sementara menyambung ulang', () => {
    for (const code of [408, 428, 503, undefined]) {
        assert.equal(closeAction(code, { paired: true }), 'reconnect');
    }
});

test('hanya 401 yang menghapus kredensial', () => {
    assert.equal(closeAction(401, { paired: true }), 'wipe');
    assert.equal(closeAction(401, { paired: false }), 'wipe');
});

test('515 menyambung lagi saat itu juga, tertaut atau belum', () => {
    assert.equal(closeAction(515, { paired: true }), 'restart');
    assert.equal(closeAction(515, { paired: false }), 'restart');
});

test('sesi digantikan atau ditolak: berhenti tanpa menghapus kredensial', () => {
    for (const code of [440, 411, 403]) {
        assert.equal(closeAction(code, { paired: true }), 'hold');
    }
});

test('QR yang tidak dipindai tidak dicoba ulang sendiri', () => {
    assert.equal(closeAction(408, { paired: false }), 'expire-qr');
    assert.equal(closeAction(500, { paired: false }), 'expire-qr');
});

test('jeda sambung ulang berlipat, dibatasi 1 menit, lalu 5 menit tanpa pernah menyerah', () => {
    assert.equal(reconnectDelay(1), 2_000);
    assert.equal(reconnectDelay(2), 4_000);
    assert.equal(reconnectDelay(5), 32_000);
    assert.equal(reconnectDelay(6), 60_000);
    assert.equal(reconnectDelay(12), 60_000);
    assert.equal(reconnectDelay(13), 300_000);
    assert.equal(reconnectDelay(5_000), 300_000);
});
