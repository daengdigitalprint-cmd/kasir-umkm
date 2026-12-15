/**
 * Prerender halaman publik (beranda, panduan, tutorial, kebijakan, afiliasi) menjadi HTML statis untuk SEO.
 *
 * Kenapa: aplikasi dirender di browser (CSR), sehingga HTML awal landing kosong
 * ("Memuat...") — crawler tanpa JavaScript (Bing, preview WhatsApp/Facebook,
 * crawler AI) tidak melihat konten apa pun. Hasil prerender disisipkan ke dalam
 * <div id="app"> oleh app.blade.php; saat JavaScript jalan, Vue (createApp().mount)
 * mengganti isinya dengan versi interaktif yang identik. Tidak butuh proses Node
 * di server.
 *
 * Langkah:
 *   npx vite build --ssr                       # SSR bundle (lokal saja, di-ignore git)
 *   node scripts/prerender-landing.mjs [URL] [--only=landing,tutorial]
 *       URL = situs sumber props (default produksi), mis. https://umkm-kasir.test
 *
 * Output: resources/prerender/<nama>.html (+ <nama>.props.json untuk halaman selain beranda),
 * ikut di-deploy. Jalankan ulang setiap mengubah komponen landing atau isi halaman publik.
 * Halaman selain beranda hanya disajikan bila props kontennya masih sama dengan
 * <nama>.props.json (LandingSeo::pagePrerenderHtml) — bila basi, server kembali ke CSR biasa.
 *
 * PENTING untuk deploy: jalankan dari folder yang SAMA dengan build klien yang di-deploy
 * (worktree .deploy-build, berkas LF). Id CSS scoped Vue (data-v-xxxx) dihitung dari isi
 * berkas; folder kerja Windows ber-CRLF menghasilkan id lain sehingga HTML prerender tidak
 * cocok dengan CSS produksi (tampilan tanpa JS rusak). Skrip memeriksa ini terhadap
 * public/build/manifest.json di folder yang sama dan gagal bila ada id yang tak ditemukan.
 */

import { spawn, execSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const SSR_BUNDLE = join(ROOT, 'bootstrap/ssr/ssr.js');
const OUT_DIR = join(ROOT, 'resources/prerender');
const args = process.argv.slice(2);
const SOURCE = new URL(args.find((a) => !a.startsWith('--')) || 'https://kasirumkm.web.id/').origin;
const ONLY = (args.find((a) => a.startsWith('--only=')) || '').slice(7).split(',').filter(Boolean);

// Harus sama dengan LandingSeo::PAGE_PRERENDERS (file, path, props konten).
const TARGETS = [
    { file: 'landing', path: '/', component: 'Landing/Index', props: null, must: ['<h1', 'Pertanyaan yang Sering Diajukan', 'Paket Starter', 'lp-blog-grid'] },
    { file: 'panduan', path: '/panduan', component: 'Landing/Panduan', props: [], must: ['<h1'] },
    { file: 'tutorial', path: '/tutorial', component: 'Landing/Tutorial', props: ['tutorial'], must: ['<h1'] },
    { file: 'privacy', path: '/privacy', component: 'Landing/Privacy', props: [], must: ['<h1'] },
    { file: 'refund', path: '/refund', component: 'Landing/RefundPolicy', props: [], must: ['<h1'] },
    { file: 'terms', path: '/terms', component: 'Landing/Terms', props: [], must: ['<h1'] },
    { file: 'afiliasi', path: '/afiliasi', component: 'Affiliate/Landing', props: ['rules', 'examples', 'viewer', 'adminPreview'], must: ['<h1'] },
].filter((t) => ONLY.length === 0 || ONLY.includes(t.file));
const PORT = 13714;

if (!existsSync(SSR_BUNDLE)) {
    console.error('SSR bundle tidak ada. Jalankan dulu: npx vite build --ssr');
    process.exit(1);
}
if (/\.test\b|localhost|127\.0\.0\.1/.test(SOURCE)) {
    process.env.NODE_TLS_REJECT_UNAUTHORIZED = '0'; // sertifikat lokal (Herd)
}

const decodeEntities = (s) =>
    s.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

async function sourcePage(target) {
    const url = SOURCE + target.path;
    const res = await fetch(url, { headers: { 'User-Agent': 'umkm-kasir-prerender' } });
    if (!res.ok) throw new Error(`Gagal mengambil ${url}: HTTP ${res.status}`);
    const html = await res.text();
    const m = html.match(/<div id="app" data-page="([^"]*)"/);
    if (!m) throw new Error(`data-page tidak ditemukan di ${url}`);
    const page = JSON.parse(decodeEntities(m[1]));
    if (page.component !== target.component) throw new Error(`Komponen ${url} bukan ${target.component}: ${page.component}`);
    return page;
}

async function waitForServer() {
    for (let i = 0; i < 60; i++) {
        try {
            const r = await fetch(`http://127.0.0.1:${PORT}/health`);
            if (r.ok) return;
        } catch {
            /* belum siap */
        }
        await new Promise((r) => setTimeout(r, 250));
    }
    throw new Error('SSR server tidak merespons');
}

function stop(child) {
    if (!child.pid) return;
    try {
        if (process.platform === 'win32') execSync(`taskkill /pid ${child.pid} /T /F`, { stdio: 'ignore' });
        else process.kill(-child.pid, 'SIGTERM');
    } catch {
        /* sudah berhenti */
    }
}

// Id CSS scoped (data-v-xxxx) di HTML harus ada di CSS build klien folder ini (komponen + impornya).
function checkScopedIds(component, html) {
    const manifestPath = join(ROOT, 'public/build/manifest.json');
    if (!existsSync(manifestPath)) throw new Error('public/build/manifest.json tidak ada — build klien dulu');
    const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
    const entry = manifest[`resources/js/pages/${component}.vue`];
    if (!entry) throw new Error(`${component} tidak ada di manifest`);
    const cssFiles = [...(entry.css || []), ...(entry.imports || []).flatMap((k) => manifest[k]?.css || [])];
    const css = cssFiles.map((f) => readFileSync(join(ROOT, 'public/build', f), 'utf8')).join('');
    const missing = [...new Set(html.match(/data-v-[0-9a-f]{8}/g) || [])].filter((id) => !css.includes(id));
    if (missing.length) throw new Error(`id CSS scoped ${missing.join(', ')} tidak ada di CSS build — SSR & build klien beda sumber (CRLF?)`);
}

async function render(page) {
    const res = await fetch(`http://127.0.0.1:${PORT}/render`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(page),
    });
    if (!res.ok) throw new Error(`SSR render ${page.component} gagal: HTTP ${res.status}`);
    const { body } = await res.json();
    // Ambil isi <div id="app" ...> saja (wrapper dirender ulang oleh blade).
    return body.replace(/^\s*<div id="app"[^>]*>/, '').replace(/<\/div>\s*$/, '');
}

const server = spawn(process.execPath, [SSR_BUNDLE], { cwd: ROOT, stdio: ['ignore', 'inherit', 'inherit'], detached: process.platform !== 'win32' });
let failed = 0;
try {
    await waitForServer();
    mkdirSync(OUT_DIR, { recursive: true });
    for (const target of TARGETS) {
        try {
            const page = await sourcePage(target);
            if (target.file === 'landing') {
                // Bagian "artikel terbaru" harus selalu ada di prerender: isinya diganti server
                // dengan artikel terbaru (LandingSeo::injectLatestArticles). Bila sumber belum
                // mengirim latestArticles (mis. produksi belum di-deploy), pakai satu placeholder.
                if (!Array.isArray(page.props.latestArticles) || page.props.latestArticles.length === 0) {
                    page.props.latestArticles = [{ title: 'Artikel', url: '/blog', excerpt: null, date: null }];
                }
            }
            let inner = await render(page);
            if (target.file !== 'landing') {
                // URL absolut situs sumber -> penanda; server menggantinya dengan url('/') miliknya
                // (LandingSeo::pagePrerenderHtml), jadi prerender dari lokal aman dipakai di produksi.
                inner = inner.split(SOURCE).join('__SITE_URL__');
            }
            checkScopedIds(target.component, inner);
            for (const must of target.must) {
                if (!inner.includes(must)) throw new Error(`Hasil prerender ${target.file} tidak memuat "${must}" — periksa error SSR`);
            }

            const out = join(OUT_DIR, `${target.file}.html`);
            writeFileSync(out, `<!-- prerender: scripts/prerender-landing.mjs dari ${SOURCE}${target.path} pada ${new Date().toISOString()} -->\n${inner}\n`);
            if (target.props !== null) {
                const contentProps = Object.fromEntries(target.props.map((k) => [k, page.props[k] ?? null]));
                writeFileSync(join(OUT_DIR, `${target.file}.props.json`), JSON.stringify(contentProps) + '\n');
            }
            const text = inner.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
            console.log(`Prerender OK -> ${out}`);
            console.log(`  ${(inner.length / 1024).toFixed(1)} KB HTML, ±${text.split(' ').length} kata, h1=${(inner.match(/<h1/g) || []).length}, h2=${(inner.match(/<h2/g) || []).length}, h3=${(inner.match(/<h3/g) || []).length}`);
        } catch (e) {
            failed++;
            console.error(`GAGAL ${target.file}: ${e.message}`);
        }
    }
} finally {
    stop(server);
}
if (failed) process.exit(1);
