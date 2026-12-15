<?php

namespace App\Support;

use App\Events\KitchenQueueUpdated;
use App\Models\CashShift;
use App\Models\CourierSettlement;
use App\Models\DeliveryOrder;
use App\Models\QueueEntry;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bayar di tempat (COD) lewat kurir — dua langkah, masing-masing oleh yang memegang uangnya:
 *
 * 1. Kurir saat sampai: "tunai diterima" (pesanan lunas, uang di kurir, belum masuk shift mana pun)
 *    atau "pelanggan bayar transfer/QRIS ke toko" (kasir memverifikasi lewat Terima pembayaran).
 * 2. Kasir menerima setoran tunai: transaksi ditautkan ke shift kas kasir yang sedang buka,
 *    sehingga kas shift ikut cocok; selisih setoran dicatat per kurir.
 *
 * Jumlah yang ditagih selalu dari total transaksi di server; kurir tidak bisa mengubahnya.
 */
final class CourierCod
{
    public const METHOD_CASH = 'cash';

    public const METHOD_TRANSFER = 'transfer';

    /** Pesanan pesan antar yang belum dibayar: kurir wajib mencatat cara bayar saat sampai. */
    public static function requiresCollection(DeliveryOrder $order): bool
    {
        $transaction = $order->transaction;

        return $transaction !== null
            && DeliveryFeatures::isSelfOrder($transaction)
            && $transaction->payment_status !== 'paid'
            && $order->cod_status === null;
    }

    /** Catat cara bayar pelanggan saat kurir menekan "Sampai". */
    public static function recordAtArrival(DeliveryOrder $order, User $courier, string $method): void
    {
        $transaction = $order->transaction;
        $amount = round((float) $transaction->total_amount, 2);

        if ($method === self::METHOD_TRANSFER) {
            // Uang belum pasti masuk rekening toko: transaksi tetap belum lunas sampai kasir memverifikasi.
            $order->update([
                'cod_status' => DeliveryOrder::COD_TRANSFER_CLAIMED,
                'cod_method' => self::METHOD_TRANSFER,
                'cod_amount' => $amount,
                'cod_collected_at' => now(),
                'cod_collected_by' => $courier->id,
            ]);

            return;
        }

        $details = $transaction->payment_details ?? [];
        $details['paid_via'] = 'courier_cod';
        $details['collected_by'] = $courier->id;
        $details['collected_at'] = now()->toIso8601String();

        // Lunas, tetapi sengaja TANPA cash_shift_id: uangnya masih di kurir, belum di laci kasir mana pun.
        // Shift kasir baru menghitungnya setelah setoran diterima (settle()).
        $transaction->update([
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'completed',
            'order_status' => 'completed',
            'amount_paid' => $amount,
            'change_amount' => 0,
            'payment_details' => $details,
            'completed_at' => now(),
        ]);

        $order->update([
            'cod_status' => DeliveryOrder::COD_CASH_HELD,
            'cod_method' => self::METHOD_CASH,
            'cod_amount' => $amount,
            'cod_collected_at' => now(),
            'cod_collected_by' => $courier->id,
        ]);

        self::syncQueueEntries($transaction, 'completed');
    }

    /** Uang tunai COD yang masih dipegang seorang kurir (belum disetor). */
    public static function cashHeld(int $storeId, int $courierId): array
    {
        $row = DeliveryOrder::query()
            ->where('store_id', $storeId)
            ->where('cod_status', DeliveryOrder::COD_CASH_HELD)
            ->where('cod_collected_by', $courierId)
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(cod_amount), 0) as total')
            ->first();

        return ['orders' => (int) ($row->orders ?? 0), 'total' => round((float) ($row->total ?? 0), 2)];
    }

    /**
     * Setoran yang menunggu diterima kasir, dikelompokkan per kurir.
     *
     * @return list<array{courier_id: int, name: string, orders: int, total: float, items: list<array<string, mixed>>}>
     */
    public static function pendingSettlements(Store $store): array
    {
        $orders = DeliveryOrder::query()
            ->where('store_id', $store->id)
            ->where('cod_status', DeliveryOrder::COD_CASH_HELD)
            ->whereNotNull('cod_collected_by')
            ->with(['transaction:id,transaction_number', 'collectedBy:id,name'])
            ->orderBy('cod_collected_at')
            ->get();

        return $orders->groupBy('cod_collected_by')->map(function ($group, $courierId) {
            $first = $group->first();

            return [
                'courier_id' => (int) $courierId,
                'name' => $first->collectedBy?->name ?? $first->courierLabel() ?? 'Kurir',
                'orders' => $group->count(),
                'total' => round((float) $group->sum('cod_amount'), 2),
                'items' => $group->map(fn (DeliveryOrder $d) => [
                    'id' => $d->id,
                    'number' => $d->transaction?->transaction_number,
                    'recipient_name' => $d->recipient_name,
                    'amount' => (float) $d->cod_amount,
                    'collected_at' => $d->cod_collected_at?->toIso8601String(),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Kasir menerima setoran tunai seorang kurir ke shift kas yang sedang buka.
     *
     * @throws ValidationException
     */
    public static function settle(Store $store, int $courierId, User $cashier, CashShift $shift, float $received, ?string $notes): CourierSettlement
    {
        return DB::transaction(function () use ($store, $courierId, $cashier, $shift, $received, $notes) {
            $orders = DeliveryOrder::query()
                ->where('store_id', $store->id)
                ->where('cod_status', DeliveryOrder::COD_CASH_HELD)
                ->where('cod_collected_by', $courierId)
                ->with('transaction')
                ->lockForUpdate()
                ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages(['courier_user_id' => 'Tidak ada uang COD kurir ini yang belum disetor.']);
            }

            $expected = round((float) $orders->sum('cod_amount'), 2);
            $received = round($received, 2);
            $courier = User::query()->find($courierId);

            $settlement = CourierSettlement::query()->create([
                'store_id' => $store->id,
                'courier_user_id' => $courierId,
                'courier_name' => $courier?->name,
                'received_by_user_id' => $cashier->id,
                'cash_shift_id' => $shift->id,
                'order_count' => $orders->count(),
                'expected_amount' => $expected,
                'received_amount' => $received,
                'difference' => round($received - $expected, 2),
                'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null,
            ]);

            foreach ($orders as $order) {
                $transaction = $order->transaction;
                if ($transaction) {
                    $details = $transaction->payment_details ?? [];
                    $details['settled_by'] = $cashier->id;
                    $details['settled_at'] = now()->toIso8601String();
                    $details['courier_settlement_id'] = $settlement->id;
                    // Masuk ke shift kas kasir: saldo kas shift kini ikut menghitung uang ini.
                    $transaction->update(['cash_shift_id' => $shift->id, 'payment_details' => $details]);
                }

                $order->update([
                    'cod_status' => DeliveryOrder::COD_SETTLED,
                    'courier_settlement_id' => $settlement->id,
                ]);
            }

            return $settlement;
        });
    }

    /** Pembayaran transfer/QRIS yang diklaim pelanggan sudah diverifikasi kasir. */
    public static function markTransferVerified(DeliveryOrder $order): void
    {
        if ($order->cod_status === DeliveryOrder::COD_TRANSFER_CLAIMED) {
            $order->update(['cod_status' => DeliveryOrder::COD_SETTLED]);
        }
    }

    private static function syncQueueEntries(Transaction $transaction, string $status): void
    {
        foreach (QueueEntry::query()->where('transaction_id', $transaction->id)->get() as $entry) {
            $entry->update(['status' => $status]);
            KitchenOrders::broadcast(KitchenQueueUpdated::fromEntry($entry->load('transaction:id,transaction_number,order_type,table_reference')));
        }
    }
}
