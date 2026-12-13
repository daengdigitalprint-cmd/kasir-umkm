<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Store;
use App\Support\PharmacyFeatures;
use App\Support\ProductQuantity;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Batch & kedaluwarsa produk dari form produk (termasuk aturan khusus apotek).
 */
class ProductBatches
{
    /**
     * @return array<int, array{quantity_remaining: mixed, expiry_date: ?string, batch_code: ?string}>|null
     */
    public function decodeBatchesJson(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'batches_json' => 'Format data batch tidak valid (JSON).',
            ]);
        }

        return $decoded;
    }

    /**
     * Apotek: setiap batch harus punya tanggal kedaluwarsa yang valid (Fase E2).
     *
     * @param  array<int, mixed>  $rows
     */
    public function assertPharmacyBatchExpiryRules(Store $store, array $rows): void
    {
        if (! PharmacyFeatures::enabled($store)) {
            return;
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'batches_json' => 'Minimal satu batch wajib untuk produk apotek yang melacak stok.',
            ]);
        }

        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $exp = $row['expiry_date'] ?? null;
            if ($exp === null || trim((string) $exp) === '') {
                throw ValidationException::withMessages([
                    'batches_json' => 'Apotek: tanggal kedaluwarsa (ED) wajib untuk setiap batch (periksa baris #'.($i + 1).').',
                ]);
            }
            try {
                Carbon::parse((string) $exp);
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'batches_json' => 'Tanggal ED tidak valid pada baris batch #'.($i + 1).'.',
                ]);
            }
        }
    }

    public function replaceProductBatches(Product $product, array $rows): void
    {
        $normalized = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $qty = ProductQuantity::normalizeStorageAmount($product, $row['quantity_remaining'] ?? $row['quantity'] ?? 0);
            $exp = $row['expiry_date'] ?? null;
            if ($exp === '') {
                $exp = null;
            }
            $code = isset($row['batch_code']) ? mb_substr((string) $row['batch_code'], 0, 120) : null;
            if ($code === '') {
                $code = null;
            }
            $normalized[] = [
                'quantity_remaining' => $qty,
                'expiry_date' => $exp,
                'batch_code' => $code,
            ];
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'batches_json' => 'Minimal satu baris batch.',
            ]);
        }

        ProductBatch::where('product_id', $product->id)->delete();
        foreach ($normalized as $r) {
            ProductBatch::create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'quantity_remaining' => $r['quantity_remaining'],
                'expiry_date' => $r['expiry_date'],
                'batch_code' => $r['batch_code'],
            ]);
        }
    }
}
