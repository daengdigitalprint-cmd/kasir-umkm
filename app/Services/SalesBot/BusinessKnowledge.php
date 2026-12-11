<?php

declare(strict_types=1);

namespace App\Services\SalesBot;

use App\Support\JenisUsaha;
use App\Support\PlanModules;

/**
 * Pengetahuan per jenis usaha untuk bot CS/Sales.
 *
 * Sumbernya App\Support\JenisUsaha, konten halaman "Aplikasi Kasir untuk
 * [jenis usaha]" yang setiap klaim fiturnya sudah dipastikan ada di aplikasi
 * dan ditandai bila hanya tersedia di paket berbayar. Bot hanya menerima
 * bagian untuk usaha yang sedang dibicarakan, supaya jawabannya spesifik.
 */
final class BusinessKnowledge
{
    /** Paling banyak sekian jenis usaha dijabarkan sekaligus. */
    private const MAX_TYPES = 2;

    /**
     * Kata penanda di chat, dari yang paling spesifik.
     *
     * @var array<string, list<string>>
     */
    private const KEYWORDS = [
        'aplikasi-kasir-penjual-ikan' => ['penjual ikan', 'pedagang ikan', 'jual ikan', 'jualan ikan', 'dagang ikan', 'ikan segar', 'ikan laut', 'ikan air tawar', 'lapak ikan', 'toko ikan', 'pasar ikan', 'hasil laut'],
        'aplikasi-kasir-laundry' => ['laundry', 'laundri', 'londri', 'kiloan', 'cuci setrika', 'cuci sepatu'],
        'aplikasi-kasir-barbershop' => ['barber', 'salon', 'pangkas', 'cukur', 'potong rambut', 'kapster'],
        'aplikasi-kasir-apotek' => ['apotek', 'apotik', 'toko obat', 'farmasi'],
        'aplikasi-kasir-toko-roti' => ['roti', 'bakery', 'kue', 'pastry', 'donat', 'brownies'],
        'aplikasi-kasir-cafe' => ['cafe', 'kafe', 'coffee', 'coffe', 'kopi', 'boba', 'es teh', 'thai tea', 'jus', 'minuman'],
        'aplikasi-kasir-restoran' => ['restoran', 'resto', 'rumah makan', 'warung makan', 'warteg', 'kuliner', 'bakso', 'mie ayam', 'ayam geprek', 'seafood', 'katering', 'catering', 'makanan'],
        'aplikasi-kasir-toko-kelontong' => ['kelontong', 'sembako', 'warung'],
        'aplikasi-kasir-toko-retail' => ['retail', 'minimarket', 'grosir', 'toko baju', 'butik', 'distro', 'toko bangunan', 'toko sepatu', 'kosmetik', 'elektronik'],
    ];

    /**
     * Jenis usaha di form lead dan di pengaturan toko (kunci yang sama).
     *
     * @var array<string, list<string>>
     */
    private const TYPE_KEYS = [
        'fnb' => ['aplikasi-kasir-cafe', 'aplikasi-kasir-restoran'],
        'retail' => ['aplikasi-kasir-toko-kelontong', 'aplikasi-kasir-toko-retail'],
        'bakery' => ['aplikasi-kasir-toko-roti'],
        'pharmacy' => ['aplikasi-kasir-apotek'],
        'laundry' => ['aplikasi-kasir-laundry'],
        'barbershop' => ['aplikasi-kasir-barbershop'],
        'fish' => ['aplikasi-kasir-penjual-ikan'],
    ];

    /**
     * Kelompok usaha tiap halaman, dipakai untuk menyaring modul yang relevan.
     *
     * @var array<string, string>
     */
    private const GROUPS = [
        'aplikasi-kasir-cafe' => 'fnb',
        'aplikasi-kasir-restoran' => 'fnb',
        'aplikasi-kasir-toko-kelontong' => 'retail',
        'aplikasi-kasir-toko-retail' => 'retail',
        'aplikasi-kasir-toko-roti' => 'bakery',
        'aplikasi-kasir-apotek' => 'pharmacy',
        'aplikasi-kasir-laundry' => 'laundry',
        'aplikasi-kasir-barbershop' => 'barbershop',
        'aplikasi-kasir-penjual-ikan' => 'fish',
    ];

    /**
     * Modul berbayar yang hanya masuk akal untuk kelompok usaha tertentu.
     * Modul yang tidak terdaftar di sini relevan untuk semua usaha.
     *
     * @var array<string, list<string>>
     */
    private const MODULE_GROUPS = [
        'recipes' => ['fnb', 'bakery'],
        'productions' => ['fnb', 'bakery'],
        'scan_meja' => ['fnb'],
        'kitchen_queue' => ['fnb'],
        'upsell' => ['fnb', 'bakery'],
        'delivery' => ['fnb', 'bakery', 'retail', 'pharmacy'],
    ];

    /** Kata di daftar fitur paket yang menandai fitur khusus makanan & minuman. */
    private const FNB_ONLY_FEATURE_WORDS = ['dapur', 'kitchen', 'f&b'];

    /**
     * Kelompok usaha yang sedang dibicarakan (fnb, retail, bakery, pharmacy, laundry, barbershop).
     *
     * @param  list<string|null>  $typeKeys
     * @return list<string>
     */
    public static function groups(string $text, array $typeKeys = []): array
    {
        return array_values(array_unique(array_map(
            fn (string $slug) => self::GROUPS[$slug],
            self::detect($text, $typeKeys),
        )));
    }

    /**
     * Label modul berbayar yang pantas disebut untuk kelompok usaha itu.
     * Tanpa kelompok (usahanya belum diketahui), semua modul dikembalikan.
     *
     * @param  list<string>  $groups
     * @return list<string>
     */
    public static function relevantModules(array $groups): array
    {
        return collect(PlanModules::MODULES)
            ->filter(fn (array $module, string $key) => $groups === []
                || ! isset(self::MODULE_GROUPS[$key])
                || array_intersect(self::MODULE_GROUPS[$key], $groups) !== [])
            ->pluck('label')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Apakah satu baris fitur paket pantas disebut untuk kelompok usaha itu.
     *
     * @param  list<string>  $groups
     */
    public static function featureIsRelevant(string $feature, array $groups): bool
    {
        if ($groups === [] || in_array('fnb', $groups, true)) {
            return true;
        }

        return ! \Illuminate\Support\Str::contains(mb_strtolower($feature), self::FNB_ONLY_FEATURE_WORDS);
    }

    /**
     * Jenis usaha yang sedang dibicarakan: yang disebut di chat didahulukan,
     * lalu yang tercatat di data lead/toko.
     *
     * @param  list<string|null>  $typeKeys
     * @return list<string> slug halaman jenis usaha
     */
    public static function detect(string $text, array $typeKeys = []): array
    {
        $text = mb_strtolower($text);
        $slugs = [];

        foreach (self::KEYWORDS as $slug => $keywords) {
            foreach ($keywords as $keyword) {
                // Awal kata saja, supaya "kopinya" dan "rotinya" tetap cocok.
                if (preg_match('/(?<![\p{L}])'.preg_quote($keyword, '/').'/u', $text) === 1) {
                    $slugs[] = $slug;

                    break;
                }
            }
        }

        foreach ($typeKeys as $key) {
            $slugs = array_merge($slugs, self::TYPE_KEYS[(string) $key] ?? []);
        }

        return array_slice(array_values(array_unique($slugs)), 0, self::MAX_TYPES);
    }

    /** Bagian prompt: daftar jenis usaha yang didukung + rincian untuk usaha yang cocok. */
    public static function section(string $text, array $typeKeys = []): string
    {
        $names = collect(JenisUsaha::all())->pluck('name')->implode(', ');

        $lines = [
            'INFO PER JENIS USAHA (sudah dipastikan tim; boleh dipakai apa adanya)',
            'Jenis usaha yang punya fitur atau panduan khusus: '.$names.'. Untuk jenis usaha lain, aplikasi tetap bisa dipakai sebagai kasir umum; jangan mengarang fitur khusus untuknya.',
        ];

        foreach (self::detect($text, $typeKeys) as $slug) {
            $page = JenisUsaha::find($slug);

            if ($page === null) {
                continue;
            }

            $lines[] = '';
            $lines[] = 'USAHA '.mb_strtoupper((string) $page['name']).' ('.$page['eyebrow'].')';
            $lines[] = 'Ringkasnya: '.$page['lead'];
            $lines[] = 'Fitur yang relevan:';

            foreach ((array) ($page['features'] ?? []) as $feature) {
                $lines[] = '- '.$feature['title'].': '.$feature['desc'].(! empty($feature['paid']) ? ' [hanya paket berbayar]' : '');
            }

            if (filled($page['features_sub'] ?? null)) {
                $lines[] = 'Catatan: '.$page['features_sub'];
            }

            if (filled($page['pricing_note'] ?? null)) {
                $lines[] = 'Soal paket: '.$page['pricing_note'];
            }

            if (! empty($page['problems'])) {
                $lines[] = 'Masalah umum dan jawabannya di aplikasi:';

                foreach ((array) $page['problems'] as $problem) {
                    $lines[] = '- '.$problem['problem'].': '.$problem['solution'];
                }
            }

            if (! empty($page['faq'])) {
                $lines[] = 'Tanya jawab:';

                foreach ((array) $page['faq'] as $faq) {
                    $lines[] = '- T: '.$faq['q'].' J: '.$faq['a'];
                }
            }
        }

        return implode("\n", $lines);
    }
}
