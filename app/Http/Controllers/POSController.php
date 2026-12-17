<?php

namespace App\Http\Controllers;

use App\Actions\Pos\PayOrderHold;
use App\Actions\Pos\ProcessPayment;
use App\Models\CashShift;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\PreOrder;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Modules\CashierPin\Services\CashierPinService;
use App\Services\Pos\OrderHolds;
use App\Services\Pos\SaleReceipt;
use App\Support\Accounting\AccountingPeriodGuard;
use App\Support\BarbershopFeatures;
use App\Support\BusinessTypePresets;
use App\Support\DeliveryFeatures;
use App\Support\FishFeatures;
use App\Support\FnBFeatures;
use App\Support\InventoryType;
use App\Support\OnlinePrices;
use App\Support\PharmacyFeatures;
use App\Support\ProductDiscountFeatures;
use App\Support\ProductQuantity;
use App\Support\ReceiptSettings;
use App\Support\SaleConsumptionResolver;
use App\Support\StorePlanLimits;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class POSController extends Controller
{
    public function __construct(
        private readonly OrderHolds $orderHolds,
        private readonly SaleReceipt $saleReceipt,
    ) {}

    public function index()
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $products = $store->products()
            ->where('is_active', true)
            ->where(function ($q) {
                // Produk jual + bahan produksi (read-only) tampil di POS
                $q->where('inventory_type', InventoryType::SELLABLE);
                $q->orWhere('inventory_type', InventoryType::PRODUCTION_OUTPUT);
                $q->orWhereNull('inventory_type'); // legacy products
                $q->orWhere('is_bundle', true);    // bundle products
            })
            ->select([
                'id', 'store_id', 'name', 'sku', 'barcode', 'price', 'wholesale_price', 'online_prices', 'stock_quantity',
                'category', 'product_category_id', 'inventory_type', 'unit', 'is_active', 'images', 'modifier_options', 'allows_decimal', 'has_variants', 'is_bundle',
                'track_stock', 'unlimited_stock', 'allow_negative_stock', 'pharmacy_sale_class', 'min_stock_level',
            ])
            ->with([
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
                'bundleItems' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')->with([
                    'componentProduct' => fn ($q2) => $q2->select(
                        'id', 'store_id', 'name', 'sku', 'stock_quantity', 'allows_decimal', 'track_stock', 'unlimited_stock', 'has_variants', 'is_active',
                    ),
                    'componentVariant' => fn ($q3) => $q3->select('id', 'product_id', 'name', 'stock_quantity'),
                ]),
                // Data komponen TIDAK disarangkan di sini: satu bahan dipakai puluhan
                // menu sehingga objeknya terduplikasi dan membengkakkan payload halaman.
                // Komponen dikirim sekali lewat prop `saleComponents`.
                'saleConsumptions' => fn ($q) => $q->select(
                    'id', 'product_id', 'product_variant_id', 'component_product_id', 'quantity', 'base_unit', 'sort_order',
                ),
                'modifierGroups:id,name,selection,is_required,options',
            ])
            ->get()
            ->append('image_url');

        $saleComponentIds = $products
            ->pluck('saleConsumptions')
            ->flatten(1)
            ->pluck('component_product_id')
            ->filter()
            ->unique()
            ->values();

        $saleComponents = $saleComponentIds->isEmpty()
            ? collect()
            : Product::query()
                ->where('store_id', $store->id)
                ->whereIn('id', $saleComponentIds)
                ->get(['id', 'name', 'stock_quantity', 'track_stock', 'unlimited_stock', 'inventory_type', 'base_unit']);

        $activeDiscounts = $store->discounts()
            ->valid()
            ->get([
                'id', 'store_id', 'name', 'code', 'type', 'value', 'buy_x', 'get_y', 'minimum_amount',
                'applicable_products', 'applicable_categories',
            ]);

        $bt = $store->business_type ?? 'general';

        $preOrderHydration = null;
        if (request()->filled('pre_order')) {
            $po = PreOrder::query()
                ->where('store_id', $store->id)
                ->where('id', (int) request()->query('pre_order'))
                ->where('status', 'open')
                ->with(['lines'])
                ->first();
            if ($po) {
                $preOrderHydration = [
                    'id' => $po->id,
                    'order_number' => $po->order_number,
                    'deposit_received' => round((float) $po->deposit_received, 2),
                    'lines' => $po->lines->map(fn ($l) => [
                        'product_id' => $l->product_id,
                        'product_variant_id' => $l->product_variant_id,
                        'quantity' => (float) $l->quantity,
                        'modifiers' => $l->modifiers ?? [],
                    ])->values()->all(),
                ];
            }
        }

        $openCashShift = CashShift::query()
            ->where('store_id', $store->id)
            ->where('user_id', $user->id)
            ->whereNull('closed_at')
            ->first();

        // Satu shift aktif per outlet: bila shift orang lain masih terbuka, kasir ini tidak bisa
        // membuka shift. Beri tahu siapa pemegangnya agar POS bisa menjelaskan langkahnya.
        $shiftHeldBy = null;
        if (! $openCashShift) {
            $blocker = CashShift::query()
                ->where('store_id', $store->id)
                ->whereNull('closed_at')
                ->with('user:id,name')
                ->first();
            if ($blocker) {
                $shiftHeldBy = [
                    'user_name' => $blocker->user?->name ?? 'kasir lain',
                    'opened_at' => $blocker->opened_at?->toIso8601String(),
                    'shift_number' => $blocker->shift_number,
                ];
            }
        }

        $cashShiftOpen = null;
        if ($openCashShift) {
            $salesCash = (float) Transaction::query()
                ->where('cash_shift_id', $openCashShift->id)
                ->where('status', 'completed')
                ->sum('cash_amount');

            $cashIn = (float) CashTransaction::query()
                ->where('cash_shift_id', $openCashShift->id)
                ->where('type', 'in')
                ->sum('amount');

            $cashOut = (float) CashTransaction::query()
                ->where('cash_shift_id', $openCashShift->id)
                ->where('type', 'out')
                ->sum('amount');

            $expectedCash = (float) $openCashShift->opening_cash + $salesCash + $cashIn - $cashOut;

            $expectedNonCash = (float) Transaction::query()
                ->where('cash_shift_id', $openCashShift->id)
                ->where('payment_method', '!=', 'cash')
                ->where('status', 'completed')
                ->sum('total_amount');

            $cashShiftOpen = [
                'id' => $openCashShift->id,
                'shift_number' => $openCashShift->shift_number,
                'opened_at' => $openCashShift->opened_at?->toIso8601String(),
                'opening_cash' => (float) $openCashShift->opening_cash,
                // Uang tunai di laci terlihat oleh semua kasir di layar POS.
                'expected_cash' => $expectedCash,
                'expected_non_cash' => $expectedNonCash,
            ];
        }

        // 10 produk paling sering dibeli (sepanjang waktu, transaksi completed)
        $popularProductIds = DB::table('transaction_items')
            ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.store_id', $store->id)
            ->where('transactions.status', 'completed')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as total_qty'))
            ->groupBy('transaction_items.product_id')
            ->orderByDesc('total_qty')
            ->limit(10)
            ->pluck('product_id')
            ->toArray();

        $pinService = app(CashierPinService::class);
        $cashiersForPin = ($store->cashier_login_mode ?? 'email') === 'pin'
            ? $pinService->getCashiersForStore($store->id)
                ->map(fn ($member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'position' => $pinService->roleLabel($member->pivot->role ?? null),
                    'has_pin' => $member->hasCashierPin(),
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('POS/Index', [
            'products' => $products,
            // F10: Pesanan Antar mandiri — saklar, ongkir bawaan, daftar kurir.
            'delivery' => DeliveryFeatures::enabled($store) ? [
                'enabled' => true,
                'default_fee' => DeliveryFeatures::defaultFee($store),
                'couriers' => DeliveryFeatures::assignableCourierNames($store),
            ] : ['enabled' => false, 'default_fee' => 0, 'couriers' => []],
            // F8: saran tambahan menu (pemicu → yang ditawarkan); kosong bila modul mati.
            'upsellMap' => \App\Support\UpsellSuggestions::map($store),
            'saleComponents' => $saleComponents,
            'popularProductIds' => $popularProductIds,
            // Toko ikan: produk yang harus habis hari ini / sudah lewat umur jual (kosong untuk toko lain).
            'freshness' => (object) collect(FishFeatures::freshness($store))->map(fn (array $f) => $f['status'])->all(),
            'categories' => ProductCategory::where('store_id', $store->id)
                ->whereHas('products', function ($q) {
                    $q->where('is_active', true)
                        ->where(function ($q2) {
                            $q2->where('inventory_type', InventoryType::SELLABLE)
                                ->orWhereNull('inventory_type')
                                ->orWhere('is_bundle', true);
                        });
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->select('id', 'name', 'sort_order')
                ->get(),
            'authUserId' => $user->id,
            'preOrderHydration' => $preOrderHydration,
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
                'tax_enabled' => $store->tax_enabled ?? false,
                'tax_rate' => $store->tax_rate ?? 11.00,
                'tax_name' => $store->tax_name ?? 'PPN',
                'business_type' => $bt,
                'fnb_enabled' => FnBFeatures::enabled($store),
                'fnb_order_types_enabled' => FnBFeatures::orderTypesEnabled($store),
                'fnb_split_bill_enabled' => FnBFeatures::splitBillEnabled($store),
                'open_bill_enabled' => FnBFeatures::openBillEnabled($store),
                // Layar Pelanggan: tautan + kanal untuk mengirim keranjang ke layar kedua (null = mati).
                'customer_display' => \App\Support\CustomerDisplay::posConfig($store),
                'cup_label_enabled' => (bool) ($store->settings['cup_label_enabled'] ?? false),
                'pharmacy_enabled' => PharmacyFeatures::enabled($store),
                'barbershop_enabled' => BarbershopFeatures::enabled($store),
                'barbers' => BarbershopFeatures::enabled($store)
                    ? User::barbersForStore($store)
                        ->map(fn ($barber) => ['id' => $barber->id, 'name' => $barber->name])
                        ->values()
                        ->all()
                    : [],
                'default_service_charge_percent' => FnBFeatures::defaultServiceChargePercent($store),
                'receipt' => ReceiptSettings::payload($store),
                'pos_show_barcode' => (bool) ($store->settings['pos_show_barcode'] ?? false),
                'wholesale_enabled' => (bool) ($store->settings['wholesale_enabled'] ?? false),
                'product_discount_enabled' => ProductDiscountFeatures::enabled($store),
                // Kasir timbang: hanya toko berjenis usaha ikan.
                'fish_enabled' => FishFeatures::enabled($store),
                'online_sales_enabled' => (bool) ($store->settings['online_sales_enabled'] ?? false),
                'online_price_enabled' => OnlinePrices::enabled($store),
                'online_commission_gofood' => (float) ($store->settings['online_commission_gofood'] ?? 20),
                'online_commission_grabfood' => (float) ($store->settings['online_commission_grabfood'] ?? 20),
                'online_commission_shopeefood' => (float) ($store->settings['online_commission_shopeefood'] ?? 15),
            ],
            'activeDiscounts' => $activeDiscounts,
            'businessTypeLabel' => BusinessTypePresets::TYPES[$bt] ?? BusinessTypePresets::TYPES['general'],
            'cashShiftOpen' => $cashShiftOpen,
            'shiftHeldBy' => $shiftHeldBy,
            // Toko yang belum pernah membuka shift: kasir menawarkan buka shift langsung (modal awal boleh 0)
            // tanpa pindah ke halaman Shift, supaya transaksi pertama tidak terhenti.
            'firstShift' => StorePlanLimits::allowsAdvancedRetailFeatures($store)
                && ! CashShift::query()->where('store_id', $store->id)->exists(),
            'cashier_login_mode' => $store->cashier_login_mode ?? 'email',
            'active_cashier' => session('active_cashier'),
            'cashiers' => $cashiersForPin,
            'accountingPeriodLock' => AccountingPeriodGuard::posLockMessage($store, now()),
        ]);
    }

    /**
     * Riwayat transaksi kasir — render halaman Reports/Sales yang sudah ada.
     */
    public function transactionHistory(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('dashboard')
                ->with('error', 'Tidak ada toko aktif.');
        }

        $startDate = $request->input('date_from', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('date_to', now()->format('Y-m-d'));

        $query = Transaction::where('store_id', $store->id)
            ->whereIn('status', ['completed', 'void'])
            ->whereBetween('created_at', [$startDate.' 00:00:00', $endDate.' 23:59:59']);

        // Cashier hanya melihat transaksi sendiri, admin/owner/superadmin melihat semua
        if ($user->isCashier()) {
            $query->where('user_id', $user->id);
        }

        $transactions = $query->with('customer:id,name,phone')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Reports/Sales', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'transactions' => $transactions,
            'readonly' => true,
            // Kasir perlu PIN persetujuan untuk void (lihat TransactionController::void).
            'voidNeedsPin' => ! $user->canAccessBackOffice() && \App\Support\CashDrawerSettings::voidRequiresApproval($store),
            'hasApprovalPin' => \App\Support\CashDrawerSettings::hasApprovalPin($store),
        ]);
    }

    /**
     * AJAX — ambil data cash shift aktif (JSON) supaya saldo POS bisa di-refresh tanpa reload.
     */
    public function cashShiftCurrent(): JsonResponse
    {
        $user = Auth::user();
        $store = $user->store;

        if (! $store) {
            return response()->json(['cashShiftOpen' => null]);
        }

        $openCashShift = CashShift::query()
            ->where('store_id', $store->id)
            ->where('user_id', $user->id)
            ->whereNull('closed_at')
            ->first();

        if (! $openCashShift) {
            return response()->json(['cashShiftOpen' => null]);
        }

        $salesCash = (float) Transaction::query()
            ->where('cash_shift_id', $openCashShift->id)
            ->where('status', 'completed')
            ->sum('cash_amount');

        $cashIn = (float) CashTransaction::query()
            ->where('cash_shift_id', $openCashShift->id)
            ->where('type', 'in')
            ->sum('amount');

        $cashOut = (float) CashTransaction::query()
            ->where('cash_shift_id', $openCashShift->id)
            ->where('type', 'out')
            ->sum('amount');

        $expectedCash = (float) $openCashShift->opening_cash + $salesCash + $cashIn - $cashOut;

        $expectedNonCash = (float) Transaction::query()
            ->where('cash_shift_id', $openCashShift->id)
            ->where('payment_method', '!=', 'cash')
            ->where('status', 'completed')
            ->sum('total_amount');

        return response()->json([
            'cashShiftOpen' => [
                'id' => $openCashShift->id,
                'shift_number' => $openCashShift->shift_number,
                'opened_at' => $openCashShift->opened_at?->toIso8601String(),
                'opening_cash' => (float) $openCashShift->opening_cash,
                // Uang tunai di laci terlihat oleh semua kasir di layar POS.
                'expected_cash' => $expectedCash,
                'expected_non_cash' => $expectedNonCash,
            ],
        ]);
    }

    public function addItem(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => ['required', 'numeric', 'min:0.0001'],
        ]);

        $product = Product::findOrFail($request->product_id);

        try {
            $qty = ProductQuantity::normalizeLineQuantity($product, $request->quantity);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'error' => $e->getMessage(),
            ], 422);
        }

        // Produk dengan konfigurasi konsumsi komponen (F&B) — stok dikelola di level komponen,
        // validasi dilakukan di processPayment(). Skip validasi stok produk induk.
        $store = auth()->user()->store;
        $hasConsumptionConfig = $store && SaleConsumptionResolver::hasConfig(
            $store,
            $product,
            null,
        );

        if (! $hasConsumptionConfig && $product->track_stock && ! $product->unlimited_stock && ! $product->allow_negative_stock && ProductQuantity::lt((string) $product->stock_quantity, $qty)) {
            return response()->json([
                'error' => 'Stok tidak mencukupi',
            ], 400);
        }

        return response()->json([
            'product' => $product,
            'quantity' => $qty,
            'subtotal' => round((float) $product->price * (float) $qty, 2),
        ]);
    }

    public function removeItem(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
        ]);

        $product = Product::findOrFail($request->product_id);

        return response()->json([
            'success' => true,
            'message' => 'Item berhasil dihapus dari keranjang',
        ]);
    }

    public function processPayment(Request $request, ProcessPayment $action)
    {
        return $action->handle($request);
    }

    /* =========================================================================
     |  Open Bills — pesanan tersimpan (BELUM BAYAR) untuk alur pelayan restoran
     * ========================================================================= */

    /** Daftar open bills: transaksi OPEN milik toko, belum dibayar. */
    public function orderHolds(Request $request): JsonResponse
    {
        $store = auth()->user()?->store;

        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Toko tidak ditemukan'], 404);
        }

        $query = Transaction::query()
            ->where('store_id', $store->id)
            ->where('order_status', 'open')
            ->where('payment_status', 'unpaid')
            ->with(['items:id,transaction_id,product_name,variant_label,quantity,unit_price,total_price'])
            ->latest();

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($sub) use ($search) {
                $sub->where('table_reference', 'like', "%{$search}%")
                    ->orWhere('transaction_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
            });
        }

        $holds = $query
            ->limit(50)
            ->get()
            ->map(fn (Transaction $t) => [
                'id' => $t->id,
                'transaction_number' => $t->transaction_number,
                'table_reference' => $t->table_reference,
                'customer_name' => $t->customer?->name,
                'order_type' => $t->order_type,
                'items_count' => (int) $t->items->sum('quantity'),
                'total_amount' => (float) $t->total_amount,
                'created_at' => $t->created_at?->toIso8601String(),
                'elapsed_minutes' => (int) abs(now()->diffInMinutes($t->created_at)),
            ]);

        return response()->json(['success' => true, 'holds' => $holds]);
    }

    /**
     * Simpan keranjang sebagai open bill (BELUM BAYAR).
     * Tidak ada pengurangan stok / jurnal / loyalitas di fase ini.
     */
    public function storeOrderHold(Request $request): JsonResponse
    {
        $user = auth()->user();
        $store = $user?->store;

        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Toko tidak ditemukan'], 404);
        }

        try {
            $request->validate([
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|exists:products,id',
                'items.*.product_variant_id' => 'nullable|integer|exists:product_variants,id',
                'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
                'items.*.unit_price' => 'nullable|numeric|min:0',
                'items.*.modifiers' => 'nullable|array',
                'items.*.notes' => 'nullable|string|max:150',
                // Kasir timbang (toko ikan): harga tawar per satuan & jual senilai rupiah.
                'items.*.negotiated_unit_price' => 'nullable|numeric|min:0',
                'items.*.target_amount' => 'nullable|numeric|min:0',
                'order_type' => 'nullable|in:dine_in,takeaway,delivery',
                'table_reference' => 'nullable|string|max:64',
                'customer_name' => 'nullable|string|max:255',
                'notes' => 'nullable|string|max:500',
                // Diisi bila keranjang dimuat dari open bill: perbarui bill itu, bukan membuat bill baru.
                'hold_id' => 'nullable|integer',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'Data tidak valid',
                'errors' => $e->errors(),
            ], 422);
        }

        // Open bill: aktif untuk F&B atau toko dengan modul open bill diaktifkan.
        if (! FnBFeatures::openBillEnabled($store)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur open bill belum diaktifkan. Aktifkan modul Open Bill di pengaturan usaha.',
            ], 422);
        }

        $customerType = ($store->settings['wholesale_enabled'] ?? false) && $request->input('customer_type') === 'grosir' ? 'grosir' : 'ecer';

        if ($request->filled('hold_id')) {
            return $this->orderHolds->updateOrderHold($request, $store, (int) $request->input('hold_id'), $customerType);
        }

        DB::beginTransaction();

        try {
            ['lines' => $cartLines, 'subtotal' => $subtotal] = $this->orderHolds->buildOrderHoldLines($store, $request->items, $customerType);

            $orderType = $request->input('order_type');
            if (! is_string($orderType) || ! in_array($orderType, ['dine_in', 'takeaway', 'delivery'], true)) {
                $orderType = null;
            }
            $tableRef = mb_substr((string) $request->input('table_reference', ''), 0, 64);
            if ($tableRef === '') {
                $tableRef = null;
            }

            $customer = null;
            if ($request->customer_name) {
                $customer = Customer::firstOrCreate([
                    'store_id' => $store->id,
                    'name' => $request->customer_name,
                ], [
                    'customer_type' => $customerType,
                ]);
            }

            StorePlanLimits::assertCanCreateTransaction($store);

            $transaction = Transaction::create([
                'store_id' => $store->id,
                'customer_id' => $customer?->id,
                'user_id' => $user->id,
                'status_token' => Str::random(64),
                'status' => 'pending',
                'order_status' => 'open',
                'payment_status' => 'unpaid',
                'payment_method' => 'cash',
                'order_type' => $orderType,
                'table_reference' => $tableRef,
                'subtotal' => $subtotal,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'service_charge_percent' => null,
                'service_charge_amount' => 0,
                'tip_amount' => 0,
                'total_amount' => $subtotal,
                'amount_paid' => 0,
                'change_amount' => 0,
                'payment_details' => [
                    'source' => 'open_bill',
                    'waiter_name' => $request->input('waiter_name') ?: null,
                ],
                'notes' => $request->input('notes'),
                'completed_at' => null,
            ]);

            $this->orderHolds->writeOrderHoldItems($transaction, $cartLines);

            DB::commit();

            \App\Services\ActivityLogger::log(
                store: $store,
                action: 'open_bill.created',
                description: "Open bill {$transaction->transaction_number} dibuat".($tableRef ? " untuk meja {$tableRef}" : ''),
                subject: $transaction,
                metadata: [
                    'transaction_number' => $transaction->transaction_number,
                    'total_amount' => $subtotal,
                    'table_reference' => $tableRef,
                ]
            );

            $transaction->load(['items', 'store']);

            // Open bill (makan dulu bayar nanti) langsung diteruskan ke Papan Dapur.
            if (\App\Support\KitchenOrders::enabled($store)) {
                \App\Support\KitchenOrders::enqueue($store, $transaction, [
                    'order_type' => $transaction->order_type,
                    'table_number' => $transaction->table_reference,
                    'customer_name' => $transaction->customer_name ?? null,
                    'notes' => $transaction->notes,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Pesanan tersimpan sebagai belum bayar',
                'transaction' => $this->saleReceipt->receiptTransactionPayload($transaction, $store),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /** Detail satu open bill (untuk dimuat kembali ke keranjang POS). */
    public function showOrderHold(Request $request, Transaction $transaction): JsonResponse
    {
        $store = auth()->user()?->store;

        if (! $store || (int) $transaction->store_id !== (int) $store->id) {
            return response()->json(['success' => false, 'message' => 'Open bill tidak ditemukan'], 404);
        }

        if ($transaction->order_status !== 'open' || $transaction->payment_status !== 'unpaid') {
            return response()->json(['success' => false, 'message' => 'Pesanan ini sudah diproses sebelumnya'], 422);
        }

        $transaction->load(['items', 'customer']);

        return response()->json([
            'success' => true,
            'hold' => [
                'id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'table_reference' => $transaction->table_reference,
                'customer_name' => $transaction->customer?->name,
                'order_type' => $transaction->order_type,
                'notes' => $transaction->notes,
                'subtotal' => (float) $transaction->subtotal,
                'total_amount' => (float) $transaction->total_amount,
                'created_at' => $transaction->created_at?->toIso8601String(),
                'items' => $transaction->items->map(fn ($i) => [
                    'product_id' => $i->product_id,
                    'product_variant_id' => $i->product_variant_id,
                    'product_name' => $i->product_name,
                    'variant_label' => $i->variant_label,
                    'quantity' => (float) $i->quantity,
                    'unit_price' => (float) $i->unit_price,
                    'total_price' => (float) $i->total_price,
                    'negotiated_unit_price' => $i->negotiated_unit_price !== null ? (float) $i->negotiated_unit_price : null,
                    'target_amount' => $i->target_amount !== null ? (float) $i->target_amount : null,
                    'modifiers' => $i->modifiers ?? [],
                ]),
            ],
        ]);
    }

    /** Bayar open bill (lihat App\Actions\Pos\PayOrderHold). */
    public function payOrderHold(Request $request, Transaction $transaction, PayOrderHold $action): JsonResponse
    {
        return $action->handle($request, $transaction);
    }

    /** Batalkan open bill sebelum pembayaran. Tidak ada jurnal/stok yang berubah. */
    public function cancelOrderHold(Request $request, Transaction $transaction): JsonResponse
    {
        $store = auth()->user()?->store;

        if (! $store || (int) $transaction->store_id !== (int) $store->id) {
            return response()->json(['success' => false, 'message' => 'Open bill tidak ditemukan'], 404);
        }

        if (! in_array($transaction->order_status, ['open'], true)) {
            return response()->json(['success' => false, 'message' => 'Hanya pesanan OPEN yang bisa dibatalkan'], 422);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $reason = trim((string) ($validated['reason'] ?? ''));
        $notesSuffix = "\n[Dibatalkan kasir".($reason !== '' ? ": {$reason}" : '').']';

        $transaction->update([
            'order_status' => 'cancelled',
            'status' => 'cancelled',
            'notes' => ($transaction->notes ?? '').$notesSuffix,
            'user_id' => auth()->id(),
        ]);

        \App\Services\ActivityLogger::log(
            store: $store,
            action: 'open_bill.cancelled',
            description: "Open bill {$transaction->transaction_number} dibatalkan",
            subject: $transaction,
            metadata: [
                'transaction_number' => $transaction->transaction_number,
                'reason' => $reason,
            ]
        );

        \App\Support\KitchenOrders::cancelForTransaction($store, $transaction);

        return response()->json([
            'success' => true,
            'message' => 'Pesanan dibatalkan',
        ]);
    }

    public function receiptJson(Transaction $transaction): JsonResponse
    {
        $user = auth()->user();
        $store = $user?->store;

        abort_unless($store && (int) $transaction->store_id === (int) $store->id, 404);

        return response()->json([
            'success' => true,
            'transaction' => $this->saleReceipt->receiptTransactionPayload($transaction, $store),
        ]);
    }

    /**
     * Halaman struk / invoice (Inertia) untuk transaksi milik toko aktif.
     */
    public function showInvoice(Transaction $transaction): InertiaResponse
    {
        $user = auth()->user();
        $store = $user?->store;

        abort_unless($store && (int) $transaction->store_id === (int) $store->id, 404);

        $transaction->load([
            'items',
            'store:id,name,address,phone,email',
            'user:id,name',
            'customer:id,name,phone,email',
            'barber:id,name',
        ]);

        return Inertia::render('Invoice', [
            'transaction' => $transaction,
            'receipt_watermark' => ReceiptSettings::payload($store)['watermark'],
            'fnb_enabled' => FnBFeatures::enabled($store),
            'pharmacy_enabled' => PharmacyFeatures::enabled($store),
            'barbershop_enabled' => BarbershopFeatures::enabled($store),
        ]);
    }

    /**
     * JSON data untuk invoice — digunakan popup modal di riwayat transaksi.
     */
    public function invoiceJson(Transaction $transaction): JsonResponse
    {
        $user = auth()->user();
        $store = $user?->store;

        abort_unless($store && (int) $transaction->store_id === (int) $store->id, 404);

        $transaction->load([
            'items',
            'store:id,name,address,phone,email',
            'user:id,name',
            'customer:id,name,phone,email',
            'barber:id,name',
            'payments',
        ]);

        return response()->json([
            'transaction' => $transaction,
            'fnb_enabled' => FnBFeatures::enabled($store),
            'pharmacy_enabled' => PharmacyFeatures::enabled($store),
            'barbershop_enabled' => BarbershopFeatures::enabled($store),
        ]);
    }

    /**
     * Unduh struk transaksi sebagai PDF.
     */
    public function exportPdf(Transaction $transaction): Response
    {
        $user = auth()->user();
        $store = $user?->store;

        abort_unless($store && (int) $transaction->store_id === (int) $store->id, 404);

        $transaction->load([
            'items',
            'store',
            'user:id,name',
            'customer:id,name,phone,email',
            'barber:id,name',
        ]);

        $pdf = Pdf::loadView('pdf.invoice', [
            'transaction' => $transaction,
            'store' => $transaction->store ?? $store,
            'receipt' => ReceiptSettings::payload($store),
        ])->setPaper('a4');

        $filename = 'invoice-'.$transaction->transaction_number.'.pdf';

        return $pdf->download($filename);
    }

    /**
     * Unduh PDF struk secara publik (tanpa login), dilindungi token acak (status_token).
     *
     * Digunakan untuk tautan yang dibagikan via WhatsApp agar pelanggan bisa
     * mengunduh PDF tanpa harus masuk ke aplikasi.
     */
    public function exportPublicPdf(string $statusToken): Response
    {
        $transaction = Transaction::with('store')
            ->where('status_token', $statusToken)
            ->first();

        abort_if(! $transaction, 404);

        $store = $transaction->store;

        $transaction->load([
            'items',
            'user:id,name',
            'customer:id,name,phone,email',
            'barber:id,name',
        ]);

        $pdf = Pdf::loadView('pdf.invoice', [
            'transaction' => $transaction,
            'store' => $store,
            'receipt' => ReceiptSettings::payload($store),
        ])->setPaper('a4');

        $filename = 'invoice-'.$transaction->transaction_number.'.pdf';

        return $pdf->download($filename);
    }
}
