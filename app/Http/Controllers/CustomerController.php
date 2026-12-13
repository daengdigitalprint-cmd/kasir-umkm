<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Store;
use App\Models\Transaction;
use App\Support\LoyaltySettings;
use App\Support\StorePlanLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    /**
     * Daftar pelanggan: cari & halaman di server, filter cepat, urutan, dan sisa utang.
     *
     * filter: debt (punya utang) | inactive (tidak datang > 30 hari) | new (baru bulan ini) | wholesale (grosir)
     * sort:   recent (terakhir datang) | spent (belanja terbanyak) | name
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $search = trim((string) $request->input('search', ''));
        $filter = in_array($request->input('filter'), ['debt', 'inactive', 'new', 'wholesale'], true) ? $request->input('filter') : '';
        $sort = in_array($request->input('sort'), ['recent', 'spent', 'name'], true) ? $request->input('sort') : 'recent';
        $inactiveSince = now()->subDays(30);

        // Sisa utang per pelanggan (bon belum lunas).
        $debtSub = fn () => Transaction::query()
            ->selectRaw('COALESCE(SUM(total_amount - amount_paid), 0)')
            ->whereColumn('transactions.customer_id', 'customers.id')
            ->where('status', 'completed')
            ->whereIn('payment_status', ['partial', 'unpaid']);

        $query = $store->customers()
            ->select('customers.*')
            ->selectSub($debtSub(), 'outstanding_debt')
            ->withCount(['transactions' => fn ($q) => $q->where('status', 'completed')]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        match ($filter) {
            'debt' => $query->whereExists(fn ($q) => $q->selectRaw('1')->from('transactions')
                ->whereColumn('transactions.customer_id', 'customers.id')
                ->where('status', 'completed')
                ->whereIn('payment_status', ['partial', 'unpaid'])),
            'inactive' => $query->whereNotNull('last_purchase_at')->where('last_purchase_at', '<', $inactiveSince),
            'new' => $query->where('customers.created_at', '>=', now()->startOfMonth()),
            'wholesale' => $query->where('customer_type', 'grosir'),
            default => null,
        };

        match ($sort) {
            'spent' => $query->orderByDesc('total_spent'),
            'name' => $query->orderBy('name'),
            default => $query->orderByRaw('CASE WHEN last_purchase_at IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('last_purchase_at')
                ->orderByDesc('customers.created_at'),
        };

        $customers = $query->paginate(20)->withQueryString()->through(fn (Customer $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'email' => $c->email,
            'customer_type' => $c->customer_type,
            'total_spent' => (float) $c->total_spent,
            'visits' => (int) $c->transactions_count,
            'last_purchase_at' => $c->last_purchase_at?->toIso8601String(),
            'points_balance' => (int) $c->points_balance,
            'outstanding_debt' => round((float) $c->outstanding_debt, 2),
        ]);

        $base = fn () => $store->customers();

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'filters' => ['search' => $search, 'filter' => $filter, 'sort' => $sort],
            'counts' => [
                'all' => $store->displayCustomersCount(),
                'debt' => $base()->whereExists(fn ($q) => $q->selectRaw('1')->from('transactions')
                    ->whereColumn('transactions.customer_id', 'customers.id')
                    ->where('status', 'completed')
                    ->whereIn('payment_status', ['partial', 'unpaid']))->count(),
                'inactive' => $base()->whereNotNull('last_purchase_at')->where('last_purchase_at', '<', $inactiveSince)->count(),
                'new' => $base()->where('created_at', '>=', now()->startOfMonth())->count(),
            ],
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        return Inertia::render('Customers/Create', [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'wholesaleEnabled' => (bool) ($store->settings['wholesale_enabled'] ?? false),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'customer_type' => 'nullable|in:ecer,grosir',
            'date_of_birth' => 'nullable|date',
            'referral_code' => 'nullable|string|max:20',
        ]);

        StorePlanLimits::assertCanCreateCustomer($store);

        // Kode referral yang diinput: pastikan milik toko yang sama & bukan diri sendiri.
        $referrer = null;
        if (! empty($validated['referral_code'])) {
            $referrer = $store->customers()
                ->where('referral_code', strtoupper(trim($validated['referral_code'])))
                ->first();
        }

        $customer = $store->customers()->create([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'customer_type' => ($store->settings['wholesale_enabled'] ?? false) && ($validated['customer_type'] ?? null) === 'grosir' ? 'grosir' : 'ecer',
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'referral_code' => $this->generateReferralCode($store),
            'referred_by' => $referrer?->id,
        ]);

        if ($referrer) {
            app(\App\Services\LoyaltyService::class)->grantReferralBonus($customer);
        }

        return redirect()->route('customers.index')
            ->with('success', 'Pelanggan berhasil ditambahkan.');
    }

    /**
     * Hasilkan kode referral unik untuk pelanggan (bila loyalitas aktif).
     */
    private function generateReferralCode(Store $store): ?string
    {
        if (! LoyaltySettings::enabled($store)) {
            return null;
        }

        do {
            $code = 'RF-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $store->name), 0, 6)).'-'.strtoupper(Str::random(5));
        } while (Customer::where('referral_code', $code)->exists());

        return $code;
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $customer = $store->customers()->findOrFail($id);

        // Get customer's transaction history
        $transactions = $customer->transactions()
            ->with('items.product')
            ->latest()
            ->paginate(10);

        // Riwayat transaksi poin loyalitas.
        $pointHistory = $customer->pointLedgers()
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'type' => $l->type,
                'points' => $l->points,
                'balance_after' => $l->balance_after,
                'description' => $l->description,
                'expires_at' => $l->expires_at?->toIso8601String(),
                'created_at' => $l->created_at?->toIso8601String(),
            ]);

        $loyaltyEnabled = StorePlanLimits::allowsAdvancedRetailFeatures($store)
            && LoyaltySettings::enabled($store);
        $availableRewards = $loyaltyEnabled
            ? $store->loyaltyRewards()->where('is_active', true)->orderBy('points_cost')->get()
            : collect();

        // Voucher hasil tukar poin yang belum dipakai — kasir perlu kodenya untuk dipakai di POS.
        $unusedVouchers = $customer->redemptions()
            ->whereNotNull('voucher_code')
            ->whereNull('used_at')
            ->where('status', '!=', 'cancelled')
            ->latest()
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'code' => $r->voucher_code,
                'reward_name' => $r->reward_name,
                'voucher_value' => (float) $r->voucher_value,
                'created_at' => $r->created_at?->toIso8601String(),
            ]);

        // Piutang pelanggan ini
        $receivables = $customer->transactions()
            ->where('status', 'completed')
            ->whereIn('payment_status', ['partial', 'unpaid'])
            ->orderBy('debt_due_at', 'asc')
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'transaction_number' => $t->transaction_number,
                'total_amount' => (float) $t->total_amount,
                'amount_paid' => (float) $t->amount_paid,
                'outstanding' => round((float) $t->total_amount - (float) $t->amount_paid, 2),
                'payment_status' => $t->payment_status,
                'debt_due_at' => $t->debt_due_at?->toDateString(),
                'created_at' => $t->created_at->toDateTimeString(),
                'is_overdue' => $t->debt_due_at && $t->debt_due_at->isPast(),
            ]);

        $totalOutstanding = $receivables->sum('outstanding');

        return Inertia::render('Customers/Show', [
            'customer' => $customer,
            'transactions' => $transactions,
            'loyalty' => [
                'enabled' => $loyaltyEnabled,
                'points_balance' => (int) $customer->points_balance,
                'points_earned_total' => (int) $customer->points_earned_total,
                'points_redeemed_total' => (int) $customer->points_redeemed_total,
                'history' => $pointHistory,
                'rewards' => $availableRewards,
                'vouchers' => $unusedVouchers,
            ],
            'receivables' => $receivables->values(),
            'totalOutstanding' => round($totalOutstanding, 2),
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $customer = $store->customers()->findOrFail($id);

        return Inertia::render('Customers/Edit', [
            'customer' => $customer,
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'currency' => $store->currency,
            ],
            'wholesaleEnabled' => (bool) ($store->settings['wholesale_enabled'] ?? false),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $customer = $store->customers()->findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'customer_type' => 'nullable|in:ecer,grosir',
            'date_of_birth' => 'nullable|date',
        ]);

        $customer->update([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->phone,
            'address' => $request->address,
            'customer_type' => ($store->settings['wholesale_enabled'] ?? false) && $request->customer_type === 'grosir' ? 'grosir' : 'ecer',
            'date_of_birth' => $request->date_of_birth ?: null,
        ]);

        return redirect()->route('customers.index')
            ->with('success', 'Pelanggan berhasil diperbarui.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $customer = $store->customers()->findOrFail($id);

        // Check if customer has transactions
        if ($customer->transactions()->count() > 0) {
            return redirect()->route('customers.index')
                ->with('error', 'Tidak dapat menghapus pelanggan yang memiliki riwayat transaksi.');
        }

        $customer->delete();

        return redirect()->route('customers.index')
            ->with('success', 'Pelanggan berhasil dihapus.');
    }

    /**
     * Pencarian pelanggan cepat untuk POS (JSON).
     */
    public function search(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return response()->json(['customers' => []]);
        }

        $q = trim($request->input('q', ''));
        if (strlen($q) < 2) {
            return response()->json(['customers' => []]);
        }

        $customers = $store->customers()
            ->where(function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%");
            })
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'phone']);

        return response()->json(['customers' => $customers]);
    }

    /**
     * Pendaftaran pelanggan baru secara instan dari halaman POS (JSON).
     * Digunakan saat kasir menjumpai pelanggan yang belum terdaftar
     * pada proses penjualan kredit, tanpa meninggalkan halaman penjualan.
     */
    public function quickStore(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return response()->json(['message' => 'Toko tidak ditemukan.'], 422);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
        ]);

        StorePlanLimits::assertCanCreateCustomer($store);

        $customer = $store->customers()->create([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'customer_type' => 'ecer',
        ]);

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
            ],
        ], 201);
    }
}
