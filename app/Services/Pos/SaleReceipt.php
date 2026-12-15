<?php

namespace App\Services\Pos;

use App\Models\Store;
use App\Models\Transaction;
use App\Support\BarbershopFeatures;
use App\Support\ReceiptSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hal yang terjadi setelah penjualan tersimpan: data struk dan stempel kartu pelanggan.
 */
class SaleReceipt
{
    public function receiptTransactionPayload(Transaction $transaction, Store $store): array
    {
        $transaction->loadMissing(['items', 'store', 'user', 'discount', 'customer', 'barber:id,name', 'payments']);

        $payload = $transaction->toArray();
        $payload['receipt'] = ReceiptSettings::payload($store);
        $payload['barbershop_enabled'] = BarbershopFeatures::enabled($store);

        return $payload;
    }

    /**
     * Payload JSON untuk pratinjau / cetak struk thermal (sama bentuknya dengan respons process-payment).
     *
     * @return array<string, mixed>
     */
    /**
     * Stempel kartu pelanggan, ditulis di dalam transaksi DB penjualan (atomik).
     * Gagal menambah stempel tidak boleh menggagalkan penjualan.
     *
     * @return array<string, mixed>|null
     */
    public function earnStamps(Transaction $transaction): ?array
    {
        if (! $transaction->customer_id) {
            return null;
        }

        try {
            return app(\App\Services\StampCardService::class)->earnFromTransaction($transaction);
        } catch (\Throwable $e) {
            Log::warning('[stamp-card] gagal menambah stempel', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
