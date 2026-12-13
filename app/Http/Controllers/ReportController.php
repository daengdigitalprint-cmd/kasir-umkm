<?php

namespace App\Http\Controllers;

use App\Enums\SalesChannel;
use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Models\CashShift;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BarbershopFeatures;
use App\Support\BatchTracking;
use App\Support\CostVisibility;
use App\Support\PharmacyFeatures;
use App\Support\StoreLocationType;
use App\Support\StorePlanLimits;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    use ResolvesReportScope;

    /**
     * Validasi parameter tanggal laporan: format, start <= end.
     * Mengembalikan array ['start_date' => ..., 'end_date' => ...] dengan default.
     */
    private function validateDateRange(Request $request): array
    {
        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        return [
            'start_date' => $validated['start_date'] ?? Carbon::now()->startOfMonth()->format('Y-m-d'),
            'end_date' => $validated['end_date'] ?? Carbon::now()->format('Y-m-d'),
        ];
    }

    /**
     * Validasi parameter tanggal `as_of`: format valid.
     */
    private function validateAsOf(Request $request): string
    {
        $validated = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $validated['as_of'] ?? Carbon::now()->format('Y-m-d');
    }

    /**
     * Daftar outlet yang bisa diakses user (untuk dropdown filter).
     */
    private function accessibleStoresData(User $user): array
    {
        return $user->stores()
            ->select('stores.id', 'stores.name', 'stores.slug')
            ->get()
            ->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name])
            ->values()
            ->all();
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, request());
        $isMultiOutlet = count($storeIds) > 1;
        $pharmacyEnabled = PharmacyFeatures::enabled($store);

        // Get date range (validasi format & urutan)
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        // Sales summary — multi-outlet
        $totalSales = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->sum('total_amount');

        $totalTransactions = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->count();

        // Penjualan bersih — definisi yang sama dengan Dashboard Owner:
        // subtotal - diskon - retur, tanpa pajak/layanan/tip/ongkir (bukan pendapatan usaha).
        $netSales = $this->netSales($storeIds, Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay());
        $averageOrderValue = $totalTransactions > 0 ? $netSales / $totalTransactions : 0;

        // Top products — dihitung dari baris transaksi, bukan harga master produk.
        // Harga master bisa berubah atau salah input, sedangkan total_price adalah
        // nilai yang benar-benar tercatat di nota.
        $topProducts = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->whereIn('transactions.store_id', $storeIds)
            ->whereBetween('transactions.created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('transactions.status', 'completed')
            ->groupBy('products.id', 'products.name')
            ->selectRaw('
                products.id as id,
                products.name as name,
                COALESCE(SUM(transaction_items.quantity), 0) as total_sold,
                COALESCE(SUM(transaction_items.total_price), 0) as total_revenue,
                COALESCE(SUM(transaction_items.gross_profit_snapshot), 0) as total_profit,
                COALESCE(SUM(CASE WHEN transaction_items.total_cost_snapshot IS NOT NULL THEN 1 ELSE 0 END), 0) as items_with_hpp
            ')
            ->orderByDesc('total_sold')
            ->get()
            ->map(function ($row) {
                $sold = (float) $row->total_sold;
                $revenue = round((float) $row->total_revenue, 2);

                return [
                    'id' => (int) $row->id,
                    'name' => $row->name,
                    'total_sold' => $sold,
                    'total_revenue' => $revenue,
                    'total_profit' => round((float) $row->total_profit, 2),
                    'has_hpp' => (int) $row->items_with_hpp > 0,
                    'avg_price' => $sold > 0 ? round($revenue / $sold, 2) : 0.0,
                ];
            })
            ->values();

        // Recent transactions — multi-outlet
        $recentTransactions = Transaction::whereIn('store_id', $storeIds)
            ->with(['customer', 'store'])
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->latest()
            ->limit(10)
            ->get();

        $rangeStart = Carbon::parse($startDate)->startOfDay();
        $rangeEnd = Carbon::parse($endDate)->endOfDay();
        // diffInDays menghasilkan pecahan bila akhir = 23:59:59; hitung dari awal hari agar
        // pembanding tepat sepanjang rentang terpilih (1–19 Nov → 13–31 Okt, bukan 12–31 Okt).
        $daysSpan = max(1, (int) $rangeStart->copy()->startOfDay()->diffInDays($rangeEnd->copy()->startOfDay()) + 1);

        $prevRangeEnd = $rangeStart->copy()->subDay()->endOfDay();
        $prevRangeStart = $prevRangeEnd->copy()->subDays($daysSpan - 1)->startOfDay();

        $prevTotalSales = (float) Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$prevRangeStart, $prevRangeEnd])
            ->where('status', 'completed')
            ->sum('total_amount');

        $prevTotalTransactions = (int) Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$prevRangeStart, $prevRangeEnd])
            ->where('status', 'completed')
            ->count();

        $salesChangePct = $prevTotalSales > 0
            ? round((($totalSales - $prevTotalSales) / $prevTotalSales) * 100, 1)
            : null;

        $prevNetSales = $this->netSales($storeIds, $prevRangeStart, $prevRangeEnd);
        $netSalesChangePct = $prevNetSales > 0
            ? round((($netSales - $prevNetSales) / $prevNetSales) * 100, 1)
            : null;

        $transactionsChangePct = $prevTotalTransactions > 0
            ? round((($totalTransactions - $prevTotalTransactions) / $prevTotalTransactions) * 100, 1)
            : null;

        $completedTxInRange = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->get(['created_at', 'subtotal', 'total_amount', 'payment_method', 'discount_amount', 'tax_amount', 'sales_channel', 'commission_amount']);

        $totalsByDay = $completedTxInRange->groupBy(fn ($t) => $t->created_at->format('Y-m-d'))
            ->map(fn ($rows) => round((float) $rows->sum(fn ($t) => (float) $t->subtotal - (float) $t->discount_amount), 2));

        $dailyTotalsMap = [];
        $cursor = $rangeStart->copy();
        while ($cursor->lte($rangeEnd)) {
            $key = $cursor->format('Y-m-d');
            $dailyTotalsMap[] = [
                'date' => $key,
                'total' => (float) ($totalsByDay[$key] ?? 0),
            ];
            $cursor->addDay();
        }

        $salesTrend = $dailyTotalsMap;
        if (count($dailyTotalsMap) > 62) {
            $grouped = collect($dailyTotalsMap)->groupBy(fn ($row) => substr($row['date'], 0, 7));
            $salesTrend = $grouped->map(function ($rows, $month) {
                return [
                    'period' => $month,
                    'label' => Carbon::parse($month.'-01')->translatedFormat('M Y'),
                    'total' => round($rows->sum('total'), 2),
                ];
            })->values()->all();
        } else {
            $salesTrend = collect($dailyTotalsMap)->map(fn ($row) => [
                'period' => $row['date'],
                'label' => Carbon::parse($row['date'])->format('d/m'),
                'total' => $row['total'],
            ])->all();
        }

        $paymentBreakdown = $completedTxInRange->groupBy('payment_method')
            ->map(function ($rows, $method) {
                return [
                    'method' => $method ?: 'cash',
                    'transaction_count' => $rows->count(),
                    'total_amount' => round((float) $rows->sum('total_amount'), 2),
                ];
            })->values()->sortByDesc('total_amount')->values()->all();

        $channelBreakdown = $completedTxInRange->groupBy('sales_channel')
            ->map(function ($rows, $channel) {
                $enum = SalesChannel::tryFrom((string) $channel) ?? SalesChannel::WalkIn;
                $gross = (float) $rows->sum('total_amount');
                $commission = (float) $rows->sum('commission_amount');

                return [
                    'channel' => $enum->value,
                    'label' => $enum->label(),
                    'group' => $enum->group(),
                    'is_aggregator' => $enum->isAggregator(),
                    'transaction_count' => $rows->count(),
                    'gross_revenue' => round($gross, 2),
                    'commission_amount' => round($commission, 2),
                    'net_revenue' => round($gross - $commission, 2),
                ];
            })->values()->sortByDesc('gross_revenue')->values()->all();

        $channelOfflineTotal = collect($channelBreakdown)->where('group', 'offline')->sum('gross_revenue');
        $channelOnlineTotal = collect($channelBreakdown)->where('group', 'online')->sum('gross_revenue');
        $channelTotalCommission = collect($channelBreakdown)->sum('commission_amount');

        $categoryExpr = "CASE WHEN products.category IS NULL OR TRIM(products.category) = '' THEN 'Tanpa kategori' ELSE products.category END";

        $categoryRevenue = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->whereIn('transactions.store_id', $storeIds)
            ->whereBetween('transactions.created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('transactions.status', 'completed')
            ->selectRaw("{$categoryExpr} as category, SUM(transaction_items.total_price) as revenue")
            ->groupByRaw($categoryExpr)
            ->orderByDesc('revenue')
            ->limit(12)
            ->get()
            ->map(fn ($row) => [
                'category' => $row->category,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->all();

        $itemsSold = (float) DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->whereIn('transactions.store_id', $storeIds)
            ->whereBetween('transactions.created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('transactions.status', 'completed')
            ->sum('transaction_items.quantity');

        $totalDiscount = round((float) $completedTxInRange->sum('discount_amount'), 2);
        $totalTax = round((float) $completedTxInRange->sum('tax_amount'), 2);

        $totalFreeQuantity = round((float) DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->whereIn('transactions.store_id', $storeIds)
            ->whereBetween('transactions.created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('transactions.status', 'completed')
            ->sum('transaction_items.free_quantity'), 4);

        $discountByType = DB::table('transactions')
            ->leftJoin('discounts', 'transactions.discount_id', '=', 'discounts.id')
            ->whereIn('transactions.store_id', $storeIds)
            ->whereBetween('transactions.created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('transactions.status', 'completed')
            ->where('transactions.discount_amount', '>', 0)
            ->selectRaw("COALESCE(discounts.type, 'manual') as type, SUM(transactions.discount_amount) as total")
            ->groupByRaw("COALESCE(discounts.type, 'manual')")
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'type' => $row->type,
                'total' => round((float) $row->total, 2),
            ])
            ->all();

        $topProductsForChart = $topProducts->take(8)->map(fn ($p) => [
            'name' => $p['name'],
            'total_sold' => $p['total_sold'],
            'revenue' => $p['total_revenue'],
        ])->values()->all();

        // Customer statistics
        $totalCustomers = \App\Models\Customer::whereIn('store_id', $storeIds)->count();
        $newCustomers = \App\Models\Customer::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->count();

        $prevNewCustomers = \App\Models\Customer::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$prevRangeStart, $prevRangeEnd])
            ->count();

        $newCustomersChangePct = $prevNewCustomers > 0
            ? round((($newCustomers - $prevNewCustomers) / $prevNewCustomers) * 100, 1)
            : null;

        // Laba kotor periode ini dari snapshot HPP per baris item.
        $hppSummary = \App\Models\TransactionItem::query()
            ->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate) {
                $q->whereIn('store_id', $storeIds)
                    ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                    ->where('status', 'completed');
            })
            ->selectRaw('
                COALESCE(SUM(total_price), 0) as total_revenue,
                COALESCE(SUM(total_cost_snapshot), 0) as total_cost,
                COALESCE(SUM(gross_profit_snapshot), 0) as total_gross_profit,
                COALESCE(SUM(CASE WHEN total_cost_snapshot IS NOT NULL THEN 1 ELSE 0 END), 0) as items_with_hpp,
                COUNT(*) as items_total
            ')
            ->first();

        $hppRevenue = (float) $hppSummary->total_revenue;
        $hppGrossProfit = (float) $hppSummary->total_gross_profit;
        $grossMarginPct = $hppRevenue > 0 ? round(($hppGrossProfit / $hppRevenue) * 100, 1) : null;

        return Inertia::render('Reports/Index', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'pharmacyEnabled' => $pharmacyEnabled,
            'accessibleStores' => $this->accessibleStoresData($user),
            'selectedStoreId' => count($storeIds) === 1 ? $storeIds[0] : null,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'comparison' => [
                'prev_start' => $prevRangeStart->format('Y-m-d'),
                'prev_end' => $prevRangeEnd->format('Y-m-d'),
                'prev_total_sales' => $prevTotalSales,
                'prev_net_sales' => $prevNetSales,
                'net_sales_change_pct' => $netSalesChangePct,
                'prev_total_transactions' => $prevTotalTransactions,
                'sales_change_pct' => $salesChangePct,
                'transactions_change_pct' => $transactionsChangePct,
            ],
            'summary' => [
                // Uang yang diterima kasir (termasuk pajak/layanan/tip/ongkir).
                'total_sales' => $totalSales,
                'net_sales' => round($netSales, 2),
                'collected_not_revenue' => round(max(0, (float) $totalSales - $this->grossBeforeReturns($storeIds, $startDate, $endDate)), 2),
                'total_transactions' => $totalTransactions,
                'average_order_value' => $averageOrderValue,
                'total_customers' => $totalCustomers,
                'new_customers' => $newCustomers,
                'items_sold' => $itemsSold,
                'total_discount' => $totalDiscount,
                'total_tax' => $totalTax,
                'total_free_quantity' => $totalFreeQuantity,
                'discount_by_type' => $discountByType,
            ],
            'new_customers_change_pct' => $newCustomersChangePct,
            'hppSummary' => [
                'total_revenue' => round($hppRevenue, 2),
                'total_cost' => round((float) $hppSummary->total_cost, 2),
                'total_gross_profit' => round($hppGrossProfit, 2),
                'gross_margin_pct' => $grossMarginPct,
                'items_with_hpp' => (int) $hppSummary->items_with_hpp,
                'items_total' => (int) $hppSummary->items_total,
            ],
            'topProducts' => $topProducts,
            'topProductsChart' => $topProductsForChart,
            'recentTransactions' => $recentTransactions,
            'salesTrend' => $salesTrend,
            'paymentBreakdown' => $paymentBreakdown,
            'channelBreakdown' => $channelBreakdown,
            'channelOfflineTotal' => round($channelOfflineTotal, 2),
            'channelOnlineTotal' => round($channelOnlineTotal, 2),
            'channelTotalCommission' => round($channelTotalCommission, 2),
            'categoryRevenue' => $categoryRevenue,
        ]);
    }

    /**
     * Penjualan bersih: subtotal - diskon - retur penjualan (nilai sebelum pajak).
     *
     * @param  array<int>  $storeIds
     */
    private function netSales(array $storeIds, Carbon $start, Carbon $end): float
    {
        $sales = (float) Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$start, $end])
            ->where('status', 'completed')
            ->sum(DB::raw('subtotal - discount_amount'));

        $returns = (float) DB::table('sales_returns')
            ->whereIn('store_id', $storeIds)
            ->whereBetween('returned_at', [$start, $end])
            ->sum(DB::raw('subtotal - discount_amount'));

        return $sales - $returns;
    }

    /** Subtotal - diskon tanpa memperhitungkan retur (untuk selisih uang diterima vs penjualan). */
    private function grossBeforeReturns(array $storeIds, string $startDate, string $endDate): float
    {
        return (float) Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->sum(DB::raw('subtotal - discount_amount'));
    }

    /**
     * Display sales report.
     */
    public function sales(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        $saleClass = $request->get('sale_class');
        $barbershopEnabled = BarbershopFeatures::enabled($store);
        $barberUserId = $barbershopEnabled ? ($request->integer('barber_user_id') ?: null) : null;

        // Validasi barber milik toko aktif (abaikan bila tidak valid).
        if ($barberUserId && $barbershopEnabled) {
            $isValidBarber = User::barbersForStore($store)->pluck('id')->contains($barberUserId);
            if (! $isValidBarber) {
                $barberUserId = null;
            }
        }

        $transactions = Transaction::whereIn('store_id', $storeIds)
            ->with(['customer', 'store', 'items.product', 'items.allocations', 'barber:id,name'])
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->when($saleClass === 'prescription', fn ($q) => $q->whereJsonContains('payment_details->has_prescription_lines', true))
            ->when($saleClass === 'non_prescription', fn ($q) => $q->where(function ($q) {
                $q->whereNull('payment_details')->orWhereJsonDoesntContain('payment_details->has_prescription_lines', true);
            }))
            ->when($barberUserId, fn ($q) => $q->where('barber_user_id', $barberUserId))
            ->latest()
            ->paginate(20);

        // Summary HPP dari snapshot per item
        $hppSummary = \App\Models\TransactionItem::query()
            ->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate, $barberUserId) {
                $q->whereIn('store_id', $storeIds)
                    ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                    ->where('status', 'completed')
                    ->when($barberUserId, fn ($qq) => $qq->where('barber_user_id', $barberUserId));
            })
            ->selectRaw('
                COALESCE(SUM(total_price), 0) as total_revenue,
                COALESCE(SUM(total_cost_snapshot), 0) as total_cost,
                COALESCE(SUM(gross_profit_snapshot), 0) as total_gross_profit,
                COALESCE(SUM(CASE WHEN total_cost_snapshot IS NOT NULL THEN 1 ELSE 0 END), 0) as items_with_hpp
            ')
            ->first();

        $customers = \App\Models\Customer::whereIn('store_id', $storeIds)
            ->active()
            ->orderBy('name')
            ->get(['id', 'name']);

        // Breakdown per teknisi (barbershop saja).
        $barberBreakdown = [];
        $barbers = [];
        if ($barbershopEnabled) {
            $barbers = User::barbersForStore($store)->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all();

            $barberRows = Transaction::whereIn('store_id', $storeIds)
                ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                ->where('status', 'completed')
                ->whereNotNull('barber_user_id')
                ->selectRaw('barber_user_id, COUNT(*) as tx_count, COALESCE(SUM(total_amount), 0) as gross, COALESCE(SUM(barber_commission_amount), 0) as commission')
                ->groupBy('barber_user_id')
                ->with('barber:id,name')
                ->get();

            $barberBreakdown = $barberRows->map(function ($row) {
                $gross = (float) $row->gross;

                return [
                    'barber_id' => (int) $row->barber_user_id,
                    'barber_name' => $row->barber?->name ?? 'Teknisi (nonaktif)',
                    'transaction_count' => (int) $row->tx_count,
                    'gross_revenue' => round($gross, 2),
                    'commission_amount' => round((float) $row->commission, 2),
                    'average_per_visit' => (int) $row->tx_count > 0 ? round($gross / (int) $row->tx_count, 2) : 0,
                ];
            })->sortByDesc('gross_revenue')->values()->all();
        }

        // Breakdown per sales channel (online vs offline + komisi aggregator).
        $salesChannelRows = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->selectRaw('sales_channel, COUNT(*) as tx_count, SUM(total_amount) as gross, SUM(commission_amount) as commission')
            ->groupBy('sales_channel')
            ->get();

        $channelBreakdown = $salesChannelRows->map(function ($row) {
            $rawChannel = $row->sales_channel instanceof SalesChannel
                ? $row->sales_channel->value
                : (string) $row->sales_channel;
            $enum = SalesChannel::tryFrom($rawChannel) ?? SalesChannel::WalkIn;
            $gross = (float) $row->gross;
            $commission = (float) $row->commission;

            return [
                'channel' => $enum->value,
                'label' => $enum->label(),
                'group' => $enum->group(),
                'is_aggregator' => $enum->isAggregator(),
                'transaction_count' => (int) $row->tx_count,
                'gross_revenue' => round($gross, 2),
                'commission_amount' => round($commission, 2),
                'net_revenue' => round($gross - $commission, 2),
            ];
        })->sortByDesc('gross_revenue')->values()->all();

        return Inertia::render('Reports/Sales', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'accessibleStores' => $this->accessibleStoresData($user),
            'selectedStoreId' => count($storeIds) === 1 ? $storeIds[0] : null,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'saleClass' => $saleClass,
            'transactions' => $transactions,
            'customers' => $customers,
            'hppSummary' => [
                'total_revenue' => $hppSummary->total_revenue,
                'total_cost' => $hppSummary->total_cost,
                'total_gross_profit' => $hppSummary->total_gross_profit,
                'items_with_hpp' => $hppSummary->items_with_hpp,
            ],
            'channelBreakdown' => $channelBreakdown,
            'barbershopEnabled' => $barbershopEnabled,
            'barbers' => $barbers,
            'barberUserId' => $barberUserId,
            'barberBreakdown' => $barberBreakdown,
            // Toko ikan: pendapatan jasa olah (bersihkan/potong/fillet) dipisah dari harga ikan.
            'fishEnabled' => \App\Support\FishFeatures::enabled($store),
            'processingBreakdown' => \App\Support\FishFeatures::enabled($store)
                ? \App\Support\FishFeatures::processingRevenue($storeIds, $startDate, $endDate)
                : [],
        ]);
    }

    /**
     * Laporan komisi teknisi — khusus toko barbershop.
     * Komisi terpisah dari komisi aggregator (kolom barber_commission_*).
     */
    public function barberCommissions(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        if (! BarbershopFeatures::enabled($store)) {
            abort(404);
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        $commissionRows = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->whereNotNull('barber_user_id')
            ->selectRaw('
                barber_user_id,
                COUNT(*) as tx_count,
                COALESCE(SUM(total_amount), 0) as gross,
                COALESCE(SUM(barber_commission_amount), 0) as commission
            ')
            ->groupBy('barber_user_id')
            ->with('barber')
            ->get();

        $rows = $commissionRows->map(fn ($row) => [
            'barber_id' => $row->barber_user_id,
            'barber_name' => $row->barber?->name ?? 'Teknisi (nonaktif)',
            'transaction_count' => (int) $row->tx_count,
            'gross_revenue' => round((float) $row->gross, 2),
            'commission_amount' => round((float) $row->commission, 2),
        ])->sortByDesc('commission_amount')->values();

        $transactions = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->whereNotNull('barber_user_id')
            ->with('barber')
            ->latest()
            ->paginate(15);

        return Inertia::render('Reports/Commissions', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'accessibleStores' => $this->accessibleStoresData($user),
            'selectedStoreId' => count($storeIds) === 1 ? $storeIds[0] : null,
            'isOwner' => $user->isOwner(),
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_commission' => round($rows->sum('commission_amount'), 2),
                'transaction_count' => (int) $rows->sum('transaction_count'),
                'gross_revenue' => round($rows->sum('gross_revenue'), 2),
                'barber_count' => $rows->count(),
            ],
            'rows' => $rows->all(),
            'transactions' => $transactions,
        ]);
    }

    /**
     * Display purchases report.
     */
    public function purchases(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        $rangeStart = Carbon::parse($startDate)->startOfDay();
        $rangeEnd = Carbon::parse($endDate)->endOfDay();

        $purchases = \App\Models\Purchase::query()
            ->whereIn('store_id', $storeIds)
            ->with(['supplier:id,name', 'user:id,name', 'store:id,name'])
            ->withCount('lines')
            ->whereBetween('purchased_at', [$rangeStart, $rangeEnd])
            ->orderByDesc('purchased_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $purchases->through(fn (\App\Models\Purchase $p) => [
            'id' => $p->id,
            'purchase_number' => $p->purchase_number,
            'purchased_at' => $p->purchased_at?->toIso8601String(),
            'supplier_name' => $p->supplier?->name,
            'user_name' => $p->user?->name,
            'store_name' => $p->store?->name,
            'lines_count' => $p->lines_count,
            'dpp_amount' => (float) $p->dpp_amount,
            'charges_amount' => (float) $p->charges_amount,
            'ppn_amount' => (float) $p->ppn_amount,
            'total_amount' => (float) $p->total_amount,
            'supplier_tax_invoice_no' => $p->supplier_tax_invoice_no,
        ]);

        $summaryRow = \App\Models\Purchase::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('purchased_at', [$rangeStart, $rangeEnd])
            ->selectRaw('
                COUNT(*) as total_purchases,
                COALESCE(SUM(dpp_amount), 0) as total_dpp,
                COALESCE(SUM(charges_amount), 0) as total_charges,
                COALESCE(SUM(ppn_amount), 0) as total_ppn,
                COALESCE(SUM(total_amount), 0) as total_amount
            ')
            ->first();

        $totalPurchases = (int) $summaryRow->total_purchases;
        $totalAmount = (float) $summaryRow->total_amount;

        // Pembelian per supplier
        $bySupplier = DB::table('purchases')
            ->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
            ->whereIn('purchases.store_id', $storeIds)
            ->whereBetween('purchases.purchased_at', [$rangeStart, $rangeEnd])
            ->selectRaw("COALESCE(suppliers.name, 'Tanpa supplier') as supplier, COUNT(*) as purchase_count, SUM(purchases.total_amount) as total_amount")
            ->groupByRaw("COALESCE(suppliers.name, 'Tanpa supplier')")
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'supplier' => $row->supplier,
                'purchase_count' => (int) $row->purchase_count,
                'total_amount' => round((float) $row->total_amount, 2),
            ])
            ->all();

        // Produk paling banyak dibeli (berdasarkan nilai subtotal)
        $topItems = DB::table('purchase_lines')
            ->join('purchases', 'purchase_lines.purchase_id', '=', 'purchases.id')
            ->whereIn('purchases.store_id', $storeIds)
            ->whereBetween('purchases.purchased_at', [$rangeStart, $rangeEnd])
            ->selectRaw('
                purchase_lines.product_name_snapshot as name,
                SUM(purchase_lines.quantity) as total_qty,
                SUM(purchase_lines.subtotal) as total_value
            ')
            ->groupBy('purchase_lines.product_name_snapshot')
            ->orderByDesc('total_value')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->name ?: 'Tanpa nama',
                'total_qty' => (float) $row->total_qty,
                'total_value' => round((float) $row->total_value, 2),
            ])
            ->all();

        // Tren pembelian harian / bulanan
        $daily = DB::table('purchases')
            ->whereIn('store_id', $storeIds)
            ->whereBetween('purchased_at', [$rangeStart, $rangeEnd])
            ->selectRaw('DATE(purchased_at) as date, SUM(total_amount) as total')
            ->groupByRaw('DATE(purchased_at)')
            ->pluck('total', 'date');

        $dailyTotals = [];
        $cursor = $rangeStart->copy();
        while ($cursor->lte($rangeEnd)) {
            $key = $cursor->format('Y-m-d');
            $dailyTotals[] = [
                'date' => $key,
                'total' => round((float) ($daily[$key] ?? 0), 2),
            ];
            $cursor->addDay();
        }

        if (count($dailyTotals) > 62) {
            $purchaseTrend = collect($dailyTotals)
                ->groupBy(fn ($row) => substr($row['date'], 0, 7))
                ->map(fn ($rows, $month) => [
                    'period' => $month,
                    'label' => Carbon::parse($month.'-01')->translatedFormat('M Y'),
                    'total' => round($rows->sum('total'), 2),
                ])
                ->values()
                ->all();
        } else {
            $purchaseTrend = collect($dailyTotals)
                ->map(fn ($row) => [
                    'period' => $row['date'],
                    'label' => Carbon::parse($row['date'])->format('d/m'),
                    'total' => $row['total'],
                ])
                ->all();
        }

        return Inertia::render('Reports/Purchases', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'accessibleStores' => $this->accessibleStoresData($user),
            'selectedStoreId' => count($storeIds) === 1 ? $storeIds[0] : null,
            'isOwner' => $user->isOwner(),
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'purchases' => $purchases,
            'summary' => [
                'total_purchases' => $totalPurchases,
                'total_dpp' => round((float) $summaryRow->total_dpp, 2),
                'total_charges' => round((float) $summaryRow->total_charges, 2),
                'total_ppn' => round((float) $summaryRow->total_ppn, 2),
                'total_amount' => round($totalAmount, 2),
                'average_purchase' => $totalPurchases > 0 ? round($totalAmount / $totalPurchases, 2) : 0,
            ],
            'bySupplier' => $bySupplier,
            'topItems' => $topItems,
            'purchaseTrend' => $purchaseTrend,
        ]);
    }

    /**
     * Display inventory report.
     */
    public function inventory(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $batchTracking = BatchTracking::enabled($store);
        $warnDays = BatchTracking::expiryWarnDays($store);
        $batchStatus = $request->get('batch_status');
        $batchCode = $request->get('batch_code');

        $products = $store->products()
            ->withSum(['transactionItems as total_sold' => function ($query) {
                $query->whereHas('transaction', function ($q) {
                    $q->where('status', 'completed');
                });
            }], 'quantity')
            ->orderBy('name')
            ->paginate(20);

        $batches = null;
        if ($batchTracking) {
            $batches = ProductBatch::query()
                ->where('store_id', $store->id)
                ->when(! $batchStatus, fn ($q) => $q->where('quantity_remaining', '>', 0))
                ->when($batchStatus, fn ($q) => $q->where('status', $batchStatus))
                ->when($batchCode, fn ($q) => $q->where('batch_code', 'like', "%{$batchCode}%"))
                ->with('product:id,name,unit')
                ->orderByRaw('expiry_date IS NULL')
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->paginate(25, ['*'], 'batch_page');

            $batches->through(function (ProductBatch $b) use ($warnDays) {
                $status = 'no_expiry';
                if ($b->expiry_date !== null) {
                    $today = now()->startOfDay();
                    $ed = $b->expiry_date->copy()->startOfDay();
                    if ($ed->lt($today)) {
                        $status = 'expired';
                    } elseif ($ed->lte($today->copy()->addDays($warnDays))) {
                        $status = 'warning';
                    } else {
                        $status = 'ok';
                    }
                }

                return [
                    'id' => $b->id,
                    'product_id' => $b->product_id,
                    'product_name' => $b->product?->name ?? '—',
                    'unit' => $b->product?->unit ?? '',
                    'batch_code' => $b->batch_code,
                    'quantity_remaining' => $b->quantity_remaining,
                    'expiry_date' => $b->expiry_date?->format('Y-m-d'),
                    'expiry_status' => $status,
                ];
            });
        }

        // Ringkasan statistik stok
        $stockStats = $store->products()
            ->selectRaw('
                COUNT(*) as total_products,
                SUM(CASE WHEN stock_quantity > 0 THEN 1 ELSE 0 END) as in_stock,
                SUM(CASE WHEN stock_quantity <= 0 OR stock_quantity IS NULL THEN 1 ELSE 0 END) as out_of_stock,
                SUM(CASE WHEN track_stock = 1 AND stock_quantity > 0 AND stock_quantity <= min_stock_level THEN 1 ELSE 0 END) as low_stock,
                SUM(CASE WHEN track_stock = 0 THEN 1 ELSE 0 END) as untracked,
                COALESCE(SUM(CASE WHEN track_stock = 1 THEN stock_quantity ELSE 0 END), 0) as total_stock_qty,
                COALESCE(SUM(CASE WHEN track_stock = 1 THEN stock_quantity * average_cost ELSE 0 END), 0) as total_stock_value
            ')
            ->first();

        // Batch expired / warning count
        $batchExpiryStats = null;
        if ($batchTracking) {
            $today = now()->startOfDay();
            $batchExpiryStats = ProductBatch::query()
                ->where('store_id', $store->id)
                ->where('quantity_remaining', '>', 0)
                ->selectRaw('
                    COUNT(*) as total_batches,
                    SUM(CASE WHEN expiry_date IS NOT NULL AND expiry_date < ? THEN 1 ELSE 0 END) as expired,
                    SUM(CASE WHEN expiry_date IS NOT NULL AND expiry_date >= ? AND expiry_date <= DATE_ADD(?, INTERVAL ? DAY) THEN 1 ELSE 0 END) as expiring_soon,
                    SUM(CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END) as no_expiry
                ', [$today, $today, $today, $warnDays])
                ->first();
        }

        return Inertia::render('Reports/Inventory', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'products' => $products,
            'batch_tracking_enabled' => $batchTracking,
            'batch_expiry_warn_days' => $warnDays,
            'batches' => $batches,
            'stockStats' => $stockStats,
            'batchExpiryStats' => $batchExpiryStats,
        ]);
    }

    /**
     * Overview stok — read-only. Kasir lihat stok toko aktif; admin & gudang
     * bisa memilih outlet lain (query `store_id`) untuk melihat stok tiap outlet.
     */
    public function stockOverview(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('dashboard')
                ->with('error', 'Tidak ada toko aktif.');
        }

        // Toko/lokasi yang boleh dilihat stoknya (multi-outlet: admin & gudang).
        $accessibleStores = $user->isSuperAdmin()
            ? Store::query()->orderBy('name')->get(['id', 'name', 'location_type'])
            : $user->stores()->orderBy('stores.name')->get(['stores.id', 'stores.name', 'stores.location_type']);

        // Pastikan toko aktif selalu ada di daftar.
        if (! $accessibleStores->contains('id', $store->id)) {
            $accessibleStores->push($store);
        }

        $selectedStoreId = (int) $request->get('store_id', $store->id);
        $selectedStore = $accessibleStores->firstWhere('id', $selectedStoreId) ?? $store;

        $search = $request->get('search', '');
        $categoryId = $request->get('category_id');
        // Filter status stok: low (menipis), out (habis), restock (keduanya —
        // dipakai tautan peringatan "Stok kritis"). `low_stock=1` = tautan lama.
        $stockFilter = $request->get('stock');
        if (! in_array($stockFilter, ['low', 'out', 'restock'], true)) {
            $stockFilter = $request->boolean('low_stock') ? 'low' : null;
        }

        $products = $selectedStore->products()
            ->where('track_stock', true)
            ->when($search, function ($q, $search) {
                $q->where(function ($q2) use ($search) {
                    $q2->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                });
            })
            ->when($categoryId, function ($q, $categoryId) {
                $q->where('product_category_id', $categoryId);
            })
            ->when($stockFilter === 'low', function ($q) {
                $q->whereColumn('stock_quantity', '<=', 'min_stock_level')
                    ->where('stock_quantity', '>', 0);
            })
            ->when($stockFilter === 'out', function ($q) {
                $q->where(fn ($q2) => $q2->where('stock_quantity', '<=', 0)->orWhereNull('stock_quantity'));
            })
            ->when($stockFilter === 'restock', function ($q) {
                $q->where(fn ($q2) => $q2->whereColumn('stock_quantity', '<=', 'min_stock_level')
                    ->orWhere('stock_quantity', '<=', 0)
                    ->orWhereNull('stock_quantity'));
            })
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $stats = $selectedStore->products()
            ->where('track_stock', true)
            ->selectRaw('
                COUNT(*) as total,
                SUM(CASE WHEN stock_quantity > 0 AND stock_quantity > COALESCE(min_stock_level, 0) THEN 1 ELSE 0 END) as in_stock,
                SUM(CASE WHEN stock_quantity <= 0 OR stock_quantity IS NULL THEN 1 ELSE 0 END) as out_of_stock,
                SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= min_stock_level THEN 1 ELSE 0 END) as low_stock,
                COALESCE(SUM(stock_quantity), 0) as total_qty,
                COALESCE(SUM(stock_quantity * COALESCE(average_cost, 0)), 0) as total_value
            ')
            // toBase(): ambil sebagai baris query, bukan model Product — aksesor
            // Product::getTotalValueAttribute() menimpa alias total_value (selalu 0).
            ->toBase()
            ->first();

        // Tampilkan filter berdasarkan inventory_type yang ada di toko
        $inventoryTypes = $selectedStore->products()
            ->where('track_stock', true)
            ->where('inventory_type', '!=', 'sellable')
            ->selectRaw('inventory_type, count(*) as cnt')
            ->groupBy('inventory_type')
            ->get();

        $categories = ProductCategory::query()
            ->where('store_id', $selectedStore->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return CostVisibility::render('StockOverview/Index', [
            'store' => [
                'id' => $selectedStore->id,
                'name' => $selectedStore->name,
            ],
            'products' => $products,
            'stats' => $stats,
            'categories' => $categories,
            'search' => $search,
            'categoryId' => $categoryId ? (int) $categoryId : null,
            'stockFilter' => $stockFilter,
            'stores' => $accessibleStores->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'location_type' => StoreLocationType::of($s),
                'location_label' => StoreLocationType::label($s),
            ])->values(),
            'selectedStoreId' => $selectedStore->id,
        ]);
    }

    /**
     * Laporan produksi: total batch, total output, total cost, rata-rata HPP per output.
     */
    public function production(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        $batches = \App\Models\ProductionBatch::query()
            ->with('product', 'recipe')
            ->where('store_id', $store->id)
            ->whereBetween('produced_at', [$startDate, $endDate.' 23:59:59'])
            ->orderByDesc('produced_at')
            ->paginate(20);

        // Summary
        $summary = \App\Models\ProductionBatch::query()
            ->where('store_id', $store->id)
            ->whereBetween('produced_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->selectRaw('
                COUNT(*) as total_batches,
                COALESCE(SUM(output_quantity_initial), 0) as total_output,
                COALESCE(SUM(total_cost), 0) as total_cost,
                COALESCE(SUM(total_cost) / NULLIF(SUM(output_quantity_initial), 0), 0) as avg_cost_per_unit
            ')
            ->first();

        return Inertia::render('Reports/Production', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'batches' => $batches,
            'summary' => [
                'total_batches' => $summary->total_batches,
                'total_output' => $summary->total_output,
                'total_cost' => $summary->total_cost,
                'avg_cost_per_unit' => $summary->avg_cost_per_unit,
            ],
        ]);
    }

    /**
     * Shift tutup per toko + filter tanggal (closed_at) & opsional kasir.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Builder, 1: string, 2: string}
     */
    protected function cashShiftsFilteredBase(Request $request, Store $store): array
    {
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];
        $rangeStart = Carbon::parse($startDate)->startOfDay();
        $rangeEnd = Carbon::parse($endDate)->endOfDay();

        $base = CashShift::query()
            ->where('store_id', $store->id)
            ->whereNotNull('closed_at')
            ->whereBetween('closed_at', [$rangeStart, $rangeEnd]);

        if ($request->filled('user_id')) {
            $base->where('user_id', (int) $request->input('user_id'));
        }

        return [$base, $startDate, $endDate];
    }

    /**
     * Laporan shift kasir (semua kasir) untuk admin/manajer — Fase F4.
     */
    public function cashShifts(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        if (! StorePlanLimits::allowsAdvancedRetailFeatures($store)) {
            return redirect()->route('reports.index')
                ->with('warning', 'Paket Starter tidak mencakup laporan shift kasir.');
        }

        [$base, $startDate, $endDate] = $this->cashShiftsFilteredBase($request, $store);

        $summaryShiftIds = (clone $base)->pluck('id');

        $totalCashSales = $summaryShiftIds->isEmpty()
            ? 0.0
            : (float) Transaction::query()
                ->whereIn('cash_shift_id', $summaryShiftIds)
                ->where('status', 'completed')
                ->sum('cash_amount');

        $shiftsClosed = (clone $base)->count();
        $shiftsWithDiff = (clone $base)
            ->whereNotNull('difference_amount')
            ->where('difference_amount', '!=', 0)
            ->count();
        $totalDifference = $summaryShiftIds->isEmpty()
            ? 0.0
            : (float) (clone $base)->sum('difference_amount');

        $openShiftsCount = CashShift::query()
            ->where('store_id', $store->id)
            ->whereNull('closed_at')
            ->count();

        $cashierIds = CashShift::query()
            ->where('store_id', $store->id)
            ->distinct()
            ->pluck('user_id');

        $cashiers = $cashierIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $cashierIds)->orderBy('name')->get(['id', 'name']);

        $paginator = (clone $base)
            ->with(['user:id,name', 'employee:id,name'])
            ->withCount(['transactions' => fn ($q) => $q->where('status', 'completed')])
            ->orderByDesc('closed_at')
            ->paginate(25)
            ->withQueryString();

        $paginator->getCollection()->transform(function (CashShift $shift) {
            $cashSales = (float) Transaction::query()
                ->where('cash_shift_id', $shift->id)
                ->where('status', 'completed')
                ->sum('cash_amount');

            // Nama kasir: prioritaskan employee (PIN mode), fallback ke user
            $cashierName = $shift->cashierDisplayName();

            return [
                'id' => $shift->id,
                'shift_number' => $shift->shift_number,
                'cashier_name' => $cashierName,
                'opened_at' => $shift->opened_at?->toIso8601ZuluString(),
                'closed_at' => $shift->closed_at?->toIso8601ZuluString(),
                'opening_cash' => (float) $shift->opening_cash,
                'expected_cash' => $shift->expected_cash !== null ? (float) $shift->expected_cash : null,
                'closing_cash_counted' => $shift->closing_cash_counted !== null ? (float) $shift->closing_cash_counted : null,
                'difference_amount' => $shift->difference_amount !== null ? (float) $shift->difference_amount : null,
                'closing_notes' => $shift->closing_notes,
                'transactions_count' => $shift->transactions_count,
                'cash_sales_total' => round($cashSales, 2),
            ];
        });

        return Inertia::render('Reports/CashShifts', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'filters' => [
                'user_id' => $request->input('user_id'),
            ],
            'cashiers' => $cashiers,
            'summary' => [
                'shifts_closed' => $shiftsClosed,
                'shifts_with_difference' => $shiftsWithDiff,
                'total_cash_sales_in_shifts' => round($totalCashSales, 2),
                'total_difference_sum' => round($totalDifference, 2),
                'open_shifts_now' => $openShiftsCount,
            ],
            'shifts' => $paginator,
        ]);
    }

    /**
     * Ekspor laporan shift kasir ke Excel (memakai filter yang sama dengan halaman).
     */
    public function exportCashShiftsExcel(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        if (! StorePlanLimits::allowsAdvancedRetailFeatures($store)) {
            return redirect()->route('reports.index')
                ->with('warning', 'Paket Starter tidak mencakup laporan shift kasir.');
        }

        [$base, $startDate, $endDate] = $this->cashShiftsFilteredBase($request, $store);

        $summaryShiftIds = (clone $base)->pluck('id');

        $totalCashSales = $summaryShiftIds->isEmpty()
            ? 0.0
            : (float) Transaction::query()
                ->whereIn('cash_shift_id', $summaryShiftIds)
                ->where('status', 'completed')
                ->sum('cash_amount');

        $shiftsClosed = (clone $base)->count();
        $shiftsWithDiff = (clone $base)
            ->whereNotNull('difference_amount')
            ->where('difference_amount', '!=', 0)
            ->count();
        $totalDifference = $summaryShiftIds->isEmpty()
            ? 0.0
            : (float) (clone $base)->sum('difference_amount');

        $openShiftsCount = CashShift::query()
            ->where('store_id', $store->id)
            ->whereNull('closed_at')
            ->count();

        $shifts = (clone $base)
            ->with(['user:id,name', 'employee:id,name'])
            ->withCount(['transactions' => fn ($q) => $q->where('status', 'completed')])
            ->orderByDesc('closed_at')
            ->get();

        $cashByShift = collect();
        if ($summaryShiftIds->isNotEmpty()) {
            $cashByShift = Transaction::query()
                ->whereIn('cash_shift_id', $summaryShiftIds)
                ->where('status', 'completed')
                ->selectRaw('cash_shift_id, SUM(cash_amount) as cash_total')
                ->groupBy('cash_shift_id')
                ->get()
                ->keyBy('cash_shift_id')
                ->map(fn ($r) => (float) $r->cash_total);
        }

        $rows = [];
        foreach ($shifts as $index => $shift) {
            $cashSales = (float) ($cashByShift[$shift->id] ?? 0);
            $rows[] = [
                $index + 1,
                $shift->shift_number,
                $shift->cashierDisplayName(),
                $shift->opened_at?->format('d/m/Y H:i') ?? '',
                $shift->closed_at?->format('d/m/Y H:i') ?? '',
                round((float) $shift->opening_cash, 2),
                round($cashSales, 2),
                $shift->expected_cash !== null ? round((float) $shift->expected_cash, 2) : '',
                $shift->closing_cash_counted !== null ? round((float) $shift->closing_cash_counted, 2) : '',
                $shift->difference_amount !== null ? round((float) $shift->difference_amount, 2) : '',
                $shift->transactions_count,
                $shift->closing_notes ?? '',
            ];
        }

        $data = [
            'store' => $store,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'shifts_closed' => $shiftsClosed,
                'shifts_with_difference' => $shiftsWithDiff,
                'total_cash_sales_in_shifts' => round($totalCashSales, 2),
                'total_difference_sum' => round($totalDifference, 2),
                'open_shifts_now' => $openShiftsCount,
            ],
            'rows' => $rows,
        ];

        $filename = 'laporan-shift-kasir-'.$store->name.'-'.$startDate.'-to-'.$endDate.'.xlsx';

        return Excel::download(new \App\Exports\CashShiftsReportExport($data), $filename, \Maatwebsite\Excel\Excel::XLSX, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Export reports to PDF.
     */
    public function exportPDF(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        // Get report data
        $totalSales = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->sum('total_amount');

        $totalTransactions = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->count();

        $averageOrderValue = $totalTransactions > 0 ? $totalSales / $totalTransactions : 0;

        $topProducts = \App\Models\Product::query()
            ->whereIn('store_id', $storeIds)
            ->withSum(['transactionItems as total_sold' => function ($query) use ($storeIds, $startDate, $endDate) {
                $query->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate) {
                    $q->whereIn('store_id', $storeIds)
                        ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                        ->where('status', 'completed');
                });
            }], 'quantity')
            ->orderByDesc('total_sold')
            ->limit(10)
            ->get();

        $recentTransactions = Transaction::whereIn('store_id', $storeIds)
            ->with('customer')
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->latest()
            ->limit(20)
            ->get();

        $data = [
            'store' => $store,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_sales' => $totalSales,
                'total_transactions' => $totalTransactions,
                'average_order_value' => $averageOrderValue,
            ],
            'topProducts' => $topProducts,
            'recentTransactions' => $recentTransactions,
        ];

        $pdf = Pdf::loadView('reports.pdf', $data);
        $pdf->setPaper('A4', 'portrait');
        $pdf->setOptions([
            'defaultFont' => 'Arial',
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'isPhpEnabled' => true,
        ]);

        $filename = 'laporan-'.$store->name.'-'.$startDate.'-to-'.$endDate.'.pdf';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Test export functionality.
     */
    public function testExport()
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return response()->json(['error' => 'Store not found'], 404);
        }

        return response()->json([
            'message' => 'Export functionality is working',
            'store' => $store->name,
            'excel_class' => class_exists(\Maatwebsite\Excel\Facades\Excel::class),
            'pdf_class' => class_exists(\Barryvdh\DomPDF\Facade\Pdf::class),
        ]);
    }

    /**
     * Alternative PDF export with stream method.
     */
    public function exportPDFStream(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        // Get report data
        $totalSales = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->sum('total_amount');

        $totalTransactions = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->count();

        $averageOrderValue = $totalTransactions > 0 ? $totalSales / $totalTransactions : 0;

        $topProducts = \App\Models\Product::query()
            ->whereIn('store_id', $storeIds)
            ->withSum(['transactionItems as total_sold' => function ($query) use ($storeIds, $startDate, $endDate) {
                $query->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate) {
                    $q->whereIn('store_id', $storeIds)
                        ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                        ->where('status', 'completed');
                });
            }], 'quantity')
            ->orderByDesc('total_sold')
            ->limit(10)
            ->get();

        $recentTransactions = Transaction::whereIn('store_id', $storeIds)
            ->with('customer')
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->latest()
            ->limit(20)
            ->get();

        $data = [
            'store' => $store,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_sales' => $totalSales,
                'total_transactions' => $totalTransactions,
                'average_order_value' => $averageOrderValue,
            ],
            'topProducts' => $topProducts,
            'recentTransactions' => $recentTransactions,
        ];

        $pdf = Pdf::loadView('reports.pdf', $data);
        $pdf->setPaper('A4', 'portrait');

        $filename = 'laporan-'.$store->name.'-'.$startDate.'-to-'.$endDate.'.pdf';

        return $pdf->stream($filename);
    }

    /**
     * Export reports to Excel.
     */
    public function exportExcel(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $storeIds = $this->resolveStoreIds($user, $request);
        $dateRange = $this->validateDateRange($request);
        $startDate = $dateRange['start_date'];
        $endDate = $dateRange['end_date'];

        // Get report data
        $totalSales = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->sum('total_amount');

        $totalTransactions = Transaction::whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->count();

        $averageOrderValue = $totalTransactions > 0 ? $totalSales / $totalTransactions : 0;

        $topProducts = \App\Models\Product::query()
            ->whereIn('store_id', $storeIds)
            ->withSum(['transactionItems as total_sold' => function ($query) use ($storeIds, $startDate, $endDate) {
                $query->whereHas('transaction', function ($q) use ($storeIds, $startDate, $endDate) {
                    $q->whereIn('store_id', $storeIds)
                        ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
                        ->where('status', 'completed');
                });
            }], 'quantity')
            ->orderByDesc('total_sold')
            ->limit(10)
            ->get();

        $recentTransactions = Transaction::whereIn('store_id', $storeIds)
            ->with('customer')
            ->whereBetween('created_at', [$startDate, $endDate.' 23:59:59'])
            ->where('status', 'completed')
            ->latest()
            ->limit(100)
            ->get();

        $data = [
            'store' => $store,
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_sales' => $totalSales,
                'total_transactions' => $totalTransactions,
                'average_order_value' => $averageOrderValue,
            ],
            'topProducts' => $topProducts,
            'recentTransactions' => $recentTransactions,
        ];

        $filename = 'laporan-'.$store->name.'-'.$startDate.'-to-'.$endDate.'.xlsx';

        return Excel::download(new \App\Exports\ReportExport($data), $filename, \Maatwebsite\Excel\Excel::XLSX, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
}
