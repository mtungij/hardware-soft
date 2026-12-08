<?php

use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\CompanyRoleService;
use App\Services\PaymentMethodService;
use App\Support\InventorySettings;
use App\Support\SalesOrderPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Permission;

function consistencyCompany(string $name): Company
{
    return Company::create(['company_name' => $name, 'business_type' => 'hardware', 'phone' => '255700000001', 'whatsapp_number' => '255700000001']);
}

function consistencyRole(string $name, ?Company $company = null, string $guard = 'web'): Role
{
    return Role::query()->create(['name' => $name, 'guard_name' => $guard, 'company_id' => $company?->id]);
}

function consistencyGrants(Role $role): array
{
    return $role->permissions()->orderBy('name')->pluck('name')->all();
}

test('forward repair adds only missing grants within the same role name pair, company and guard', function () {
    $a = consistencyCompany('Legacy Hardware A');
    $b = consistencyCompany('Legacy Hardware B');
    $c = consistencyCompany('Legacy mixed roles');
    consistencyRole('Manufacturing Operator', $a);
    $globalAdmin = consistencyRole('Admin');
    $aSuper = consistencyRole('Super Admin', $a);
    $bAdmin = consistencyRole('Admin', $b);
    $aAdmin = consistencyRole('Admin', $a);
    $globalSuper = consistencyRole('Super Admin');
    $bSuper = consistencyRole('Super Admin', $b);
    $mixedAdmin = consistencyRole('Admin', $c);
    $apiAdmin = consistencyRole('Admin', $a, 'api');
    $apiSuper = consistencyRole('Super Admin', $a, 'api');

    // Write the historical fixture directly to reproduce installs that predate
    // parity enforcement, including a pivot with the wrong guard.
    foreach ([
        [$globalAdmin, 'fixture.global', 'web'], [$globalSuper, 'fixture.global.extra', 'web'],
        [$aAdmin, 'access pos', 'web'], [$aAdmin, 'fixture.a', 'web'], [$aSuper, 'fixture.a.extra', 'web'],
        [$bAdmin, 'fixture.b', 'web'], [$bSuper, 'fixture.b.extra', 'web'],
        [$mixedAdmin, 'fixture.mixed', 'web'],
        [$apiAdmin, 'fixture.api', 'api'], [$aAdmin, 'fixture.api', 'api'], [$mixedAdmin, 'fixture.api', 'api'],
    ] as [$role, $name, $guard]) {
        DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => Permission::findOrCreate($name, $guard)->id]);
    }
    $legacySuper = User::factory()->create(['company_id' => $c->id, 'branch_id' => null, 'is_system_owner' => false]);
    $legacySuper->assignRole($globalSuper);
    $assignments = DB::table('model_has_roles')->get()->all();
    $roles = DB::table('roles')->orderBy('id')->get()->all();
    $before = collect([$globalSuper, $aSuper, $bSuper, $apiSuper])->map(fn (Role $role) => consistencyGrants($role))->all();
    expect($before)->toBe([['fixture.global.extra'], ['fixture.a.extra'], ['fixture.b.extra'], []]);

    $migration = require database_path('migrations/2026_12_07_000001_reconcile_admin_role_permissions.php');
    $migration->up();
    $after = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all();
    $migration->up();

    expect(consistencyGrants($globalSuper))->toBe(['fixture.global', 'fixture.global.extra'])
        ->and(consistencyGrants($aSuper))->toBe(['access pos', 'fixture.a', 'fixture.a.extra'])
        ->and(consistencyGrants($bSuper))->toBe(['fixture.b', 'fixture.b.extra'])
        ->and(consistencyGrants($apiSuper))->toBe(['fixture.api']);
    $this->assertEquals($after, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->all());
    $this->assertEquals($assignments, DB::table('model_has_roles')->get()->all());
    $this->assertEquals($roles, DB::table('roles')->orderBy('id')->get()->all());
    expect($legacySuper->fresh()->can('fixture.mixed'))->toBeTrue()
        ->and($legacySuper->fresh()->can('fixture.a'))->toBeFalse()
        ->and($legacySuper->fresh()->getAllPermissions()->pluck('name')->all())->toContain('fixture.mixed')->not->toContain('fixture.api');
});

test('fresh templates and newly provisioned company roles use the same Admin permission floor', function () {
    $this->seed(RolePermissionSeeder::class);
    $company = consistencyCompany('Fresh Hardware');
    $roles = app(CompanyRoleService::class)->provision($company);
    $admin = $roles->firstWhere('name', 'Admin');
    $super = $roles->firstWhere('name', 'Super Admin');
    expect($admin->company_id)->toBe($company->id)
        ->and(consistencyGrants($admin))->toBe(consistencyGrants($super))
        ->and(consistencyGrants($admin))->toContain('sales.create', 'sales_orders.convert', 'sms.send', 'roles.manage');
    Permission::findOrCreate('fixture.new_deployment_permission', 'web');
    $admin->givePermissionTo('fixture.new_deployment_permission');
    expect(consistencyGrants($super))->toContain('fixture.new_deployment_permission');
    $super->revokePermissionTo('fixture.new_deployment_permission');
    expect(consistencyGrants($super))->toContain('fixture.new_deployment_permission');
});

test('role editing propagates newly selected company grants and preserves Super Admin extras', function () {
    $company = consistencyCompany('Edited Hardware');
    $admin = consistencyRole('Admin', $company);
    $super = consistencyRole('Super Admin', $company);
    Permission::findOrCreate('fixture.new_editor_permission', 'web');
    $super->givePermissionTo('roles.manage');
    $actor = User::factory()->create(['company_id' => $company->id]);
    $actor->assignRole($super);
    $this->actingAs($actor);

    app(CompanyRoleService::class)->save($actor, $admin->id, ['name' => 'Admin'], ['fixture.new_editor_permission']);
    expect(consistencyGrants($super))->toBe(['fixture.new_editor_permission', 'roles.manage']);
    app(CompanyRoleService::class)->save($actor, $super->id, ['name' => 'Super Admin'], ['roles.manage']);
    expect(consistencyGrants($super))->toBe(['fixture.new_editor_permission', 'roles.manage'])
        ->and($actor->fresh()->roles()->pluck('roles.id')->all())->toBe([$super->id]);
});

test('POS link and route agree for legacy and modern grants and a branchless Super Admin can select an authorized branch', function (string $roleName, string $permission) {
    $company = consistencyCompany('POS permission company');
    $foreign = consistencyCompany('Foreign POS permission company');
    $branch = Branch::create(['company_id' => $company->id, 'name' => 'Original Branch', 'code' => 'MAIN']);
    $selling = Branch::create(['company_id' => $company->id, 'name' => 'Permission Counter Branch', 'code' => 'ALT']);
    $outside = Branch::create(['company_id' => $foreign->id, 'name' => 'Foreign Permission Branch', 'code' => 'MAIN']);
    Setting::create(['company_id' => $company->id, 'company_name' => $company->company_name,
        'default_branch_id' => $branch->id, 'enable_warehouse' => true, 'tax_enabled' => false]);
    $location = StockLocation::create(['company_id' => $company->id, 'branch_id' => $selling->id,
        'name' => 'Authorized Permission Counter', 'code' => 'COUNTER', 'type' => 'dispensing',
        'status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true]);
    Permission::findOrCreate($permission, 'web');
    $role = consistencyRole($roleName, $company);
    $role->givePermissionTo($permission);
    $actor = User::factory()->unverified()->create(['company_id' => $company->id, 'branch_id' => null, 'is_system_owner' => false]);
    $actor->assignRole($role);
    PaymentMethodService::seedDefaults($company->id);
    $unit = Unit::create(['company_id' => $company->id, 'name' => 'Piece', 'short_name' => 'piece']);
    $category = Category::create(['company_id' => $company->id, 'branch_id' => $selling->id, 'name' => 'Stocked products', 'code' => 'POS']);
    $product = Product::create([
        'company_id' => $company->id, 'branch_id' => $selling->id, 'category_id' => $category->id,
        'unit_id' => $unit->id, 'name' => 'Sellable permission fixture', 'sku' => 'POS-PERM', 'buying_price' => 10, 'selling_price' => 50,
    ]);
    StockMovement::create([
        'company_id' => $company->id, 'branch_id' => $selling->id, 'stock_location_id' => $location->id,
        'product_id' => $product->id, 'movement_type' => 'direct_stock_in', 'quantity' => 10,
        'quantity_in' => 10, 'unit_cost' => 10, 'created_by' => $actor->id, 'movement_date' => today(),
    ]);
    $this->actingAs($actor)->withSession(['staff_locale' => 'en']);

    expect($actor->canAccessPos())->toBeTrue()
        ->and(InventorySettings::posSaleLocations($actor, $outside->id))->toBeEmpty();
    $this->get(route('help-center.index', absolute: false))->assertOk()->assertSee(route('pos.index'), false);
    $this->get(route('pos.index'))->assertOk()->assertDontSee($outside->name);
    Volt::test('pos.index')->set('branch_id', (string) $selling->id)
        ->assertSet('stock_location_id', (string) $location->id)->assertSee($location->name)
        ->call('addProduct', $product->id, $location->id)->call('completeSale')->assertHasNoErrors();
    Volt::test('pos.index')->set('branch_id', (string) $outside->id)->assertForbidden();
    $sale = Sale::sole();
    expect((int) $sale->company_id)->toBe($company->id)->and((float) $sale->total_amount)->toBe(50.0);
    $this->assertDatabaseHas('stock_movements', [
        'company_id' => $company->id, 'branch_id' => $selling->id, 'stock_location_id' => $location->id,
        'product_id' => $product->id, 'movement_type' => 'sale_out', 'quantity_out' => 1,
    ]);

    if ($permission === 'access pos') {
        Artisan::call('permissions:audit', ['--staff-id' => $actor->id]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['staff_pos_access'];
        expect($report['sales_grants'])->toBe(['sales.create' => false, 'create sales' => false, 'access pos' => true])
            ->and($report['pos_route_and_menu_ability'])->toBeTrue()
            ->and($report['selling_location_ids_by_branch'][$selling->id])->toBe([$location->id])
            ->and($report['email_verification_required'])->toBeFalse();
    }
})->with([
    ['Admin', 'access pos'],
    ['Super Admin', 'create sales'],
    ['Counter Operator', 'sales.create'],
]);

test('role title and selling location alone do not authorize POS', function () {
    $company = consistencyCompany('Restricted POS');
    $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'code' => 'MAIN']);
    Setting::create(['company_id' => $company->id, 'company_name' => $company->company_name]);
    StockLocation::create(['company_id' => $company->id, 'branch_id' => $branch->id,
        'name' => 'Available counter', 'code' => 'DENIED', 'type' => 'dispensing',
        'status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true]);
    $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'is_system_owner' => false]);
    $actor->assignRole(consistencyRole('Super Admin', $company));
    $this->actingAs($actor);
    expect(InventorySettings::posSaleLocations($actor, $branch->id))->toHaveCount(1)
        ->and($actor->canAccessPos())->toBeFalse();
    $this->get(route('help-center.index', absolute: false))->assertOk()->assertDontSee(route('pos.index'), false);
    $this->get(route('pos.index'))->assertForbidden();
});

test('public company registration provisions tenant Admin and Super Admin before assignment', function () {
    Volt::test('auth.register')->set('name', 'New Hardware Admin')->set('phone', '255701000001')
        ->set('business_name', 'Registered Hardware')->set('email', 'role-registration@example.test')
        ->set('password', 'fixture-password')->set('password_confirmation', 'fixture-password')
        ->set('branch_name', 'First Branch')->set('terms', true)->call('register')->assertHasNoErrors();
    $actor = User::where('email', 'role-registration@example.test')->firstOrFail();
    $admin = $actor->roles()->sole();
    $super = Role::namedForCompany('Super Admin', $actor->company_id);
    expect($admin->name)->toBe('Admin')->and($admin->company_id)->toBe($actor->company_id)
        ->and(consistencyGrants($admin))->toBe(consistencyGrants($super))
        ->and(consistencyGrants($admin))->toContain(...SalesOrderPermissions::DEFAULTS);
    $this->get(route('pos.index'))->assertOk();
});
