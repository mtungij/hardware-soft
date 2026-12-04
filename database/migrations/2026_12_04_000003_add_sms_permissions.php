<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $grants = [
            'sms.settings.view' => ['Super Admin', 'Admin'],
            'sms.settings.manage' => ['Super Admin', 'Admin'],
            'sms.test' => ['Super Admin', 'Admin'],
            'sms.send' => ['Super Admin', 'Admin', 'Manager', 'Cashier'],
            'sms.logs.view' => ['Super Admin', 'Admin', 'Manager'],
            'sms.logs.retry' => ['Super Admin', 'Admin', 'Manager'],
        ];

        foreach ($grants as $name => $roles) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where(['name' => $name, 'guard_name' => 'web'])->value('id');
            DB::table('role_has_permissions')->insertOrIgnoreUsing(['permission_id', 'role_id'],
                DB::table('roles')->where('guard_name', 'web')
                    ->where(function ($eligible) use ($roles) {
                        $eligible->where(fn ($templates) => $templates->whereNull('company_id')->whereIn('name', $roles))
                            ->orWhereIn('source_role_id', DB::table('roles')->whereNull('company_id')->where('guard_name', 'web')->whereIn('name', $roles)->select('id'));
                    })->selectRaw('? as permission_id, id', [$id]));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
