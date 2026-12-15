<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Support\ModifierOptions;
use Illuminate\Validation\ValidationException;

/**
 * Pilihan tambahan (modifier) produk: membaca JSON form dan menyelaraskan grup pilihan.
 */
class ProductModifiers
{
    public function decodeModifierOptionsJson(?string $raw): ?array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'modifier_options_json' => 'Format opsi modifier tidak valid (JSON).',
            ]);
        }

        return ModifierOptions::normalize($decoded);
    }

    /**
     * @return array<int, array{key: string, label: string, price: float}>|null
     */
    /**
     * Tempel grup pilihan tambahan ke produk. Null = form tidak mengirim field ini
     * (mis. klien lama) sehingga tautan yang ada dibiarkan. Paket tidak memakai pilihan.
     */
    public function syncModifierGroups(Product $product, ?string $raw): void
    {
        if ($raw === null) {
            return;
        }

        $ids = json_decode($raw, true);
        $ids = is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];

        if ($product->is_bundle || $ids === []) {
            $product->modifierGroups()->detach();

            return;
        }

        $valid = \App\Models\ModifierGroup::query()
            ->where('store_id', $product->store_id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        $sync = [];
        foreach ($ids as $order => $id) {
            if (in_array($id, $valid, true)) {
                $sync[$id] = ['sort_order' => $order];
            }
        }

        $product->modifierGroups()->sync($sync);
    }
}
