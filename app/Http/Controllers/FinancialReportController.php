<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Models\AccountingPeriod;
use App\Models\CashShift;
use App\Models\ChartOfAccount;
use App\Models\FinancialReportStatus;
use App\Models\Store;
use App\Support\Accounting\AccountingFeatures;
use App\Support\Accounting\ChartOfAccountsBootstrap;
use App\Support\Accounting\JournalPoster;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Laporan keuangan (modul akuntansi): neraca saldo, laba rugi, neraca, CaLK, rekonsiliasi,
 * perubahan ekuitas, arus kas, ringkasan PPN, serta status dan penomoran laporan.
 */
class FinancialReportController extends Controller
{
    use ResolvesReportScope;

    /**
     * Gate modul akuntansi: semua endpoint laporan keuangan (financial.*)
     * 404 saat modul mati agar tidak bocor via URL langsung.
     */
    private function abortUnlessAccountingEnabled(): void
    {
        $user = auth()->user();
        $store = $user?->store;

        if (! $store || ! AccountingFeatures::enabled($store)) {
            abort(404);
        }
    }

    /**
     * Neraca saldo (mutasi jurnal per akun dalam periode).
     */
    public function financialTrialBalance(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $startDate = $validated['start_date'] ?? Carbon::now()->startOfMonth()->format('Y-m-d');
        $endDate = $validated['end_date'] ?? Carbon::now()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($endDate)->endOfDay())
            ->selectRaw('coa.code, coa.name, coa.type,
                SUM(CASE WHEN je.entry_date < ? THEN jl.debit ELSE 0 END) as opening_debit,
                SUM(CASE WHEN je.entry_date < ? THEN jl.credit ELSE 0 END) as opening_credit,
                SUM(CASE WHEN je.entry_date BETWEEN ? AND ? THEN jl.debit ELSE 0 END) as debit,
                SUM(CASE WHEN je.entry_date BETWEEN ? AND ? THEN jl.credit ELSE 0 END) as credit', [$startDate, $startDate, $startDate, $endDate, $startDate, $endDate])
            ->groupBy('coa.code', 'coa.name', 'coa.type')
            ->orderBy('coa.code')
            ->get();

        $normalDebitTypes = [ChartOfAccount::TYPE_ASSET, ChartOfAccount::TYPE_COGS, ChartOfAccount::TYPE_EXPENSE];

        $lines = $rows->map(function ($r) use ($normalDebitTypes) {
            $openingDebit = round((float) $r->opening_debit, 2);
            $openingCredit = round((float) $r->opening_credit, 2);
            $dr = round((float) $r->debit, 2);
            $cr = round((float) $r->credit, 2);
            $isNormalDebit = in_array($r->type, $normalDebitTypes, true);
            $openingSigned = $isNormalDebit ? $openingDebit - $openingCredit : $openingCredit - $openingDebit;
            $closingSigned = $openingSigned + ($isNormalDebit ? $dr - $cr : $cr - $dr);

            return [
                'code' => $r->code,
                'name' => $r->name,
                'type' => $r->type,
                'opening_balance' => abs($openingSigned) < 0.005 ? 0 : round(abs($openingSigned), 2),
                'opening_balance_side' => abs($openingSigned) < 0.005 ? 'netral' : ($openingSigned > 0 ? ($isNormalDebit ? 'debit' : 'kredit') : ($isNormalDebit ? 'kredit' : 'debit')),
                'debit' => $dr,
                'credit' => $cr,
                'closing_balance' => abs($closingSigned) < 0.005 ? 0 : round(abs($closingSigned), 2),
                'closing_balance_side' => abs($closingSigned) < 0.005 ? 'netral' : ($closingSigned > 0 ? ($isNormalDebit ? 'debit' : 'kredit') : ($isNormalDebit ? 'kredit' : 'debit')),
            ];
        })->values()->all();

        return Inertia::render('Reports/FinancialTrialBalance', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'lines' => $lines,
            'totals' => [
                'debit' => round(collect($lines)->sum('debit'), 2),
                'credit' => round(collect($lines)->sum('credit'), 2),
            ],
        ]);
    }

    /**
     * Laba rugi sederhana dari mutasi jurnal (pendapatan, HPP, beban).
     */
    public function financialIncomeStatement(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $startDate = $validated['start_date'] ?? Carbon::now()->startOfMonth()->format('Y-m-d');
        $endDate = $validated['end_date'] ?? Carbon::now()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->whereBetween('je.entry_date', [$startDate, $endDate])
            ->whereIn('coa.type', [ChartOfAccount::TYPE_REVENUE, ChartOfAccount::TYPE_COGS, ChartOfAccount::TYPE_EXPENSE])
            ->selectRaw('coa.code, coa.name, coa.type, coa.balance_sheet_group, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code', 'coa.name', 'coa.type', 'coa.balance_sheet_group')
            ->orderBy('coa.code')
            ->get();

        // Hitung total per tipe akun
        $agg = $rows->groupBy('type')->map(fn ($accounts) => (object) [
            'dr' => $accounts->sum('dr'),
            'cr' => $accounts->sum('cr'),
        ]);

        // Hitung beban pajak terpisah dari kode akun '6.1.03' (CODE_BEBAN_PAJAK)
        $taxRows = $rows->filter(fn ($r) => $r->code === ChartOfAccountsBootstrap::CODE_BEBAN_PAJAK);
        $taxExpense = round((float) $taxRows->sum('dr') - (float) $taxRows->sum('cr'), 2);

        // Hitung beban operasional murni (tanpa beban pajak)
        $expenseRows = $rows->filter(fn ($r) => $r->type === ChartOfAccount::TYPE_EXPENSE && $r->code !== ChartOfAccountsBootstrap::CODE_BEBAN_PAJAK);
        $expenseNet = round((float) $expenseRows->sum('dr') - (float) $expenseRows->sum('cr'), 2);

        $revenueNet = isset($agg['revenue'])
            ? round((float) $agg['revenue']->cr - (float) $agg['revenue']->dr, 2)
            : 0.0;
        $cogsNet = isset($agg['cogs'])
            ? round((float) $agg['cogs']->dr - (float) $agg['cogs']->cr, 2)
            : 0.0;

        $grossProfit = round($revenueNet - $cogsNet, 2);
        $operatingIncome = round($grossProfit - $expenseNet, 2);
        $incomeBeforeTax = $operatingIncome;
        $netIncome = round($incomeBeforeTax - $taxExpense, 2);

        // Perbandingan periode sebelumnya (panjang periode sama, outlet sama).
        $daysSpan = max(1, Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) + 1);
        $prevEnd = Carbon::parse($startDate)->subDay()->format('Y-m-d');
        $prevStart = Carbon::parse($prevEnd)->subDays($daysSpan - 1)->format('Y-m-d');

        $prevRows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->whereBetween('je.entry_date', [$prevStart, $prevEnd])
            ->whereIn('coa.type', [ChartOfAccount::TYPE_REVENUE, ChartOfAccount::TYPE_COGS, ChartOfAccount::TYPE_EXPENSE])
            ->selectRaw('coa.code, coa.type, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code', 'coa.type')
            ->get();

        $prevAgg = $prevRows->groupBy('type')->map(fn ($a) => (object) [
            'dr' => $a->sum('dr'),
            'cr' => $a->sum('cr'),
        ]);

        $prevRevenueNet = isset($prevAgg['revenue']) ? round((float) $prevAgg['revenue']->cr - (float) $prevAgg['revenue']->dr, 2) : 0.0;
        $prevCogsNet = isset($prevAgg['cogs']) ? round((float) $prevAgg['cogs']->dr - (float) $prevAgg['cogs']->cr, 2) : 0.0;

        $prevTaxRows = $prevRows->filter(fn ($r) => $r->code === ChartOfAccountsBootstrap::CODE_BEBAN_PAJAK);
        $prevTaxExpense = round((float) $prevTaxRows->sum('dr') - (float) $prevTaxRows->sum('cr'), 2);

        $prevExpenseOnly = $prevRows->filter(fn ($r) => $r->type === ChartOfAccount::TYPE_EXPENSE && $r->code !== ChartOfAccountsBootstrap::CODE_BEBAN_PAJAK);
        $prevExpenseNet = round((float) $prevExpenseOnly->sum('dr') - (float) $prevExpenseOnly->sum('cr'), 2);

        $prevGrossProfit = round($prevRevenueNet - $prevCogsNet, 2);
        $prevNetIncome = round($prevGrossProfit - $prevExpenseNet - $prevTaxExpense, 2);

        $grossMargin = $revenueNet != 0 ? round(($grossProfit / $revenueNet) * 100, 2) : null;
        $netMargin = $revenueNet != 0 ? round(($netIncome / $revenueNet) * 100, 2) : null;
        $revenueChangePct = $prevRevenueNet != 0 ? round((($revenueNet - $prevRevenueNet) / abs($prevRevenueNet)) * 100, 1) : null;
        $netIncomeChangePct = $prevNetIncome != 0 ? round((($netIncome - $prevNetIncome) / abs($prevNetIncome)) * 100, 1) : null;

        $accounts = $rows->map(function ($row) {
            $amount = match ($row->type) {
                ChartOfAccount::TYPE_REVENUE => (float) $row->cr - (float) $row->dr,
                default => (float) $row->dr - (float) $row->cr,
            };

            return ['code' => $row->code, 'name' => $row->name, 'type' => $row->type, 'amount' => round($amount, 2)];
        })->groupBy('type')->map->values()->all();

        return Inertia::render('Reports/FinancialIncomeStatement', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'amounts' => [
                'revenue' => $revenueNet,
                'cogs' => $cogsNet,
                'gross_profit' => $grossProfit,
                'expense' => $expenseNet,
                'operating_income' => $operatingIncome,
                'income_before_tax' => $incomeBeforeTax,
                'tax_expense' => $taxExpense,
                'net_income' => $netIncome,
            ],
            'comparison' => [
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'prev_revenue' => $prevRevenueNet,
                'prev_gross_profit' => $prevGrossProfit,
                'prev_net_income' => $prevNetIncome,
                'revenue_change_pct' => $revenueChangePct,
                'net_income_change_pct' => $netIncomeChangePct,
            ],
            'margins' => [
                'gross_margin' => $grossMargin,
                'net_margin' => $netMargin,
            ],
            'accounts' => $accounts,
            'reportStatus' => $this->reportStatus($store, 'laba_rugi', $endDate),
        ]);
    }

    /**
     * Rekap PPN dari jurnal (Utang PPN Keluaran vs PPN Masukan).
     */
    public function taxPpnSummary(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        ChartOfAccountsBootstrap::ensureForStore($store);

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $startDate = $validated['start_date'] ?? Carbon::now()->startOfMonth()->format('Y-m-d');
        $endDate = $validated['end_date'] ?? Carbon::now()->format('Y-m-d');

        $kel = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->where('je.store_id', $store->id)
            ->whereBetween('je.entry_date', [$startDate, $endDate])
            ->where('coa.code', ChartOfAccountsBootstrap::CODE_UTANG_PPN_KELUARAN)
            ->selectRaw('COALESCE(SUM(jl.debit),0) as dr, COALESCE(SUM(jl.credit),0) as cr')
            ->first();

        $mas = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->where('je.store_id', $store->id)
            ->whereBetween('je.entry_date', [$startDate, $endDate])
            ->where('coa.code', ChartOfAccountsBootstrap::CODE_PPN_MASUKAN)
            ->selectRaw('COALESCE(SUM(jl.debit),0) as dr, COALESCE(SUM(jl.credit),0) as cr')
            ->first();

        $ppnKeluaran = round((float) $kel->cr - (float) $kel->dr, 2);
        $ppnMasukan = round((float) $mas->dr - (float) $mas->cr, 2);
        $netPosition = round($ppnKeluaran - $ppnMasukan, 2);

        return Inertia::render('Reports/TaxPpnSummary', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'dateRange' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'amounts' => [
                'ppn_keluaran' => $ppnKeluaran,
                'ppn_masukan' => $ppnMasukan,
                'net_position' => $netPosition,
            ],
        ]);
    }

    /**
     * Neraca / Laporan Posisi Keuangan (saldo kumulatif s.d. tanggal tertentu).
     */
    public function financialBalanceSheet(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $asOf = $validated['as_of'] ?? Carbon::now()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($asOf)->endOfDay())
            ->selectRaw('coa.code, coa.name, coa.type, coa.balance_sheet_group, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code', 'coa.name', 'coa.type', 'coa.balance_sheet_group')
            ->orderBy('coa.code')
            ->get();

        $assets = [
            ChartOfAccount::GROUP_CURRENT_ASSET => ['label' => 'Aset Lancar', 'rows' => [], 'subtotal' => 0.0],
            ChartOfAccount::GROUP_NON_CURRENT_ASSET => ['label' => 'Aset Tidak Lancar', 'rows' => [], 'subtotal' => 0.0],
        ];
        $liabilities = [
            ChartOfAccount::GROUP_CURRENT_LIABILITY => ['label' => 'Liabilitas Jangka Pendek', 'rows' => [], 'subtotal' => 0.0],
            ChartOfAccount::GROUP_NON_CURRENT_LIABILITY => ['label' => 'Liabilitas Jangka Panjang', 'rows' => [], 'subtotal' => 0.0],
        ];
        $equity = ['rows' => [], 'subtotal' => 0.0];
        $totalAssets = 0.0;
        $totalLiabilities = 0.0;
        $totalEquity = 0.0;
        $revenueNet = 0.0;
        $cogsNet = 0.0;
        $expenseNet = 0.0;

        foreach ($rows as $r) {
            $dr = round((float) $r->dr, 2);
            $cr = round((float) $r->cr, 2);

            switch ($r->type) {
                case ChartOfAccount::TYPE_ASSET:
                    $bal = round($dr - $cr, 2);
                    $group = $r->balance_sheet_group ?: ChartOfAccount::GROUP_CURRENT_ASSET;
                    $assets[$group] ??= ['label' => $group, 'rows' => [], 'subtotal' => 0.0];
                    $assets[$group]['rows'][] = ['code' => $r->code, 'name' => $r->name, 'balance' => $bal];
                    $assets[$group]['subtotal'] += $bal;
                    $totalAssets += $bal;
                    break;
                case ChartOfAccount::TYPE_LIABILITY:
                    $bal = round($cr - $dr, 2);
                    $group = $r->balance_sheet_group ?: ChartOfAccount::GROUP_CURRENT_LIABILITY;
                    $liabilities[$group] ??= ['label' => $group, 'rows' => [], 'subtotal' => 0.0];
                    $liabilities[$group]['rows'][] = ['code' => $r->code, 'name' => $r->name, 'balance' => $bal];
                    $liabilities[$group]['subtotal'] += $bal;
                    $totalLiabilities += $bal;
                    break;
                case ChartOfAccount::TYPE_EQUITY:
                    $bal = round($cr - $dr, 2);
                    $equity['rows'][] = ['code' => $r->code, 'name' => $r->name, 'balance' => $bal];
                    $equity['subtotal'] += $bal;
                    $totalEquity += $bal;
                    break;
                case ChartOfAccount::TYPE_REVENUE:
                    $revenueNet += round($cr - $dr, 2);
                    break;
                case ChartOfAccount::TYPE_COGS:
                    $cogsNet += round($dr - $cr, 2);
                    break;
                case ChartOfAccount::TYPE_EXPENSE:
                    $expenseNet += round($dr - $cr, 2);
                    break;
            }
        }

        $retainedEarnings = round($revenueNet - $cogsNet - $expenseNet, 2);
        $equity['rows'][] = [
            'code' => '3.9.99',
            'name' => 'Laba (rugi) berjalan',
            'balance' => $retainedEarnings,
        ];
        $equity['subtotal'] += $retainedEarnings;
        $totalEquity = round($totalEquity + $retainedEarnings, 2);

        foreach ($assets as &$group) {
            $group['subtotal'] = round($group['subtotal'], 2);
        }
        foreach ($liabilities as &$group) {
            $group['subtotal'] = round($group['subtotal'], 2);
        }
        $equity['subtotal'] = round($equity['subtotal'], 2);

        $totalAssets = round($totalAssets, 2);
        $totalLiabilities = round($totalLiabilities, 2);
        $totalLiabilitiesEquity = round($totalLiabilities + $totalEquity, 2);

        return Inertia::render('Reports/FinancialBalanceSheet', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'asOf' => $asOf,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'totals' => [
                'assets' => $totalAssets,
                'liabilities' => $totalLiabilities,
                'equity' => $totalEquity,
                'liabilities_equity' => $totalLiabilitiesEquity,
                'balanced' => abs($totalAssets - $totalLiabilitiesEquity) < 0.01,
                'difference' => round($totalAssets - $totalLiabilitiesEquity, 2),
            ],
            'reportStatus' => $this->reportStatus($store, 'neraca', $asOf),
        ]);
    }

    /**
     * Catat setoran modal pemilik (Debit Kas, Kredit Modal).
     */
    public function storeCapitalInjection(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'entry_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        JournalPoster::postCapitalInjection(
            $store,
            (float) $validated['amount'],
            Carbon::parse($validated['entry_date'])->format('Y-m-d'),
            $user->id,
            $validated['note'] ?? null,
        );

        return redirect()->route('financial.balance-sheet')
            ->with('success', 'Setoran modal berhasil dicatat.');
    }

    /**
     * Catatan atas Laporan Keuangan (CaLK) — SAK EMKM.
     */
    public function financialCaLK(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);

        ChartOfAccountsBootstrap::ensureForStore($store);

        $asOf = $validated['as_of'] ?? Carbon::now()->format('Y-m-d');

        $totalProducts = $store->products()->count();
        $totalStockQty = $store->products()->where('track_stock', true)->sum('stock_quantity');
        $totalStockValue = $store->products()->where('track_stock', true)
            ->selectRaw('COALESCE(SUM(stock_quantity * average_cost), 0) as val')
            ->value('val') ?? 0;

        $journalCount = DB::table('journal_entries')
            ->where('store_id', $store->id)
            ->whereYear('entry_date', date('Y'))
            ->count();

        // Saldo akun neraca per tanggal pelaporan (dari jurnal).
        $codes = [
            ChartOfAccountsBootstrap::CODE_KAS,
            ChartOfAccountsBootstrap::CODE_BANK,
            ChartOfAccountsBootstrap::CODE_PIUTANG_USAHA,
            ChartOfAccountsBootstrap::CODE_PERSEDIAAN,
            ChartOfAccountsBootstrap::CODE_UTANG_USAHA,
            ChartOfAccountsBootstrap::CODE_MODAL,
        ];

        $bookRows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->where('je.store_id', $store->id)
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($asOf)->endOfDay())
            ->whereIn('coa.code', $codes)
            ->selectRaw('coa.code, coa.type, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code', 'coa.type')
            ->get()
            ->keyBy('code');

        $book = function (string $code) use ($bookRows): float {
            $r = $bookRows->get($code);
            if (! $r) {
                return 0.0;
            }
            $dr = (float) $r->dr;
            $cr = (float) $r->cr;

            return in_array($r->type, [ChartOfAccount::TYPE_LIABILITY, ChartOfAccount::TYPE_EQUITY], true)
                ? $cr - $dr
                : $dr - $cr;
        };

        $balances = [
            'kas' => round($book(ChartOfAccountsBootstrap::CODE_KAS), 2),
            'bank' => round($book(ChartOfAccountsBootstrap::CODE_BANK), 2),
            'piutang_usaha' => round($book(ChartOfAccountsBootstrap::CODE_PIUTANG_USAHA), 2),
            'persediaan' => round($book(ChartOfAccountsBootstrap::CODE_PERSEDIAAN), 2),
            'utang_usaha' => round($book(ChartOfAccountsBootstrap::CODE_UTANG_USAHA), 2),
            'modal' => round($book(ChartOfAccountsBootstrap::CODE_MODAL), 2),
        ];

        return Inertia::render('Reports/FinancialCaLK', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'asOf' => $asOf,
            'summary' => [
                'total_products' => $totalProducts,
                'total_stock_qty' => $totalStockQty,
                'total_stock_value' => (float) $totalStockValue,
                'journal_count' => $journalCount,
                'currency' => $store->currency ?? 'IDR',
            ],
            'balances' => $balances,
            'reportStatus' => $this->reportStatus($store, 'calk', $asOf),
        ]);
    }

    /**
     * Rekonsiliasi kas, bank, piutang, utang, dan persediaan.
     *
     * Membandingkan saldo buku (jurnal) dengan saldo operasional/fisik.
     */
    public function financialReconciliation(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $asOf = $validated['as_of'] ?? Carbon::now()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        $codes = [
            ChartOfAccountsBootstrap::CODE_KAS,
            ChartOfAccountsBootstrap::CODE_BANK,
            ChartOfAccountsBootstrap::CODE_PIUTANG_USAHA,
            ChartOfAccountsBootstrap::CODE_PERSEDIAAN,
            ChartOfAccountsBootstrap::CODE_UTANG_USAHA,
        ];

        $bookRows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($asOf)->endOfDay())
            ->whereIn('coa.code', $codes)
            ->selectRaw('coa.code, coa.type, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code', 'coa.type')
            ->get()
            ->keyBy('code');

        $book = function (string $code) use ($bookRows): float {
            $r = $bookRows->get($code);
            if (! $r) {
                return 0.0;
            }
            $dr = (float) $r->dr;
            $cr = (float) $r->cr;

            return $r->type === ChartOfAccount::TYPE_LIABILITY ? $cr - $dr : $dr - $cr;
        };

        // Kas fisik: hitungan kas dari shift terakhir yang sudah ditutup.
        $cashPhysical = null;
        $lastShift = CashShift::query()
            ->whereIn('store_id', $storeIds)
            ->whereNotNull('closed_at')
            ->whereNotNull('closing_cash_counted')
            ->orderByDesc('closed_at')
            ->first();
        if ($lastShift) {
            $cashPhysical = round((float) $lastShift->closing_cash_counted, 2);
        }

        // Bank & piutang: sumber data operasional belum tersedia di modul kasir.
        $bankPhysical = null;
        $receivablePhysical = null;

        // Utang: sisa tagihan pembelian yang belum lunas.
        $payablePhysical = round((float) \App\Models\Purchase::query()
            ->whereIn('store_id', $storeIds)
            ->where('is_paid', false)
            ->whereNotNull('total_amount')
            ->get()
            ->reduce(fn ($carry, $p) => $carry + max(0, (float) $p->total_amount - (float) $p->amount_paid), 0.0), 2);

        // Persediaan: nilai stok fisik (qty x biaya rata-rata) produk yang dilacak.
        $inventoryPhysical = round((float) DB::table('products')
            ->whereIn('store_id', $storeIds)
            ->where('track_stock', true)
            ->sum(DB::raw('COALESCE(stock_quantity, 0) * COALESCE(average_cost, 0)')), 2);

        $make = function (string $code, string $name, ?float $physical, string $note) use ($book): array {
            $bookBalance = round($book($code), 2);
            $difference = $physical === null ? null : round($bookBalance - $physical, 2);
            $status = $physical === null
                ? 'belum_tersedia'
                : (abs((float) $difference) < 0.01 ? 'cocok' : 'selisih');

            return [
                'code' => $code,
                'name' => $name,
                'book_balance' => $bookBalance,
                'physical_balance' => $physical,
                'difference' => $difference,
                'status' => $status,
                'note' => $note,
            ];
        };

        $rows = [
            $make(ChartOfAccountsBootstrap::CODE_KAS, 'Kas', $cashPhysical, 'Hitungan kas dari shift terakhir yang ditutup.'),
            $make(ChartOfAccountsBootstrap::CODE_BANK, 'Bank (non-tunai)', $bankPhysical, 'Belum ada data mutasi rekening bank.'),
            $make(ChartOfAccountsBootstrap::CODE_PIUTANG_USAHA, 'Piutang usaha', $receivablePhysical, 'Belum ada ledger piutang pelanggan.'),
            $make(ChartOfAccountsBootstrap::CODE_UTANG_USAHA, 'Utang usaha', $payablePhysical, 'Sisa tagihan pembelian yang belum lunas.'),
            $make(ChartOfAccountsBootstrap::CODE_PERSEDIAAN, 'Persediaan barang dagangan', $inventoryPhysical, 'Nilai stok fisik (qty x biaya rata-rata).'),
        ];

        $summary = [
            'cocok' => collect($rows)->where('status', 'cocok')->count(),
            'selisih' => collect($rows)->where('status', 'selisih')->count(),
            'belum_tersedia' => collect($rows)->where('status', 'belum_tersedia')->count(),
        ];

        return Inertia::render('Reports/FinancialReconciliation', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'asOf' => $asOf,
            'rows' => $rows,
            'summary' => $summary,
        ]);
    }

    /**
     * Laporan perubahan ekuitas (Simplified).
     */
    public function statementOfEquityChanges(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $endDate = $validated['end_date'] ?? Carbon::now()->format('Y-m-d');
        $startDate = $validated['start_date'] ?? Carbon::now()->startOfYear()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        // Saldo ekuitas sebelum periode (opening).
        $equityCodes = [
            ChartOfAccountsBootstrap::CODE_MODAL,
            ChartOfAccountsBootstrap::CODE_SALDO_LABA,
        ];

        $openingRows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '<', \Illuminate\Support\Carbon::parse($startDate)->startOfDay())
            ->whereIn('coa.code', $equityCodes)
            ->selectRaw('coa.code, SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->groupBy('coa.code')
            ->get()
            ->keyBy('code');

        $equilibriumBalance = function (string $code) use ($openingRows): float {
            $r = $openingRows->get($code);
            if (! $r) {
                return 0.0;
            }

            return round((float) $r->cr - (float) $r->dr, 2);
        };

        $openingModal = $equilibriumBalance(ChartOfAccountsBootstrap::CODE_MODAL);
        $openingSaldoLaba = $equilibriumBalance(ChartOfAccountsBootstrap::CODE_SALDO_LABA);

        // Perubahan modal selama periode: kredit = setoran, debit = penarikan.
        $modalChanges = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '>=', \Illuminate\Support\Carbon::parse($startDate)->startOfDay())
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($endDate)->endOfDay())
            ->where('coa.code', ChartOfAccountsBootstrap::CODE_MODAL)
            ->selectRaw('SUM(jl.debit) as dr, SUM(jl.credit) as cr')
            ->first();

        $setoranModal = round(max(0, (float) ($modalChanges->cr ?? 0) - (float) ($modalChanges->dr ?? 0)), 2);
        $penarikanModal = round(max(0, (float) ($modalChanges->dr ?? 0) - (float) ($modalChanges->cr ?? 0)), 2);

        // Laba bersih periode: pendapatan - HPP - beban.
        $pnlAccountsByType = ChartOfAccount::query()
            ->whereIn('store_id', $storeIds)
            ->whereIn('type', [
                ChartOfAccount::TYPE_REVENUE,
                ChartOfAccount::TYPE_COGS,
                ChartOfAccount::TYPE_EXPENSE,
            ])
            ->pluck('type')
            ->unique();

        $revenueNet = 0.0;
        $cogsNet = 0.0;
        $expenseNet = 0.0;

        foreach ($pnlAccountsByType as $type) {
            $typeLine = DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
                ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
                ->whereIn('je.store_id', $storeIds)
                ->where('je.entry_date', '>=', \Illuminate\Support\Carbon::parse($startDate)->startOfDay())
                ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($endDate)->endOfDay())
                ->where('coa.type', $type)
                ->selectRaw('SUM(jl.debit) as dr, SUM(jl.credit) as cr')
                ->first();

            switch ($type) {
                case ChartOfAccount::TYPE_REVENUE:
                    $revenueNet = round((float) ($typeLine->cr ?? 0) - (float) ($typeLine->dr ?? 0), 2);
                    break;
                case ChartOfAccount::TYPE_COGS:
                    $cogsNet = round((float) ($typeLine->dr ?? 0) - (float) ($typeLine->cr ?? 0), 2);
                    break;
                case ChartOfAccount::TYPE_EXPENSE:
                    $expenseNet = round((float) ($typeLine->dr ?? 0) - (float) ($typeLine->cr ?? 0), 2);
                    break;
            }
        }

        $labaBersih = round($revenueNet - $cogsNet - $expenseNet, 2);

        // Saldo akhir.
        $closingModal = round($openingModal + $setoranModal - $penarikanModal, 2);
        $closingSaldoLaba = round($openingSaldoLaba + $labaBersih, 2);

        $equityColumns = [
            'modal' => $closingModal,
            'saldo_laba' => $closingSaldoLaba,
            'total' => round($closingModal + $closingSaldoLaba, 2),
        ];

        return Inertia::render('Reports/StatementOfEquityChanges', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'startDate' => $startDate,
            'endDate' => $endDate,
            'rows' => [
                'opening_modal' => $openingModal,
                'opening_saldo_laba' => $openingSaldoLaba,
                'opening_total' => round($openingModal + $openingSaldoLaba, 2),
                'setoran_modal' => $setoranModal,
                'penarikan_modal' => $penarikanModal,
                'laba_bersih' => $labaBersih,
                'closing_modal' => $closingModal,
                'closing_saldo_laba' => $closingSaldoLaba,
                'closing_total' => round($closingModal + $closingSaldoLaba, 2),
            ],
            'summary' => $equityColumns,
            'reportStatus' => $this->reportStatus($store, 'perubahan_ekuitas', $endDate),
        ]);
    }

    /**
     * Laporan arus kas akuntansi berbasis jurnal (metode langsung).
     */
    public function financialCashFlow(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);
        $storeIds = $this->resolveStoreIds($user, $request);
        $endDate = $validated['end_date'] ?? Carbon::now()->format('Y-m-d');
        $startDate = $validated['start_date'] ?? Carbon::now()->startOfYear()->format('Y-m-d');

        foreach (Store::query()->whereIn('id', $storeIds)->get() as $reportStore) {
            ChartOfAccountsBootstrap::ensureForStore($reportStore);
        }

        $cashCodes = [
            ChartOfAccountsBootstrap::CODE_KAS,
            ChartOfAccountsBootstrap::CODE_BANK,
        ];

        $lines = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'jl.journal_entry_id', '=', 'je.id')
            ->join('chart_of_accounts as coa', 'jl.chart_of_account_id', '=', 'coa.id')
            ->whereIn('je.store_id', $storeIds)
            ->where('je.entry_date', '>=', \Illuminate\Support\Carbon::parse($startDate)->startOfDay())
            ->where('je.entry_date', '<=', \Illuminate\Support\Carbon::parse($endDate)->endOfDay())
            ->select('jl.journal_entry_id', 'jl.debit', 'jl.credit', 'coa.code', 'coa.type', 'coa.balance_sheet_group')
            ->get()
            ->groupBy('journal_entry_id');

        // Klasifikasi aktivitas berdasarkan akun lawan (non-kas/bank).
        $classify = function (object $line): string {
            if ($line->type === ChartOfAccount::TYPE_EQUITY) {
                return 'financing';
            }
            if (in_array($line->balance_sheet_group, [
                ChartOfAccount::GROUP_NON_CURRENT_ASSET,
                ChartOfAccount::GROUP_NON_CURRENT_LIABILITY,
            ], true)) {
                return 'investing';
            }

            return 'operating';
        };

        $buckets = [
            'operating' => ['inflow' => 0.0, 'outflow' => 0.0],
            'investing' => ['inflow' => 0.0, 'outflow' => 0.0],
            'financing' => ['inflow' => 0.0, 'outflow' => 0.0],
        ];

        foreach ($lines as $entryId => $entryLines) {
            $cashDelta = 0.0;
            $activity = null;

            foreach ($entryLines as $line) {
                $isCash = in_array($line->code, $cashCodes, true);
                if ($isCash) {
                    $cashDelta += (float) $line->debit - (float) $line->credit;
                } elseif ($activity === null) {
                    $activity = $classify($line);
                }
            }

            if (abs($cashDelta) < 0.01) {
                continue;
            }

            $activity ??= 'operating';
            if ($cashDelta > 0) {
                $buckets[$activity]['inflow'] += $cashDelta;
            } else {
                $buckets[$activity]['outflow'] += abs($cashDelta);
            }
        }

        $roundBucket = fn (array $b) => [
            'inflow' => round($b['inflow'], 2),
            'outflow' => round($b['outflow'], 2),
            'net' => round($b['inflow'] - $b['outflow'], 2),
        ];

        $operating = $roundBucket($buckets['operating']);
        $investing = $roundBucket($buckets['investing']);
        $financing = $roundBucket($buckets['financing']);

        $netIncrease = round($operating['net'] + $investing['net'] + $financing['net'], 2);

        return Inertia::render('Reports/FinancialCashFlow', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'startDate' => $startDate,
            'endDate' => $endDate,
            'operating' => $operating,
            'investing' => $investing,
            'financing' => $financing,
            'netIncrease' => $netIncrease,
            'reportStatus' => $this->reportStatus($store, 'arus_kas', $endDate),
        ]);
    }

    /**
     * Status efektif laporan keuangan: draft, final, atau periode ditutup.
     */
    private function reportStatus(Store $store, string $reportType, string $periodEnd): array
    {
        $closed = AccountingPeriod::query()
            ->where('store_id', $store->id)
            ->where('status', AccountingPeriod::STATUS_CLOSED)
            ->where('start_date', '<=', \Illuminate\Support\Carbon::parse($periodEnd)->endOfDay())
            ->where('end_date', '>=', \Illuminate\Support\Carbon::parse($periodEnd)->startOfDay())
            ->exists();

        if ($closed) {
            return [
                'status' => 'closed',
                'label' => 'Periode ditutup',
                'finalized_at' => null,
                'finalized_by' => null,
                'report_number' => null,
                'issued_at' => null,
                'prepared_by' => null,
                'reviewed_by' => null,
            ];
        }

        $record = FinancialReportStatus::query()
            ->where('store_id', $store->id)
            ->where('report_type', $reportType)
            ->whereBetween('period_end', [\Illuminate\Support\Carbon::parse($periodEnd)->startOfDay(), \Illuminate\Support\Carbon::parse($periodEnd)->endOfDay()])
            ->first();

        if ($record && $record->status === FinancialReportStatus::STATUS_FINAL) {
            return [
                'status' => 'final',
                'label' => 'Final',
                'finalized_at' => $record->finalized_at?->toDateTimeString(),
                'finalized_by' => $record->finalizedBy?->name,
                'report_number' => $record->report_number,
                'issued_at' => $record->issued_at?->toDateTimeString(),
                'prepared_by' => $record->preparedBy?->name,
                'reviewed_by' => $record->reviewed_by,
            ];
        }

        return [
            'status' => 'draft',
            'label' => 'Draft',
            'finalized_at' => null,
            'finalized_by' => null,
            'report_number' => null,
            'issued_at' => null,
            'prepared_by' => null,
            'reviewed_by' => null,
        ];
    }

    /**
     * Ubah status laporan (draft/final).
     */
    public function updateFinancialReportStatus(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'report_type' => ['required', 'string', 'max:40'],
            'period_end' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:draft,final'],
        ]);

        $closed = AccountingPeriod::query()
            ->where('store_id', $store->id)
            ->where('status', AccountingPeriod::STATUS_CLOSED)
            ->where('start_date', '<=', \Illuminate\Support\Carbon::parse($validated['period_end'])->endOfDay())
            ->where('end_date', '>=', \Illuminate\Support\Carbon::parse($validated['period_end'])->startOfDay())
            ->exists();

        if ($closed) {
            return back()->with('error', 'Periode sudah ditutup. Status laporan tidak dapat diubah.');
        }

        if ($validated['status'] === FinancialReportStatus::STATUS_FINAL) {
            $existing = FinancialReportStatus::query()
                ->where('store_id', $store->id)
                ->where('report_type', $validated['report_type'])
                ->whereBetween('period_end', [\Illuminate\Support\Carbon::parse($validated['period_end'])->startOfDay(), \Illuminate\Support\Carbon::parse($validated['period_end'])->endOfDay()])
                ->first();

            FinancialReportStatus::query()->updateOrCreate(
                [
                    'store_id' => $store->id,
                    'report_type' => $validated['report_type'],
                    'period_end' => $validated['period_end'],
                ],
                [
                    'status' => FinancialReportStatus::STATUS_FINAL,
                    'finalized_by' => $user->id,
                    'finalized_at' => now(),
                    'report_number' => $existing?->report_number
                        ?? $this->generateReportNumber($store, $validated['report_type'], $validated['period_end']),
                    'issued_at' => $existing?->issued_at ?? now(),
                    'prepared_by' => $existing?->prepared_by ?? $user->id,
                ],
            );
        } else {
            FinancialReportStatus::query()
                ->where('store_id', $store->id)
                ->where('report_type', $validated['report_type'])
                ->whereBetween('period_end', [\Illuminate\Support\Carbon::parse($validated['period_end'])->startOfDay(), \Illuminate\Support\Carbon::parse($validated['period_end'])->endOfDay()])
                ->delete();
        }

        return back()->with('success', 'Status laporan diperbarui.');
    }

    /**
     * Simpan nama pemeriksa pada laporan final.
     */
    public function updateReportReviewer(Request $request)
    {
        $this->abortUnlessAccountingEnabled();
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'report_type' => ['required', 'string', 'max:40'],
            'period_end' => ['required', 'date_format:Y-m-d'],
            'reviewed_by' => ['nullable', 'string', 'max:120'],
        ]);

        FinancialReportStatus::query()
            ->where('store_id', $store->id)
            ->where('report_type', $validated['report_type'])
            ->whereBetween('period_end', [\Illuminate\Support\Carbon::parse($validated['period_end'])->startOfDay(), \Illuminate\Support\Carbon::parse($validated['period_end'])->endOfDay()])
            ->update(['reviewed_by' => $validated['reviewed_by'] ?: null]);

        return back()->with('success', 'Pemeriksa laporan diperbarui.');
    }

    private function reportTypeCode(string $reportType): string
    {
        return match ($reportType) {
            'laba_rugi' => 'LR',
            'neraca' => 'NRC',
            'calk' => 'CALK',
            'perubahan_ekuitas' => 'PE',
            'arus_kas' => 'AK',
            default => 'LAP',
        };
    }

    private function generateReportNumber(Store $store, string $reportType, string $periodEnd): string
    {
        $code = $this->reportTypeCode($reportType);
        $month = Carbon::parse($periodEnd)->format('Ym');
        $start = Carbon::parse($periodEnd)->startOfMonth();
        $end = Carbon::parse($periodEnd)->endOfMonth();

        $count = FinancialReportStatus::query()
            ->where('store_id', $store->id)
            ->where('report_type', $reportType)
            ->whereNotNull('report_number')
            ->where('period_end', '>=', \Illuminate\Support\Carbon::parse($start)->startOfDay())
            ->where('period_end', '<=', \Illuminate\Support\Carbon::parse($end)->endOfDay())
            ->count();

        return sprintf('%s-%s-%04d', $code, $month, $count + 1);
    }
}
