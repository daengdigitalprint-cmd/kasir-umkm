<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductSaleConsumption;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\BaseUnit;
use App\Support\InventoryType;
use Illuminate\Validation\ValidationException;

/**
 * Pemakaian bahan saat produk terjual (resep sederhana): katalog bahan, membaca dan
 * merapikan kiriman form, lalu menyimpannya.
 */
class ProductSaleConsumptions
{
    /**
     * Produk aktif yang boleh dikonsumsi ketika produk jual terjual.
     *
     * @return list<array<string, mixed>>
     */
    public function saleConsumptionCatalogForStore(Store $store, ?Product $excludeProduct): array
    {
        $query = $store->products()
            ->where('is_active', true)
            ->where('track_stock', true)
            ->whereIn('inventory_type', [InventoryType::RAW_MATERIAL, InventoryType::PRODUCTION_OUTPUT, InventoryType::PACKAGING]);

        if ($excludeProduct) {
            $query->whereKeyNot($excludeProduct->id);
        }

        return $query->orderBy('name')
            ->get(['id', 'name', 'sku', 'inventory_type', 'base_unit', 'average_cost', 'cost_price', 'stock_quantity'])
            ->map(fn (Product $component) => [
                'id' => $component->id,
                'name' => $component->name,
                'sku' => $component->sku,
                'inventory_type' => $component->inventoryType(),
                'base_unit' => $component->baseUnit(),
                'average_cost' => $component->currentAverageCost(),
                'stock_quantity' => $component->stock_quantity,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, mixed>|null
     */
    public function decodeSaleConsumptionsJson(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'sale_consumptions_json' => 'Format konsumsi saat penjualan tidak valid (JSON).',
            ]);
        }

        return $decoded;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    public function normalizeSaleConsumptions(Product $target, Store $store, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        if ($target->inventoryType() !== InventoryType::SELLABLE || $target->is_bundle) {
            throw ValidationException::withMessages([
                'sale_consumptions_json' => 'Konsumsi saat penjualan hanya dapat diatur untuk produk jual non-paket.',
            ]);
        }

        $normalized = [];
        $duplicates = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Baris konsumsi #'.($index + 1).' tidak valid.',
                ]);
            }

            $componentId = (int) ($row['component_product_id'] ?? 0);
            $component = Product::query()
                ->where('store_id', $store->id)
                ->whereKey($componentId)
                ->where('is_active', true)
                ->where('track_stock', true)
                ->whereIn('inventory_type', [InventoryType::RAW_MATERIAL, InventoryType::PRODUCTION_OUTPUT, InventoryType::PACKAGING])
                ->first();

            if (! $component || ($target->id && (int) $component->id === (int) $target->id)) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Komponen pada baris #'.($index + 1).' tidak valid untuk toko ini.',
                ]);
            }

            $variantId = isset($row['product_variant_id']) && $row['product_variant_id'] !== ''
                ? (int) $row['product_variant_id']
                : null;

            if ($target->has_variants) {
                // null = berlaku untuk semua varian, angka = varian spesifik
                if ($variantId !== null) {
                    $variant = ProductVariant::query()
                        ->whereKey($variantId)
                        ->where('product_id', $target->id)
                        ->where('store_id', $store->id)
                        ->where('is_active', true)
                        ->first();
                    if (! $variant) {
                        throw ValidationException::withMessages([
                            'sale_consumptions_json' => 'Pilih varian aktif yang valid pada baris konsumsi #'.($index + 1).'.',
                        ]);
                    }
                }
            } elseif ($variantId !== null) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Produk tanpa varian tidak boleh memiliki target varian.',
                ]);
            }

            $quantity = $row['quantity'] ?? null;
            if (! is_numeric($quantity) || bccomp((string) $quantity, '0', 4) <= 0) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Kuantitas konsumsi pada baris #'.($index + 1).' harus lebih dari nol.',
                ]);
            }

            $inputUnit = trim((string) ($row['input_unit'] ?? $row['base_unit'] ?? ''));
            if (! BaseUnit::isConvertible($inputUnit, $component->baseUnit())) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Satuan konsumsi «'.$inputUnit.'» tidak sesuai dengan komponen «'.$component->name.'».',
                ]);
            }

            $duplicateKey = ($variantId ?? 'product').':'.$component->id;
            if (isset($duplicates[$duplicateKey])) {
                throw ValidationException::withMessages([
                    'sale_consumptions_json' => 'Komponen «'.$component->name.'» duplikat untuk target produk atau varian yang sama.',
                ]);
            }
            $duplicates[$duplicateKey] = true;

            $normalized[] = [
                'product_variant_id' => $variantId,
                'component_product_id' => $component->id,
                'quantity' => BaseUnit::toBaseQuantity($quantity, $inputUnit, $component->baseUnit()),
                'base_unit' => $component->baseUnit(),
                'sort_order' => count($normalized),
                'component_inventory_type' => $component->inventoryType(),
            ];
        }

        return $normalized;
    }

    /** @param list<array<string, mixed>> $rows */
    public function replaceSaleConsumptions(Product $product, array $rows): void
    {
        $product->saleConsumptions()->delete();

        foreach ($rows as $row) {
            ProductSaleConsumption::create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'product_variant_id' => $row['product_variant_id'],
                'component_product_id' => $row['component_product_id'],
                'quantity' => $row['quantity'],
                'base_unit' => $row['base_unit'],
                'sort_order' => $row['sort_order'],
            ]);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    public function hasProductionOutputConsumption(array $rows): bool
    {
        foreach ($rows as $row) {
            if (($row['component_inventory_type'] ?? null) === InventoryType::PRODUCTION_OUTPUT) {
                return true;
            }
        }

        return false;
    }
}
