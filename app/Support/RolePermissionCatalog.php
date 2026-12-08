<?php

namespace App\Support;

use App\Models\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class RolePermissionCatalog
{
    public static function groups(): Collection
    {
        return Permission::query()->where('guard_name', 'web')->where('name', '!=', 'view sales')->orderBy('name')->get()
            ->reject(fn ($permission) => ! CompanyFeatures::manufacturingEnabled() && ManufacturingRoleAccess::permission($permission->name))
            ->groupBy(fn ($permission) => self::module($permission->name))->sortKeys();
    }

    public static function selection(Role $role): Collection
    {
        $grants = $role->permissions->pluck('name');

        return $grants->reject(fn (string $name) => $name === 'view sales')
            ->when($grants->contains('view sales') && ! $role->legacy_sales_view_disabled,
                fn (Collection $names) => $names->push('sales.view'))
            ->unique()->values();
    }

    public static function module(string $name): string
    {
        return match (true) {
            str_starts_with($name, 'production.') => 'Production',
            str_starts_with($name, 'quotations.'), str_starts_with($name, 'sales_orders.'), $name === 'print receipt' => 'Sales / POS',
            str_ends_with($name, ' expenses') => 'Expenses',
            str_contains($name, 'report'), str_contains($name, 'export'), str_contains($name, 'print') => 'Reports',
            str_contains($name, 'dashboard') => 'Dashboard',
            str_contains($name, 'sale'), str_contains($name, 'pos') => 'Sales / POS',
            str_contains($name, 'purchase'), str_contains($name, 'supplier') => 'Purchases',
            str_contains($name, 'stock'), str_contains($name, 'inventory'), str_contains($name, 'goods receipt') => 'Warehouse / Stock',
            str_contains($name, 'product'), str_contains($name, 'categor'), str_contains($name, 'unit') => 'Products',
            str_contains($name, 'customer') => 'Customers',
            str_contains($name, 'accounting'), str_contains($name, 'expense'), str_contains($name, 'cashbook'), str_contains($name, 'profit') => 'Accounting',
            str_contains($name, 'user'), str_contains($name, 'role') => 'Users',
            default => 'Settings & Other',
        };
    }

    public static function label(string $name): string
    {
        if (str_starts_with($name, 'sales_orders.')) {
            return __('sales_orders.permissions.'.substr($name, strlen('sales_orders.')));
        }
        if (str_starts_with($name, 'sms.')) {
            return __('sms.permissions.'.str_replace('.', '_', substr($name, 4)));
        }
        if ($name === 'sales.discount') {
            return __('permissions.apply_discount');
        }
        if ($name === 'sales.cancel') {
            return __('roles.cancel_sales');
        }
        $key = 'permissions.p_'.substr(sha1($name), 0, 12);

        return Lang::has($key, app()->getLocale(), false)
            ? __($key) : Str::headline(str_replace('.', ' ', $name));
    }
}
