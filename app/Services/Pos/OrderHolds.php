<?php

namespace App\Services\Pos;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Support\FishFeatures;
use App\Support\ProductQuantity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Open bill (pesanan yang disimpan dulu, dibayar belakangan): menyusun baris, menyimpan,
 * mengganti isi, dan memperbarui bill yang masih terbuka.
 */
class OrderHolds
{
    public function __construct(
        private readonly CartPricing $cartPricing,
        private readonly SaleReceipt $saleReceipt,
    ) {}

    /**
     * Hitung baris open bill dari isi keranjang (harga dari katalog, bukan dari klien).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{lines: list<array<string, mixed>>, subtotal: float}
     */
    public function buildOrderHoldLines(Store $store, array $items, string $customerType): array
    {
        $cartLines = [];
        $subtotal = 0.0;
        $holdUser = auth()->user();
        $cashierDiscountLimit = (! $holdUser || $holdUser->canAccessBackOffice())
            ? null
            : \App\Support\CashDrawerSettings::cashierDiscountLimit($store);

        foreach ($items as $item) {
            $product = Product::query()
                ->where('store_id', $store->id)
                ->where('id', $item['product_id'])
                ->firstOrFail();

            if (! $product->is_active) {
                throw new \Exception("Produk {$product->name} tidak aktif");
            }

            try {
                $qty = ProductQuantity::normalizeLineQuantity($product, $item['quantity']);
            } catch (\InvalidArgumentException $e) {
                throw new \Exception($e->getMessage());
            }

            $variant = null;

            if (! empty($item['product_variant_id'])) {
                $variant = ProductVariant::query()
                    ->where('id', (int) $item['product_variant_id'])
                    ->where('product_id', $product->id)
                    ->where('store_id', $store->id)
                    ->where('is_active', true)
                    ->first();
                if (! $variant) {
                    throw new \Exception("Varian tidak valid untuk {$product->name}.");
                }
            }

            $modifiers = $this->cartPricing->normalizeLineModifiers($product, $item['modifiers'] ?? null, $item['notes'] ?? null);
            $modifierUnitSum = 0.0;
            foreach ($modifiers as $m) {
                $modifierUnitSum += (float) $m['price'];
            }
            $baseUnit = $variant
                ? $this->cartPricing->resolveLinePrice($variant->wholesale_price ?? $product->wholesale_price, $variant->effectiveUnitPrice(), $customerType)
                : $this->cartPricing->resolveLinePrice($product->wholesale_price, (float) $product->price, $customerType);
            try {
                $weigh = FishFeatures::priceLine($store, $product, $item, (float) $baseUnit, $modifierUnitSum, $qty);
            } catch (\InvalidArgumentException $e) {
                throw new \Exception($e->getMessage());
            }
            // Open bill tidak punya langkah PIN: tawar di atas batas kasir hanya lewat pembayaran langsung.
            if ($cashierDiscountLimit !== null && $weigh['negotiated_percent'] > $cashierDiscountLimit) {
                throw new \Exception("Tawar {$product->name} di atas batas {$cashierDiscountLimit}% perlu persetujuan. Bayar langsung dari kasir, tanpa disimpan sebagai open bill.");
            }
            $unitPrice = $weigh['unit_price'];
            $lineTotal = $weigh['line_total'];
            $subtotal += $lineTotal;

            $cartLines[] = [
                'product' => $product,
                'variant' => $variant,
                'quantity' => $qty,
                'line_total' => $lineTotal,
                'unit_price' => $unitPrice,
                'negotiated_unit_price' => $weigh['negotiated_unit_price'],
                'target_amount' => $weigh['target_amount'],
                'modifiers' => $modifiers,
            ];
        }

        return ['lines' => $cartLines, 'subtotal' => round($subtotal, 2)];
    }

    /** @param  list<array<string, mixed>>  $lines */
    public function writeOrderHoldItems(Transaction $transaction, array $lines): void
    {
        foreach ($lines as $line) {
            TransactionItem::create([
                'transaction_id' => $transaction->id,
                'product_id' => $line['product']->id,
                'product_variant_id' => $line['variant']?->id,
                'product_name' => $line['variant']
                    ? "{$line['product']->name} — {$line['variant']->name}"
                    : $line['product']->name,
                'product_sku' => $line['variant']?->sku ?? $line['product']->sku,
                'variant_label' => $line['variant']?->name,
                'quantity' => $line['quantity'],
                'free_quantity' => '0.0000',
                'unit_price' => $line['unit_price'],
                'negotiated_unit_price' => $line['negotiated_unit_price'] ?? null,
                'total_price' => $line['line_total'],
                'target_amount' => $line['target_amount'] ?? null,
                'discount_amount' => 0,
                'product_snapshot' => $line['product']->toArray(),
                'modifiers' => $line['modifiers'] !== [] ? $line['modifiers'] : null,
            ]);
        }
    }

    /**
     * Ganti isi open bill dengan keranjang terbaru (tamu menambah/mengubah pesanan).
     * Hanya untuk bill yang masih terbuka dan belum dibayar.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function replaceOrderHoldItems(Store $store, Transaction $hold, array $items, string $customerType): void
    {
        ['lines' => $lines, 'subtotal' => $subtotal] = $this->buildOrderHoldLines($store, $items, $customerType);

        $hold->items()->delete();
        $this->writeOrderHoldItems($hold, $lines);
        $hold->update(['subtotal' => $subtotal, 'total_amount' => $subtotal]);
        $hold->unsetRelation('items');
    }

    /** Open bill milik toko yang masih terbuka & belum dibayar, atau respons galat. */
    public function findOpenHold(Store $store, int $id, bool $lock = false): Transaction|JsonResponse
    {
        $query = Transaction::query()->where('store_id', $store->id)->whereKey($id);
        $hold = $lock ? $query->lockForUpdate()->first() : $query->first();

        if (! $hold) {
            return response()->json(['success' => false, 'message' => 'Open bill tidak ditemukan'], 404);
        }
        if ($hold->order_status !== 'open' || $hold->payment_status !== 'unpaid') {
            return response()->json([
                'success' => false,
                'message' => $hold->order_status === 'cancelled'
                    ? 'Open bill ini sudah dibatalkan, jadi tidak bisa diubah.'
                    : 'Open bill ini sudah diproses sebelumnya.',
                'code' => $hold->order_status === 'cancelled' ? 'order_cancelled' : 'order_not_open',
            ], 422);
        }

        return $hold;
    }

    /** Simpan Order dari keranjang yang dimuat dari open bill: perbarui bill itu. */
    public function updateOrderHold(Request $request, Store $store, int $holdId, string $customerType): JsonResponse
    {
        DB::beginTransaction();

        try {
            $hold = $this->findOpenHold($store, $holdId, true);
            if ($hold instanceof JsonResponse) {
                DB::rollBack();

                return $hold;
            }

            $before = (float) $hold->subtotal;
            $this->replaceOrderHoldItems($store, $hold, $request->items, $customerType);

            $changes = [];
            $orderType = $request->input('order_type');
            if (is_string($orderType) && in_array($orderType, ['dine_in', 'takeaway', 'delivery'], true)) {
                $changes['order_type'] = $orderType;
            }
            $tableRef = mb_substr(trim((string) $request->input('table_reference', '')), 0, 64);
            if ($tableRef !== '') {
                $changes['table_reference'] = $tableRef;
            }
            if (trim((string) $request->input('notes', '')) !== '') {
                $changes['notes'] = $request->input('notes');
            }
            if ($request->customer_name) {
                $changes['customer_id'] = Customer::firstOrCreate(
                    ['store_id' => $store->id, 'name' => $request->customer_name],
                    ['customer_type' => $customerType],
                )->id;
            }
            if ($changes !== []) {
                $hold->update($changes);
            }

            DB::commit();

            $hold->refresh()->load(['items', 'store']);

            \App\Services\ActivityLogger::log(
                store: $store,
                action: 'open_bill.updated',
                description: "Open bill {$hold->transaction_number} diperbarui".($hold->table_reference ? " (meja {$hold->table_reference})" : ''),
                subject: $hold,
                metadata: [
                    'transaction_number' => $hold->transaction_number,
                    'total_before' => $before,
                    'total_amount' => (float) $hold->subtotal,
                    'table_reference' => $hold->table_reference,
                ]
            );

            \App\Support\KitchenOrders::refreshItems($store, $hold, [
                'order_type' => $hold->order_type,
                'table_number' => $hold->table_reference,
                'notes' => $hold->notes,
            ]);

            return response()->json([
                'success' => true,
                'updated' => true,
                'message' => 'Pesanan diperbarui',
                'transaction' => $this->saleReceipt->receiptTransactionPayload($hold, $store),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
