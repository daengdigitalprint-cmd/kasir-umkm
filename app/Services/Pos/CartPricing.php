<?php

namespace App\Services\Pos;

use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\ProductQuantity;

/**
 * Harga baris keranjang kasir: harga eceran/grosir, pilihan tambahan (modifier),
 * dan perhitungan diskon (kode diskon, cakupan produk, beli X gratis Y).
 */
class CartPricing
{
    /**
     * Pilih harga satuan per baris POS berdasarkan tipe pelanggan.
     * Grosir memakai harga grosir bila tersedia, selain itu harga ecer.
     */
    public function resolveLinePrice($wholesalePrice, float $retailPrice, string $customerType): float
    {
        if ($customerType === 'grosir' && $wholesalePrice !== null && is_numeric($wholesalePrice)) {
            return (float) $wholesalePrice;
        }

        return $retailPrice;
    }

    public function normalizeLineModifiers(Product $product, ?array $raw, ?string $note = null): array
    {
        return \App\Support\ModifierOptions::resolveLine($product, $raw, $note);
    }

    public function productMatchesDiscountScope(Discount $discount, Product $product): bool
    {
        $pidFilter = $discount->applicable_products;
        $catFilter = $discount->applicable_categories;
        $hasP = is_array($pidFilter) && count($pidFilter) > 0;
        $hasC = is_array($catFilter) && count($catFilter) > 0;

        if (! $hasP && ! $hasC) {
            return true;
        }
        if ($hasP && in_array((int) $product->id, array_map('intval', $pidFilter), true)) {
            return true;
        }
        if ($hasC && $product->category && in_array($product->category, $catFilter, true)) {
            return true;
        }

        return false;
    }

    /**
     * Validasi kode diskon kasir lalu hitung nominalnya untuk isi keranjang.
     * Kode kosong → tanpa diskon. Kode tidak berlaku / minimum belum terpenuhi → Exception.
     *
     * @param  array<int, array{product: Product, variant: ?ProductVariant, quantity: string, line_total: float, line_discount?: float}>  $cartLines
     * @return array{model: ?Discount, amount: float, allocation: array{discount_amount?: float, allocations: array<int, array{free_quantity: string, discount_amount: float}>}}
     */
    public function resolveDiscountCode(Store $store, mixed $code, array $cartLines, float $netSubtotal): array
    {
        $rawCode = is_string($code) ? trim($code) : '';
        if ($rawCode === '') {
            return ['model' => null, 'amount' => 0.0, 'allocation' => ['allocations' => []]];
        }

        $discount = Discount::query()
            ->where('store_id', $store->id)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($rawCode)])
            ->valid()
            ->first();

        if (! $discount || ! $discount->code) {
            throw new \Exception('Kode diskon tidak valid atau sudah tidak berlaku.');
        }

        $eligible = $this->eligibleSubtotalForDiscount($discount, $cartLines);

        if ($discount->minimum_amount && $eligible < (float) $discount->minimum_amount) {
            throw new \Exception('Subtotal belum memenuhi minimum untuk diskon ini.');
        }

        $allocation = ['allocations' => []];
        if ($discount->type === 'buy_x_get_y') {
            $allocation = $this->computeBuyXGetYAllocation($discount, $cartLines);
            $amount = $allocation['discount_amount'];
        } elseif ($discount->type === 'percentage') {
            $amount = round($eligible * ((float) $discount->value / 100), 2);
        } else {
            $amount = min(round((float) $discount->value, 2), $eligible);
        }

        return ['model' => $discount, 'amount' => min($amount, $netSubtotal), 'allocation' => $allocation];
    }

    public function eligibleSubtotalForDiscount(Discount $discount, array $cartLines): float
    {
        $eligible = 0.0;
        foreach ($cartLines as $line) {
            if ($this->productMatchesDiscountScope($discount, $line['product'])) {
                $eligible += $line['line_total'] - ($line['line_discount'] ?? 0.0);
            }
        }

        return round($eligible, 2);
    }

    /**
     * Hitung diskon Beli X Gratis Y beserta alokasi unit gratis & nominal diskon per baris keranjang.
     *
     * @param  array<int, array{product: Product, variant: ?ProductVariant, quantity: string, line_total: float}>  $cartLines
     * @return array{discount_amount: float, allocations: array<int, array{free_quantity: string, discount_amount: float}>}
     */
    public function computeBuyXGetYAllocation(Discount $discount, array $cartLines): array
    {
        $buyX = (int) ($discount->buy_x ?? 0);
        $getY = (int) ($discount->get_y ?? 0);
        if ($buyX < 1 || $getY < 1) {
            throw new \Exception('Promo Beli X Gratis Y belum dikonfigurasi (menu Diskon).');
        }

        $den = $buyX + $getY;
        $groups = [];

        foreach ($cartLines as $idx => $line) {
            if (! $this->productMatchesDiscountScope($discount, $line['product'])) {
                continue;
            }
            $vid = $line['variant']?->id ?? 0;
            $key = $line['product']->id.'_'.$vid;
            if (! isset($groups[$key])) {
                $groups[$key] = ['qty' => '0.0000', 'subtotal' => 0.0, 'lines' => []];
            }
            $groups[$key]['qty'] = bcadd($groups[$key]['qty'], $line['quantity'], ProductQuantity::SCALE);
            $groups[$key]['subtotal'] = round($groups[$key]['subtotal'] + $line['line_total'], 2);
            $groups[$key]['lines'][] = $idx;
        }

        $totalDiscount = 0.0;
        $allocations = [];

        foreach ($groups as $g) {
            $qty = $g['qty'];
            $sub = $g['subtotal'];
            if (ProductQuantity::cmp($qty, '0.0000') <= 0 || $sub <= 0) {
                continue;
            }
            $ratio = bcdiv($qty, (string) $den, 8);
            $bundles = (int) floor(((float) $ratio) + 1e-10);
            if ($bundles < 1) {
                continue;
            }
            $freeUnits = bcmul((string) $getY, (string) $bundles, ProductQuantity::SCALE);
            $unitAvg = bcdiv(number_format($sub, 2, '.', ''), $qty, 6);
            $groupDisc = round((float) bcmul($freeUnits, $unitAvg, 4), 2);
            $groupDisc = min($groupDisc, $sub);
            $totalDiscount += $groupDisc;

            // Sebar diskon & unit gratis ke baris dalam grup, proporsional subtotal.
            $remainingDisc = $groupDisc;
            $remainingFree = $freeUnits;
            $lineCount = count($g['lines']);
            foreach ($g['lines'] as $i => $idx) {
                $line = $cartLines[$idx];
                $isLast = $i === $lineCount - 1;
                if ($isLast) {
                    $lineDisc = round($remainingDisc, 2);
                    $lineFree = $remainingFree;
                } else {
                    $lineDisc = round($groupDisc * ($line['line_total'] / $sub), 2);
                    $remainingDisc = round($remainingDisc - $lineDisc, 2);
                    $lineFree = ProductQuantity::min(
                        $remainingFree,
                        bcmul($line['quantity'], bcdiv($freeUnits, $qty, 8), 4),
                    );
                    $remainingFree = ProductQuantity::sub($remainingFree, $lineFree);
                }
                $allocations[$idx] = [
                    'free_quantity' => $lineFree,
                    'discount_amount' => max(0.0, $lineDisc),
                ];
            }
        }

        $cartSubtotal = round(array_sum(array_column($cartLines, 'line_total')), 2);

        return [
            'discount_amount' => round(min($totalDiscount, $cartSubtotal), 2),
            'allocations' => $allocations,
        ];
    }
}
