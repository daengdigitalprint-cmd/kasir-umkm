<?php

namespace App\Support;

use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\TransactionItem;
use Illuminate\Support\Carbon;

/**
 * Modul kasir timbang untuk jenis usaha penjual ikan / seafood.
 *
 * Hanya aktif bila business_type toko = fish; toko jenis lain tidak berubah
 * (tampilan kasir maupun hitungan harga).
 */
class FishFeatures
{
    public const TYPE = 'fish';

    public static function enabled(?Store $store): bool
    {
        return $store !== null && ($store->business_type ?? '') === self::TYPE;
    }

    public const PROCESSING_GROUP = 'Jasa olah';

    /**
     * Produk contoh untuk toko ikan baru (harga hanya saran, stok 0).
     *
     * @return list<array{name: string, category: string, price: int, unit: string, weighed: bool, fresh_days: ?int, processing: bool}>
     */
    public static function sampleProducts(): array
    {
        return [
            ['name' => 'Ikan nila', 'category' => 'Ikan Air Tawar', 'price' => 36000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => true],
            ['name' => 'Ikan lele', 'category' => 'Ikan Air Tawar', 'price' => 26000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => true],
            ['name' => 'Ikan bandeng', 'category' => 'Ikan Laut', 'price' => 37000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => true],
            ['name' => 'Ikan kembung', 'category' => 'Ikan Laut', 'price' => 46000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => true],
            ['name' => 'Ikan cakalang', 'category' => 'Ikan Laut', 'price' => 42000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => true],
            ['name' => 'Udang vaname', 'category' => 'Udang & Kerang', 'price' => 88000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => false],
            ['name' => 'Cumi-cumi', 'category' => 'Cumi & Sotong', 'price' => 78000, 'unit' => 'kg', 'weighed' => true, 'fresh_days' => 2, 'processing' => false],
            ['name' => 'Bakso ikan', 'category' => 'Olahan & Frozen', 'price' => 24000, 'unit' => 'pack', 'weighed' => false, 'fresh_days' => null, 'processing' => false],
        ];
    }

    /**
     * Tambahkan produk contoh ke toko ikan (yang namanya sudah ada dilewati).
     *
     * @return array{created: int, skipped: int}
     */
    public static function addSampleProducts(Store $store): array
    {
        StoreDefaultProductCategories::ensureForStore($store);
        $group = self::ensureDefaults($store);
        $categoryIds = $store->productCategories()->pluck('id', 'name');
        $created = 0;
        $skipped = 0;

        foreach (self::sampleProducts() as $sample) {
            if ($store->products()->where('name', $sample['name'])->exists()) {
                $skipped++;

                continue;
            }
            $product = $store->products()->create([
                'name' => $sample['name'],
                'category' => $sample['category'],
                'product_category_id' => $categoryIds[$sample['category']] ?? null,
                'price' => $sample['price'],
                'unit' => $sample['unit'],
                'inventory_type' => InventoryType::normalize('sellable'),
                'allows_decimal' => $sample['weighed'],
                'track_stock' => true,
                'stock_quantity' => 0,
                'min_stock_level' => 0,
                'fresh_days' => $sample['fresh_days'],
                'tax_rate' => 0,
                'is_active' => true,
            ]);
            if ($sample['processing'] && $group) {
                $product->modifierGroups()->syncWithoutDetaching([$group->id]);
            }
            $created++;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Grup pilihan "Jasa olah" bawaan toko ikan (harga per satuan berat). Dibuat sekali;
     * bila pemilik sudah mengubah atau menghapus opsinya, isinya tidak ditimpa.
     */
    public static function ensureDefaults(?Store $store): ?ModifierGroup
    {
        if (! self::enabled($store)) {
            return null;
        }

        return ModifierGroup::query()->firstOrCreate(
            ['store_id' => $store->id, 'name' => self::PROCESSING_GROUP],
            [
                'selection' => ModifierGroup::SELECTION_SINGLE,
                'is_required' => true,
                'options' => [
                    ['key' => 'tanpa_olah', 'label' => 'Tanpa olah', 'price' => 0],
                    ['key' => 'bersihkan', 'label' => 'Bersihkan', 'price' => 2000],
                    ['key' => 'potong', 'label' => 'Potong', 'price' => 1000],
                    ['key' => 'fillet', 'label' => 'Fillet', 'price' => 8000],
                ],
                'sort_order' => 0,
            ],
        );
    }

    /**
     * Pendapatan jasa olah / pilihan berbayar per label pada periode laporan.
     * Biaya pilihan berlaku per satuan, jadi pendapatannya = harga pilihan × berat baris.
     *
     * @param  list<int>  $storeIds
     * @return list<array{label: string, line_count: int, quantity: float, revenue: float}>
     */
    public static function processingRevenue(array $storeIds, string $startDate, string $endDate): array
    {
        $rows = [];

        TransactionItem::query()
            ->whereNotNull('modifiers')
            ->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate) {
                $q->whereIn('store_id', $storeIds)
                    ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                    ->where('status', 'completed');
            })
            ->select(['id', 'quantity', 'modifiers'])
            ->orderBy('id')
            ->chunk(500, function ($items) use (&$rows) {
                foreach ($items as $item) {
                    foreach ((array) $item->modifiers as $modifier) {
                        $price = (float) ($modifier['price'] ?? 0);
                        // Label snapshot grup berbentuk "Jasa olah: Bersihkan"; awalan grupnya dibuang.
                        $label = trim(\Illuminate\Support\Str::after((string) ($modifier['label'] ?? ''), self::PROCESSING_GROUP.': '));
                        if ($price <= 0 || $label === '') {
                            continue;
                        }
                        $rows[$label] ??= ['label' => $label, 'line_count' => 0, 'quantity' => 0.0, 'revenue' => 0.0];
                        $rows[$label]['line_count']++;
                        $rows[$label]['quantity'] += (float) $item->quantity;
                        $rows[$label]['revenue'] += $price * (float) $item->quantity;
                    }
                }
            });

        return collect($rows)
            ->map(fn (array $r) => [...$r, 'quantity' => round($r['quantity'], 3), 'revenue' => round($r['revenue'], 2)])
            ->sortByDesc('revenue')
            ->values()
            ->all();
    }

    public const FRESH_TODAY = 'today';

    public const FRESH_EXPIRED = 'expired';

    /** Mutasi yang dihitung sebagai "stok baru datang" (retur & pembalik tidak membuat ikan jadi segar lagi). */
    private const STOCK_IN_TYPES = [
        StockMovement::TYPE_PURCHASE,
        StockMovement::TYPE_TRANSFER_IN,
        StockMovement::TYPE_PRODUCTION_OUTPUT,
        StockMovement::TYPE_ADJUSTMENT,
        StockMovement::TYPE_OPNAME,
        StockMovement::TYPE_REPACK,
    ];

    /** Simpan umur jual dari form produk; hanya toko ikan, kosong = tidak dipantau. */
    public static function saveFreshDays(?Store $store, Product $product, mixed $raw): void
    {
        if (! self::enabled($store)) {
            return;
        }
        $days = ($raw === null || $raw === '') ? null : max(1, min(365, (int) $raw));
        if ($product->fresh_days !== $days) {
            $product->forceFill(['fresh_days' => $days])->save();
        }
    }

    /**
     * Kesegaran produk yang masih ada stoknya, dihitung dari stok masuk terakhir
     * (bukan per batch). Dengan umur jual N hari: hari masuk = hari ke-1, hari ke-N
     * berstatus "jual hari ini", sesudahnya "lewat". Produk yang masih segar tidak ikut.
     *
     * @return array<int, array{product_id: int, name: string, unit: ?string, stock: float, status: string, age_days: int, fresh_days: int}>
     */
    public static function freshness(?Store $store): array
    {
        if (! self::enabled($store)) {
            return [];
        }

        $products = Product::query()
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->whereNotNull('fresh_days')
            ->where('stock_quantity', '>', 0)
            ->get(['id', 'name', 'unit', 'stock_quantity', 'fresh_days', 'created_at']);
        if ($products->isEmpty()) {
            return [];
        }

        $lastIn = StockMovement::query()
            ->where('store_id', $store->id)
            ->whereIn('product_id', $products->pluck('id'))
            ->whereIn('type', self::STOCK_IN_TYPES)
            ->where('quantity_change', '>', 0)
            ->selectRaw('product_id, MAX(created_at) as last_in')
            ->groupBy('product_id')
            ->pluck('last_in', 'product_id');

        $timezone = $store->timezone ?: config('app.timezone');
        $today = Carbon::now($timezone)->startOfDay();
        $out = [];

        foreach ($products as $product) {
            $arrived = $lastIn[$product->id] ?? $product->created_at;
            if (! $arrived) {
                continue;
            }
            $age = (int) Carbon::parse($arrived)->timezone($timezone)->startOfDay()->diffInDays($today);
            $freshDays = (int) $product->fresh_days;
            $status = $age >= $freshDays ? self::FRESH_EXPIRED : ($age >= $freshDays - 1 ? self::FRESH_TODAY : null);
            if ($status === null) {
                continue;
            }
            $out[$product->id] = [
                'product_id' => (int) $product->id,
                'name' => $product->name,
                'unit' => $product->unit,
                'stock' => (float) $product->stock_quantity,
                'status' => $status,
                'age_days' => $age,
                'fresh_days' => $freshDays,
            ];
        }

        return $out;
    }

    /** Toko pengguna yang sedang login berjenis usaha ikan? (dipakai label struk) */
    public static function enabledForCurrentUser(): bool
    {
        return self::enabled(auth()->user()?->store);
    }

    /** Berat untuk struk: "0,741 kg" (maksimal 3 desimal, koma desimal). */
    public static function qtyLabel(float|string $quantity, ?string $unit): string
    {
        $text = rtrim(rtrim(number_format((float) $quantity, 3, ',', '.'), '0'), ',');

        return trim($text.' '.($unit ?: 'kg'));
    }

    /**
     * Harga satu baris keranjang dengan aturan kasir timbang:
     *
     * - negotiated_unit_price: harga dasar per satuan hasil tawar (tidak boleh di atas
     *   harga toko). Jasa olah (modifier) tetap ditambahkan di atasnya.
     * - target_amount: pembeli menyebut nominal ("lele 20 ribu"). Berat sudah dihitung
     *   kasir; server memastikan berat × harga cocok dengan nominal itu lalu
     *   menggenapkan total baris ke nominal (selisih pembulatan berat diserap).
     *
     * Untuk toko non-ikan atau produk non-desimal kedua kolom diabaikan dan hasilnya
     * sama persis dengan hitungan biasa.
     *
     * @param  array<string, mixed>  $item  baris keranjang dari request
     * @return array{unit_price: float, line_total: float, negotiated_unit_price: ?float, target_amount: ?float, negotiated_percent: float}
     *
     * @throws \InvalidArgumentException
     */
    public static function priceLine(?Store $store, Product $product, array $item, float $baseUnit, float $modifierUnitSum, string $qty): array
    {
        $negotiated = null;
        $target = null;
        $negotiatedPercent = 0.0;

        if (self::enabled($store) && $product->allows_decimal && ! $product->is_bundle) {
            $rawNego = $item['negotiated_unit_price'] ?? null;
            if ($rawNego !== null && $rawNego !== '') {
                $nego = round((float) $rawNego, 2);
                if ($nego <= 0) {
                    throw new \InvalidArgumentException("Harga tawar {$product->name} harus lebih dari 0.");
                }
                if ($nego > $baseUnit + 0.004) {
                    throw new \InvalidArgumentException("Harga tawar {$product->name} tidak boleh di atas harga toko.");
                }
                if ($nego < $baseUnit - 0.004) {
                    $negotiated = $nego;
                    $negotiatedPercent = $baseUnit > 0 ? round(($baseUnit - $nego) / $baseUnit * 100, 4) : 0.0;
                    $baseUnit = $nego;
                }
            }

            $rawTarget = $item['target_amount'] ?? null;
            if ($rawTarget !== null && $rawTarget !== '') {
                $target = round((float) $rawTarget, 2);
                if ($target <= 0) {
                    throw new \InvalidArgumentException("Nominal {$product->name} harus lebih dari 0.");
                }
            }
        }

        $unitPrice = round($baseUnit + $modifierUnitSum, 2);
        $lineTotal = round($unitPrice * (float) $qty, 2);

        if ($target !== null) {
            // Berat dibulatkan 4 desimal, jadi berat × harga boleh meleset sedikit dari nominal.
            $tolerance = max(1.0, $unitPrice * 0.0001) + 0.01;
            if (abs($lineTotal - $target) > $tolerance) {
                throw new \InvalidArgumentException("Harga {$product->name} berubah. Hapus dari keranjang lalu timbang ulang.");
            }
            $lineTotal = $target;
        }

        return [
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'negotiated_unit_price' => $negotiated,
            'target_amount' => $target,
            'negotiated_percent' => $negotiatedPercent,
        ];
    }
}
