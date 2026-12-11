<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionItem extends Model
{
    protected $fillable = [
        'transaction_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'product_sku',
        'variant_label',
        'quantity',
        'free_quantity',
        'unit_price',
        'negotiated_unit_price',
        'total_price',
        'target_amount',
        'discount_amount',
        'tax_amount',
        'product_snapshot',
        'modifiers',
        'unit_cost_snapshot',
        'total_cost_snapshot',
        'gross_profit_snapshot',
    ];

    /** Label berat untuk struk toko ikan ("0,741 kg"); null untuk toko/produk lain. */
    protected $appends = ['qty_label'];

    public function getQtyLabelAttribute(): ?string
    {
        $snapshot = $this->product_snapshot;
        if (! is_array($snapshot) || empty($snapshot['allows_decimal'])) {
            return null;
        }
        if (! \App\Support\FishFeatures::enabledForCurrentUser()) {
            return null;
        }

        return \App\Support\FishFeatures::qtyLabel((string) $this->quantity, $snapshot['unit'] ?? null);
    }

    protected $casts = [
        'quantity' => 'decimal:4',
        'free_quantity' => 'decimal:4',
        'unit_price' => 'decimal:2',
        'negotiated_unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'target_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'unit_cost_snapshot' => 'decimal:6',
        'total_cost_snapshot' => 'decimal:2',
        'gross_profit_snapshot' => 'decimal:2',
        'product_snapshot' => 'array',
        'modifiers' => 'array',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function allocations()
    {
        return $this->hasMany(SaleConsumptionAllocation::class);
    }
}
