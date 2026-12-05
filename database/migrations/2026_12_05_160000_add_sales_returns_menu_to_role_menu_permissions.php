<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menu Retur penjualan belum pernah masuk hak akses bawaan, jadi tersembunyi untuk semua role.
     * Role yang sudah boleh membuka Retur pembelian (pemilik, admin, manager) kini juga boleh
     * membuka Retur penjualan. Toko yang menyimpan pengaturan menu sendiri tidak diubah.
     */
    public function up(): void
    {
        $roles = DB::table('role_menu_permissions')
            ->where('menu_key', 'purchase_returns')
            ->whereIn('role', ['owner', 'admin', 'manager']) // rute sales-returns khusus back-office
            ->pluck('role')
            ->unique()
            ->all();

        foreach ($roles as $role) {
            DB::table('role_menu_permissions')->updateOrInsert(
                ['role' => $role, 'menu_key' => 'sales_returns'],
                ['created_at' => now(), 'updated_at' => now()],
            );
        }

        \App\Models\RoleMenuPermission::flushMenuCache();
    }

    public function down(): void
    {
        DB::table('role_menu_permissions')
            ->where('menu_key', 'sales_returns')
            ->delete();

        \App\Models\RoleMenuPermission::flushMenuCache();
    }
};
