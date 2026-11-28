<?php

use App\Models\RoleMenuPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Role 'courier' (label: Kurir): hanya membuka halaman Tugas Antar (/kurir) untuk
 * melihat alamat tujuan, menandai "Sampai", dan mengunggah foto bukti paket diterima.
 *
 * - MySQL: enum users.role & store_user.role diperluas via ALTER TABLE.
 * - SQLite (test): store_user dibuat ulang (pola sama dengan migrasi role staff).
 * - Hak akses menu bawaan: hanya 'courier'.
 * - delivery_orders: foto bukti terima + siapa yang menandai sampai.
 */
return new class extends Migration
{
    private const ROLES = ['admin', 'manager', 'cashier', 'kitchen', 'warehouse', 'owner', 'barber', 'staff', 'courier'];

    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            $enum = implode("','", self::ROLES);
            DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('{$enum}') NOT NULL DEFAULT 'cashier'");
            DB::statement("ALTER TABLE store_user MODIFY COLUMN role ENUM('{$enum}') NOT NULL DEFAULT 'cashier'");
        } elseif ($driver === 'sqlite') {
            $rows = DB::table('store_user')->get();

            Schema::drop('store_user');

            Schema::create('store_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->enum('role', self::ROLES)->default('cashier');
                $table->timestamps();

                $table->unique(['store_id', 'user_id']);
                $table->index(['user_id', 'store_id']);
            });

            foreach ($rows as $row) {
                DB::table('store_user')->insert((array) $row);
            }
        }

        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->string('proof_photo_path')->nullable()->after('notes');
            $table->foreignId('delivered_by_user_id')->nullable()->after('proof_photo_path')->constrained('users')->nullOnDelete();
            $table->index(['store_id', 'courier_user_id', 'status']);
        });

        RoleMenuPermission::query()->where('role', 'courier')->delete();
        RoleMenuPermission::create(['role' => 'courier', 'menu_key' => 'courier']);
    }

    public function down(): void
    {
        RoleMenuPermission::query()->where('role', 'courier')->delete();
        RoleMenuPermission::query()->where('menu_key', 'courier')->delete();

        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'courier_user_id', 'status']);
            $table->dropConstrainedForeignId('delivered_by_user_id');
            $table->dropColumn('proof_photo_path');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            $enum = implode("','", array_filter(self::ROLES, fn (string $role) => $role !== 'courier'));
            DB::statement('UPDATE users SET role = \'cashier\' WHERE role = \'courier\'');
            DB::statement('UPDATE store_user SET role = \'cashier\' WHERE role = \'courier\'');
            DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('{$enum}') NOT NULL DEFAULT 'cashier'");
            DB::statement("ALTER TABLE store_user MODIFY COLUMN role ENUM('{$enum}') NOT NULL DEFAULT 'cashier'");
        }

        // SQLite: tidak perlu rollback, hanya lingkungan test.
    }
};
