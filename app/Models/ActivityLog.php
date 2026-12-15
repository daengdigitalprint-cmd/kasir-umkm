<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use MassPrunable;

    /**
     * Log yang boleh dihapus oleh `model:prune` (terjadwal harian): lebih tua dari
     * ACTIVITY_LOG_RETENTION_DAYS. Tanpa nilai itu tidak ada yang dihapus (simpan selamanya).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = (int) config('activity_log.retention_days');

        return $days > 0
            ? static::query()->where('created_at', '<', now()->subDays($days))
            : static::query()->whereRaw('1 = 0');
    }

    protected $fillable = [
        'store_id',
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'description',
        'metadata',
        'ip_address',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mendapatkan subjek polimorfik (opsional).
     */
    public function subject()
    {
        if ($this->subject_type && $this->subject_id) {
            return $this->morphTo('subject', 'subject_type', 'subject_id');
        }

        return null;
    }
}
