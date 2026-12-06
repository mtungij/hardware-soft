<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnitConversion;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\LocationPriceService;
use App\Services\PosQuotationService;
use App\Services\SalesOrderService;
use Database\Seeders\DatabaseSeeder;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->owner = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->owner->update(['branch_id' => null, 'is_system_owner' => true]);
    $this->owner->syncRoles(['Admin']);
    $this->branch = Branch::where('company_id', $this->owner->company_id)->where('code', 'MAIN')->firstOrFail();
    Setting::where('company_id', $this->owner->company_id)->update([
        'default_branch_id' => $this->branch->id, 'inventory_mode' => 'single_location', 'tax_enabled' => false,
    ]);
    $this->product = Product::where('sku', 'BM-MAB-G28')->firstOrFail();
    $this->product->update(['name' => 'Yoo POS product', 'barcode' => 'YOO-POS', 'buying_price' => 100, 'selling_price' => 150]);
    $this->location = app(InventoryService::class)->getDispensingLocation($this->branch->id);
    app(LocationPriceService::class)->savePrices($this->product, $this->location, null, ['retail_price' => 175]);
    StockMovement::create([
        'company_id' => $this->owner->company_id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_location_id' => $this->location->id,
        'movement_type' => 'direct_stock_in', 'quantity' => 100, 'quantity_in' => 100,
        'quantity_out' => 0, 'unit_cost' => 100, 'created_by' => $this->owner->id, 'movement_date' => today(),
    ]);

    $other = Company::create(['company_name' => 'Other POS tenant', 'business_type' => 'hardware', 'phone' => '255711000002', 'whatsapp_number' => '255711000002']);
    $otherBranch = $this->branch->replicate()->fill(['company_id' => $other->id, 'name' => 'Other POS branch']);
    $otherBranch->save();
    $this->foreignBranch = $otherBranch;
    Setting::create(['company_id' => $other->id, 'company_name' => $other->company_name, 'tax_enabled' => false]);
    $this->foreignLocation = $this->location->replicate()->fill(['company_id' => $other->id, 'branch_id' => $otherBranch->id]);
    $this->foreignLocation->save();
    $unit = $this->product->unit->replicate()->fill(['company_id' => $other->id]);
    $unit->save();
    $this->foreignProduct = $this->product->replicate()->fill([
        'company_id' => $other->id, 'branch_id' => $otherBranch->id, 'unit_id' => $unit->id, 'selling_unit_id' => $unit->id,
        'name' => 'AAA Foreign POS product', 'sku' => 'OTHER-POS', 'barcode' => 'OTHER-POS',
    ]);
    $this->foreignProduct->save();
    $this->foreignCustomer = Customer::create(['name' => 'Foreign POS Customer', 'phone' => '255711000003', 'customer_type' => 'cash', 'status' => 'active', 'company_id' => $other->id, 'branch_id' => $otherBranch->id]);

    $this->foreignActor = User::factory()->create(['company_id' => $other->id, 'branch_id' => $otherBranch->id, 'is_system_owner' => false]);
    $this->foreignActor->givePermissionTo(['sales.create', 'sales_orders.create', 'sales_orders.print', 'quotations.create']);

    $this->actingAs($this->owner)->withSession(['staff_locale' => 'en']);
});

test('branchless system owner opens and checks out in their company with location pricing', function () {
    // Reproduce the original rendering failure with the active company location selected on mount.
    $this->get(route('pos.index'))->assertOk()->assertSee('Yoo POS product')->assertDontSee('AAA Foreign POS product');

    Volt::test('pos.index')->assertSet('branch_id', (string) $this->branch->id)
        ->assertSet('stock_location_id', (string) $this->location->id)
        ->set('search', 'OTHER-POS')->assertDontSee('AAA Foreign POS product')
        ->set('search', '')->set('barcode', 'OTHER-POS')->call('addBarcode')->assertSet('cart', [])
        ->call('addProduct', $this->foreignProduct->id)->assertHasErrors('cart')->assertSet('cart', [])
        ->set('barcode', 'YOO-POS')->call('addBarcode')->assertCount('cart', 1)
        ->assertSet('cart.0.unit_price', '175.00')->call('completeSale')->assertHasNoErrors();

    $sale = Sale::sole();
    $this->assertDatabaseHas('stock_movements', [
        'company_id' => $this->owner->company_id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_location_id' => $this->location->id,
        'movement_type' => 'sale_out', 'quantity_out' => 1, 'reference_id' => $sale->id,
    ]);
    expect((int) $sale->company_id)->toBe((int) $this->owner->company_id)
        ->and((float) $sale->total_amount)->toBe(175.0)
        ->and($sale->items()->sole()->product_id)->toBe($this->product->id)
        ->and($this->owner->fresh()->branch_id)->toBeNull()
        ->and($this->owner->fresh()->is_system_owner)->toBeTrue()
        ->and(Product::find($this->foreignProduct->id))->not->toBeNull();
});

test('POS rejects forged foreign locations, products, customers and conversions before posting a sale', function () {
    $unit = Unit::where('company_id', $this->owner->company_id)->where('short_name', 'box')->firstOrFail()
        ->replicate()->fill(['company_id' => $this->foreignProduct->company_id]);
    $unit->save();
    $conversion = ProductUnitConversion::create([
        'company_id' => $this->foreignProduct->company_id,
        'product_id' => $this->foreignProduct->id, 'unit_id' => $unit->id,
        'conversion_factor' => 2, 'retail_price' => 200, 'active' => true, 'can_sell' => true,
    ]);
    Volt::test('pos.index')->set('branch_id', (string) $this->foreignBranch->id)->assertForbidden();

    $pos = Volt::test('pos.index')->assertDontSee($this->foreignCustomer->name)
        ->call('requestStockLocationChange', $this->foreignLocation->id)
        ->assertHasErrors('stock_location_id')->assertSet('stock_location_id', (string) $this->location->id)
        ->call('addProduct', $this->product->id, $this->location->id)
        ->set('cart.0.stock_location_id', $this->foreignLocation->id)->call('completeSale')
        ->assertHasErrors('cart.0.stock_location_id')
        ->set('cart.0.stock_location_id', $this->location->id)
        ->set('cart.0.product_id', $this->foreignProduct->id)->call('completeSale')->assertHasErrors('cart')
        ->set('cart.0.product_id', $this->product->id)
        ->set('customer_id', (string) $this->foreignCustomer->id)->call('completeSale')->assertHasErrors('customer_id')
        ->set('customer_id', '')
        ->call('changeLineUnit', 0, (string) $conversion->id)->assertHasErrors('cart.0.product_unit_conversion_id')
        ->set('cart.0.product_unit_conversion_id', $conversion->id)->call('completeSale')
        ->assertHasErrors('unit');

    expect(Sale::count())->toBe(0);
    $pos->set('cart.0.product_unit_conversion_id', null)->call('completeSale')->assertHasNoErrors();
    expect(Sale::count())->toBe(1);
});

test('foreign quotations and sales orders are unavailable to a branchless system owner in POS', function () {
    $cart = [['product_id' => $this->foreignProduct->id, 'stock_location_id' => $this->foreignLocation->id, 'quantity' => 1]];
    $branch = $this->foreignBranch->id;
    $this->actingAs($this->foreignActor);
    $quote = app(PosQuotationService::class)->create($this->foreignActor, $branch, $this->foreignCustomer->id, $cart,
        'retail', ['mode' => 'none'], ['quote_name' => 'Foreign document', 'quote_phone' => '0764123456', 'quote_date' => today()->toDateString()], (string) str()->uuid());
    $order = app(SalesOrderService::class)->create($this->foreignActor, $branch, $this->foreignCustomer->id, $cart,
        'retail', ['mode' => 'none'], (string) str()->uuid(), $this->foreignLocation->id);

    $this->actingAs($this->owner);
    $this->get(route('pos.index', ['quotation' => $quote->id]))->assertNotFound();
    $this->get(route('pos.index', ['order' => $order->id]))->assertOk()->assertSee(__('sales_orders.not_found'));
    Volt::test('pos.index')->set('barcode', $order->reference)->call('addBarcode')
        ->assertHasErrors('order')->assertSet('cart', [])->assertSet('source_order_id', null);
    expect(Sale::count())->toBe(0);
});

test('quotation handoff keeps an authorized cart and discards a stale foreign draft', function () {
    $component = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id);
    $quote = app(PosQuotationService::class)->create($this->owner, $this->branch->id, null, $component->get('cart'),
        'retail', ['mode' => 'none'], ['quote_name' => 'Yoo quotation', 'quote_phone' => '0764123456', 'quote_date' => today()->toDateString()], (string) str()->uuid());

    $key = 'pos-draft.'.$this->owner->company_id.'.'.$this->owner->id;
    $draft = [
        'cart' => $component->get('cart'), 'branch_id' => (string) $this->branch->id,
        'stock_location_id' => (string) $this->location->id, 'sale_type' => 'retail',
        'payments' => $component->get('payments'), 'customer_id' => '',
    ];
    $this->withSession([$key => $draft]);
    Volt::test('pos.index', ['quotation' => $quote->id])->assertSet('pending_quote_id', $quote->id)
        ->assertDispatched('open-modal', 'replace-pos-cart');

    $draft['cart'][0]['product_id'] = $this->foreignProduct->id;
    $this->withSession([$key => $draft])->get(route('pos.index', ['quotation' => $quote->id]))
        ->assertOk()->assertSee('The saved POS draft is no longer available')->assertSessionMissing($key);
});

test('an unrestricted Admin and a branch Cashier can still complete checkout', function (string $role) {
    $this->branch->update(['code' => 'YOO']);
    $staff = User::factory()->create([
        'company_id' => $this->owner->company_id, 'branch_id' => $role === 'Cashier' ? $this->branch->id : null,
        'is_system_owner' => false,
    ]);
    $staff->assignRole($role);
    $this->actingAs($staff)->get(route('pos.index'))->assertOk()->assertSee('Yoo POS product')->assertDontSee('AAA Foreign POS product');
    Volt::test('pos.index')->assertSet('branch_id', (string) $this->branch->id)
        ->call('addProduct', $this->product->id, $this->location->id)->call('completeSale')->assertHasNoErrors();

    expect(Sale::sole()->created_by)->toBe($staff->id)
        ->and((float) Sale::sole()->total_amount)->toBe(175.0);
})->with(['Admin', 'Cashier']);
