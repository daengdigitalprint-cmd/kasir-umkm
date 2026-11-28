<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tautan (slug) lama sebuah toko: dipakai untuk mengalihkan /antar/{slug-lama} ke tautan baru. */
class StoreSlugRedirect extends Model
{
    protected $fillable = ['store_id', 'old_slug'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
