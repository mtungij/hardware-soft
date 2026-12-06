<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class PosCatalog
{
    public static function products(User $user, bool $withConversions = true): Builder
    {
        // The owner's global scope bypass still applies outside POS.
        $company = fn ($query) => $query->where($query->qualifyColumn('company_id'), $user->company_id);

        return BranchAccess::scopeAccessibleToUser(Product::query(), $user)
            ->whereHas('unit', $company)
            ->where(fn ($query) => $query->whereNull('selling_unit_id')->orWhereHas('sellingUnit', $company))
            ->where(fn ($query) => $query->whereNull('product_size_id')->orWhereHas('size', $company))
            ->with([
                'category' => $company,
                'measurementType',
                'unit' => $company,
                'sellingUnit' => $company,
                'size' => $company,
            ])->when($withConversions, fn ($query) => $query->with([
                'unitConversions' => fn ($query) => $company($query)->whereHas('unit', $company),
                'unitConversions.unit' => $company,
            ]));
    }

    public static function customers(User $user, int $branch): Builder
    {
        return BranchAccess::scopeAccessibleToUser(Customer::query(), $user)
            ->where('branch_id', $branch)->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('is_system_customer')->orWhere('is_system_customer', false));
    }
}
