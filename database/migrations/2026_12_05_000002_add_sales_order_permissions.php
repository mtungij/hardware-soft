<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $sources = [
            'sales_orders.view' => 'sales.view',
            'sales_orders.create' => 'sales.create',
            'sales_orders.print' => 'sales.create',
            'sales_orders.convert' => 'sales.create',
            'sales_orders.cancel' => 'sales.cancel',
        ];
        foreach ($sources as $name => $source) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            $permission = DB::table('permissions')->where(['name' => $name, 'guard_name' => 'web'])->value('id');
            $existing = DB::table('permissions')->where(['name' => $source, 'guard_name' => 'web'])->value('id');
            if ($existing) {
                DB::table('role_has_permissions')->insertOrIgnoreUsing(['permission_id', 'role_id'],
                    DB::table('role_has_permissions')->where('permission_id', $existing)->selectRaw('? as permission_id, role_id', [$permission]));
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
