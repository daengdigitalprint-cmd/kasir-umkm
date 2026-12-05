/**
 * Template pesan follow-up WhatsApp untuk pemilik toko (dipakai di dashboard superadmin).
 * Pesan dipilih otomatis dari kondisi toko: status langganan, trial, serta sudah/belumnya
 * ada produk dan transaksi. Semua fungsi di sini murni (tanpa efek samping).
 */

export interface FollowUpStore {
    name: string;
    is_active: boolean;
    subscription_end: string | null;
    created_at: string;
    pro_trial_used?: boolean;
    pro_trial_active?: boolean;
    pro_trial_end?: string | null;
    owner?: { name: string; phone: string | null } | null;
    subscription_plan?: { slug?: string | null; price?: number | null } | null;
    /** Diisi server; undefined berarti tidak diketahui (jangan dianggap nol). */
    products_count?: number | null;
    transactions_count?: number | null;
    transactions_max_created_at?: string | null;
}

export type FollowUpKey =
    | 'bantu_input'
    | 'belum_produk'
    | 'belum_transaksi'
    | 'lama_tidak_aktif'
    | 'tawarkan_trial'
    | 'trial_berjalan'
    | 'trial_segera_habis'
    | 'trial_selesai'
    | 'langganan_segera_habis'
    | 'langganan_habis'
    | 'premium_aktif'
    | 'toko_nonaktif'
    | 'sapaan_umum';

export interface FollowUpOption {
    key: FollowUpKey;
    label: string;
    /** Alasan singkat kenapa template ini cocok untuk toko ini. */
    reason: string;
    message: string;
}

const DAY = 1000 * 60 * 60 * 24;
/** Toko gratis dianggap "lama tidak aktif" bila transaksi terakhirnya lebih dari ini. */
const IDLE_DAYS = 14;
/** Trial dianggap "segera habis" bila sisa harinya tidak lebih dari ini. */
const TRIAL_ENDING_DAYS = 3;
/** Langganan dianggap "segera habis" bila sisa harinya tidak lebih dari ini. */
const SUBSCRIPTION_ENDING_DAYS = 7;
/** Tawaran "kami bantu inputkan" tetap ditampilkan selama produknya belum lebih dari ini. */
const FEW_PRODUCTS = 5;

const PLAN_NAMES: Record<string, string> = {
    starter: 'Starter',
    'starter-tahunan': 'Starter',
    growup: 'GrowUp',
    'growup-tahunan': 'GrowUp',
};

const formatDate = (date: string | Date) => new Date(date).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
const formatNumber = (n: number) => new Intl.NumberFormat('id-ID').format(n);

/** Selisih hari ke depan (dibulatkan ke atas); negatif bila sudah lewat. */
const daysUntil = (date: string, now: Date) => Math.ceil((new Date(date).getTime() - now.getTime()) / DAY);
/** Sudah berapa hari berlalu sejak tanggal itu (dibulatkan ke bawah). */
const daysSince = (date: string, now: Date) => Math.max(0, Math.floor((now.getTime() - new Date(date).getTime()) / DAY));

const inDays = (n: number) => (n <= 0 ? 'hari ini' : n === 1 ? 'besok' : `${n} hari lagi`);
const daysAgo = (n: number) => (n <= 0 ? 'hari ini' : n === 1 ? 'kemarin' : `${n} hari lalu`);

/** Nama panggilan: kata pertama dari nama pemilik, dirapikan huruf besarnya. */
export function firstName(fullName?: string | null): string {
    const word = (fullName ?? '').trim().split(/\s+/)[0] ?? '';
    if (!word) return '';
    const plain = word === word.toLowerCase() || word === word.toUpperCase();
    return plain ? word.charAt(0).toUpperCase() + word.slice(1).toLowerCase() : word;
}

/** Nomor WhatsApp internasional tanpa tanda (62…), atau null bila nomornya tidak layak. */
export function waNumber(phone?: string | null): string | null {
    let digits = (phone || '').replace(/\D+/g, '');
    if (digits.startsWith('0')) digits = '62' + digits.slice(1);
    else if (digits.startsWith('8')) digits = '62' + digits;
    return digits.length >= 9 ? digits : null;
}

/** Link wa.me; bila pesan diisi, WhatsApp terbuka dengan pesan itu sudah terketik. */
export function waUrl(phone?: string | null, message?: string | null): string | null {
    const number = waNumber(phone);
    if (!number) return null;
    const text = (message ?? '').trim();
    return text ? `https://wa.me/${number}?text=${encodeURIComponent(text)}` : `https://wa.me/${number}`;
}

function isFreeStarter(store: FollowUpStore): boolean {
    const slug = store.subscription_plan?.slug ?? '';
    const price = Number(store.subscription_plan?.price ?? NaN);
    return (slug === 'starter' || slug === 'starter-tahunan') && Number.isFinite(price) && price === 0;
}

/**
 * Toko dengan paket berbayar (punya paket, dan bukan Starter gratis).
 * Trial Pro menempelkan paket GrowUp ke toko, tapi selama trial berjalan toko itu belum membayar.
 */
function isPaid(store: FollowUpStore): boolean {
    return !!store.subscription_plan?.slug && !isFreeStarter(store) && !store.pro_trial_active;
}

function planName(store: FollowUpStore): string {
    const slug = store.subscription_plan?.slug ?? '';
    return PLAN_NAMES[slug] ?? '';
}

/**
 * Template yang paling cocok untuk kondisi toko saat ini.
 * Urutan: toko nonaktif → paket berbayar → produk kosong → trial berjalan → toko gratis (dari yang paling awal mandek).
 */
export function pickFollowUpKey(store: FollowUpStore, now: Date = new Date()): FollowUpKey {
    if (!store.is_active) return 'toko_nonaktif';

    if (isPaid(store)) {
        if (!store.subscription_end) return 'premium_aktif';
        if (new Date(store.subscription_end).getTime() < now.getTime()) return 'langganan_habis';
        return daysUntil(store.subscription_end, now) <= SUBSCRIPTION_ENDING_DAYS ? 'langganan_segera_habis' : 'premium_aktif';
    }

    // Produk kosong adalah titik mandek terbesar toko baru, juga selama trial:
    // tawarkan bantuan input lebih dulu daripada mengingatkan soal trial.
    if (store.products_count === 0) return 'bantu_input';

    if (store.pro_trial_active) {
        const left = store.pro_trial_end ? daysUntil(store.pro_trial_end, now) : null;
        return left !== null && left <= TRIAL_ENDING_DAYS ? 'trial_segera_habis' : 'trial_berjalan';
    }

    if (store.transactions_count === 0) return 'belum_transaksi';
    if (store.transactions_max_created_at && daysSince(store.transactions_max_created_at, now) > IDLE_DAYS) return 'lama_tidak_aktif';
    if (store.pro_trial_used) return 'trial_selesai';
    if (store.transactions_count == null) return 'sapaan_umum';
    return 'tawarkan_trial';
}

/** Semua template yang masuk akal untuk toko ini; yang disarankan selalu di urutan pertama. */
export function followUpOptions(store: FollowUpStore, now: Date = new Date()): FollowUpOption[] {
    const nama = firstName(store.owner?.name);
    const sapaan = nama ? `Kak ${nama}` : 'Kak';
    const toko = `*${store.name}*`;
    const buka = `Halo ${sapaan} 👋\nSaya dari tim Kasir UMKM.`;
    const paket = planName(store);
    const langganan = paket ? `Langganan ${paket}` : 'Langganan';

    const produk = store.products_count;
    const transaksi = store.transactions_count;
    const terakhir = store.transactions_max_created_at ?? null;
    const sejakDaftar = daysSince(store.created_at, now);
    const free = !isPaid(store);
    const paid = isPaid(store);

    const options: FollowUpOption[] = [];
    const add = (key: FollowUpKey, label: string, reason: string, body: string) =>
        options.push({ key, label, reason, message: `${buka} ${body}`.trim() });

    // Kami yang menginputkan produknya: untuk toko yang produknya kosong atau baru segelintir dan belum berjualan.
    if (free && produk != null && produk <= FEW_PRODUCTS && (transaksi ?? 0) === 0) {
        const kirim =
            `Cukup kirim daftar produk dan harganya ke chat ini. Boleh foto menu, foto daftar harga, catatan tulisan tangan, atau file Excel. ` +
            `Kami yang masukkan ke aplikasi, ${sapaan} tinggal cek lalu langsung bisa dipakai jualan.`;
        add(
            'bantu_input',
            'Tawarkan bantu input',
            produk === 0 ? `Daftar ${daysAgo(sejakDaftar)}, produk masih kosong` : `Baru ${formatNumber(produk)} produk, belum ada transaksi`,
            produk === 0
                ? `Terima kasih sudah mendaftarkan ${toko} ${daysAgo(sejakDaftar)} 🙏

` +
                      `Saya lihat produknya belum diisi, Kak. Mengisi produk memang bagian yang paling makan waktu, jadi biar kami bantu inputkan, gratis.

` +
                      kirim
                : `Saya lihat ${toko} baru punya ${formatNumber(produk)} produk dan belum ada transaksi.

` +
                      `Kalau sisanya belum sempat diisi, biar kami bantu inputkan, gratis.

` +
                      kirim,
        );
    }

    if (free && produk === 0) {
        add(
            'belum_produk',
            'Belum isi produk',
            `Daftar ${daysAgo(sejakDaftar)}, produk masih kosong`,
            `Terima kasih sudah mendaftarkan ${toko} ${daysAgo(sejakDaftar)} 🙏\n\n` +
                `Saya lihat produknya belum diisi, Kak. Ada kendala saat mulai? ` +
                `Kalau ada yang bingung, saya bisa pandu langkah demi langkah lewat chat ini sampai tokonya siap dipakai jualan.`,
        );
    }

    if (free && transaksi === 0 && (produk ?? 0) > 0) {
        add(
            'belum_transaksi',
            'Belum ada transaksi',
            `${formatNumber(produk ?? 0)} produk, belum ada transaksi`,
            `Saya lihat ${toko} sudah punya ${formatNumber(produk ?? 0)} produk, tapi belum ada transaksi yang tercatat.\n\n` +
                `Ada kendala di halaman kasir, Kak? Kalau mau, saya pandu transaksi pertamanya lewat chat ini, cuma butuh beberapa menit.`,
        );
    }

    if (terakhir && daysSince(terakhir, now) > IDLE_DAYS) {
        const lama = daysSince(terakhir, now);
        add(
            'lama_tidak_aktif',
            'Lama tidak aktif',
            `Transaksi terakhir ${daysAgo(lama)}`,
            `Saya lihat ${toko} terakhir mencatat transaksi ${daysAgo(lama)} (${formatDate(terakhir)}).\n\n` +
                `Boleh tahu ada kendala apa, Kak? Masukannya sangat berarti buat kami, dan kalau ada yang bisa dibantu supaya bisa dipakai lagi, saya siap bantu.`,
        );
    }

    if (store.pro_trial_active) {
        const left = store.pro_trial_end ? daysUntil(store.pro_trial_end, now) : null;
        const sampai = store.pro_trial_end ? ` sampai ${formatDate(store.pro_trial_end)}` : '';
        if (left !== null && left <= TRIAL_ENDING_DAYS) {
            add(
                'trial_segera_habis',
                'Trial segera habis',
                `Trial Pro berakhir ${inDays(left)}`,
                `Mau mengingatkan, Trial Pro di ${toko} berakhir ${inDays(left)} (${formatDate(store.pro_trial_end!)}).\n\n` +
                    `Supaya fitur Pro tetap bisa dipakai, ${sapaan} bisa lanjut berlangganan dari menu Langganan di aplikasi. ` +
                    `Mau saya bantu pilihkan paket yang paling cocok?`,
            );
        }
        add(
            'trial_berjalan',
            'Trial berjalan',
            left !== null ? `Trial Pro, sisa ${Math.max(0, left)} hari` : 'Trial Pro sedang berjalan',
            `Trial Pro di ${toko} sedang berjalan${sampai}.\n\n` +
                `Bagaimana sejauh ini, Kak? Ada fitur yang masih bingung atau belum sempat dicoba? Saya bisa bantu jelaskan lewat chat ini.`,
        );
    }

    if (free && !store.pro_trial_active && store.pro_trial_used) {
        const selesai = store.pro_trial_end ? ` pada ${formatDate(store.pro_trial_end)}` : '';
        add(
            'trial_selesai',
            'Trial sudah selesai',
            store.pro_trial_end ? `Trial Pro selesai ${daysAgo(daysSince(store.pro_trial_end, now))}` : 'Trial Pro sudah dipakai',
            `Trial Pro di ${toko} sudah selesai${selesai}.\n\n` +
                `Bagaimana pengalamannya, Kak? Kalau ada fitur Pro yang terasa membantu, ${sapaan} bisa lanjut berlangganan dari menu Langganan di aplikasi. ` +
                `Kalau ada yang kurang pas, saya juga senang dengar masukannya.`,
        );
    }

    if (free && store.is_active && !store.pro_trial_active && !store.pro_trial_used && (transaksi ?? 0) > 0) {
        add(
            'tawarkan_trial',
            'Tawarkan Trial Pro',
            `${formatNumber(transaksi ?? 0)} transaksi, belum pernah trial`,
            `Terima kasih sudah memakai Kasir UMKM di ${toko}, sudah ${formatNumber(transaksi ?? 0)} transaksi tercatat 🙏\n\n` +
                `${sapaan} belum mencoba Trial Pro. Mau saya aktifkan supaya bisa coba fitur lengkapnya gratis selama 7 hari? Cukup balas *MAU* ya.`,
        );
    }

    if (paid && store.subscription_end) {
        const left = daysUntil(store.subscription_end, now);
        const sudahHabis = new Date(store.subscription_end).getTime() < now.getTime();
        if (sudahHabis) {
            const lewat = daysSince(store.subscription_end, now);
            add(
                'langganan_habis',
                'Langganan habis',
                `Langganan berakhir ${daysAgo(lewat)}`,
                `${langganan} untuk ${toko} sudah berakhir ${daysAgo(lewat)} (${formatDate(store.subscription_end)}).\n\n` +
                    `Untuk memakai lagi fitur lengkapnya, perpanjangan bisa dilakukan dari menu Langganan di aplikasi. ` +
                    `Ada kendala yang membuat belum lanjut, Kak? Saya siap bantu.`,
            );
        } else if (left <= SUBSCRIPTION_ENDING_DAYS) {
            add(
                'langganan_segera_habis',
                'Langganan segera habis',
                `Langganan berakhir ${inDays(left)}`,
                `Mau mengingatkan, langganan${paket ? ` ${paket}` : ''} untuk ${toko} berakhir ${inDays(left)} (${formatDate(store.subscription_end)}).\n\n` +
                    `Supaya pemakaiannya tidak terputus, perpanjangan bisa dilakukan dari menu Langganan di aplikasi. ` +
                    `Kalau butuh bantuan soal pembayaran, kabari saya di sini ya.`,
            );
        }
    }

    if (paid && store.is_active && !(store.subscription_end && new Date(store.subscription_end).getTime() < now.getTime())) {
        add(
            'premium_aktif',
            'Sapa pelanggan Premium',
            paket ? `Paket ${paket} aktif` : 'Paket berbayar aktif',
            `Terima kasih sudah berlangganan${paket ? ` paket ${paket}` : ''} untuk ${toko} 🙏\n\n` +
                `Sejauh ini lancar, Kak? Kalau ada kendala atau usulan fitur, langsung kabari saya di sini ya.`,
        );
    }

    if (!store.is_active) {
        add(
            'toko_nonaktif',
            'Toko nonaktif',
            'Toko berstatus nonaktif',
            `Saya lihat ${toko} saat ini berstatus nonaktif.\n\n` +
                `Kalau ${sapaan} ingin memakainya lagi atau ada yang perlu dibantu, kabari saya di sini ya.`,
        );
    }

    add('sapaan_umum', 'Sapaan umum', 'Pesan pembuka netral', `Saya mau menyapa soal ${toko}.\n\nAda yang bisa saya bantu, Kak?`);

    // Yang disarankan naik ke urutan pertama; sisanya tetap pada urutan di atas.
    const picked = pickFollowUpKey(store, now);
    const index = options.findIndex((o) => o.key === picked);
    if (index > 0) options.unshift(...options.splice(index, 1));
    return options;
}
