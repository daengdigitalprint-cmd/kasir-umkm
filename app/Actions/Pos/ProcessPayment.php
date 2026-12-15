<?php

namespace App\Actions\Pos;

use App\Enums\SalesChannel;
use App\Exceptions\ComponentStockInsufficientException;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\PreOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionPayment;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Services\Pos\CartPricing;
use App\Services\Pos\PaymentLines;
use App\Services\Pos\SaleReceipt;
use App\Services\Pos\SaleStock;
use App\Support\Accounting\AccountingPeriodGuard;
use App\Support\Accounting\JournalPoster;
use App\Support\BarbershopFeatures;
use App\Support\DeliveryFeatures;
use App\Support\FishFeatures;
use App\Support\FnBFeatures;
use App\Support\InventoryCosting;
use App\Support\LoyaltySettings;
use App\Support\OnlinePrices;
use App\Support\PharmacyFeatures;
use App\Support\ProductDiscountFeatures;
use App\Support\ProductQuantity;
use App\Support\SaleConsumptionResolver;
use App\Support\StorePlanLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Proses pembayaran di kasir: validasi keranjang, hitung harga/diskon/pajak, potong stok,
 * simpan transaksi dan pembayarannya, posting jurnal, lalu kembalikan data struk.
 */
class ProcessPayment
{
    public function __construct(
        private readonly CartPricing $cartPricing,
        private readonly PaymentLines $paymentLines,
        private readonly SaleReceipt $saleReceipt,
        private readonly SaleStock $saleStock,
    ) {}

    public function handle(Request $request)
    {
        try {
            $request->validate([
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:products,id',
                'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
                'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
                'items.*.unit_price' => 'nullable|numeric|min:0',
                'items.*.subtotal' => 'nullable|numeric|min:0',
                'items.*.product_name' => 'nullable|string|max:255',
                'items.*.variant_name' => 'nullable|string|max:255',
                'items.*.modifiers' => 'nullable|array',
                'items.*.modifiers.*.key' => 'required|string|max:64',
                'items.*.notes' => 'nullable|string|max:150',
                'items.*.line_discount' => 'nullable|numeric|min:0',
                // Kasir timbang (toko ikan): harga tawar per satuan & jual senilai rupiah.
                'items.*.negotiated_unit_price' => 'nullable|numeric|min:0',
                'items.*.target_amount' => 'nullable|numeric|min:0',
                // PIN owner/supervisor bila kasir memberi diskon manual di atas batas.
                'approval_pin' => 'nullable|string|max:12',
                'payment_method' => 'required|in:cash,card,ewallet,transfer,other,credit',
                'amount_paid' => 'required|numeric|min:0|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                'payments' => 'nullable|array|max:5',
                'payments.*.method' => ['required_with:payments', 'string', Rule::in(TransactionPayment::METHODS)],
                'payments.*.amount' => 'required_with:payments|numeric|min:0.01|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                'payments.*.reference' => 'nullable|string|max:100',
                'is_credit' => 'nullable|boolean',
                'customer_id' => 'nullable|integer|exists:customers,id',
                'debt_due_at' => 'nullable|date',
                'total_amount' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
                'customer_name' => 'nullable|string|max:255',
                'customer_type' => 'nullable|in:ecer,grosir',
                'discount_code' => 'nullable|string|max:100',
                'loyalty_voucher_code' => 'nullable|string|max:40',
                'order_type' => 'nullable|in:dine_in,takeaway,delivery',
                'sales_channel' => 'nullable|string|in:'.implode(',', array_column(SalesChannel::cases(), 'value')),
                'commission_percent' => 'nullable|numeric|min:0|max:100',
                'table_reference' => 'nullable|string|max:64',
                'service_charge_percent' => 'nullable|numeric|min:0|max:100',
                'tip_amount' => 'nullable|numeric|min:0|max:'.PaymentLines::MAX_PAYMENT_AMOUNT,
                // F10 Pesanan Antar mandiri (kurir sendiri)
                'delivery' => 'nullable|array',
                'delivery.recipient_name' => 'nullable|string|max:120',
                'delivery.phone' => 'nullable|string|max:30',
                'delivery.address' => 'required_with:delivery|string|max:500',
                'delivery.fee' => 'nullable|numeric|min:0|max:10000000',
                // Kurir cukup nama; `courier_user_id` hanya diterima dari kasir versi lama.
                'delivery.courier_name' => 'nullable|string|max:120',
                'delivery.courier_user_id' => 'nullable|integer',
                'delivery.notes' => 'nullable|string|max:500',
                'pre_order_id' => 'nullable|integer|exists:pre_orders,id',
                'split_bill_count' => 'nullable|integer|min:1|max:20',
                'pharmacy_sale_reference' => 'nullable|string|max:512',
                'prescription' => 'nullable|array',
                'prescription.reference' => 'nullable|string|max:512',
                'prescription.number' => 'nullable|string|max:512',
                'prescription.patient_name' => 'nullable|string|max:255',
                'prescription.doctor_name' => 'nullable|string|max:255',
                'prescription.issued_at' => 'nullable|date',
                'prescription.items' => 'nullable|array',
                'prescription.items.*.product_id' => 'required_with:prescription.items|integer|exists:products,id',
                'prescription.items.*.quantity' => 'required_with:prescription.items|numeric|min:0.0001',
                'storeId' => 'nullable|integer',
                'created_at' => 'nullable|string',
                'barber_user_id' => 'nullable|integer|exists:users,id',
            ], PaymentLines::PAYMENT_AMOUNT_MESSAGES);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validasi POS gagal', [
                'errors' => $e->errors(),
                'request_data' => $request->all(),
            ]);

            // Nominal kepanjangan punya pesan sendiri supaya kasir tahu apa yang salah.
            $amountError = collect(['amount_paid', 'tip_amount'])
                ->map(fn ($field) => $e->errors()[$field][0] ?? null)
                ->merge(collect($e->errors())->filter(fn ($_, $key) => str_starts_with($key, 'payments.'))->flatten())
                ->first(fn ($message) => is_string($message) && str_contains($message, 'terlalu besar'));

            return response()->json([
                'success' => false,
                'message' => $amountError ?: 'Data tidak valid',
                'errors' => $e->errors(),
            ], 422);
        }

        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return response()->json([
                'success' => false,
                'message' => 'Store not found',
            ], 404);
        }

        $offlineSaleId = $request->header('X-Offline-Sale-Id');
        $isCredit = (bool) $request->input('is_credit', false);

        $barberUserId = null;
        if (BarbershopFeatures::enabled($store) && $request->filled('barber_user_id')) {
            $barberUserId = (int) $request->input('barber_user_id');
            if (! User::barbersForStore($store)->contains('id', $barberUserId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Teknisi tidak valid atau bukan anggota toko',
                ], 422);
            }
        }

        // Transaksi kredit diblokir ketika request berasal dari antrean offline.
        if ($isCredit && $offlineSaleId) {
            return response()->json([
                'success' => false,
                'message' => 'Penjualan kredit tidak dapat diproses dalam mode offline.',
            ], 422);
        }

        // Kunci idempotensi: antrean offline memakai X-Offline-Sale-Id, kasir online
        // memakai X-Pos-Idempotency-Key. Keduanya disimpan di kolom unik yang sama
        // sehingga kirim ulang akibat jaringan putus tidak membuat transaksi ganda.
        $idempotencyKey = $offlineSaleId ?: $request->header('X-Pos-Idempotency-Key');

        if ($idempotencyKey) {
            $existing = Transaction::where('offline_sale_id', $idempotencyKey)->first();
            if ($existing) {
                $existing->load(['items.product', 'items.productVariant', 'store', 'user', 'discount', 'customer']);
                $payload = $this->saleReceipt->receiptTransactionPayload($existing, $store);

                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                    'transaction' => $payload,
                    'message' => 'Transaksi duplicate (sudah diproses sebelumnya)',
                ]);
            }
        }

        // Aturan sistem: transaksi tidak boleh diproses tanpa shift kasir terbuka.
        // Berlaku hanya bila fitur shift aktif (paket advanced retail) — pengguna
        // paket dasar tidak memakai modul shift sehingga tetap boleh transaksi.
        if (StorePlanLimits::allowsAdvancedRetailFeatures($store)) {
            $hasOpenShift = CashShift::query()
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->whereNull('closed_at')
                ->exists();

            if (! $hasOpenShift) {
                return response()->json([
                    'success' => false,
                    'message' => 'Buka shift kasir terlebih dahulu sebelum melakukan transaksi.',
                ], 422);
            }
        }

        $periodLock = AccountingPeriodGuard::posLockMessage($store, now());
        if ($periodLock) {
            return response()->json([
                'success' => false,
                'message' => $periodLock,
            ], 422);
        }

        DB::beginTransaction();

        try {
            $lockedPreOrder = null;
            if ($request->filled('pre_order_id')) {
                $lockedPreOrder = PreOrder::query()
                    ->where('store_id', $store->id)
                    ->where('id', (int) $request->input('pre_order_id'))
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first();
                if (! $lockedPreOrder) {
                    throw new \Exception('Pre-order tidak ditemukan, sudah selesai, atau dibatalkan.');
                }
            }

            $cartLines = [];
            $subtotal = 0.0;
            $lineDiscountTotal = 0.0;
            $productDiscountEnabled = ProductDiscountFeatures::enabled($store);
            // Kasir (bukan pengelola): diskon manual per baris di atas batas % perlu PIN persetujuan.
            // null = tanpa batas (bawaan), atau pengelola yang tidak dibatasi.
            $cashierDiscountLimit = $user->canAccessBackOffice() ? null : \App\Support\CashDrawerSettings::cashierDiscountLimit($store);
            $needsDiscountApproval = false;
            $cartHasPrescription = false;
            $cartHasLimited = false;
            $cartPrescriptionItems = [];
            $customerType = ($store->settings['wholesale_enabled'] ?? false) && $request->input('customer_type') === 'grosir' ? 'grosir' : 'ecer';

            // Sales channel: dari mana transaksi datang (walk_in, gofood, dll).
            // Ditentukan sebelum baris keranjang dihitung karena kanal aggregator
            // (GoFood/GrabFood/ShopeeFood) bisa punya harga jual sendiri per produk.
            $salesChannel = SalesChannel::tryFrom((string) $request->input('sales_channel', SalesChannel::WalkIn->value))
                ?? SalesChannel::WalkIn;

            // Guard: aggregator hanya tersedia jika modul online aktif.
            if ($salesChannel->isAggregator() && ! OnlinePrices::salesEnabled($store)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sales_channel' => 'Modul penjualan online belum diaktifkan. Aktifkan di Pengaturan > Toko.',
                ]);
            }

            // Harga khusus pesanan online hanya dipakai bila saklarnya aktif di Pengaturan.
            $onlinePricingEnabled = OnlinePrices::enabled($store);

            foreach ($request->items as $item) {
                // Baris produk dikunci selama transaksi berjalan: tanpa ini dua kasir
                // bisa sama-sama lolos pengecekan stok untuk unit terakhir yang sama.
                $product = Product::query()
                    ->where('store_id', $store->id)
                    ->where('id', $item['product_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $product->is_active) {
                    throw new \Exception("Produk {$product->name} tidak aktif");
                }

                if (PharmacyFeatures::enabled($store)) {
                    $saleClass = (string) ($product->pharmacy_sale_class ?? 'otc');
                    if ($saleClass === 'prescription') {
                        $cartHasPrescription = true;
                    } elseif ($saleClass === 'limited') {
                        $cartHasLimited = true;
                    }
                }

                try {
                    $qty = ProductQuantity::normalizeLineQuantity($product, $item['quantity']);
                } catch (\InvalidArgumentException $e) {
                    throw new \Exception($e->getMessage());
                }

                $variant = null;

                if ($product->is_bundle) {
                    if (! empty($item['product_variant_id'])) {
                        throw new \Exception("Produk paket «{$product->name}» tidak memakai varian.");
                    }
                    if ($product->has_variants) {
                        throw new \Exception('Konfigurasi produk paket tidak valid.');
                    }
                    $rawModsBundle = $item['modifiers'] ?? null;
                    if (is_array($rawModsBundle) && count($rawModsBundle) > 0) {
                        throw new \Exception('Produk paket tidak mendukung modifier.');
                    }
                    $product->load([
                        'bundleItems' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')->with(['componentProduct', 'componentVariant']),
                    ]);
                    if ($product->bundleItems->isEmpty()) {
                        throw new \Exception("Paket «{$product->name}» belum memiliki komponen.");
                    }
                    foreach ($product->bundleItems as $bi) {
                        $comp = $bi->componentProduct;
                        if (! $comp || (int) $comp->store_id !== (int) $store->id || ! $comp->is_active) {
                            throw new \Exception('Komponen paket tidak valid atau nonaktif.');
                        }
                        $vComp = $bi->componentVariant;
                        if ($comp->has_variants) {
                            if (! $vComp || (int) $vComp->product_id !== (int) $comp->id) {
                                throw new \Exception('Komponen paket «'.$comp->name.'» tidak lengkap (varian).');
                            }
                        } elseif ($vComp) {
                            throw new \Exception('Data komponen paket tidak konsisten.');
                        }
                        $need = bcmul($qty, (string) $bi->quantity, ProductQuantity::SCALE);
                        if (ProductQuantity::cmp($need, '0.0000') <= 0) {
                            continue;
                        }
                        if (! $comp->track_stock || $comp->unlimited_stock || $comp->allow_negative_stock) {
                            continue;
                        }

                        // Refresh data dari database untuk memastikan stok terbaru
                        $comp->refresh();
                        if ($vComp) {
                            $vComp->refresh();
                        }

                        if ($vComp) {
                            if (ProductQuantity::lt((string) $vComp->stock_quantity, $need)) {
                                throw new \Exception("Stok komponen «{$comp->name}» ({$vComp->name}) tidak mencukupi untuk jumlah paket ini.");
                            }
                        } elseif (ProductQuantity::lt((string) $comp->stock_quantity, $need)) {
                            throw new \Exception("Stok komponen «{$comp->name}» tidak mencukupi untuk jumlah paket ini.");
                        }
                    }
                } else {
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

                    if ($product->has_variants) {
                        if (! $variant) {
                            throw new \Exception("Pilih varian untuk {$product->name}.");
                        }
                    } elseif ($variant) {
                        throw new \Exception("Produk {$product->name} tidak memakai varian.");
                    }

                    // Refresh data dari database untuk memastikan stok terbaru
                    $product->refresh();
                    if ($variant) {
                        $variant->refresh();
                    }

                    if ($product->track_stock && ! $product->unlimited_stock && ! $product->allow_negative_stock) {
                        if ($variant && ! $variant->allow_negative_stock) {
                            if (ProductQuantity::lt((string) $variant->stock_quantity, $qty)) {
                                throw new \Exception("Stok varian {$product->name} ({$variant->name}) tidak mencukupi");
                            }
                        } elseif (ProductQuantity::lt((string) $product->stock_quantity, $qty)) {
                            throw new \Exception("Stok produk {$product->name} tidak mencukupi");
                        }
                    }

                    // Validasi stok komponen konsumsi penjualan
                    SaleConsumptionResolver::validateStock($store, $product, $variant, $qty);
                }

                $modifiers = $this->cartPricing->normalizeLineModifiers($product, $item['modifiers'] ?? null, $item['notes'] ?? null);
                $modifierUnitSum = 0.0;
                foreach ($modifiers as $m) {
                    $modifierUnitSum += (float) $m['price'];
                }
                // Harga toko online kanal ini didahulukan bila diisi; kosong = harga toko
                // (ecer/grosir). Selalu dihitung di server, harga kiriman browser diabaikan.
                $baseUnit = ($onlinePricingEnabled ? OnlinePrices::resolve($product, $variant, $salesChannel) : null)
                    ?? ($variant
                        ? $this->cartPricing->resolveLinePrice($variant->wholesale_price ?? $product->wholesale_price, $variant->effectiveUnitPrice(), $customerType)
                        : $this->cartPricing->resolveLinePrice($product->wholesale_price, (float) $product->price, $customerType));
                // Toko ikan: harga tawar & jual senilai rupiah. Toko lain: hitungan biasa.
                try {
                    $weigh = FishFeatures::priceLine($store, $product, $item, (float) $baseUnit, $modifierUnitSum, $qty);
                } catch (\InvalidArgumentException $e) {
                    throw new \Exception($e->getMessage());
                }
                $unitPrice = $weigh['unit_price'];
                $lineTotal = $weigh['line_total'];
                // Tawar di atas batas diskon kasir perlu PIN persetujuan, sama seperti diskon manual.
                if ($cashierDiscountLimit !== null && $weigh['negotiated_percent'] > $cashierDiscountLimit) {
                    $needsDiscountApproval = true;
                }
                // Diskon manual per baris dari kasir, dibatasi maksimal sebesar nilai baris.
                // Diabaikan bila modul Diskon per Produk dinonaktifkan di pengaturan toko.
                $lineDiscount = $productDiscountEnabled
                    ? min(round((float) ($item['line_discount'] ?? 0), 2), $lineTotal)
                    : 0.0;
                $subtotal += $lineTotal;
                $lineDiscountTotal += $lineDiscount;
                if (PharmacyFeatures::enabled($store) && ($product->pharmacy_sale_class ?? 'otc') === 'prescription') {
                    $cartPrescriptionItems[$product->id] = isset($cartPrescriptionItems[$product->id])
                        ? bcadd($cartPrescriptionItems[$product->id], $qty, ProductQuantity::SCALE)
                        : $qty;
                }
                if ($cashierDiscountLimit !== null && $lineDiscount > 0
                    && $lineDiscount > round($lineTotal * $cashierDiscountLimit / 100, 2)) {
                    $needsDiscountApproval = true;
                }
                $cartLines[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'quantity' => $qty,
                    'line_total' => $lineTotal,
                    'line_discount' => $lineDiscount,
                    'unit_price' => $unitPrice,
                    'negotiated_unit_price' => $weigh['negotiated_unit_price'],
                    'target_amount' => $weigh['target_amount'],
                    'modifiers' => $modifiers,
                ];
            }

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

            $subtotal = round($subtotal, 2);
            $lineDiscountTotal = round($lineDiscountTotal, 2);
            $netSubtotal = round($subtotal - $lineDiscountTotal, 2);

            $pharmacySaleReference = '';
            $prescription = null;
            if (PharmacyFeatures::enabled($store)) {
                $rawPrescription = $request->input('prescription');
                if (is_array($rawPrescription)) {
                    $prescription = array_filter([
                        'reference' => isset($rawPrescription['reference']) ? trim((string) $rawPrescription['reference']) : null,
                        'number' => isset($rawPrescription['number']) ? trim((string) $rawPrescription['number']) : null,
                        'patient_name' => isset($rawPrescription['patient_name']) ? trim((string) $rawPrescription['patient_name']) : null,
                        'doctor_name' => isset($rawPrescription['doctor_name']) ? trim((string) $rawPrescription['doctor_name']) : null,
                        'issued_at' => $rawPrescription['issued_at'] ?? null,
                    ], fn ($value) => $value !== null && $value !== '');
                    $prescription = $prescription ?: null;
                }
                $rawPhRef = $request->input('pharmacy_sale_reference');
                $pharmacySaleReference = is_string($rawPhRef) ? trim(mb_substr($rawPhRef, 0, 512)) : '';
                $pharmacySaleReference = $pharmacySaleReference !== '' ? $pharmacySaleReference : (string) ($prescription['reference'] ?? $prescription['number'] ?? '');
                if ($cartHasPrescription && $pharmacySaleReference === '') {
                    throw new \Exception('Transaksi berisi obat resep: isi nomor atau rujukan resep terlebih dahulu.');
                }
                if ($cartHasPrescription) {
                    $canonicalPrescriptionItems = collect($cartPrescriptionItems)
                        ->map(fn ($quantity, $productId) => [
                            'product_id' => (int) $productId,
                            'quantity' => $quantity,
                        ])
                        ->values()
                        ->all();

                    if (is_array($rawPrescription) && array_key_exists('items', $rawPrescription)) {
                        if ($rawPrescription['items'] === []) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'prescription.items' => 'Daftar item resep wajib diisi untuk obat resep.',
                            ]);
                        }

                        $prescriptionItems = [];
                        foreach ($rawPrescription['items'] as $item) {
                            $productId = (int) $item['product_id'];
                            $product = Product::query()->where('store_id', $store->id)->find($productId);
                            if (! $product || ($product->pharmacy_sale_class ?? 'otc') !== 'prescription') {
                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    'prescription.items' => 'Daftar item resep tidak cocok dengan keranjang.',
                                ]);
                            }
                            $quantity = ProductQuantity::normalizeLineQuantity($product, $item['quantity']);
                            $prescriptionItems[$productId] = isset($prescriptionItems[$productId])
                                ? bcadd($prescriptionItems[$productId], $quantity, ProductQuantity::SCALE)
                                : $quantity;
                        }

                        ksort($prescriptionItems);
                        ksort($cartPrescriptionItems);
                        if (array_keys($prescriptionItems) !== array_keys($cartPrescriptionItems)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'prescription.items' => 'Daftar item resep tidak cocok dengan keranjang.',
                            ]);
                        }
                        foreach ($cartPrescriptionItems as $productId => $quantity) {
                            if (ProductQuantity::lt($prescriptionItems[$productId], $quantity)) {
                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    'prescription.items' => 'Jumlah item resep tidak mencukupi untuk keranjang.',
                                ]);
                            }
                        }
                    }

                    $prescription = array_merge($prescription ?? [], ['items' => $canonicalPrescriptionItems]);
                }
            }

            [
                'model' => $discountModel,
                'amount' => $discountAmount,
                'allocation' => $buyXGetYAllocation,
            ] = $this->cartPricing->resolveDiscountCode($store, $request->input('discount_code'), $cartLines, $netSubtotal);

            $afterDiscount = max(0, round($netSubtotal - $discountAmount, 2));

            // Voucher loyalitas: validasi kode & kunci barisnya (lockForUpdate) di dalam
            // transaksi DB agar tidak bisa dipakai dua kali secara bersamaan.
            $voucherRedemption = null;
            $voucherAmount = 0.0;
            if ($request->filled('loyalty_voucher_code')) {
                $voucherRedemption = app(LoyaltyService::class)->previewVoucher($store, $request->input('loyalty_voucher_code'));
                $voucherAmount = min(round((float) $voucherRedemption->voucher_value, 2), $afterDiscount);
                $afterDiscount = round($afterDiscount - $voucherAmount, 2);
            }

            $fnb = FnBFeatures::enabled($store);
            $svcPct = 0.0;
            if ($fnb) {
                $rawSvc = $request->input('service_charge_percent');
                if ($rawSvc === null || $rawSvc === '') {
                    $svcPct = FnBFeatures::defaultServiceChargePercent($store);
                } else {
                    $svcPct = max(0.0, min(100.0, (float) $rawSvc));
                }
            }
            $serviceChargeAmount = $fnb && $svcPct > 0
                ? round($afterDiscount * ($svcPct / 100), 2)
                : 0.0;

            $taxRate = ($store->tax_enabled && $store->tax_rate) ? (float) $store->tax_rate : 0.0;
            $taxAmount = 0.0;
            if ($taxRate > 0) {
                if ($serviceChargeAmount > 0) {
                    $taxBase = $afterDiscount + $serviceChargeAmount;
                    $taxAmount = round($taxBase * ($taxRate / 100), 2);
                } else {
                    $taxAmount = round($afterDiscount * ($taxRate / 100), 2);
                }
            }

            $tipAmount = $fnb ? max(0.0, round((float) $request->input('tip_amount', 0), 2)) : 0.0;

            // F10: ongkir kurir sendiri — di luar pajak, masuk total sebagai komponen terpisah.
            $deliveryInput = $request->input('delivery');
            $deliveryFee = 0.0;
            if (is_array($deliveryInput) && $deliveryInput !== []) {
                if (! DeliveryFeatures::enabled($store)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'delivery' => 'Modul Pesanan Antar belum aktif. Aktifkan di menu Pengantaran.',
                    ]);
                }
                $deliveryFee = max(0.0, round((float) ($deliveryInput['fee'] ?? 0), 2));
            }

            $totalAmount = round($afterDiscount + $serviceChargeAmount + $taxAmount + $tipAmount + $deliveryFee, 2);

            $orderType = $fnb ? $request->input('order_type') : null;
            if (! is_string($orderType) || $orderType === '' || ! in_array($orderType, ['dine_in', 'takeaway', 'delivery'], true)) {
                $orderType = null;
            }
            if (is_array($deliveryInput) && $deliveryInput !== []) {
                $orderType = 'delivery';
            }
            $tableRef = $fnb ? mb_substr((string) $request->input('table_reference', ''), 0, 64) : null;
            if ($tableRef === '') {
                $tableRef = null;
            }

            // Komisi aggregator: default per channel, bisa di-override dari input.
            $commissionPercent = 0.0;
            $commissionAmount = 0.0;
            if ($salesChannel->isAggregator()) {
                $inputPercent = (float) $request->input('commission_percent', $salesChannel->defaultCommissionPercent());
                $commissionPercent = max(0.0, min(100.0, round($inputPercent, 2)));
                if ($commissionPercent > 0) {
                    $commissionAmount = round($totalAmount * $commissionPercent / 100, 2);
                }
            }

            // Komisi teknisi barbershop: khusus toko barbershop, terpisah dari komisi aggregator.
            // Tarif per produk (override) didahulukan, lalu tarif global toko. Nilai informatif.
            $barberCommissionPercent = null;
            $barberCommissionAmount = 0.0;
            if ($barberUserId !== null && BarbershopFeatures::enabled($store)) {
                $linePercents = [];
                foreach ($cartLines as $line) {
                    $rate = BarbershopFeatures::commissionForLine(
                        $store,
                        $line['product'],
                        (float) $line['line_total'],
                        (int) $line['quantity'],
                    );
                    if ($rate['amount'] > 0) {
                        $barberCommissionAmount += $rate['amount'];
                        $linePercents[$rate['percent']] = true;
                    }
                }
                $barberCommissionAmount = round($barberCommissionAmount, 2);

                // Catat persentase hanya bila semua baris berbasis persen dengan tarif seragam.
                if ($barberCommissionAmount > 0 && count($linePercents) === 1) {
                    $onlyPercent = (float) array_key_first($linePercents);
                    if ($onlyPercent > 0) {
                        $barberCommissionPercent = $onlyPercent;
                    }
                }
            }

            $customer = null;
            // Pelanggan yang dipilih kasir (cari no. WA / pindai kartu stempel) dikaitkan lewat ID,
            // bukan dicocokkan dari nama, supaya stempel/poin tidak salah orang.
            $chosenCustomer = $request->filled('customer_id')
                ? Customer::query()->where('id', $request->input('customer_id'))->where('store_id', $store->id)->first()
                : null;
            if ($chosenCustomer) {
                $customer = $chosenCustomer;
            } elseif ($request->customer_name) {
                $customer = Customer::firstOrCreate([
                    'store_id' => $store->id,
                    'name' => $request->customer_name,
                ], [
                    'customer_type' => $customerType,
                ]);
            } elseif ($voucherRedemption) {
                // Voucher melekat pada satu pelanggan — pakai pemiliknya bila belum dipilih.
                $customer = $voucherRedemption->customer;
            }

            // Voucher wajib dimiliki pelanggan yang dipakai pada transaksi ini.
            if ($voucherRedemption && $customer && (int) $voucherRedemption->customer_id !== (int) $customer->id) {
                throw new \Exception('Voucher bukan milik pelanggan yang dipilih.');
            }
            if ($voucherRedemption && ! $customer) {
                $customer = Customer::find($voucherRedemption->customer_id);
            }

            // Kaitkan transaksi ke shift terbuka untuk semua metode bayar,
            // agar ringkasan non-tunai per shift ikut terhitung.
            $cashShiftId = CashShift::query()
                ->where('store_id', $store->id)
                ->where('user_id', $user->id)
                ->whereNull('closed_at')
                ->value('id');

            // Cek batas transaksi bulanan untuk paket Starter
            StorePlanLimits::assertCanCreateTransaction($store);

            $paymentDetails = null;
            if ($fnb && $request->filled('split_bill_count')) {
                $n = max(1, min(20, (int) $request->input('split_bill_count')));
                if ($n >= 2) {
                    $paymentDetails = [
                        'split_bill' => [
                            'count' => $n,
                            'shares' => $this->paymentLines->splitTotalIntoRupiahShares($totalAmount, $n),
                        ],
                    ];
                }
            }

            $depositApplied = 0.0;
            $balanceDue = $totalAmount;
            if ($lockedPreOrder) {
                $depRaw = round(max(0.0, (float) $lockedPreOrder->deposit_received), 2);
                $depositApplied = min($depRaw, $totalAmount);
                $balanceDue = round($totalAmount - $depositApplied, 2);
                $preOrderMeta = [
                    'id' => $lockedPreOrder->id,
                    'order_number' => $lockedPreOrder->order_number,
                    'deposit_applied' => $depositApplied,
                    'balance_due' => $balanceDue,
                ];
                $paymentDetails = is_array($paymentDetails)
                    ? array_merge($paymentDetails, ['pre_order' => $preOrderMeta])
                    : ['pre_order' => $preOrderMeta];
            }

            if (PharmacyFeatures::enabled($store) && ($cartHasPrescription || $cartHasLimited || $pharmacySaleReference !== '' || $prescription !== null)) {
                $pharmacyMeta = [
                    'sale_reference' => $pharmacySaleReference !== '' ? $pharmacySaleReference : null,
                    'prescription' => $prescription,
                    'has_prescription_lines' => $cartHasPrescription,
                    'has_limited_lines' => $cartHasLimited,
                ];
                $paymentDetails = is_array($paymentDetails)
                    ? array_merge($paymentDetails, ['pharmacy' => $pharmacyMeta])
                    : ['pharmacy' => $pharmacyMeta];
            }

            // Split tender: kasir boleh membagi satu tagihan ke beberapa metode.
            // Bila kolom `payments` tidak dikirim, pembayaran dianggap satu metode
            // sesuai `payment_method` seperti sebelumnya.
            $paymentLines = $this->paymentLines->resolvePaymentLines($request, $balanceDue, $isCredit);
            $amountPaid = $paymentLines === []
                ? round((float) $request->amount_paid, 2)
                : round(array_sum(array_column($paymentLines, 'amount')), 2);

            if ($voucherRedemption) {
                $paymentDetails = is_array($paymentDetails) ? $paymentDetails : [];
                $paymentDetails['loyalty_voucher'] = [
                    'code' => $voucherRedemption->voucher_code,
                    'amount' => $voucherAmount,
                    'redemption_id' => $voucherRedemption->id,
                ];
            }

            if ($isCredit) {
                // Mode kredit: validasi customer wajib ada jika ada sisa tagihan
                if ($amountPaid < $balanceDue - 0.009) {
                    $creditCustomer = $request->input('customer_id')
                        ? \App\Models\Customer::where('id', $request->input('customer_id'))
                            ->where('store_id', $store->id)
                            ->first()
                        : null;
                    if (! $creditCustomer) {
                        throw new \Exception('Pilih pelanggan terlebih dahulu untuk penjualan kredit.');
                    }
                    // Ganti customer yang sudah dipilih dari customer_name ke customer_id
                    $customer = $creditCustomer;
                }
            } else {
                if ($amountPaid + 0.009 < $balanceDue) {
                    throw new \Exception('Jumlah bayar kurang dari sisa yang harus dibayar (setelah DP pre-order).');
                }
            }

            // Tentukan payment_status: paid, partial, atau unpaid
            $outstandingAmount = max(0, round($balanceDue - $amountPaid, 2));
            $paymentStatus = match (true) {
                $outstandingAmount <= 0.009 => 'paid',
                $amountPaid > 0.009 => 'partial',
                default => 'unpaid',
            };

            $debtDueAt = ($paymentStatus !== 'paid' && $request->filled('debt_due_at'))
                ? $request->input('debt_due_at')
                : null;

            $transaction = Transaction::create([
                'store_id' => $store->id,
                'customer_id' => $customer?->id,
                'discount_id' => $discountModel?->id,
                'user_id' => $user->id,
                'barber_user_id' => $barberUserId,
                'cash_shift_id' => $cashShiftId,
                'status_token' => Str::random(64),
                'status' => 'completed',
                // Metode dengan nominal terbesar dipakai sebagai label transaksi
                // supaya tampilan dan laporan lama tetap masuk akal; rincian
                // sebenarnya disimpan di tabel transaction_payments.
                'payment_method' => $this->paymentLines->dominantPaymentMethod($paymentLines, $request->payment_method),
                'payment_status' => $paymentStatus,
                'order_type' => $orderType,
                'table_reference' => $tableRef,
                'sales_channel' => $salesChannel->value,
                'commission_percent' => $commissionPercent,
                'commission_amount' => $commissionAmount,
                'barber_commission_percent' => $barberCommissionPercent,
                'barber_commission_amount' => $barberCommissionAmount > 0 ? $barberCommissionAmount : null,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'discount_amount' => round($discountAmount + $lineDiscountTotal, 2),
                'service_charge_percent' => $fnb && $svcPct > 0 ? round($svcPct, 2) : null,
                'service_charge_amount' => $serviceChargeAmount,
                'tip_amount' => $tipAmount,
                'delivery_fee' => $deliveryFee,
                'total_amount' => $totalAmount,
                'amount_paid' => $amountPaid,
                'cash_amount' => $this->paymentLines->cashPortion($paymentLines, $request->payment_method, $amountPaid, $balanceDue, $isCredit),
                'change_amount' => max(0, round($amountPaid - $balanceDue, 2)),
                'payment_details' => $paymentDetails,
                'completed_at' => now(),
                'offline_sale_id' => $idempotencyKey,
                'debt_due_at' => $debtDueAt,
            ]);

            $this->paymentLines->storePaymentLines($transaction, $paymentLines, $amountPaid, $balanceDue);

            if (is_array($deliveryInput) && $deliveryInput !== []) {
                DeliveryOrder::create([
                    'store_id' => $store->id,
                    'transaction_id' => $transaction->id,
                    'recipient_name' => mb_substr(trim((string) ($deliveryInput['recipient_name'] ?? $customer?->name ?? '')), 0, 120) ?: null,
                    'phone' => mb_substr(trim((string) ($deliveryInput['phone'] ?? '')), 0, 30) ?: null,
                    'address' => trim((string) $deliveryInput['address']),
                    'delivery_fee' => $deliveryFee,
                    'courier_name' => DeliveryFeatures::cleanCourierName($deliveryInput['courier_name'] ?? null)
                        ?? DeliveryFeatures::legacyCourierName($store, $deliveryInput['courier_user_id'] ?? null),
                    'status' => DeliveryOrder::STATUS_PREPARING,
                    'notes' => mb_substr(trim((string) ($deliveryInput['notes'] ?? '')), 0, 500) ?: null,
                ]);
            }

            // Tandai voucher sudah dipakai (atomik dengan pembuatan transaksi).
            if ($voucherRedemption) {
                app(LoyaltyService::class)->markVoucherUsed($store, $voucherRedemption->voucher_code, $customer, $transaction);
            }

            foreach ($cartLines as $idx => $line) {
                $product = $line['product'];
                $variant = $line['variant'];
                $qty = $line['quantity'];
                $alloc = $buyXGetYAllocation['allocations'][$idx] ?? null;
                $freeQty = $alloc['free_quantity'] ?? '0.0000';
                $itemDiscount = round(($alloc['discount_amount'] ?? 0.0) + $line['line_discount'], 2);

                $displayName = $variant
                    ? "{$product->name} — {$variant->name}"
                    : $product->name;

                $transactionItem = TransactionItem::create([
                    'transaction_id' => $transaction->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'product_name' => $displayName,
                    'product_sku' => $variant?->sku ?? $product->sku,
                    'variant_label' => $variant?->name,
                    'quantity' => $qty,
                    'free_quantity' => $freeQty,
                    'unit_price' => $line['unit_price'],
                    'negotiated_unit_price' => $line['negotiated_unit_price'] ?? null,
                    'total_price' => $line['line_total'],
                    'target_amount' => $line['target_amount'] ?? null,
                    'discount_amount' => $itemDiscount,
                    'product_snapshot' => $product->toArray(),
                    'modifiers' => $line['modifiers'] !== [] ? $line['modifiers'] : null,
                ]);

                if ($product->is_bundle) {
                    $product->loadMissing([
                        'bundleItems' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')->with(['componentProduct', 'componentVariant']),
                    ]);
                    foreach ($product->bundleItems as $bi) {
                        $comp = $bi->componentProduct;
                        $vComp = $bi->componentVariant;
                        $need = bcmul($qty, (string) $bi->quantity, ProductQuantity::SCALE);
                        if (ProductQuantity::cmp($need, '0.0000') <= 0 || ! $comp || ! $comp->track_stock) {
                            continue;
                        }
                        $noteSuffix = ' (paket: '.$product->name.')';
                        $this->saleStock->applySaleStockDeduction($store, $user, $comp, $vComp, $need, $transaction, $noteSuffix);
                    }
                } elseif (SaleConsumptionResolver::hasConfig($store, $product, $variant)) {
                    // Konfigurasi konsumsi penjualan (production_output / packaging)
                    $hpp = SaleConsumptionResolver::consume(
                        $store, $user, $product, $variant, $qty,
                        $transactionItem, $transaction->transaction_number,
                    );
                    if ($hpp) {
                        $transactionItem->update([
                            'unit_cost_snapshot' => $hpp['unit_cost'],
                            'total_cost_snapshot' => $hpp['total_cost'],
                            'gross_profit_snapshot' => $hpp['gross_profit'],
                        ]);
                    }
                } elseif ($product->track_stock) {
                    $this->saleStock->applySaleStockDeduction($store, $user, $product, $variant, $qty, $transaction, null);
                    // HPP snapshot untuk produk track_stock biasa (bukan bundle/SaleConsumption)
                    // ponytail: weighted average dari InventoryCosting sudah cukup untuk SAK EMKM;
                    // upgrade ke FIFO layer kalau margin tipis perlu costing lebih granular.
                    if ($product->track_stock && ! $product->unlimited_stock) {
                        $unitCost = InventoryCosting::currentAverageCost($product);
                        $totalCost = InventoryCosting::extendedCost($qty, $unitCost, 2);
                        $lineRevenue = (float) $line['line_total'];
                        $transactionItem->update([
                            'unit_cost_snapshot' => round($unitCost, 6),
                            'total_cost_snapshot' => $totalCost,
                            'gross_profit_snapshot' => round($lineRevenue - $itemDiscount - $totalCost, 2),
                        ]);
                    }
                }
            }

            if ($discountModel && $discountAmount > 0) {
                $discountModel->increment('used_count');
            }

            if ($customer) {
                $customer->increment('total_orders');
                $customer->increment('total_spent', $totalAmount);
            }

            if ($lockedPreOrder) {
                $lockedPreOrder->update([
                    'status' => 'completed',
                    'fulfilled_transaction_id' => $transaction->id,
                ]);
            }

            $transaction->load(['items.product', 'items.productVariant', 'store', 'user', 'discount', 'customer']);
            JournalPoster::postSaleTransaction($store, $transaction);

            // Poin loyalitas ditulis di DALAM transaksi DB (sebelum commit) agar penjualan
            // dan poin atomik — tidak ada jendela crash antara commit dan poin hilang.
            $pointsEarned = 0;
            if ($customer && StorePlanLimits::allowsAdvancedRetailFeatures($store) && LoyaltySettings::enabled($store)) {
                try {
                    $pointsEarned = app(LoyaltyService::class)->earnFromTransaction($transaction);
                } catch (\Throwable $e) {
                    Log::warning('[loyalty] gagal menambah poin transaksi', [
                        'transaction_id' => $transaction->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $stampCard = $this->saleReceipt->earnStamps($transaction);

            DB::commit();

            // Log aktivitas transaksi
            \App\Services\ActivityLogger::log(
                store: $store,
                action: 'transaction.created',
                description: "Transaksi POS {$transaction->transaction_number} sebesar ".number_format($totalAmount, 0, ',', '.'),
                subject: $transaction,
                metadata: [
                    'transaction_number' => $transaction->transaction_number,
                    'total_amount' => $totalAmount,
                    'items_count' => count($cartLines),
                    'payment_method' => $transaction->payment_method,
                    'split_payment' => count($paymentLines) > 1,
                ]
            );

            $payload = $this->saleReceipt->receiptTransactionPayload($transaction, $store);
            $payload['loyalty_points_earned'] = $pointsEarned;
            $payload['stamp_card'] = $stampCard;

            // Antrean otomatis: Papan Dapur (Antrian Dapur) atau Antrian Pelanggan.
            \App\Support\KitchenOrders::enqueue($store, $transaction, [
                'order_type' => $orderType,
                'table_number' => $tableRef,
                'customer_name' => $request->customer_name,
                'customer_phone' => $customer?->phone,
                'barber_user_id' => $barberUserId,
            ]);

            return response()->json([
                'success' => true,
                'transaction' => $payload,
                'message' => 'Transaksi berhasil diproses',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();

            $firstError = collect($e->errors())->flatten()->first();

            return response()->json([
                'success' => false,
                'message' => is_string($firstError) ? $firstError : 'Data tidak valid',
                'errors' => $e->errors(),
            ], 422);
        } catch (ComponentStockInsufficientException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'component_stock_issues' => $e->getIssues(),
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
