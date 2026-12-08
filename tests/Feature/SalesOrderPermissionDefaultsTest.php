<?php

use App\Models\Company;
use App\Models\CustomerAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyRoleService;
use App\Services\SalesOrderService;
use App\Support\SalesOrderPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('Sales Order upgrade adds grants to web roles and preserves existing assignments and unrelated permissions', function () {
    $tenant = Company::create(['company_name' => 'Role defaults tenant', 'business_type' => 'hardware', 'phone' => '255701001001', 'whatsapp_number' => '255701001001']);
    $shared = Role::create(['name' => 'Existing shared staff role', 'guard_name' => 'web']);
    $custom = Role::create(['name' => 'Existing tenant staff role', 'guard_name' => 'web', 'company_id' => $tenant->id]);
    $customerRole = Role::create(['name' => 'Customer-only role fixture', 'guard_name' => 'customer']);
    $permission = Permission::findOrCreate('fixture.custom.permission', 'web');
    $custom->givePermissionTo($permission);
    $staff = User::factory()->create(['company_id' => $tenant->id]);
    $staff->assignRole($custom);
    $staff->givePermissionTo($permission);
    $before = DB::table('model_has_roles')->get()->all();
    $direct = DB::table('model_has_permissions')->get()->all();

    $migration = require database_path('migrations/2026_12_07_000002_restore_sales_action_permissions.php');
    $migration->up();
    $grants = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all();
    $migration->up();

    $this->assertEquals($grants, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all());
    $this->assertEquals($before, DB::table('model_has_roles')->get()->all());
    $this->assertEquals($direct, DB::table('model_has_permissions')->get()->all());
    expect($shared->fresh()->permissions->pluck('name')->all())->toContain(...SalesOrderPermissions::DEFAULTS)
        ->and($custom->fresh()->permissions->pluck('name')->all())->toContain($permission->name, ...SalesOrderPermissions::DEFAULTS)
        ->and($customerRole->fresh()->permissions)->toBeEmpty()
        ->and(class_uses_recursive(CustomerAccount::class))->not->toContain(HasRoles::class)
        ->and($staff->fresh()->can('sales_orders.cancel'))->toBeTrue()
        ->and($staff->fresh()->can('sales.cancel'))->toBeFalse();
    expect(fn () => app(SalesOrderService::class)->find($staff->fresh(), 1, 'sales_orders.convert'))
        ->toThrow(HttpException::class);
});

test('new staff inherit role defaults and a later explicit revocation survives provisioning and sign-in', function () {
    $this->seed(RolePermissionSeeder::class);
    $tenant = Company::create(['company_name' => 'New role defaults tenant', 'business_type' => 'hardware', 'phone' => '255701001002', 'whatsapp_number' => '255701001002']);
    $roles = app(CompanyRoleService::class)->provision($tenant);
    foreach ($roles as $role) {
        expect($role->permissions->pluck('name')->all())->toContain(...SalesOrderPermissions::DEFAULTS);
    }
    $role = $roles->firstWhere('name', 'Store Keeper');
    $staff = User::factory()->create(['company_id' => $tenant->id]);
    $staff->assignRole($role);
    expect($staff->fresh()->can('sales_orders.print'))->toBeTrue();
    $role->revokePermissionTo('sales_orders.print');
    app(CompanyRoleService::class)->provision($tenant);
    $this->seed(RolePermissionSeeder::class);

    expect(auth('web')->attempt(['email' => $staff->email, 'password' => 'password']))->toBeTrue()
        ->and(auth('web')->user()->can('sales_orders.print'))->toBeFalse()
        ->and(auth('web')->user()->can('sales_orders.view'))->toBeTrue();
});

test('tenant role provisioning preserves revoked shared Sales Order permissions', function () {
    $this->seed(RolePermissionSeeder::class);

    $shared = Role::query()
        ->whereNull('company_id')
        ->where('guard_name', 'web')
        ->where('name', 'Cashier')
        ->firstOrFail();

    expect($shared->hasPermissionTo('sales_orders.print'))
        ->toBeTrue();

    $shared->revokePermissionTo('sales_orders.print');

    $tenant = Company::create([
        'company_name' => 'Shared role revocation tenant',
        'business_type' => 'hardware',
        'phone' => '255701001003',
        'whatsapp_number' => '255701001003',
    ]);

    $roles = app(CompanyRoleService::class)->provision($tenant);

    $cashier = $roles->firstWhere('name', 'Cashier');

    expect($cashier)->not->toBeNull()
        ->and($cashier->hasPermissionTo('sales_orders.print'))->toBeFalse()
        ->and($cashier->hasPermissionTo('sales_orders.view'))->toBeTrue()
        ->and($shared->fresh()->hasPermissionTo('sales_orders.print'))->toBeFalse();

    $staff = User::factory()->create([
        'company_id' => $tenant->id,
    ]);

    $staff->assignRole($cashier);

    expect($staff->fresh()->can('sales_orders.print'))->toBeFalse()
        ->and($staff->fresh()->can('sales_orders.view'))->toBeTrue();

    app(CompanyRoleService::class)->provision($tenant);

    expect($cashier->fresh()->hasPermissionTo('sales_orders.print'))
        ->toBeFalse();
});
