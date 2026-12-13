<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'business_type',
        'password',
        'store_id',
        'role',
        'is_active',
        'is_super_admin',
        'cashier_pin_hash',
        'cashier_pin_set_at',
        'can_login_pos',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_super_admin' => 'boolean',
            'can_login_pos' => 'boolean',
            'cashier_pin_set_at' => 'datetime',
        ];
    }

    public function hasCashierPin(): bool
    {
        return ! empty($this->cashier_pin_hash);
    }

    /**
     * Akun karyawan tanpa email: masuk hanya lewat PIN di perangkat kasir toko.
     * Kolom email wajib & unik, jadi diisi alamat internal ber-TLD .invalid
     * (RFC 2606) yang tidak pernah bisa menerima email.
     */
    public const PIN_ONLY_EMAIL_DOMAIN = 'pin.kasirumkm.invalid';

    /** Peran yang boleh dibuat sebagai akun PIN (tanpa email). */
    public const PIN_ONLY_ROLES = ['cashier', 'kitchen', 'warehouse', 'barber', 'staff', 'courier'];

    /** Peran Karyawan: karyawan biasa yang hanya memakai Absensi. */
    public const STAFF_ROLE = 'staff';

    /** Peran Kurir: hanya membuka Tugas Antar (/kurir). */
    public const COURIER_ROLE = 'courier';

    public static function pinOnlyEmailFor(int $storeId): string
    {
        return 'staf-'.$storeId.'-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(12)).'@'.self::PIN_ONLY_EMAIL_DOMAIN;
    }

    public function isPinOnly(): bool
    {
        return str_ends_with((string) $this->email, '@'.self::PIN_ONLY_EMAIL_DOMAIN);
    }

    public function verifyCashierPin(string $pin): bool
    {
        if (! $this->hasCashierPin()) {
            return false;
        }

        return \Illuminate\Support\Facades\Hash::check($pin, $this->cashier_pin_hash);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /** Semua toko yang dapat diakses pengguna (multi-outlet). */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_user')
            ->withPivot(['role'])
            ->withTimestamps();
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /** Keanggotaan program afiliasi (null bila bukan afiliator). */
    public function affiliate(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Affiliate::class);
    }

    /** Afiliator yang tidak punya toko: areanya hanya /afiliasi. */
    public function isAffiliateOnly(): bool
    {
        return ! $this->store_id && ! $this->stores()->exists() && $this->affiliate()->exists();
    }

    public function cashShifts()
    {
        return $this->hasMany(CashShift::class);
    }

    public function isAdmin()
    {
        return $this->getRoleForActiveStore() === 'admin';
    }

    public function isManager()
    {
        return $this->getRoleForActiveStore() === 'manager';
    }

    public function isCashier()
    {
        return $this->getRoleForActiveStore() === 'cashier';
    }

    public function isWarehouseStaff(): bool
    {
        return $this->getRoleForActiveStore() === 'warehouse';
    }

    public function isKitchenStaff(): bool
    {
        return $this->getRoleForActiveStore() === 'kitchen';
    }

    /** Karyawan biasa: hanya Absensi (absen, riwayat, pengajuan, slip gaji sendiri). */
    public function isStaff(): bool
    {
        return $this->getRoleForActiveStore() === self::STAFF_ROLE;
    }

    /** Kurir toko: melihat tugas antar, menandai sampai, dan mengunggah bukti terima. */
    public function isCourier(): bool
    {
        return $this->getRoleForActiveStore() === self::COURIER_ROLE;
    }

    /** Teknisi barbershop / salon. */
    public function isBarber(): bool
    {
        return $this->getRoleForActiveStore() === 'barber';
    }

    /** Semua teknisi (role barber) aktif di satu toko. */
    public static function barbersForStore(Store|int $store): \Illuminate\Database\Eloquent\Collection
    {
        $storeId = $store instanceof Store ? $store->id : $store;

        return static::query()
            ->where('is_active', true)
            ->where(function ($query) use ($storeId) {
                $query->whereHas(
                    'stores',
                    fn ($q) => $q->where('stores.id', $storeId)->where('store_user.role', 'barber')
                )->orWhere(function ($q) use ($storeId) {
                    $q->where('role', 'barber')->where('store_id', $storeId);
                });
            })
            ->orderBy('name')
            ->get();
    }

    public function isOwner(): bool
    {
        $activeRole = $this->getRoleForActiveStore();
        if ($activeRole === 'owner') {
            return true;
        }

        // Cek apakah user punya role owner di salah satu store-nya (pivot table).
        // Di-memo: dipanggil lewat canAccessBackOffice/canAccessInventory/dst. belasan kali per request.
        return $this->ownsAnyStoreMemo ??= $this->stores()->wherePivot('role', 'owner')->exists();
    }

    /** Owner — akses panel owner (monitoring, laporan lintas outlet). */
    public function canAccessOwnerPanel(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isOwner();
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    /** Admin toko atau manajer — laporan, diskon, pelanggan, dan modul “komersial” penuh. */
    public function canAccessBackOffice(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isAdmin() || $this->isManager() || $this->isOwner();
    }

    /** Admin gudang + manajer + admin — stok, produk, pembelian, transfer (Fase F3). */
    public function canAccessInventory(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isAdmin() || $this->isManager() || $this->isWarehouseStaff() || $this->isOwner();
    }

    /** Menu Penyesuaian stok — peran inventory + kasir. */
    public function canAccessStockAdjustment(): bool
    {
        return $this->canAccessInventory() || $this->isCashier();
    }

    /** Kasir, manajer, admin, super admin, owner — POS & shift (bukan admin gudang). */
    public function canUsePointOfSale(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isAdmin() || $this->isManager() || $this->isCashier() || $this->isOwner();
    }

    /**
     * Admin toko atau pemilik usaha — pengaturan toko, PPN, tim & akses, data sensitif.
     *
     * Owner hanya untuk toko yang SEDANG AKTIF (peran di toko itu = owner), bukan isOwner()
     * yang juga benar bila menjadi owner di toko lain: owner toko A yang membuka toko B
     * sebagai kasir tidak boleh mendapat hak kelola toko B.
     */
    public function canManageStoreSettings(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->isAdmin() || $this->getRoleForActiveStore() === 'owner';
    }

    /** Daftar menu_key yang diizinkan untuk role user ini. */
    public function allowedMenus(): array
    {
        if ($this->isSuperAdmin()) {
            return RoleMenuPermission::allMenuKeys();
        }

        // Gunakan role dari store yang sedang aktif jika ada
        $effectiveRole = $this->getRoleForActiveStore();

        return RoleMenuPermission::allowedMenus($effectiveRole, $this->store);
    }

    /**
     * Dapatkan role user untuk store yang sedang aktif.
     * Jika user punya store aktif (store_id), ambil role dari pivot table.
     * Jika tidak, gunakan role global dari kolom users.role.
     */
    /**
     * Cache role per store_id selama umur instance (satu request).
     * Method ini dipanggil belasan kali per request (isAdmin, isCashier, abilities, menu),
     * tanpa memo setiap panggilan = 1 query ke pivot store_user.
     *
     * @var array<string, string>
     */
    private array $activeRoleMemo = [];

    /** Memo "owner di salah satu toko" selama umur instance (satu request); lihat isOwner(). */
    private ?bool $ownsAnyStoreMemo = null;

    /** Kosongkan memo role (panggil setelah pivot role/store aktif diubah di request yang sama). */
    public function forgetActiveRoleMemo(): static
    {
        $this->activeRoleMemo = [];
        $this->ownsAnyStoreMemo = null;

        return $this;
    }

    public function refresh()
    {
        $this->activeRoleMemo = [];
        $this->ownsAnyStoreMemo = null;

        return parent::refresh();
    }

    public function getRoleForActiveStore(): string
    {
        $memoKey = (string) ($this->store_id ?? '-').'|'.($this->role ?? '');

        return $this->activeRoleMemo[$memoKey] ??= $this->resolveRoleForActiveStore();
    }

    private function resolveRoleForActiveStore(): string
    {
        $storeQuery = $this->stores();
        if ($this->store_id) {
            $storeQuery->where('stores.id', $this->store_id);
        }
        $store = $storeQuery->first();

        if ($store) {
            if ($store && $store->pivot && $store->pivot->role) {
                return $store->pivot->role;
            }
        }

        // Fallback ke role global
        return $this->role ?? 'cashier';
    }

    /** Cek apakah user boleh akses menu_key tertentu. */
    public function canAccessMenu(string $menuKey): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($menuKey, $this->allowedMenus(), true);
    }

    public function isMemberOfStore(Store|int $store): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $storeId = $store instanceof Store ? $store->id : $store;

        return $this->stores()->where('stores.id', $storeId)->exists();
    }

    /**
     * Berikan akses owner ke semua outlet dalam satu organization (grup usaha).
     * Digunakan saat role owner di-assign: user otomatis dapat mengelola semua outlet grup.
     */
    public function attachAsOwnerToAllStoresInOrganization(Store $store): void
    {
        if (! $store->organization_id) {
            return;
        }

        $storeIds = $store->organization->stores()->pluck('stores.id')->all();

        if (empty($storeIds)) {
            return;
        }

        // updateOrInsert memastikan role selalu 'owner' (termasuk menimpa pivot yang sudah ada)
        foreach ($storeIds as $storeId) {
            \Illuminate\Support\Facades\DB::table('store_user')->updateOrInsert(
                [
                    'store_id' => $storeId,
                    'user_id' => $this->id,
                ],
                [
                    'role' => 'owner',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    /**
     * Cek apakah user boleh akses log aktivitas.
     * Hanya admin dan owner yang bisa melihat log.
     */
    public function canAccessActivityLogs(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $role = $this->getRoleForActiveStore();

        return in_array($role, ['admin', 'owner'], true);
    }
}
