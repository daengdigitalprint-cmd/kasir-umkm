<?php

namespace App\Support;

use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Layar Pelanggan (customer display): layar kedua yang menghadap pembeli dan menampilkan
 * belanjaan, total, pembayaran, serta banner promo saat kasir sedang menganggur.
 *
 * Dua cara pakai, keduanya membuka halaman publik yang sama (/layar/{token}):
 *  - monitor kedua di perangkat kasir → sinkron instan lewat BroadcastChannel di browser;
 *  - tablet/HP terpisah → POS mengirim keadaan keranjang ke server, layar mengambilnya berkala.
 *
 * Fitur dinyalakan di Pengaturan → Fitur (lihat OptionalFeatures: customer_display);
 * halaman Layar Pelanggan hanya mengatur tampilannya. Pengaturan disimpan di settings toko
 * (awalan customer_display_). Keadaan keranjang hanya disimpan di cache (tidak masuk
 * database) dan kedaluwarsa sendiri.
 */
class CustomerDisplay
{
    public const MAX_BANNERS = 8;

    /** Ukuran banner yang disarankan: layar penuh mendatar (16:9). */
    public const BANNER_WIDTH = 1920;

    public const BANNER_HEIGHT = 1080;

    public const BANNER_MAX_KB = 3072;

    public const MAX_ITEMS = 150;

    /**
     * Tata letak saat ada belanjaan (saat kasir kosong selalu banner layar penuh):
     *  - minimarket  : promo besar di kiri, belanjaan + total di kanan;
     *  - minimarket2 : dua gambar promo bertumpuk di kiri, belanjaan + total di kanan;
     *  - klasik      : belanjaan di kiri, total + banner kecil di kanan;
     *  - fokus       : belanjaan di kiri, total di kanan, tanpa banner.
     */
    public const LAYOUTS = ['minimarket', 'minimarket2', 'klasik', 'fokus'];

    public const DEFAULT_LAYOUT = 'minimarket';

    /** Layar dianggap terhubung bila mengambil data dalam rentang ini (detik). */
    public const PRESENCE_SECONDS = 30;

    private const STATE_TTL_HOURS = 12;

    private const KEY_ENABLED = 'customer_display_enabled';

    private const KEY_TOKEN = 'customer_display_token';

    private const KEY_BANNERS = 'customer_display_banners';

    private const DEFAULT_WELCOME = 'Selamat datang';

    private const DEFAULT_THANKS = 'Terima kasih, sampai jumpa lagi';

    public static function enabled(?Store $store): bool
    {
        return $store !== null && (bool) ($store->settings[self::KEY_ENABLED] ?? false);
    }

    /** Token tautan layar; dibuat saat pertama dibutuhkan. */
    public static function token(Store $store): string
    {
        $token = $store->settings[self::KEY_TOKEN] ?? null;
        if (is_string($token) && $token !== '') {
            return $token;
        }

        return self::regenerateToken($store);
    }

    /** Ganti token: tautan lama langsung tidak berlaku (mis. tablet hilang). */
    public static function regenerateToken(Store $store): string
    {
        $settings = $store->settings ?? [];
        $old = $settings[self::KEY_TOKEN] ?? null;
        $settings[self::KEY_TOKEN] = $token = Str::lower(Str::random(32));
        $store->update(['settings' => $settings]);

        if (is_string($old) && $old !== '') {
            Cache::forget(self::tokenCacheKey($old));
        }

        return $token;
    }

    public static function publicUrl(Store $store): string
    {
        return url('/layar/'.self::token($store));
    }

    /**
     * Cari toko dari token tautan. Hasilnya di-cache karena layar memanggil ini tiap detik;
     * token → id toko + versi pengaturan (layar memuat ulang dirinya bila versi berubah).
     *
     * @return array{store_id: int, version: string}|null
     */
    public static function resolveToken(string $token): ?array
    {
        if (! preg_match('/^[a-z0-9]{32}$/', $token)) {
            return null;
        }

        $hit = Cache::remember(self::tokenCacheKey($token), now()->addMinutes(30), function () use ($token) {
            $store = Store::query()->where('settings->'.self::KEY_TOKEN, $token)->first();
            if (! $store || ! self::enabled($store) || ! $store->is_active) {
                return ['store_id' => 0, 'version' => ''];
            }

            return ['store_id' => (int) $store->id, 'version' => self::version($store)];
        });

        return ($hit['store_id'] ?? 0) > 0 ? $hit : null;
    }

    /**
     * Pengaturan untuk halaman layar (publik): hanya hal yang memang tampil ke pembeli.
     *
     * @return array<string, mixed>
     */
    public static function screenConfig(Store $store): array
    {
        $s = $store->settings ?? [];

        return [
            'store_name' => $store->name,
            'logo_url' => self::url($store->logo),
            'welcome' => self::text($s['customer_display_welcome'] ?? null, self::DEFAULT_WELCOME),
            'tagline' => self::text($s['customer_display_tagline'] ?? null, ''),
            'thanks' => self::text($s['customer_display_thanks'] ?? null, self::DEFAULT_THANKS),
            'banner_urls' => array_column(self::banners($store), 'url'),
            'banner_seconds' => self::bannerSeconds($s),
            'layout' => self::layout($s),
            'accent_color' => self::color($s),
            'qris_image_url' => ($s['customer_display_show_qris'] ?? true) ? self::qrisImageUrl($store) : null,
            'currency' => $store->currency ?: 'IDR',
            'version' => self::version($store),
        ];
    }

    /**
     * Data untuk halaman pengaturan Layar Pelanggan.
     *
     * @return array<string, mixed>
     */
    public static function settingsPayload(Store $store): array
    {
        $s = $store->settings ?? [];

        return [
            'enabled' => self::enabled($store),
            'url' => self::publicUrl($store),
            'welcome' => (string) ($s['customer_display_welcome'] ?? ''),
            'tagline' => (string) ($s['customer_display_tagline'] ?? ''),
            'thanks' => (string) ($s['customer_display_thanks'] ?? ''),
            'default_welcome' => self::DEFAULT_WELCOME,
            'default_thanks' => self::DEFAULT_THANKS,
            'banners' => self::banners($store),
            'banner_seconds' => self::bannerSeconds($s),
            'layout' => self::layout($s),
            'accent_color' => self::color($s),
            'show_qris' => (bool) ($s['customer_display_show_qris'] ?? true),
            'has_qris_image' => self::qrisImageUrl($store) !== null,
            'banner_limits' => [
                'max' => self::MAX_BANNERS,
                'width' => self::BANNER_WIDTH,
                'height' => self::BANNER_HEIGHT,
                'max_mb' => (int) (self::BANNER_MAX_KB / 1024),
            ],
        ];
    }

    /**
     * Yang dibutuhkan halaman POS untuk mengirim keranjang ke layar. null = fitur mati.
     *
     * @return array{url: string, channel: string}|null
     */
    public static function posConfig(Store $store): ?array
    {
        if (! self::enabled($store)) {
            return null;
        }

        $token = self::token($store);

        return ['url' => url('/layar/'.$token), 'channel' => self::channelName($token)];
    }

    /** Nama BroadcastChannel yang dipakai POS dan layar di browser yang sama. */
    public static function channelName(string $token): string
    {
        return 'kasir-layar-'.$token;
    }

    /** Hapus cache token: dipanggil saat saklar fitur atau pengaturan berubah. */
    public static function forget(Store $store): void
    {
        $token = $store->settings[self::KEY_TOKEN] ?? null;
        if (is_string($token) && $token !== '') {
            Cache::forget(self::tokenCacheKey($token));
        }
    }

    /** Validasi lalu simpan form pengaturan (teks, warna, banner). Saklar fitur ada di Pengaturan → Fitur. */
    public static function save(Store $store, Request $request): void
    {
        $request->validate([
            'welcome' => 'nullable|string|max:60',
            'tagline' => 'nullable|string|max:90',
            'thanks' => 'nullable|string|max:60',
            'banner_seconds' => 'required|integer|min:3|max:60',
            'layout' => ['nullable', 'string', \Illuminate\Validation\Rule::in(self::LAYOUTS)],
            'accent_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'show_qris' => 'nullable|boolean',
            'banners' => 'nullable|array|max:'.self::MAX_BANNERS,
            'banners.*' => 'file|image|mimes:jpeg,jpg,png,webp|max:'.self::BANNER_MAX_KB,
            'remove_banners' => 'nullable|array',
            'remove_banners.*' => 'string|max:150',
        ], [
            'accent_color.regex' => 'Warna tidak dikenali. Pilih lagi warnanya.',
            'layout.in' => 'Tata letak tidak dikenali. Pilih lagi tata letaknya.',
            'banner_seconds.min' => 'Pergantian banner paling cepat 3 detik.',
            'banner_seconds.max' => 'Pergantian banner paling lama 60 detik.',
            'banners.max' => 'Banner paling banyak '.self::MAX_BANNERS.' gambar.',
            'banners.*.image' => 'Banner harus berupa gambar JPG, PNG, atau WebP.',
            'banners.*.mimes' => 'Banner harus berupa gambar JPG, PNG, atau WebP.',
            'banners.*.max' => 'Ukuran tiap banner paling besar '.(int) (self::BANNER_MAX_KB / 1024).' MB.',
            'banners.*.file' => 'Banner gagal diunggah. Coba pilih ulang gambarnya.',
        ]);

        $settings = $store->settings ?? [];

        // Banner: hitung dulu hasil akhirnya, baru menyentuh berkas, supaya penolakan tidak menghapus apa pun.
        $current = self::bannerPaths($settings);
        $remove = array_map('strval', (array) $request->input('remove_banners', []));
        $kept = array_values(array_filter($current, fn (string $path) => ! in_array(basename($path), $remove, true)));
        $uploads = array_values((array) $request->file('banners', []));

        if (count($kept) + count($uploads) > self::MAX_BANNERS) {
            throw ValidationException::withMessages([
                'banners' => 'Banner paling banyak '.self::MAX_BANNERS.' gambar. Hapus dulu banner lama sebelum menambah yang baru.',
            ]);
        }

        foreach (array_diff($current, $kept) as $path) {
            Storage::disk('public')->delete($path);
        }
        foreach ($uploads as $file) {
            $kept[] = $file->store('customer-display/'.$store->id, 'public');
        }
        if ($kept === []) {
            unset($settings[self::KEY_BANNERS]);
        } else {
            $settings[self::KEY_BANNERS] = $kept;
        }

        $settings['customer_display_banner_seconds'] = (int) $request->input('banner_seconds');
        if ($request->filled('layout')) {
            $settings['customer_display_layout'] = (string) $request->input('layout');
        }
        $settings['customer_display_show_qris'] = $request->boolean('show_qris', true);

        foreach (['welcome', 'tagline', 'thanks'] as $field) {
            $value = trim((string) $request->input($field, ''));
            if ($value === '') {
                unset($settings['customer_display_'.$field]);
            } else {
                $settings['customer_display_'.$field] = $value;
            }
        }

        $color = strtolower((string) $request->input('accent_color', ''));
        if ($color === '') {
            unset($settings['customer_display_color']);
        } else {
            $settings['customer_display_color'] = $color;
        }

        if (empty($settings[self::KEY_TOKEN])) {
            $settings[self::KEY_TOKEN] = Str::lower(Str::random(32));
        }

        $store->update(['settings' => $settings]);

        // Layar yang sedang terbuka mengambil versi pengaturan baru pada pengambilan berikutnya.
        Cache::forget(self::tokenCacheKey($settings[self::KEY_TOKEN]));
    }

    /**
     * Rapikan keadaan keranjang kiriman POS: hanya kolom yang dikenal, ukurannya dibatasi.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function sanitizeState(array $input): array
    {
        $phase = in_array($input['phase'] ?? '', ['idle', 'cart', 'payment', 'paid'], true) ? $input['phase'] : 'idle';
        $num = fn ($v) => round(max(0, min(9_999_999_999, (float) (is_numeric($v) ? $v : 0))), 2);
        $str = fn ($v, int $max) => Str::limit(trim((string) (is_scalar($v) ? $v : '')), $max, '');

        $items = [];
        foreach (array_slice(array_values((array) ($input['items'] ?? [])), 0, self::MAX_ITEMS) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $items[] = [
                'name' => $str($row['name'] ?? '', 120),
                'detail' => $str($row['detail'] ?? '', 200),
                'qty' => $num($row['qty'] ?? 0),
                'unit' => $str($row['unit'] ?? '', 12),
                'total' => $num($row['total'] ?? 0),
                'discount' => $num($row['discount'] ?? 0),
            ];
        }

        $totals = [];
        foreach (['subtotal', 'discount', 'service', 'tax', 'tip', 'delivery', 'deposit', 'total', 'due'] as $key) {
            $totals[$key] = $num(($input['totals'] ?? [])[$key] ?? 0);
        }

        $payment = (array) ($input['payment'] ?? []);

        return [
            'phase' => $phase,
            'ver' => (int) max(0, min(PHP_INT_MAX, (float) ($input['ver'] ?? 0))),
            'items' => $items,
            'item_count' => $num($input['item_count'] ?? 0),
            'totals' => $totals,
            'tax_name' => $str($input['tax_name'] ?? '', 20),
            'payment' => [
                'method' => $str($payment['method'] ?? '', 40),
                'label' => $str($payment['label'] ?? '', 60),
                'paid' => $num($payment['paid'] ?? 0),
                'change' => $num($payment['change'] ?? 0),
            ],
            'customer' => $str($input['customer'] ?? '', 80),
            'cashier' => $str($input['cashier'] ?? '', 80),
        ];
    }

    /** Simpan keadaan keranjang satu kasir; kasir terakhir yang aktif menjadi bawaan layar. */
    public static function putState(Store $store, int $registerId, array $state): void
    {
        $ttl = now()->addHours(self::STATE_TTL_HOURS);
        Cache::put(self::stateKey($store->id, (string) $registerId), $state, $ttl);
        Cache::put(self::stateKey($store->id, 'last'), $registerId, $ttl);
    }

    /**
     * Keadaan untuk layar. $register kosong = kasir yang terakhir aktif.
     *
     * @return array<string, mixed>|null
     */
    public static function getState(int $storeId, ?string $register): ?array
    {
        if ($register === null || $register === '') {
            $register = (string) Cache::get(self::stateKey($storeId, 'last'), '');
            if ($register === '') {
                return null;
            }
        }

        $state = Cache::get(self::stateKey($storeId, $register));

        return is_array($state) ? $state : null;
    }

    /** Layar memberi tanda hadir (dipanggil sesekali, bukan tiap pengambilan data). */
    public static function markSeen(int $storeId): void
    {
        Cache::put('cd:seen:'.$storeId, now()->timestamp, now()->addSeconds(self::PRESENCE_SECONDS * 2));
    }

    /** Ada layar terpisah yang baru saja mengambil data? Dipakai POS untuk menampilkan "terhubung". */
    public static function remoteSeen(int $storeId): bool
    {
        $at = (int) Cache::get('cd:seen:'.$storeId, 0);

        return $at > 0 && $at >= now()->timestamp - self::PRESENCE_SECONDS;
    }

    /** Sidik pengaturan yang tampil di layar; berubah = layar memuat ulang dirinya. */
    public static function version(Store $store): string
    {
        $relevant = collect($store->settings ?? [])
            ->filter(fn ($v, $k) => str_starts_with((string) $k, 'customer_display_') || $k === 'scan_meja_payment_methods')
            ->sortKeys()
            ->all();

        return substr(md5(json_encode([$store->name, $store->logo, $relevant])), 0, 12);
    }

    /**
     * @return list<array{id: string, url: string}>
     */
    private static function banners(Store $store): array
    {
        $out = [];
        foreach (self::bannerPaths($store->settings ?? []) as $path) {
            $url = self::url($path);
            if ($url !== null) {
                $out[] = ['id' => basename($path), 'url' => $url];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private static function bannerPaths(array $settings): array
    {
        $paths = $settings[self::KEY_BANNERS] ?? [];

        return is_array($paths) ? array_values(array_filter($paths, fn ($p) => is_string($p) && $p !== '')) : [];
    }

    /** @param  array<string, mixed>  $settings */
    private static function bannerSeconds(array $settings): int
    {
        return max(3, min(60, (int) ($settings['customer_display_banner_seconds'] ?? 6)));
    }

    /** @param  array<string, mixed>  $settings */
    private static function layout(array $settings): string
    {
        $layout = $settings['customer_display_layout'] ?? null;

        return in_array($layout, self::LAYOUTS, true) ? $layout : self::DEFAULT_LAYOUT;
    }

    /** @param  array<string, mixed>  $settings */
    private static function color(array $settings): ?string
    {
        $color = $settings['customer_display_color'] ?? null;

        return is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', $color) === 1 ? strtolower($color) : null;
    }

    /** Gambar QRIS toko (diunggah di Pengaturan → metode pembayaran menu digital), bila ada. */
    private static function qrisImageUrl(Store $store): ?string
    {
        foreach ((array) ($store->settings['scan_meja_payment_methods'] ?? []) as $method) {
            if (is_array($method) && ($method['type'] ?? '') === 'qris' && ! empty($method['image'])) {
                return self::url((string) $method['image']);
            }
        }

        return null;
    }

    private static function text(mixed $value, string $default): string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : $default;
    }

    private static function url(?string $path): ?string
    {
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    private static function tokenCacheKey(string $token): string
    {
        return 'cd:token:'.$token;
    }

    private static function stateKey(int $storeId, string $register): string
    {
        return 'cd:state:'.$storeId.':'.$register;
    }
}
