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
use App\Services\LocationPriceService;
use App\Services\PaymentMethodService;
use App\Services\PosQuotationService;
use App\Support\InventorySettings;
use App\Support\PosCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->foreign = Company::create(['company_name' => 'Unrelated Company', 'business_type' => 'hardware', 'phone' => '255700000001', 'whatsapp_number' => '255700000001']);
    $this->company = Company::create(['company_name' => 'Legacy POS Company', 'business_type' => 'hardware', 'phone' => '255700000002', 'whatsapp_number' => '255700000002']);
    $this->branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Main Branch', 'code' => 'MAIN']);
    $this->otherBranch = Branch::create(['company_id' => $this->company->id, 'name' => 'Second Branch', 'code' => 'ALT']);
    Setting::create([
        'company_id' => $this->company->id, 'company_name' => $this->company->company_name,
        'default_branch_id' => $this->branch->id, 'enable_warehouse' => true, 'inventory_mode' => 'multi_location',
        'tax_enabled' => false, 'show_receipt_after_sale' => false,
    ]);
    $this->counter = StockLocation::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
        'code' => 'COUNTER', 'name' => 'Legacy Dispensing Counter', 'type' => 'dispensing',
        'status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true, 'is_default' => false,
    ]);
    $this->store = StockLocation::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
        'code' => 'STORE', 'name' => 'Non-selling Main Store', 'type' => 'store',
        'status' => 'active', 'is_active' => true, 'can_sell' => false, 'is_sellable' => false, 'is_default' => false,
    ]);
    $this->unit = Unit::create(['company_id' => $this->company->id, 'name' => 'Piece', 'short_name' => 'pc']);
    $this->category = Category::create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'name' => 'Hardware', 'code' => 'HW']);
    $this->product = Product::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'unit_id' => $this->unit->id,
        'category_id' => $this->category->id, 'sku' => 'POS-LEGACY', 'barcode' => '6027000000001',
        'name' => 'Legacy POS Spanner', 'selling_price' => 50, 'buying_price' => 10, 'status' => 'active',
    ]);
    PaymentMethodService::seedDefaults($this->company->id);
});

function compatibilityStaff($test, string $role, bool $branchless = false): User
{
    $customRole = Role::create([
        'company_id' => $test->company->id, 'guard_name' => 'web', 'name' => $role,
        'sales_scope' => 'company', 'stock_scope' => 'company', 'report_scope' => 'company',
    ]);
    $customRole->givePermissionTo(array_map(
        fn ($name) => Permission::findOrCreate($name, 'web'),
        ['access pos', 'sales.view', 'reports.sales', 'print receipt'],
    ));
    $user = User::factory()->create([
        'company_id' => $test->company->id, 'branch_id' => $branchless ? null : $test->branch->id,
        'sales_location_access' => 'dispensing', 'is_system_owner' => false,
    ]);
    $user->assignRole($customRole);

    return $user;
}

test('legacy assigned selling counter opens the catalog and posts stock without a default location', function (string $role, bool $branchless) {
    $actor = compatibilityStaff($this, $role, $branchless);
    $actor->stockLocations()->attach($this->counter->id, ['company_id' => null, 'can_view' => true, 'can_sell' => true, 'is_default' => false]);
    $actor->stockLocations()->attach($this->store->id, ['company_id' => $this->company->id, 'can_sell' => false, 'is_default' => false]);
    StockMovement::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'stock_location_id' => $this->counter->id,
        'product_id' => $this->product->id, 'movement_type' => 'direct_stock_in', 'quantity' => 10,
        'quantity_in' => 10, 'unit_cost' => 10, 'created_by' => $actor->id, 'movement_date' => today(),
    ]);
    app(LocationPriceService::class)->savePrices($this->product, $this->counter, null, ['retail_price' => 60]);
    $this->actingAs($actor);

    expect($actor->can('sales.create'))->toBeTrue()
        ->and(InventorySettings::posSaleLocations($actor, $this->branch->id)->pluck('id')->all())->toBe([$this->counter->id])
        ->and(app(PosQuotationService::class)->permittedLocations($actor)->whereKey($this->counter->id)->exists())->toBeTrue();
    $this->get('/pos')->assertOk()->assertSee($this->product->name)->assertDontSee($this->store->name);
    Volt::test('pos.index')->assertSet('stock_location_id', (string) $this->counter->id)
        ->set('search', 'missing')->assertDontSee($this->product->name)
        ->set('search', 'Spanner')->assertSee($this->product->name)
        ->set('barcode', $this->product->barcode)->call('addBarcode')
        ->assertSet('cart.0.unit_price', '60.00')->call('completeSale')->assertHasNoErrors();

    $sale = Sale::sole();
    expect((float) $sale->total_amount)->toBe(60.0)->and($sale->items()->sole()->product_id)->toBe($this->product->id);
    $this->assertDatabaseHas('stock_movements', [
        'company_id' => $this->company->id, 'stock_location_id' => $this->counter->id, 'product_id' => $this->product->id,
        'movement_type' => 'sale_out', 'quantity_out' => 1,
    ]);
    $this->get(route('sales.index', ['search' => $sale->sale_number]))->assertOk()->assertSee($this->product->name);
})->with([
    'Admin' => ['Admin', false],
    'Super Admin' => ['Super Admin', false],
    'Cashier' => ['Cashier', false],
    'branchless Super Admin' => ['Super Admin', true],
]);

test('a non-null conflicting pivot company remains an explicit selling denial', function () {
    $actor = compatibilityStaff($this, 'Admin');
    $actor->stockLocations()->attach($this->counter->id, ['company_id' => $this->foreign->id, 'can_sell' => true]);
    $this->actingAs($actor);
    expect(InventorySettings::posSaleLocations($actor, $this->branch->id))->toBeEmpty()
        ->and(InventorySettings::canUserSellFromLocation($actor, $this->counter))->toBeFalse()
        ->and(app(PosQuotationService::class)->permittedLocations($actor)->whereKey($this->counter->id)->exists())->toBeFalse();
    $this->get('/pos')->assertOk()->assertDontSee($this->product->name);
});

test('authorized staff see historical product names while a foreign product reference stays hidden', function () {
    $admin = compatibilityStaff($this, 'Admin');
    $super = compatibilityStaff($this, 'Super Admin');
    $relocated = $this->product->replicate()->fill(['branch_id' => $this->otherBranch->id, 'name' => 'Relocated Historical Spanner', 'sku' => 'HISTORY-NEW-BRANCH', 'barcode' => null]);
    $relocated->save();
    $relocated->delete();
    $legacy = $this->product->replicate()->fill(['name' => 'Legacy Historical Spanner', 'sku' => 'HISTORY-NULL-TENANT', 'barcode' => null]);
    $legacy->save();
    $foreign = $this->product->replicate()->fill(['company_id' => $this->foreign->id, 'branch_id' => null, 'name' => 'Confidential Foreign Product', 'sku' => 'FOREIGN-PRIVATE', 'barcode' => null]);
    $foreign->save();
    $sale = Sale::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'stock_location_id' => $this->counter->id,
        'sale_number' => 'SALE-LEGACY-REPORT', 'sale_date' => today(), 'status' => 'completed',
        'created_by' => $super->id, 'sold_by' => $super->id, 'subtotal' => 150, 'total_amount' => 150,
    ]);
    foreach ([$relocated, $legacy, $foreign] as $lineProduct) {
        $sale->items()->create([
            'company_id' => $this->company->id, 'product_id' => $lineProduct->id, 'stock_location_id' => $this->counter->id,
            'quantity' => 1, 'selling_unit_code_snapshot' => 'pc', 'unit_price' => 50, 'line_total' => 50,
        ]);
    }
    DB::table('products')->where('id', $legacy->id)->update(['company_id' => null]);
    $lines = DB::table('sale_items')->where('sale_id', $sale->id)->orderBy('id')->get()->all();

    foreach ([$admin, $super] as $viewer) {
        $this->actingAs($viewer);
        foreach ([
            route('sales.index', ['search' => $sale->sale_number]),
            route('sales.index', ['search' => $sale->sale_number, 'view' => 'sales']),
            route('sales.index', ['search' => $sale->sale_number, 'view' => 'product']),
            route('reports.sales', ['search' => $sale->sale_number]),
            route('sales.receipt', $sale),
        ] as $page) {
            $this->get($page)->assertOk()->assertSee($relocated->name)->assertSee($legacy->name)->assertDontSee($foreign->name);
        }
    }

    $this->assertEquals($lines, DB::table('sale_items')->where('sale_id', $sale->id)->orderBy('id')->get()->all());
});

test('UHONDO staff can sell company-owned products without a permanent branch', function (bool $superAdmin) {
    $legacyGrants = ['view products', 'create products', 'edit products', 'access pos', 'create sales', 'view sales', 'view all stock locations'];
    $modernGrants = ['products.view', 'products.create', 'products.edit', 'sales.create', 'sales.view', 'stock.view'];
    $roles = [];
    foreach (['Admin' => $legacyGrants, 'Super Admin' => [...$legacyGrants, ...$modernGrants]] as $name => $grants) {
        $roles[$name] = Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web', 'company_id' => null]);
        $roles[$name]->update(['sales_scope' => 'company', 'stock_scope' => 'company', 'report_scope' => 'company']);
        $roles[$name]->syncPermissions(array_map(fn ($grant) => Permission::findOrCreate($grant, 'web'), $grants));
    }

    $staff = [];
    foreach ($roles as $name => $role) {
        $staff[$name] = User::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'sales_location_access' => 'dispensing', 'is_system_owner' => false,
        ])->assignRole($role);
        foreach ([$this->counter, $this->store] as $location) {
            $staff[$name]->stockLocations()->attach($location->id, [
                'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'can_view' => true,
                'can_sell' => $location->is($this->counter), 'is_default' => $name === 'Super Admin' && $location->is($this->counter),
            ]);
        }
    }
    $staff['Admin']->givePermissionTo(Permission::findOrCreate('view products', 'web'));
    $actor = $staff[$superAdmin ? 'Super Admin' : 'Admin'];

    $this->product->update(['branch_id' => null, 'name' => 'Twiga Cement 42.5R']);
    DB::table('products')->insert(array_map(fn (int $index) => [
        'company_id' => $this->company->id, 'branch_id' => null, 'unit_id' => $this->unit->id,
        'category_id' => $this->category->id, 'sku' => 'UHONDO-SHARED-'.$index, 'name' => 'Warehouse catalog product '.$index,
        'selling_price' => 50, 'buying_price' => 10, 'status' => 'active',
    ], range(1, 258)));

    $foreignUnit = Unit::create(['company_id' => $this->foreign->id, 'name' => 'Foreign Piece', 'short_name' => 'fp']);
    $foreign = $this->product->replicate()->fill([
        'company_id' => $this->foreign->id, 'unit_id' => $foreignUnit->id,
        'sku' => 'UHONDO-FOREIGN', 'barcode' => '6027000000002',
    ]);
    $foreign->save();
    $otherBranchProduct = $this->product->replicate()->fill([
        'branch_id' => $this->otherBranch->id, 'sku' => 'UHONDO-OTHER-BRANCH', 'barcode' => null, 'status' => 'inactive',
    ]);
    $otherBranchProduct->save();
    $otherCounter = StockLocation::create([
        'company_id' => $this->company->id, 'branch_id' => $this->otherBranch->id,
        'code' => 'OTHER', 'name' => 'Other Branch Dispensing', 'type' => 'dispensing',
        'status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true,
    ]);

    $pack = Unit::create(['company_id' => $this->company->id, 'name' => 'Pack', 'short_name' => 'pk']);
    $conversion = $this->product->unitConversions()->create([
        'company_id' => $this->company->id, 'unit_id' => $pack->id, 'conversion_factor' => 2,
        'can_sell' => true, 'active' => true,
    ]);
    foreach ([$this->counter, $this->store, $otherCounter] as $location) {
        StockMovement::create([
            'company_id' => $this->company->id, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
            'product_id' => $this->product->id, 'movement_type' => 'direct_stock_in', 'quantity' => 10,
            'quantity_in' => 10, 'unit_cost' => 10, 'created_by' => $actor->id, 'movement_date' => today(),
        ]);
    }
    app(LocationPriceService::class)->savePrices($this->product, $this->counter, null, ['retail_price' => 60]);
    app(LocationPriceService::class)->savePrices($this->product, $this->counter, $conversion, ['retail_price' => 110]);

    $existing = Sale::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'stock_location_id' => $this->counter->id,
        'sale_number' => 'SALE-20261207-0020', 'sale_date' => today(), 'status' => 'completed',
        'created_by' => $staff['Super Admin']->id, 'sold_by' => $staff['Super Admin']->id, 'subtotal' => 50, 'total_amount' => 50,
    ]);
    $line = $existing->items()->create([
        'company_id' => $this->company->id, 'product_id' => $this->product->id, 'stock_location_id' => $this->counter->id,
        'quantity' => 1, 'selling_unit_code_snapshot' => 'pc', 'unit_price' => 50, 'line_total' => 50,
    ]);

    $this->actingAs($actor);
    $catalog = PosCatalog::products($actor)->where('status', 'active');
    expect($actor->can('products.view'))->toBeTrue()
        ->and($actor->hasPermissionTo('products.view'))->toBe($superAdmin)
        ->and($actor->can('view products'))->toBeTrue()
        ->and($actor->can('sales.create'))->toBeTrue()
        ->and(InventorySettings::posSaleLocations($actor, $this->branch->id)->pluck('id')->all())->toBe([$this->counter->id])
        ->and($catalog->count())->toBe(259)
        ->and(Product::query()->whereKey($this->product->id)->exists())->toBeTrue()
        ->and(Product::withTrashed()->whereKey($this->product->id)->exists())->toBeTrue()
        ->and(Product::withTrashed()->whereKey($foreign->id)->exists())->toBeFalse()
        ->and(Product::query()->whereKey($otherBranchProduct->id)->exists())->toBe($superAdmin)
        ->and($line->fresh()->product?->name)->toBe('Twiga Cement 42.5R');

    if (! $superAdmin) {
        expect(fn () => Product::findOrFail($this->product->id)->update(['name' => 'Unauthorized company-wide edit']))
            ->toThrow(ValidationException::class)
            ->and(fn () => Product::findOrFail($this->product->id)->delete())
            ->toThrow(ValidationException::class);
    }

    $this->get(route('sales.index', ['search' => $existing->sale_number]))->assertOk()->assertSee('Twiga Cement 42.5R');
    $this->get('/pos')->assertOk()->assertSee('Twiga Cement 42.5R')->assertDontSee($otherCounter->name)->assertDontSee($this->store->name);
    Volt::test('pos.index')->assertSet('stock_location_id', (string) $this->counter->id)
        ->call('addProduct', $this->product->id, $this->store->id)->assertHasErrors('cart')
        ->call('addProduct', $this->product->id, $otherCounter->id)->assertHasErrors('cart')
        ->set('barcode', $foreign->barcode)->call('addBarcode')->assertSet('cart', [])
        ->set('search', 'Cement')->assertSee('Twiga Cement 42.5R')
        ->set('barcode', $this->product->barcode)->call('addBarcode')
        ->assertSet('cart.0.unit_price', '60.00')
        ->call('changeLineUnit', 0, (string) $conversion->id)->assertSet('cart.0.unit_price', '110.00')
        ->call('completeSale')->assertHasNoErrors();

    $newSale = Sale::query()->whereKeyNot($existing->id)->sole();
    expect((float) $newSale->total_amount)->toBe(110.0)
        ->and($newSale->items()->sole()->product_id)->toBe($this->product->id);
    $this->assertDatabaseHas('stock_movements', [
        'company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'stock_location_id' => $this->counter->id,
        'product_id' => $this->product->id, 'movement_type' => 'sale_out', 'quantity_out' => 2,
    ]);
    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'branch_id' => null, 'deleted_at' => null]);
})->with(['legacy Admin' => false, 'Super Admin' => true]);
