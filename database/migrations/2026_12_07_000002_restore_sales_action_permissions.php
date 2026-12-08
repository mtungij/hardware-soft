<?php

use App\Support\SalesOrderPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'legacy_sales_view_disabled')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->boolean('legacy_sales_view_disabled')->default(false);
            });
        }

        $now = now();
        DB::table('permissions')->insertOrIgnore(array_map(
            fn (string $name) => ['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now],
            ['sales.view', ...SalesOrderPermissions::DEFAULTS, 'sales_orders.delete'],
        ));
        DB::table('role_has_permissions')->insertOrIgnoreUsing(['role_id', 'permission_id'],
            DB::table('roles')->crossJoin('permissions')
                ->where('roles.guard_name', 'web')->where('permissions.guard_name', 'web')
                ->whereIn('permissions.name', SalesOrderPermissions::DEFAULTS)
                ->select('roles.id', 'permissions.id'),
        );

        DB::table('role_has_permissions')->insertOrIgnoreUsing(
            ['role_id', 'permission_id'],
            DB::table('roles')->crossJoin('permissions')
                ->where('roles.guard_name', 'web')
                ->where('permissions.guard_name', 'web')
                ->whereIn('roles.name', ['Admin', 'Super Admin'])
                ->where('permissions.name', 'sales_orders.delete')
                ->select('roles.id', 'permissions.id'),
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
