<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Cakupan laporan yang dipakai bersama controller laporan: outlet yang boleh dilihat,
 * rentang tanggal, dan syarat modul akuntansi.
 */
trait ResolvesReportScope
{
    /**
     * Resolve store IDs untuk laporan.
     * Owner bisa pilih outlet tertentu atau semua outlet.
     * Role lain hanya lihat store aktif saja.
     */
    private function resolveStoreIds(User $user, Request $request): array
    {
        $store = $user->store;
        if (! $store) {
            return [];
        }

        // Owner bisa pilih outlet tertentu atau konsolidasi semua outlet.
        if ($user->isOwner()) {
            $owned = $user->stores()->pluck('stores.id')->toArray();

            $storeId = $request->integer('store_id');
            if ($storeId && in_array($storeId, $owned, true)) {
                return [$storeId];
            }

            // Tanpa store_id: konsolidasi seluruh outlet milik owner.
            return $owned;
        }

        return [$store->id];
    }
}
