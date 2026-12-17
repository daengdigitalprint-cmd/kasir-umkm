<?php

namespace App\Http\Middleware;

use App\Models\QueueEntry;
use App\Models\Store;
use App\Models\User;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Attendance\Support\AttendanceSettings;
use App\Services\AttendancePayrollAddOnService;
use App\Services\TrialService;
use App\Support\Accounting\AccountingFeatures;
use App\Support\Accounting\AccountingPeriodGuard;
use App\Support\BarbershopFeatures;
use App\Support\FnBFeatures;
use App\Support\LaundryFeatures;
use App\Support\PharmacyFeatures;
use App\Support\PlanModules;
use App\Support\ProductDiscountFeatures;
use App\Support\StockAdjustmentApproval;
use App\Support\StoreLocationType;
use App\Support\StorePlanLimits;
use App\Support\UiMode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        $user = $request->user();

        // Resolve active store with fallback to first accessible store
        $activeStore = null;
        if ($user) {
            $activeStore = $user->store;
            if (! $activeStore) {
                $activeStore = $user->stores()->first();
            }
        }

        // Semua nilai yang butuh query dibungkus closure: Inertia baru menghitungnya saat
        // halaman dirender. Request yang tidak merender halaman (endpoint JSON kasir, redirect,
        // partial reload tanpa prop ini) tidak lagi membayar belasan query yang tak terpakai.
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
                'status' => fn () => $request->session()->get('status'),
                'show_product_modal' => fn () => $request->session()->get('show_product_modal'),
                'new_store_checklist' => fn () => $request->session()->get('new_store_checklist'),
                // Peristiwa analitik sekali tayang (mis. 'sign_up' setelah daftar) untuk dataLayer GTM.
                'analytics_event' => fn () => $request->session()->get('analytics_event'),
            ],
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $user,
                'active_role' => fn () => $user?->getRoleForActiveStore(),
            ],
            'abilities' => fn () => [
                'backoffice' => $user?->canAccessBackOffice() ?? false,
                'inventory' => $user?->canAccessInventory() ?? false,
                'stock_adjustment' => $user?->canAccessStockAdjustment() ?? false,
                'pos' => $user?->canUsePointOfSale() ?? false,
                'cashier' => $user?->isCashier() ?? false,
                'manage_store_settings' => $user?->canManageStoreSettings() ?? false,
                // Pengelola SDM (absensi & gaji): owner, admin, manajer — sama dengan otorisasi server.
                'manage_hr' => $user ? ($user->isSuperAdmin() || in_array($user->getRoleForActiveStore(), ['admin', 'manager', 'owner'], true)) : false,
                'owner' => $user?->canAccessOwnerPanel() ?? false,
                // HPP, biaya rata-rata, nilai stok: hanya pengelola (lihat App\Support\CostVisibility).
                'view_cost' => \App\Support\CostVisibility::canSee($user),
            ],
            'allowed_menus' => fn () => $user?->allowedMenus() ?? [],
            'fnb_enabled' => fn () => $activeStore ? FnBFeatures::enabled($activeStore) : false,
            'pharmacy_enabled' => fn () => $activeStore ? PharmacyFeatures::enabled($activeStore) : false,
            'laundry_enabled' => fn () => $activeStore ? LaundryFeatures::enabled($activeStore) : false,
            'barbershop_enabled' => fn () => $activeStore ? BarbershopFeatures::enabled($activeStore) : false,
            'fish_enabled' => fn () => \App\Support\FishFeatures::enabled($activeStore),
            'attendance_enabled' => fn () => $activeStore ? AttendanceSettings::enabled($activeStore) : false,
            'attendance_settings' => fn () => $activeStore ? AttendanceSettings::forFrontend($activeStore) : null,
            'payroll_enabled' => fn () => $activeStore ? AttendancePayrollAddOnService::isPurchased($activeStore) : false,
            // F10 Pesanan Antar mandiri (menu Pengantaran).
            'delivery_enabled' => fn () => \App\Support\DeliveryFeatures::enabled($activeStore),
            // Layar Pelanggan (menu disembunyikan sampai dinyalakan di Pengaturan → Fitur).
            'customer_display_enabled' => fn () => \App\Support\CustomerDisplay::enabled($activeStore),
            // F8 Saran Menu (menu disembunyikan sampai dinyalakan).
            'upsell_enabled' => fn () => \App\Support\UpsellSuggestions::enabled($activeStore),
            // Kartu stempel digital (menu & pilih pelanggan di kasir muncul saat dinyalakan).
            'stamp_card_enabled' => fn () => \App\Support\StampCardSettings::enabled($activeStore),
            // Gudang Pusat Pro (Permintaan Stok, Pantau Stok) — add-on per grup usaha.
            'central_kitchen_enabled' => fn () => \App\Support\CentralKitchenModule::enabled($activeStore),
            // Badge menu Permintaan Stok: permintaan masuk yang menunggu disetujui.
            'pending_stock_requests' => fn () => $activeStore && \App\Support\CentralKitchenModule::enabled($activeStore)
                ? \App\Models\StockRequest::query()->where('to_store_id', $activeStore->id)->where('status', 'requested')->count()
                : 0,
            // Badge menu Transfer stok: kiriman antar outlet yang menunggu diterima di toko aktif.
            'incoming_transfer_count' => fn () => $activeStore
                ? \App\Models\StockTransfer::query()->where('to_store_id', $activeStore->id)->where('status', 'sent')->count()
                : 0,
            // Badge menu SDM: pengajuan cuti/lembur yang menunggu persetujuan (hanya untuk back-office).
            'pending_hr_requests' => fn () => $this->pendingHrRequests($user, $activeStore),
            // Saklar modul berbayar selalu lewat PlanModules::settingOn (mati bila dikunci paket Gratis).
            'recipes_enabled' => fn () => PlanModules::settingOn($activeStore, 'recipes_enabled'),
            'productions_enabled' => fn () => PlanModules::settingOn($activeStore, 'productions_enabled'),
            'kitchen_queue_enabled' => fn () => PlanModules::settingOn($activeStore, 'kitchen_queue_enabled'),
            'queue_module_enabled' => $activeStore
                ? (bool) ($activeStore->settings['queue_module_enabled'] ?? false)
                : false,
            'scan_meja_enabled' => fn () => PlanModules::settingOn($activeStore, 'scan_meja_enabled'),
            'accounting_enabled' => fn () => $activeStore ? AccountingFeatures::enabled($activeStore) : false,
            'receivables_enabled' => fn () => PlanModules::settingOn($activeStore, 'receivables_enabled'),
            'product_discount_enabled' => fn () => ProductDiscountFeatures::enabled($activeStore),
            'ai_chat_enabled' => fn () => $activeStore ? PlanModules::settingOn($activeStore, 'ai_chat_enabled') : true,
            // Menu & saklar yang dikunci paket Gratis (ditampilkan nonaktif dengan ajakan upgrade).
            'plan_locked_menus' => fn () => ($user && $activeStore) ? PlanModules::lockedMenus($activeStore) : [],
            // Trial Pro (pola reverse trial): status, sisa hari, pesan yang belum dibaca. Hanya pemilik/admin.
            'trial' => fn () => ($user && $activeStore && $user->canManageStoreSettings()) ? TrialService::payload($activeStore) : null,
            // Selama trial, menu berbayar diberi lencana "Pro" agar pengguna tahu apa yang akan dikunci nanti.
            'plan_pro_menus' => fn () => ($activeStore && $activeStore->pro_trial_active)
                ? array_values(array_unique(array_merge(...array_values(array_map(fn (array $m) => $m['menus'], PlanModules::MODULES)))))
                : [],
            'plan_locked_settings' => fn () => ($user && $activeStore)
                ? array_values(array_filter(
                    array_map(fn (array $m) => $m['setting'] ?? null, PlanModules::MODULES),
                    fn (?string $key) => $key !== null && PlanModules::settingLocked($activeStore, $key),
                ))
                : [],
            'pending_queue_count' => fn () => $activeStore && ($activeStore->settings['queue_module_enabled'] ?? false)
                ? QueueEntry::where('store_id', $activeStore->id)
                    ->whereNull('transaction_id')
                    ->where('status', 'waiting')
                    ->whereBetween('created_at', [today(), today()->endOfDay()])
                    ->count()
                : 0,
            'pending_kitchen_order_count' => fn () => $activeStore && PlanModules::settingOn($activeStore, 'kitchen_queue_enabled')
                ? QueueEntry::where('store_id', $activeStore->id)
                    ->whereNotNull('transaction_id')
                    ->where('status', 'waiting')
                    ->whereBetween('created_at', [today(), today()->endOfDay()])
                    ->count()
                : 0,
            'pending_table_order_count' => fn () => $activeStore && PlanModules::settingOn($activeStore, 'scan_meja_enabled')
                ? \App\Support\TableOrders::pendingCount($activeStore->id)
                : 0,
            // Pesanan dari tautan pesan antar yang menunggu diterima/ditolak kasir.
            'pending_delivery_order_count' => fn () => $activeStore && \App\Support\DeliveryFeatures::enabled($activeStore)
                ? \App\Support\DeliveryFeatures::pendingSelfOrderCount($activeStore)
                : 0,
            // Pesanan meja yang sudah diterima tetapi belum dibayar (bukan Open Bill POS).
            'unpaid_table_order_count' => fn () => $activeStore && PlanModules::settingOn($activeStore, 'scan_meja_enabled')
                ? \App\Support\TableOrders::unpaidCount($activeStore->id)
                : 0,
            'location_type' => fn () => $activeStore
                ? StoreLocationType::of($activeStore)
                : 'outlet',
            'direct_stock_edit' => fn () => $activeStore
                ? StockAdjustmentApproval::directStockEdit($activeStore)
                : false,
            // Mode tampilan: 'simple' menyaring sidebar ke menu inti (lihat App\Support\UiMode).
            'ui_mode' => fn () => UiMode::of($activeStore),
            'simple_visible_menus' => fn () => ($user && $activeStore && UiMode::isSimple($activeStore))
                ? UiMode::visibleMenus($activeStore)
                : [],
            'accessible_stores' => fn () => $user ? $this->accessibleStores($user) : [],
            'subscription' => fn () => ($user && $activeStore) ? $this->subscriptionData($activeStore) : null,
            'plan_limits' => fn () => ($user && $activeStore) ? $this->planLimits($activeStore) : null,
            'can_access_activity_logs' => fn () => $user ? $user->canAccessActivityLogs() : false,
            'can_use_ai_assistant' => fn () => $user
                ? (($activeStore === null || PlanModules::settingOn($activeStore, 'ai_chat_enabled'))
                    && ($user->isSuperAdmin() || $user->isAdmin() || $user->isManager() || $user->isCashier() || $user->isOwner()))
                : false,
            'can_manage_ai_settings' => fn () => $user ? ($user->isSuperAdmin() || $user->isAdmin()) : false,
            'cashier_login_mode' => $activeStore
                ? ($activeStore->cashier_login_mode ?? 'email')
                : 'email',
            'active_cashier' => $user ? $request->session()->get('active_cashier') : null,
            // Banner pengingat tutup buku: periode lampau yang masih terbuka
            // (hanya dihitung untuk user backoffice agar POS ringan).
            'unclosed_period_reminders' => fn () => ($user && $activeStore && $user->canAccessBackOffice())
                ? AccountingPeriodGuard::unclosedPastPeriods($activeStore)
                    ->map(fn ($period) => [
                        'id' => $period->id,
                        'name' => $period->name,
                        'end_date' => $period->end_date->toDateString(),
                    ])
                    ->values()
                    ->all()
                : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Lencana menu Afiliasi di panel super admin: permintaan pencairan yang menunggu transfer.
            'pending_affiliate_payouts' => fn () => $user?->isSuperAdmin()
                ? (int) rescue(fn () => \App\Models\AffiliatePayout::requested()->count(), 0, false)
                : 0,
            // Lencana menu Bot WhatsApp: percakapan yang diserahkan bot ke admin.
            'sales_bot_attention' => fn () => $user?->isSuperAdmin()
                ? (int) rescue(fn () => \App\Models\WaContact::query()->where('needs_human', true)->count(), 0, false)
                : 0,
            'csrf_token' => csrf_token(),
            'app_url' => config('app.url'),
        ];
    }

    /**
     * Toko yang bisa dibuka pengguna (pemilih toko di sidebar).
     *
     * @return list<array{id: int, name: string, slug: string, organization_id: int|null, organization_name: string|null}>
     */
    private function accessibleStores(User $user): array
    {
        $stores = $user->isSuperAdmin()
            ? Store::query()
                ->with(['organization:id,name'])
                ->orderBy('name')
                ->select(['id', 'organization_id', 'name', 'slug'])
                ->limit(400)
                ->get()
            : $user->stores()
                ->with(['organization:id,name'])
                ->orderBy('stores.name')
                ->get();

        return $stores
            ->map(fn (Store $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'slug' => $s->slug,
                'organization_id' => $s->organization_id,
                'organization_name' => $s->organization?->name,
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function subscriptionData(Store $store): array
    {
        $store->loadMissing('subscriptionPlan');
        $plan = StorePlanLimits::planForDisplay($store);
        $daysRemaining = $store->getDaysRemaining();
        $starterFree = StorePlanLimits::isStarterFreePlan($plan) && $store->is_subscription_active;

        return [
            'is_active' => $store->isSubscriptionActive(),
            'days_remaining' => $starterFree ? null : $daysRemaining,
            'subscription_end' => $store->subscription_end?->toISOString(),
            'starter_free' => $starterFree,
            'status' => ! $store->is_subscription_active ? 'inactive'
                : ($starterFree ? 'active'
                : (! $store->subscription_end ? 'unlimited'
                : ($daysRemaining <= 0 ? 'expired'
                : ($daysRemaining <= 7 ? 'expiring' : 'active')))),
            'has_pending_payment' => $store->subscriptionPayments()->where('status', 'pending')->exists(),
        ];
    }

    /** @return array<string, mixed> */
    private function planLimits(Store $store): array
    {
        $store->loadMissing('subscriptionPlan');
        $plan = StorePlanLimits::planForDisplay($store);

        return [
            'plan_name' => $plan?->name,
            'plan_slug' => $plan?->slug,
            'max_products' => $plan?->max_products,
            'max_customers' => $plan?->max_customers,
            'products_count' => $store->displayProductsCount(),
            'customers_count' => $store->displayCustomersCount(),
            'allows_advanced_retail' => StorePlanLimits::allowsAdvancedRetailFeatures($store),
        ];
    }

    /**
     * Pengajuan cuti/lembur yang menunggu persetujuan.
     * `leave`/`overtime` = outlet aktif; `others` = outlet lain yang juga dikelola user
     * (owner multi-outlet), supaya pengajuan di outlet lain tidak terlewat.
     *
     * @return array{leave: int, overtime: int, total: int, others: list<array{id: int, name: string, leave: int, overtime: int}>}
     */
    private function pendingHrRequests(?User $user, ?Store $store): array
    {
        $empty = ['leave' => 0, 'overtime' => 0, 'total' => 0, 'others' => []];
        if (! $user || ! $store || ! $user->canAccessBackOffice()) {
            return $empty;
        }

        $stores = $user->isSuperAdmin()
            ? collect([$store])
            : $user->stores()->wherePivotIn('role', ['admin', 'manager', 'owner'])->where('stores.is_active', true)->get();
        if (! $stores->contains('id', $store->id)) {
            $stores->push($store);
        }
        // Pakai instance toko aktif (relasinya sudah termuat) dan muat grup usaha outlet lain
        // sekaligus: AttendanceSettings::enabled() membaca organization tiap outlet.
        $stores = (new \Illuminate\Database\Eloquent\Collection($stores->map(fn (Store $s) => $s->is($store) ? $store : $s)->all()))
            ->loadMissing('organization');
        $stores = $stores->filter(fn (Store $s) => AttendanceSettings::enabled($s))->keyBy('id');
        if ($stores->isEmpty()) {
            return $empty;
        }

        $ids = $stores->keys()->all();
        $leave = LeaveRequest::query()->whereIn('store_id', $ids)->where('status', 'pending')
            ->selectRaw('store_id, COUNT(*) as n')->groupBy('store_id')->pluck('n', 'store_id');
        $overtime = OvertimeRequest::query()->whereIn('store_id', $ids)->where('status', 'pending')
            ->selectRaw('store_id, COUNT(*) as n')->groupBy('store_id')->pluck('n', 'store_id');

        $others = $stores->except($store->id)
            ->map(fn (Store $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'leave' => (int) ($leave[$s->id] ?? 0),
                'overtime' => (int) ($overtime[$s->id] ?? 0),
            ])
            ->filter(fn (array $row) => $row['leave'] + $row['overtime'] > 0)
            ->values()
            ->all();

        return [
            'leave' => (int) ($leave[$store->id] ?? 0),
            'overtime' => (int) ($overtime[$store->id] ?? 0),
            'total' => (int) ($leave->sum() + $overtime->sum()),
            'others' => $others,
        ];
    }
}
