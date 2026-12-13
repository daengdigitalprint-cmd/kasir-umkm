<?php

namespace App\Actions\Pos;

use App\Models\CashShift;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionPayment;
use App\Services\LoyaltyService;
use App\Services\Pos\CartPricing;
use App\Services\Pos\OrderHolds;
use App\Services\Pos\PaymentLines;
use App\Services\Pos\SaleReceipt;
use App\Services\Pos\SaleStock;
use App\Support\Accounting\AccountingPeriodGuard;
use App\Support\Accounting\JournalPoster;
use App\Support\FnBFeatures;
use App\Support\LoyaltySettings;
use App\Support\ProductDiscountFeatures;
use App\Support\ProductQuantity;
use App\Support\SaleConsumptionResolver;
use App\Support\StorePlanLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Bayar open bill: finalisasi transaksi yang disimpan dulu (potong stok, posting jurnal, dsb.).
 */
class PayOrderHold
{
    public function __construct(
        private readonly CartPricing $cartPricing,
        private readonly OrderHolds $orderHolds,
        private readonly PaymentLines $paymentLines,
        private readonly SaleReceipt $saleReceipt,
        private readonly SaleStock $saleStock,
    ) {}

    /**
     * Bayar open bill: finalisasi transaksi — potong stok, posting jurnal, dsb.
     * Semua perhitungan pajak/service charge dihitung ulang dari items saat bayar.
     */
    public function handle(Request $request, Transaction $transaction): JsonResponse
    {
        $user = auth()->user();
        $store = $user?->store;

        if (! $store || (int) $transaction->store_id !== (int) $store->id) {
            return response()->json(['success' => false, 'message' => 'Open bill tidak ditemukan'], 404);
        }

        if ($transaction->payment_status === 'paid') {
            return response()->json(['success' => false, 'message' => 'Pesanan sudah dibayar'], 422);
        }
        if ($transaction->order_status !== 'open') {
            return response()->json([
                'success' => false,
                'message' => $transaction->order_status === 'cancelled'
                    ? 'Open bill ini sudah dibatalkan, jadi tidak bisa dibayar.'
                    : 'Pesanan tidak dapat dibayar (status: '.$transaction->order_status.')',
                // Kasir memakai kode ini untuk melepas keranjang dari open bill yang batal.
                'code' => $transaction->order_status === 'cancelled' ? 'order_cancelled' : 'order_not_open',
            ], 422);
        }

        try {
            $request->validate([
                'payment_method' => 'required|in:cash,card,ewallet,transfer,other',
                'amount_paid' => 'required|numeric|min:0|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                'discount_code' => 'nullable|string|max:100',
                'service_charge_percent' => 'nullable|numeric|min:0|max:100',
                'tip_amount' => 'nullable|numeric|min:0|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                'split_bill_count' => 'nullable|integer|min:1|max:20',
                // Isi keranjang terkini (tamu menambah pesanan setelah bill dibuka).
                'items' => 'nullable|array|min:1',
                'items.*.product_id' => 'required_with:items|exists:products,id',
                'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
                'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.0001'],
                'items.*.modifiers' => 'nullable|array',
                'items.*.notes' => 'nullable|string|max:150',
                'items.*.line_discount' => 'nullable|numeric|min:0',
                // Kasir timbang (toko ikan): harga tawar per satuan & jual senilai rupiah.
                'items.*.negotiated_unit_price' => 'nullable|numeric|min:0',
                'items.*.target_amount' => 'nullable|numeric|min:0',
                'loyalty_voucher_code' => 'nullable|string|max:40',
                'approval_pin' => 'nullable|string|max:20',
                'payments' => 'nullable|array|max:5',
                'payments.*.method' => ['required_with:payments', 'string', Rule::in(TransactionPayment::METHODS)],
                'payments.*.amount' => 'required_with:payments|numeric|min:0.01|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                'payments.*.reference' => 'nullable|string|max:100',
                'customer_id' => 'nullable|integer',
            ], PaymentLines::PAYMENT_AMOUNT_MESSAGES);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Data tidak valid',
            ], 422);
        }

        // Shift kasir wajib terbuka untuk toko paket advanced retail.
        if (StorePlanLimits::allowsAdvancedRetailFeatures($store)) {
            $hasOpenShift = CashShift::query()
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->whereNull('closed_at')
                ->exists();

            if (! $hasOpenShift) {
                return response()->json([
                    'success' => false,
                    'message' => 'Buka shift kasir terlebih dahulu sebelum memproses pembayaran.',
                ], 422);
            }
        }

        $periodLock = AccountingPeriodGuard::posLockMessage($store, now());
        if ($periodLock) {
            return response()->json(['success' => false, 'message' => $periodLock], 422);
        }

        DB::beginTransaction();

        try {
            $itemsChanged = false;
            if (is_array($request->input('items')) && $request->input('items') !== []) {
                // Kunci bill lalu samakan isinya dengan keranjang kasir, supaya menu
                // tambahan ikut tertagih dan stoknya terpotong.
                $transaction = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
                if ($transaction->order_status !== 'open' || $transaction->payment_status !== 'unpaid') {
                    throw new \Exception('Pesanan ini sudah diproses sebelumnya.');
                }
                $customerType = ($store->settings['wholesale_enabled'] ?? false) && $request->input('customer_type') === 'grosir' ? 'grosir' : 'ecer';
                $this->orderHolds->replaceOrderHoldItems($store, $transaction, $request->input('items'), $customerType);
                $transaction->refresh();
                $itemsChanged = true;
            }

            // Urut id = urutan baris keranjang yang baru ditulis (untuk mencocokkan diskon per baris).
            $items = TransactionItem::query()
                ->where('transaction_id', $transaction->id)
                ->with(['product', 'productVariant'])
                ->orderBy('id')
                ->get();

            // Hitung ulang diskon, service charge, tip, dan pajak dari data tersimpan.
            $subtotal = (float) $transaction->subtotal;
            $fnb = FnBFeatures::enabled($store);

            // Diskon manual per baris dari kasir: aturan sama seperti transaksi biasa
            // (modul Diskon per Produk aktif, maksimal sebesar nilai baris, PIN bila di atas batas kasir).
            $requestItems = $itemsChanged ? array_values($request->input('items')) : [];
            $productDiscountEnabled = ProductDiscountFeatures::enabled($store);
            $cashierDiscountLimit = $user->canAccessBackOffice() ? null : \App\Support\CashDrawerSettings::cashierDiscountLimit($store);
            $needsDiscountApproval = false;
            $lineDiscountTotal = 0.0;
            $discountLines = [];
            foreach ($items->values() as $idx => $i) {
                if (! $i->product) {
                    continue;
                }
                $lineTotal = (float) $i->total_price;
                $lineDiscount = $productDiscountEnabled
                    ? max(0.0, min(round((float) ($requestItems[$idx]['line_discount'] ?? 0), 2), $lineTotal))
                    : 0.0;
                if ($cashierDiscountLimit !== null && $lineDiscount > 0
                    && $lineDiscount > round($lineTotal * $cashierDiscountLimit / 100, 2)) {
                    $needsDiscountApproval = true;
                }
                $lineDiscountTotal += $lineDiscount;
                $discountLines[$idx] = [
                    'product' => $i->product,
                    'variant' => $i->productVariant,
                    'quantity' => ProductQuantity::normalizeStorageAmount($i->product, (string) $i->quantity),
                    'line_total' => $lineTotal,
                    'line_discount' => $lineDiscount,
                    'item' => $i,
                ];
            }
            $lineDiscountTotal = round($lineDiscountTotal, 2);
            if ($needsDiscountApproval) {
                if (! \App\Support\CashDrawerSettings::hasApprovalPin($store)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'approval_pin' => "Diskon di atas {$cashierDiscountLimit}% per barang perlu PIN persetujuan, tetapi toko belum mengatur PIN. Minta admin/manajer, atau atur PIN di Kas Masuk/Keluar → Pengaturan.",
                    ]);
                }
                if ($pinError = \App\Support\CashDrawerSettings::checkApprovalPin($store, $user, $request->input('approval_pin'))) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'approval_pin' => "Diskon di atas {$cashierDiscountLimit}% per barang perlu persetujuan. {$pinError}",
                    ]);
                }
            }
            $netSubtotal = max(0.0, round($subtotal - $lineDiscountTotal, 2));

            // Kode diskon dihitung dengan aturan yang sama seperti transaksi kasir biasa.
            [
                'model' => $discountModel,
                'amount' => $discountAmount,
                'allocation' => $discountAllocation,
            ] = $this->cartPricing->resolveDiscountCode($store, $request->input('discount_code'), $discountLines, $netSubtotal);

            $afterDiscount = max(0.0, round($netSubtotal - $discountAmount, 2));

            // Voucher loyalitas: dikunci (lockForUpdate) sampai transaksi selesai agar tidak terpakai dua kali.
            $voucherRedemption = null;
            $voucherAmount = 0.0;
            if ($request->filled('loyalty_voucher_code')) {
                $voucherRedemption = app(LoyaltyService::class)->previewVoucher($store, $request->input('loyalty_voucher_code'));
                $voucherAmount = min(round((float) $voucherRedemption->voucher_value, 2), $afterDiscount);
                $afterDiscount = round($afterDiscount - $voucherAmount, 2);
            }

            $svcPct = 0.0;
            if ($fnb) {
                $rawSvc = $request->input('service_charge_percent');
                $svcPct = ($rawSvc === null || $rawSvc === '')
                    ? FnBFeatures::defaultServiceChargePercent($store)
                    : max(0.0, min(100.0, (float) $rawSvc));
            }
            $serviceChargeAmount = $fnb && $svcPct > 0 ? round($afterDiscount * ($svcPct / 100), 2) : 0.0;

            $taxRate = ($store->tax_enabled && $store->tax_rate) ? (float) $store->tax_rate : 0.0;
            $taxAmount = 0.0;
            if ($taxRate > 0) {
                $taxBase = $afterDiscount + $serviceChargeAmount;
                $taxAmount = round($taxBase * ($taxRate / 100), 2);
            }

            $tipAmount = $fnb ? max(0.0, round((float) $request->input('tip_amount', 0), 2)) : 0.0;

            $totalAmount = round($afterDiscount + $serviceChargeAmount + $taxAmount + $tipAmount, 2);

            $splitDetails = null;
            if ($fnb && $request->filled('split_bill_count')) {
                $n = max(1, min(20, (int) $request->input('split_bill_count')));
                if ($n >= 2) {
                    $splitDetails = [
                        'split_bill' => [
                            'count' => $n,
                            'shares' => $this->paymentLines->splitTotalIntoRupiahShares($totalAmount, $n),
                        ],
                    ];
                }
            }

            $paymentLines = $this->paymentLines->resolvePaymentLines($request, $totalAmount, false);
            $amountPaid = $paymentLines === []
                ? round((float) $request->amount_paid, 2)
                : round(array_sum(array_column($paymentLines, 'amount')), 2);
            if ($amountPaid + 0.009 < $totalAmount) {
                throw new \Exception('Jumlah bayar kurang dari total tagihan.');
            }

            // Kaitkan ke shift kasir terbuka.
            $cashShiftId = CashShift::query()
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->whereNull('closed_at')
                ->value('id');

            $details = is_array($transaction->payment_details) ? $transaction->payment_details : [];
            $details['paid_by'] = $user->id;
            $details['paid_at'] = now()->toIso8601String();
            if ($splitDetails) {
                $details = array_merge($details, $splitDetails);
            }
            if ($voucherRedemption) {
                $details['loyalty_voucher'] = [
                    'code' => $voucherRedemption->voucher_code,
                    'amount' => $voucherAmount,
                    'redemption_id' => $voucherRedemption->id,
                ];
            }

            $transaction->update([
                'cash_shift_id' => $cashShiftId,
                'user_id' => $user->id,
                'status' => 'completed',
                'order_status' => 'completed',
                'payment_status' => 'paid',
                'payment_method' => $this->paymentLines->dominantPaymentMethod($paymentLines, $request->payment_method),
                'discount_id' => $discountModel?->id,
                'discount_amount' => round($discountAmount + $lineDiscountTotal, 2),
                'service_charge_percent' => $svcPct > 0 ? round($svcPct, 2) : null,
                'service_charge_amount' => $serviceChargeAmount,
                'tax_amount' => $taxAmount,
                'tip_amount' => $tipAmount,
                'total_amount' => $totalAmount,
                'amount_paid' => $amountPaid,
                'cash_amount' => $this->paymentLines->cashPortion($paymentLines, $request->payment_method, $amountPaid, $totalAmount, false),
                'change_amount' => max(0, round($amountPaid - $totalAmount, 2)),
                'payment_details' => $details,
                'completed_at' => now(),
            ]);

            $transaction->payments()->delete();
            $this->paymentLines->storePaymentLines($transaction, $paymentLines, $amountPaid, $totalAmount);

            // Diskon per baris (manual + Beli X Gratis Y) & unit gratis, sama seperti transaksi biasa.
            foreach ($discountLines as $idx => $line) {
                $alloc = $discountAllocation['allocations'][$idx] ?? null;
                $itemDiscount = round((float) ($alloc['discount_amount'] ?? 0) + $line['line_discount'], 2);
                if ($alloc || $itemDiscount > 0) {
                    $line['item']->update([
                        'free_quantity' => $alloc['free_quantity'] ?? '0.0000',
                        'discount_amount' => $itemDiscount,
                    ]);
                }
            }
            if ($discountModel && $discountAmount > 0) {
                $discountModel->increment('used_count');
            }

            // Kunci semua baris produk yang akan dipotong, searah dengan processPayment,
            // supaya pembayaran open bill tidak balapan dengan transaksi kasir lain.
            $lockedProductIds = $items->pluck('product_id')->filter()->unique()->sort()->values();
            if ($lockedProductIds->isNotEmpty()) {
                Product::query()
                    ->where('store_id', $store->id)
                    ->whereIn('id', $lockedProductIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            // Deduksi stok per item (sama seperti processPayment).
            foreach ($items as $item) {
                $product = $item->product;
                if (! $product) {
                    continue;
                }
                $product->refresh();
                $qty = ProductQuantity::normalizeStorageAmount($product, (string) $item->quantity);
                $variant = $item->productVariant;

                if ($product->is_bundle) {
                    continue; // Bundle ditangani saat item dibuat; sederhanakan: skip bundle di open bill.
                } elseif (SaleConsumptionResolver::hasConfig($store, $product, $variant)) {
                    SaleConsumptionResolver::consume(
                        $store, $user, $product, $variant, $qty, $item, $transaction->transaction_number,
                    );
                } elseif ($product->track_stock) {
                    $this->saleStock->applySaleStockDeduction($store, $user, $product, $variant, $qty, $transaction, null);
                }
            }

            // Pelanggan bisa dipilih saat bayar open bill (cari no. WA / pindai kartu stempel).
            if (! $transaction->customer_id && $request->filled('customer_id')) {
                $payCustomer = Customer::query()->where('id', $request->input('customer_id'))->where('store_id', $store->id)->first();
                if ($payCustomer) {
                    $transaction->update(['customer_id' => $payCustomer->id]);
                    $transaction->load('customer');
                }
            }

            // Voucher melekat pada satu pelanggan: pakai pemiliknya bila bill belum berpelanggan.
            if ($voucherRedemption) {
                if ($transaction->customer_id && (int) $transaction->customer_id !== (int) $voucherRedemption->customer_id) {
                    throw new \Exception('Voucher bukan milik pelanggan yang dipilih.');
                }
                if (! $transaction->customer_id) {
                    $transaction->update(['customer_id' => $voucherRedemption->customer_id]);
                }
                $transaction->load('customer');
                app(LoyaltyService::class)->markVoucherUsed($store, $voucherRedemption->voucher_code, $transaction->customer, $transaction);
            }

            if ($transaction->customer) {
                $transaction->customer->increment('total_orders');
                $transaction->customer->increment('total_spent', $totalAmount);
            }

            JournalPoster::postSaleTransaction($store, $transaction->fresh());

            // Poin loyalitas atomik dengan pembayaran open bill (sebelum commit).
            $pointsEarned = 0;
            if ($transaction->customer && StorePlanLimits::allowsAdvancedRetailFeatures($store) && LoyaltySettings::enabled($store)) {
                try {
                    $pointsEarned = app(LoyaltyService::class)->earnFromTransaction($transaction->fresh());
                } catch (\Throwable $e) {
                    Log::warning('[loyalty] gagal menambah poin open bill', [
                        'transaction_id' => $transaction->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $stampCard = $this->saleReceipt->earnStamps($transaction->fresh());

            DB::commit();

            \App\Services\ActivityLogger::log(
                store: $store,
                action: 'open_bill.paid',
                description: "Open bill {$transaction->transaction_number} dibayar sebesar ".number_format($totalAmount, 0, ',', '.'),
                subject: $transaction,
                metadata: [
                    'transaction_number' => $transaction->transaction_number,
                    'total_amount' => $totalAmount,
                    'payment_method' => $transaction->payment_method,
                    'split_payment' => count($paymentLines) > 1,
                ]
            );

            if ($itemsChanged) {
                \App\Support\KitchenOrders::refreshItems($store, $transaction->fresh(), [
                    'order_type' => $transaction->order_type,
                    'table_number' => $transaction->table_reference,
                    'notes' => $transaction->notes,
                ]);
            }

            $payload = $this->saleReceipt->receiptTransactionPayload($transaction->fresh(), $store);
            $payload['loyalty_points_earned'] = $pointsEarned;
            $payload['stamp_card'] = $stampCard;

            return response()->json([
                'success' => true,
                'message' => 'Pembayaran berhasil',
                'transaction' => $payload,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();

            // Kasir memakai errors.approval_pin untuk meminta PIN persetujuan lalu mengirim ulang.
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Data tidak valid',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
