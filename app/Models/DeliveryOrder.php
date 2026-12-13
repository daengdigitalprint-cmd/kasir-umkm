<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F10 — Pesanan antar dengan kurir sendiri. */
class DeliveryOrder extends Model
{
    /** Pesanan dari tautan pesan antar yang belum diterima/ditolak kasir. */
    public const STATUS_PENDING = 'pending';

    public const STATUS_PREPARING = 'preparing';

    public const STATUS_ON_THE_WAY = 'on_the_way';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    /** COD: kurir sudah menerima tunai dari pelanggan; uangnya belum disetor ke kasir. */
    public const COD_CASH_HELD = 'cash_held';

    /** COD: pelanggan bilang sudah transfer/QRIS ke toko; kasir perlu mencocokkan mutasi. */
    public const COD_TRANSFER_CLAIMED = 'transfer_claimed';

    /** COD: uang tunai sudah disetor ke kasir, atau transfer sudah diverifikasi. */
    public const COD_SETTLED = 'settled';

    public const LABELS = [
        self::STATUS_PENDING => 'Menunggu konfirmasi',
        self::STATUS_PREPARING => 'Disiapkan',
        self::STATUS_ON_THE_WAY => 'Diantar',
        self::STATUS_DELIVERED => 'Selesai',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    /** Perpindahan status yang diizinkan. */
    public const TRANSITIONS = [
        // Menunggu konfirmasi hanya keluar lewat aksi Terima/Tolak (DeliveryOrderController::accept/reject).
        self::STATUS_PENDING => [],
        self::STATUS_PREPARING => [self::STATUS_ON_THE_WAY, self::STATUS_CANCELLED],
        self::STATUS_ON_THE_WAY => [self::STATUS_DELIVERED, self::STATUS_PREPARING, self::STATUS_CANCELLED],
        self::STATUS_DELIVERED => [],
        self::STATUS_CANCELLED => [],
    ];

    protected $fillable = [
        'store_id',
        'transaction_id',
        'recipient_name',
        'phone',
        'address',
        'latitude',
        'longitude',
        'delivery_fee',
        'courier_user_id',
        'courier_name',
        'status',
        'notes',
        'proof_photo_path',
        'delivered_by_user_id',
        'cod_status',
        'cod_method',
        'cod_amount',
        'cod_collected_at',
        'cod_collected_by',
        'courier_settlement_id',
        'dispatched_at',
        'delivered_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'delivery_fee' => 'decimal:2',
            'latitude' => 'float',
            'longitude' => 'float',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cod_amount' => 'decimal:2',
            'cod_collected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Nama kurir yang cocok dengan akun berperan Kurir di toko ini ditautkan ke akunnya,
        // supaya pengantaran muncul di halaman Tugas Antar kurir tersebut.
        static::saving(function (DeliveryOrder $order) {
            if ($order->isDirty('courier_name') && ! $order->isDirty('courier_user_id')) {
                $order->courier_user_id = \App\Support\DeliveryFeatures::courierAccountId($order->store_id, $order->courier_name);
            }
        });
    }

    /** URL foto bukti paket diterima (diunggah kurir), atau null. */
    public function proofPhotoUrl(): ?string
    {
        return $this->proof_photo_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->proof_photo_path) : null;
    }

    /**
     * Nama kurir yang ditampilkan. Kurir tidak perlu punya akun: namanya disimpan sebagai teks.
     * Data lama yang memakai akun pengguna (`courier_user_id`) tetap terbaca.
     */
    public function courierLabel(): ?string
    {
        $name = trim((string) $this->courier_name);

        return $name !== '' ? $name : ($this->courier_user_id ? $this->courier?->name : null);
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    /** Kurir yang menerima pembayaran COD dari pelanggan. */
    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cod_collected_by');
    }

    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by_user_id');
    }
}
