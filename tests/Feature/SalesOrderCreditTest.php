<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\CashbookService;
use App\Services\FinancialReportService;
use App\Services\InventoryService;
use App\Services\SalesOrderService;
use App\Support\InventorySettings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->actingAs($this->staff)->withSession(['staff_locale' => 'en']);
    $this->branch = $this->staff->branch_id;
    $this->location = StockLocation::query()->where('branch_id', $this->branch)->where('type', 'dispensing')->firstOrFail();
    $this->location->update(['status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true]);
    $this->settings = Setting::where('company_id', $this->staff->company_id)->firstOrFail();
    $this->settings->update(['tax_enabled' => false, 'show_receipt_after_sale' => false]);
    $this->product = Product::where('sku', 'BM-MAB-G28')->firstOrFail();
    $this->product->update(['selling_price' => 25000, 'buying_price' => 1000, 'taxable' => true, 'barcode' => 'FIXTURE-PRODUCT']);
    $this->customer = Customer::create([
        'company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'name' => 'Order Customer',
        'status' => 'active', 'customer_type' => 'credit', 'phone' => '0755000302', 'credit_limit' => 100000,
    ]);
    StockMovement::create([
        'company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'product_id' => $this->product->id,
        'stock_location_id' => $this->location->id, 'movement_type' => 'direct_stock_in', 'quantity' => 10,
        'quantity_in' => 10, 'quantity_out' => 0, 'unit_cost' => 1000, 'created_by' => $this->staff->id, 'movement_date' => today(),
    ]);
    $this->cart = [['product_id' => $this->product->id, 'quantity' => 1, 'stock_location_id' => $this->location->id]];
    $this->orders = app(SalesOrderService::class);
    $this->stock = app(InventoryService::class);
    Queue::fake();
    Http::preventStrayRequests();
});

function orderFixture($test, ?string $key = null, ?array $cart = null): SalesOrder
{
    return $test->orders->create($test->staff, $test->branch, $test->customer->id, $cart ?? $test->cart, 'retail',
        ['mode' => 'none'], $key ?? (string) str()->uuid(), $test->location->id);
}

function orderCheckout($test, SalesOrder $order, array $payments, ?string $key = null, ?string $review = null): Sale
{
    $current = $test->orders->restore($test->staff, $order);

    return $test->stock->completeSale($current['cart'], $payments, $test->customer->id, $test->location->id,
        $test->branch, $test->staff->id, creditDetails: ['expected_payment_date' => today()->addWeek()->toDateString()],
        idempotencyKey: $key ?? (string) str()->uuid(), discountDetails: ['mode' => 'none'],
        sourceOrderId: $order->id, orderReview: $review ?? SalesOrderService::snapshotToken($current));
}

test('authorized administrators can soft delete an eligible cancelled order', function (string $role) {
    $key = (string) str()->uuid();
    $order = orderFixture($this, key: $key);
    $this->orders->cancel($this->staff, $order->id, 'Duplicate request');
    $items = $order->items()->pluck('snapshot')->all();
    $tables = ['sales', 'sale_items', 'sale_payments', 'stock_movements', 'customer_payments', 'customer_payment_allocations', 'whatsapp_notifications', 'sms_notifications'];
    $counts = fn () => collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    $before = $counts();
    $actor = User::factory()->create(['company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'is_system_owner' => false]);
    if ($role === 'Order Observer') {
        Role::create(['company_id' => $actor->company_id, 'name' => $role, 'guard_name' => 'web'])->givePermissionTo('sales_orders.view');
    }
    $actor->assignRole($role);
    expect($actor->can('sales_orders.view'))->toBeTrue()
        ->and($actor->can('sales_orders.delete'))->toBeTrue();
    if ($role === 'Order Observer') {
        expect($actor->can('sales_orders.cancel'))->toBeFalse()->and($actor->can('sales_orders.print'))->toBeFalse();
    }

    $this->actingAs($actor)->get(route('sales-orders.index'))->assertOk()->assertSee($order->reference)
        ->assertSee('data-testid="delete-sales-order"', false);
    $this->delete(route('sales-orders.destroy', $order))->assertRedirect(route('sales-orders.index'))
        ->assertSessionHas('success', __('sales_orders.deleted'));
    $listing = $this->get(route('sales-orders.index', ['reference' => $order->reference]))->assertOk()
        ->assertDontSee('data-testid="delete-sales-order"', false);
    expect($listing->viewData('page')->isEmpty())->toBeTrue()->and($listing->viewData('stats')->has('cancelled'))->toBeFalse();
    $this->get(route('sales-orders.show', $order))->assertNotFound();
    $this->deleteJson(route('sales-orders.destroy', $order))->assertNotFound();

    $deleted = SalesOrder::withTrashed()->findOrFail($order->id);
    expect($deleted->deleted_by)->toBe($actor->id)->and($deleted->trashed())->toBeTrue()
        ->and($deleted->cancellation_reason)->toBe('Duplicate request')->and($deleted->items()->pluck('snapshot')->all())->toBe($items)
        ->and($counts())->toBe($before);
    Queue::assertNothingPushed();

    $this->actingAs($this->staff)->get(route('sales-orders.print', $order))->assertNotFound();
    Volt::test('pos.index')->call('requestOrder', $order->id)->assertHasErrors('order')->assertSet('source_order_id', null);
    expect(fn () => orderFixture($this, key: $key))->toThrow(ValidationException::class);
    expect(orderFixture($this)->reference)->toBe(substr($order->reference, 0, -6).'000002');
})->with(['Admin', 'Super Admin']);

test('only cancelled orders without linked sales or payments can be deleted', function () {
    $awaiting = orderFixture($this);
    $completed = orderFixture($this);
    $this->from(route('sales-orders.index'))->delete(route('sales-orders.destroy', $awaiting))
        ->assertRedirect(route('sales-orders.index'))->assertSessionHasErrors('order');
    $sale = orderCheckout($this, $completed, [['payment_method' => 'cash', 'amount' => '25000']]);
    $this->from(route('sales-orders.index'))->delete(route('sales-orders.destroy', $completed))
        ->assertRedirect(route('sales-orders.index'))->assertSessionHasErrors('order');
    expect($sale->checkoutPayments()->exists())->toBeTrue();

    // Retain protection even when imported data marks a linked order as cancelled.
    $completed->update(['status' => 'cancelled']);
    $this->get(route('sales-orders.index'))->assertOk()->assertDontSee('data-testid="delete-sales-order"', false);
    $this->from(route('sales-orders.index'))->delete(route('sales-orders.destroy', $completed))
        ->assertRedirect(route('sales-orders.index'))->assertSessionHasErrors('order');
    expect($completed->fresh()->trashed())->toBeFalse()->and($awaiting->fresh()->trashed())->toBeFalse();
});

test('deleting a cancelled order respects permission company and branch boundaries', function () {
    $order = orderFixture($this);
    $this->orders->cancel($this->staff, $order->id, 'Duplicate request');
    $company = Company::create(['company_name' => 'External tenant', 'business_type' => 'hardware', 'phone' => '255711990021', 'whatsapp_number' => '255711990021']);
    $branch = Branch::create(['company_id' => $this->staff->company_id, 'name' => 'Separate branch', 'code' => 'ORDER-OTHER']);
    $denied = User::factory()->create(['company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'is_system_owner' => false]);
    $this->actingAs($denied)->deleteJson(route('sales-orders.destroy', $order))->assertForbidden();

    foreach ([[$company->id, null], [$this->staff->company_id, $branch->id]] as [$tenantId, $branchId]) {
        auth()->logout();
        $actor = User::factory()->create(['company_id' => $tenantId, 'branch_id' => $branchId, 'is_system_owner' => false]);
        $actor->givePermissionTo(['sales_orders.view', 'sales_orders.delete']);
        $this->actingAs($actor)->deleteJson(route('sales-orders.destroy', $order))->assertNotFound();
    }
    expect(SalesOrder::withoutGlobalScopes()->findOrFail($order->id)->deleted_at)->toBeNull();
});

test('POS prints and clears a persisted financially neutral order with a genuine barcode and three print formats', function () {
    $tables = ['sales', 'sale_items', 'sale_payments', 'stock_movements', 'customer_payments', 'customer_payment_allocations', 'whatsapp_notifications', 'sms_notifications'];
    $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    $pos = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id)
        ->set('customer_id', (string) $this->customer->id)->set('payments.0.amount', '10000');
    $pos->call('openPrintOrder')->assertSet('order_name', $this->customer->name)->assertSet('order_phone', $this->customer->phone)
        ->assertSet('order_date', app(\App\Support\PosSaleDate::class)->today($this->staff->company_id))
        ->assertSet('order_paper', $this->settings->default_receipt_width)
        ->call('printOrder')->assertHasNoErrors()->assertSet('cart', []);
    $order = SalesOrder::sole();
    $pos->assertRedirect(route('sales-orders.print', ['order' => $order->id, 'autoprint' => 1]));
    expect($order->status)->toBe('awaiting_payment')->and($order->reference)->toMatch('/^ORD-\d{4}-\d{6}$/')
        ->and($order->items()->sole()->snapshot)->toMatchArray([
            'product_id' => $this->product->id, 'stock_location_id' => $this->location->id,
            'unit_price' => 25000, 'tax_amount' => 0, 'discount_amount' => 0,
        ]);
    foreach (['58', '80', 'a4'] as $paper) {
        $this->get(route('sales-orders.print', ['order' => $order, 'paper' => $paper]))
            ->assertOk()->assertSee('CUSTOMER ORDER')->assertSee('Awaiting Payment')->assertSee('Code 128 '.$order->reference)->assertSee('25,000')
            ->assertSee($this->customer->name)->assertSee($this->customer->phone)
            ->assertSee($this->location->name)->assertSee('Retail')
            ->assertSee('data-paper-size="'.$paper.'"', false)->assertSee('data-receipt-actions', false)
            ->assertSee('receipt-item-location', false)->assertSee('printCustomerReceipt()', false)
            ->assertSee('window.location.assign(window.hardexReceiptReturnUrl)', false)
            ->assertSee(__('sales_orders.view_all'))->assertDontSee(__('sales_orders.amount_paid'))
            ->assertDontSee("window.addEventListener('load', window.printCustomerReceipt", false);
    }
    $this->get(route('sales-orders.print', ['order' => $order, 'autoprint' => 1]))->assertOk()
        ->assertSee("window.addEventListener('load', window.printCustomerReceipt", false);
    auth()->logout();
    $this->get(route('sales-orders.show', $order))->assertRedirect(route('login'));
    $this->actingAs($this->staff)->get(route('sales-orders.index', ['reference' => $order->reference]))->assertOk()->assertSee($order->reference);
    expect(SalesOrder::count())->toBe(1)
        ->and(collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all())->toBe($before);
    Queue::assertNothingPushed();
});

test('both previews use the live company paper setting and keep overrides request-local', function () {
    $order = orderFixture($this);
    $order->update(['paper_size' => '58']);
    $sale = orderCheckout($this, $order, [['payment_method' => 'cash', 'amount' => '25000']]);

    foreach (InventorySettings::RECEIPT_WIDTHS as $width) {
        Volt::test('settings.inventory')->set('default_receipt_width', $width)->call('saveReceiptSettings')->assertHasNoErrors();
        foreach ([['sales.receipt', ['sale' => $sale]], ['sales-orders.print', ['order' => $order]],
            ['sales-orders.print', ['order' => $order, 'autoprint' => 1]]] as [$route, $parameters]) {
            $this->get(route($route, $parameters))->assertOk()->assertSee('data-paper-size="'.$width.'"', false);
            foreach (InventorySettings::RECEIPT_PAPER_SIZES as $override) {
                $this->get(route($route, $parameters + ['paper' => $override]))->assertOk()
                    ->assertSee('data-paper-size="'.$override.'"', false);
            }
            $this->get(route($route, $parameters))->assertOk()->assertSee('data-paper-size="'.$width.'"', false);
        }
        expect($this->settings->fresh()->default_receipt_width)->toBe($width);
    }
    expect($order->refresh()->paper_size)->toBe('58');
});

test('order conversion posts one full, mixed-partial or credit sale through the usual transaction', function (array $payments, string $paid, string $balance, string $status) {
    $order = orderFixture($this, $key = (string) str()->uuid());
    expect(orderFixture($this, $key)->id)->toBe($order->id);
    $sale = orderCheckout($this, $order, $payments, $key);
    expect($sale->source_order_id)->toBe($order->id)->and($order->refresh()->status)->toBe('completed')
        ->and($sale->paid_amount)->toBe($paid)->and($sale->balance_amount)->toBe($balance)->and($sale->payment_status)->toBe($status)
        ->and((float) $sale->payments()->sum('amount'))->toBe((float) $paid)
        ->and((float) $this->customer->refresh()->balance_amount)->toBe((float) $balance)
        ->and($this->stock->getProductStock($this->product->id, $this->location->id, $this->branch))->toBe(9.0);
    expect(fn () => orderCheckout($this, $order, $payments))->toThrow(ValidationException::class);
    expect(Sale::count())->toBe(1);
    $this->get(route('sales.receipt', ['sale' => $sale, 'paper' => 'a4']))->assertOk()->assertSee($order->reference)
        ->assertSee(__('sales_orders.'.$status))->assertSee('Outstanding balance');
})->with([
    'paid' => [[['payment_method' => 'cash', 'amount' => '25000']], '25000.00', '0.00', 'paid'],
    'mixed partial' => [[['payment_method' => 'cash', 'amount' => '5000'], ['payment_method' => 'mobile_money', 'amount' => '5000'], ['payment_method' => 'credit', 'amount' => '0']], '10000.00', '15000.00', 'partial'],
    'credit' => [[['payment_method' => 'credit', 'amount' => '0']], '0.00', '25000.00', 'unpaid'],
]);

test('partial POS tender survives enabling credit, requires a customer and supports later allocated repayments', function () {
    $pos = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id)
        ->set('payments.0.amount', '10000')->assertSet('payments.0.amount', '10000')
        ->call('completeSale')->assertHasErrors(['payments'])
        ->call('addCreditBalance')->assertSet('payments.0.amount', '10000')
        ->call('completeSale')->assertHasErrors(['customer_id'])
        ->set('customer_id', (string) $this->customer->id)->assertSet('payments.0.amount', '10000')
        ->call('completeSale')->assertHasNoErrors();
    $sale = Sale::sole();
    expect($sale->balance_amount)->toBe('15000.00')->and($sale->payment_status)->toBe('partial');
    $base = ['payment_method' => 'cash', 'payment_date' => today()->toDateString(), 'branch_id' => $this->branch, 'sale_id' => $sale->id];
    $repay = app(AccountingService::class);
    $payment = $repay->receiveCustomerPayment($this->customer, $base + ['amount' => '5000', 'payment_submission_key' => $key = (string) str()->uuid()], $this->staff->id);
    expect($sale->refresh()->balance_amount)->toBe('10000.00')->and($payment->allocations()->sole()->sale_id)->toBe($sale->id);
    expect($repay->receiveCustomerPayment($this->customer, $base + ['amount' => '5000', 'payment_submission_key' => $key], $this->staff->id)->id)->toBe($payment->id);
    $repay->receiveCustomerPayment($this->customer, $base + ['amount' => '10000'], $this->staff->id);
    expect($sale->refresh()->payment_status)->toBe('paid')->and($sale->paid_amount)->toBe('25000.00')
        ->and($sale->balance_amount)->toBe('0.00')->and(Sale::count())->toBe(1)
        ->and(StockMovement::where('movement_type', 'sale_out')->count())->toBe(1)
        ->and(app(CashbookService::class)->totals($this->branch, today()->toDateString())['cash_in'])->toBe(25000.0);
    $this->get(route('sales.receipt', $sale))->assertOk()->assertSee('Paid at checkout')->assertSee('Later repayments')->assertSee('15,000');
    $this->get(route('customer-payments.receipt', $payment))->assertOk()->assertSee($payment->receipt_number)
        ->assertSee($sale->sale_number)->assertSee('5,000');
});

test('price and stock changes block conversion without posting and cancellation preserves the order', function () {
    $order = orderFixture($this);
    $stale = SalesOrderService::snapshotToken($this->orders->restore($this->staff, $order));
    $this->product->update(['selling_price' => 26000]);
    $payments = [['payment_method' => 'cash', 'amount' => '26000']];
    expect(fn () => orderCheckout($this, $order, $payments, review: $stale))->toThrow(ValidationException::class);
    StockMovement::where('product_id', $this->product->id)->where('stock_location_id', $this->location->id)->delete();
    expect(fn () => orderCheckout($this, $order, $payments))->toThrow(ValidationException::class);
    expect($order->refresh()->status)->toBe('awaiting_payment')->and(Sale::count())->toBe(0);
    $this->orders->cancel($this->staff, $order->id, 'Customer requested cancellation');
    expect($order->refresh()->status)->toBe('cancelled')->and($order->cancelled_by)->toBe($this->staff->id)
        ->and($order->items()->count())->toBe(1);
});

test('opening a saved order replaces the POS draft and prepares checkout without confirmation', function () {
    $order = orderFixture($this);
    $pos = Volt::test('pos.index')->set('barcode', 'FIXTURE-PRODUCT')->call('addBarcode')->assertCount('cart', 1);
    $pos->set('cart.0.quantity', '2')->set('payments.0.amount', '127')->call('addPayment')->set('payments.1.amount', '38');
    $before = StockMovement::count();
    $pos->set('barcode', $order->reference)->call('addBarcode')
        ->assertSet('source_order_id', $order->id)->assertSet('customer_id', (string) $this->customer->id)
        ->assertSet('order_customer_name', $this->customer->name)->assertSet('order_customer_phone', $this->customer->phone)
        ->assertSet('order_review', [])->assertSet('cart.0.quantity', '1')->assertCount('payments', 1)
        ->assertSet('payments.0.amount', '25000')->assertSee($order->reference)->assertNotDispatched('open-modal')
        ->assertHasNoErrors();
    expect($pos->get('reviewed_order_token'))->not->toBeNull();
    expect(Sale::count())->toBe(0)->and(StockMovement::count())->toBe($before)
        ->and($order->refresh()->status)->toBe('awaiting_payment');
});

test('opening and completing an order require explicit approval only for genuine price changes', function () {
    $order = orderFixture($this);
    $this->product->update(['selling_price' => 26000]);

    $pos = Volt::test('pos.index')->call('requestOrder', $order->id)
        ->assertDispatched('open-modal', 'review-sales-order')->assertSet('cart.0.unit_price', '25000')
        ->assertSet('reviewed_order_token', null)->call('completeSale')->assertHasErrors('order');
    expect(Sale::count())->toBe(0);

    $pos->call('acceptSalesOrderReview')->assertHasNoErrors()->assertSet('cart.0.unit_price', '26000');
    $this->product->update(['selling_price' => 27000]);
    $pos->call('completeSale')->assertHasErrors('order')->assertDispatched('open-modal', 'review-sales-order')
        ->assertSet('cart.0.unit_price', '26000')->assertSet('reviewed_order_token', null);
    expect(Sale::count())->toBe(0);

    $pos->call('acceptSalesOrderReview')->assertHasNoErrors()->assertSet('payments.0.amount', '27000')
        ->call('completeSale')->assertHasNoErrors();
    expect(Sale::sole()->total_amount)->toBe('27000.00')->and($order->refresh()->status)->toBe('completed');
});

test('an unchanged wholesale order restores its saved discount and VAT on the POS route', function () {
    $this->product->update(['wholesale_price' => 22000]);
    $this->settings->update(['tax_enabled' => true]);
    $order = $this->orders->create($this->staff, $this->branch, $this->customer->id, $this->cart, 'wholesale',
        ['mode' => 'order', 'type' => 'fixed', 'value' => 1000], (string) str()->uuid(), $this->location->id);
    $draftKey = 'pos-draft.'.$this->staff->company_id.'.'.$this->staff->id;
    $this->withSession([$draftKey => ['payments' => [['payment_method' => 'cash', 'amount' => '127']], 'credit_enabled' => true]])
        ->get(route('pos.index', ['order' => $order->id]))->assertOk()->assertSee($order->reference);

    $pos = Volt::test('pos.index')->call('requestOrder', $order->id)->assertHasNoErrors()->assertNotDispatched('open-modal')
        ->assertSet('sale_type', 'wholesale')->assertSet('discount_mode', 'order')->assertSet('order_discount_value', '1000');
    expect((float) $pos->get('cart.0.unit_price'))->toBe(22000.0)
        ->and((float) $pos->get('cart.0.tax_amount'))->toBe((float) $order->tax_amount)
        ->and((float) $pos->get('payments.0.amount'))->toBe((float) $order->total_amount)
        ->and($pos->get('reviewed_order_token'))->not->toBeNull();

    $pos->call('completeSale')->assertHasNoErrors();
    $sale = Sale::sole();
    expect($sale->sale_type)->toBe('wholesale')->and($sale->discount_amount)->toBe('1000.00')
        ->and($sale->tax_amount)->toBe($order->tax_amount)->and($sale->total_amount)->toBe($order->total_amount);
});

test('credit guard enforces existing exposure, sale permissions and tenant-scoped print access', function () {
    $this->customer->update(['credit_limit' => 20000, 'opening_balance' => 6000]);
    $order = orderFixture($this);
    expect(fn () => orderCheckout($this, $order, [['payment_method' => 'cash', 'amount' => '10000'], ['payment_method' => 'credit', 'amount' => '0']]))
        ->toThrow(ValidationException::class);
    expect(Sale::count())->toBe(0);
    auth()->logout();
    $other = Company::create(['company_name' => 'Other company', 'business_type' => 'hardware', 'phone' => '255711000002', 'whatsapp_number' => '255711000002']);
    Setting::create(['company_id' => $other->id, 'company_name' => $other->company_name]);
    $actor = User::factory()->create(['company_id' => $other->id, 'branch_id' => null, 'is_system_owner' => false]);
    $actor->givePermissionTo(['sales_orders.view', 'sales_orders.print']);
    $this->actingAs($actor)->get(route('sales-orders.print', $order))->assertNotFound();
    $this->get(route('sales-orders.index'))->assertOk()->assertDontSee($order->reference);
    $actor->givePermissionTo('sales.create');
    $this->get(route('pos.index', ['order' => $order->id]))->assertForbidden();
    $actor->givePermissionTo('sales_orders.convert');
    $this->get(route('pos.index', ['order' => $order->id]))->assertOk()
        ->assertSee(__('sales_orders.not_found'))->assertDontSee($order->reference);
});

test('VAT snapshots survive printing and a fresh sale calculation honors company tax settings and cash change', function () {
    $this->settings->update(['tax_enabled' => true]);
    $order = orderFixture($this);
    expect($order->tax_amount)->toBe('4500.00')->and($order->total_amount)->toBe('29500.00');
    $this->get(route('sales-orders.print', $order))->assertOk()->assertSee('4,500')->assertSee('29,500');

    $sale = orderCheckout($this, $order, [['payment_method' => 'cash', 'amount' => '30000.25']]);
    expect($sale->change_amount)->toBe('500.25')->and($sale->paid_amount)->toBe('29500.00')
        ->and($sale->checkoutPayments()->sole()->amount)->toBe('29500.00');

    $this->settings->update(['tax_enabled' => false]);
    $plainOrder = orderFixture($this);
    expect($plainOrder->tax_amount)->toBe('0.00')->and($plainOrder->total_amount)->toBe('25000.00');
    expect(app(FinancialReportService::class)->profitLoss($this->branch, today()->toDateString(), today()->toDateString())['revenue'])
        ->toBe(29500.0);
    $this->get(route('reports.sales'))->assertOk()->assertSee('29,500')->assertSee('Collections for these sales by method');
});

test('unauthorized credit and invalid payment data leave stock and receivables untouched', function () {
    $cashier = User::factory()->create(['company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'is_system_owner' => false]);
    $cashier->givePermissionTo('sales.create');
    $checkout = fn (array $payments) => $this->stock->completeSale($this->cart, $payments, $this->customer->id, $this->location->id,
        $this->branch, $cashier->id, discountDetails: ['mode' => 'none'], posCheckout: true);
    expect(fn () => $checkout([['payment_method' => 'credit', 'amount' => '0']]))->toThrow(ValidationException::class)
        ->and(fn () => $checkout([['payment_method' => 'cash', 'amount' => '-1']]))->toThrow(ValidationException::class)
        ->and(fn () => $checkout([['payment_method' => 'not-a-payment-method', 'amount' => '25000']]))->toThrow(ValidationException::class);
    expect(Sale::count())->toBe(0)->and(StockMovement::where('movement_type', 'sale_out')->count())->toBe(0);
});

test('multi-location orders preserve separate stock and historical labels for a shared product', function () {
    $this->staff->update(['sales_location_access' => 'both']);
    $this->settings->update(['enable_warehouse' => true, 'allow_sales_from_store' => true]);
    $warehouse = $this->location->replicate()->fill([
        'name' => 'Order warehouse', 'code' => 'ORD-WH', 'type' => 'store', 'is_warehouse' => true,
        'is_dispensing_location' => false, 'is_default' => false,
    ]);
    $warehouse->save();
    $product = $this->product->replicate()->fill(['branch_id' => null, 'sku' => 'ORD-SHARED', 'barcode' => null, 'selling_price' => 2000]);
    $product->save();
    StockMovement::create([
        'company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'product_id' => $product->id,
        'stock_location_id' => $warehouse->id, 'movement_type' => 'opening_stock', 'quantity' => 8,
        'quantity_in' => 8, 'quantity_out' => 0, 'unit_cost' => 1000, 'created_by' => $this->staff->id, 'movement_date' => today(),
    ]);
    $locationName = $this->location->name;
    $warehouseName = $warehouse->name;
    $cart = [...$this->cart,
        ['product_id' => $product->id, 'stock_location_id' => $warehouse->id, 'quantity' => 2],
        ['product_id' => $product->id, 'stock_location_id' => $this->location->id, 'quantity' => 1],
    ];
    $ledgerCount = StockMovement::count();
    $order = orderFixture($this, cart: $cart);
    $locations = [$this->location->id, $warehouse->id, $this->location->id];
    expect($order->items()->orderBy('id')->pluck('stock_location_id')->all())->toBe($locations)
        ->and(array_column($this->orders->lines($order), 'stock_location_name_snapshot'))->toBe([$locationName, $warehouseName, $locationName]);

    $warehouse->update(['name' => 'Renamed stock location', 'can_sell' => false]);
    Volt::test('pos.index')->call('requestOrder', $order->id)->assertHasErrors('order')->assertSet('cart', []);
    foreach (InventorySettings::RECEIPT_PAPER_SIZES as $paper) {
        $this->get(route('sales-orders.print', ['order' => $order, 'paper' => $paper]))
            ->assertOk()->assertSeeInOrder([$locationName, $warehouseName, $locationName])->assertDontSee('Renamed stock location');
    }
    $this->get(route('sales-orders.show', $order))->assertOk()->assertSeeInOrder([$locationName, $warehouseName, $locationName]);
    expect(StockMovement::count())->toBe($ledgerCount)->and(Sale::count())->toBe(0);

    $warehouse->update(['can_sell' => true]);
    $pos = Volt::test('pos.index')->call('requestOrder', $order->id)->assertHasNoErrors()->assertNotDispatched('open-modal');
    expect($pos->get('order_stock_warnings'))->not->toBeEmpty();
    expect(array_column($pos->get('cart'), 'stock_location_id'))->toBe($locations);
    $pos->call('changeLineLocation', 1, $this->location->id)->assertHasErrors('order')->assertSet('cart.1.stock_location_id', $warehouse->id);
    $pos->call('completeSale')->assertHasErrors('cart.2.quantity')->assertSee($locationName);
    expect(StockMovement::count())->toBe($ledgerCount)->and(Sale::count())->toBe(0);

    StockMovement::create([
        'company_id' => $this->staff->company_id, 'branch_id' => $this->branch, 'product_id' => $product->id,
        'stock_location_id' => $this->location->id, 'movement_type' => 'opening_stock', 'quantity' => 4,
        'quantity_in' => 4, 'quantity_out' => 0, 'unit_cost' => 1000, 'created_by' => $this->staff->id, 'movement_date' => today(),
    ]);
    $sale = orderCheckout($this, $order, [['payment_method' => 'cash', 'amount' => '31000']]);
    expect($sale->items()->orderBy('id')->pluck('stock_location_id')->all())->toBe($locations)
        ->and($this->stock->getProductStock($product->id, $warehouse->id, $this->branch))->toBe(6.0)
        ->and($this->stock->getProductStock($product->id, $this->location->id, $this->branch))->toBe(3.0)
        ->and(StockMovement::where('reference_type', Sale::class)->where('reference_id', $sale->id)->where('movement_type', 'sale_out')->count())->toBe(3);
});

test('cancelling the completed sale returns stock without reopening the order', function () {
    $order = orderFixture($this);
    $sale = orderCheckout($this, $order, [['payment_method' => 'cash', 'amount' => '10000'], ['payment_method' => 'credit', 'amount' => '0']]);
    $cancelled = $this->stock->cancelSale($sale->id, $this->staff->id);

    expect($cancelled->status)->toBe('cancelled')
        ->and($order->refresh()->status)->toBe('completed')
        ->and($this->stock->getProductStock($this->product->id, $this->location->id, $this->branch))->toBe(10.0)
        ->and($this->customer->refresh()->balance_amount)->toBe('0.00')
        ->and($sale->payments()->count())->toBe(1);
    expect(fn () => $this->orders->cancel($this->staff, $order->id, 'Already completed'))->toThrow(ValidationException::class);
});

test('POS toggles credit without losing tender or payment feedback and can print while underpaid', function () {
    $this->product->update(['selling_price' => 36000, 'taxable' => false]);

    $pos = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id)
        ->set('payments.0.amount', '3600')
        ->call('completeSale')->assertHasErrors('payments')->assertHasNoErrors('sale')
        ->call('addCreditBalance')->assertHasNoErrors('payments')->assertSet('credit_enabled', true)
        ->assertSet('payments.0.amount', '3600')->assertSee(__('sales_orders.partial'))
        ->assertSee('32,400')
        ->call('completeSale')->assertHasErrors('customer_id')
        ->set('customer_id', (string) $this->customer->id)->assertHasNoErrors('customer_id')
        ->set('payments.0.amount', '0')->assertSee(__('sales_orders.full_credit'))
        ->set('payments.0.amount', '3600')
        ->call('addCreditBalance')->assertSet('credit_enabled', false)->assertSet('payments.0.amount', '3600')
        ->call('completeSale')->assertHasErrors('payments')->assertHasNoErrors('sale')
        ->call('openPrintOrder')->set('order_name', 'Walk-in verification')->call('printOrder')->assertHasNoErrors()->assertSet('cart', []);

    $order = SalesOrder::sole();
    $pos->assertRedirect(route('sales-orders.print', ['order' => $order->id, 'autoprint' => 1]));
    expect($order->total_amount)->toBe('36000.00')->and($order->status)->toBe('awaiting_payment')
        ->and(Sale::count())->toBe(0);
});

test('a manually named order stays searchable and reprintable without creating a customer or posting transactions', function () {
    $this->settings->update(['default_receipt_width' => '58']);
    $name = 'Walk-in '.str_repeat('LongCustomerName', 12);
    $phone = '+255 755 123 450';
    $notes = "Call when ready.\nUse the side entrance.";
    $tables = ['customers', 'sales', 'sale_payments', 'stock_movements', 'customer_payments', 'whatsapp_notifications', 'sms_notifications'];
    $counts = fn () => collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    $before = $counts();

    $pos = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id)
        ->call('openPrintOrder')->assertSet('order_name', '')->assertSet('order_paper', '58')
        ->set('order_name', '   ')->call('printOrder')->assertHasErrors('order_name')
        ->set('order_name', $name)->set('order_phone', $phone)->set('order_notes', $notes)->set('order_paper', '80')
        ->call('printOrder')->assertHasNoErrors();

    $order = SalesOrder::sole();
    $pos->assertRedirect(route('sales-orders.print', ['order' => $order->id, 'autoprint' => 1, 'paper' => '80']));
    expect($order->customer_id)->toBeNull()->and($order->customer_name)->toBe($name)
        ->and($order->customer_phone)->toBe($phone)->and($order->notes)->toBe($notes)->and($order->paper_size)->toBe('80');

    auth()->logout();
    $this->get(route('sales-orders.print', ['order' => $order]))->assertRedirect(route('login'));
    $this->actingAs($this->staff);
    foreach (['reference' => $order->reference, 'customer' => $name, 'phone' => $phone] as $key => $value) {
        $this->get(route('sales-orders.index', [$key => $value]))->assertOk()->assertSee($order->reference)->assertSee($name)->assertSee($phone);
    }
    $this->get(route('sales-orders.print', $order))->assertOk()->assertSee('data-paper="58"', false);
    foreach (InventorySettings::RECEIPT_PAPER_SIZES as $paper) {
        $this->get(route('sales-orders.print', ['order' => $order, 'paper' => $paper]))->assertOk()
            ->assertSee($name)->assertSee($phone)->assertSee($notes)->assertSee('NOT A PAYMENT RECEIPT')->assertSee('Code 128 '.$order->reference);
    }

    expect($counts())->toBe($before)->and(SalesOrder::count())->toBe(1)
        ->and($this->settings->fresh()->default_receipt_width)->toBe('58');
    Queue::assertNothingPushed();
});

test('an unregistered order converts through the existing walk-in and credit rules', function (bool $partial) {
    $order = $this->orders->create($this->staff, $this->branch, null, $this->cart, 'retail', ['mode' => 'none'],
        (string) str()->uuid(), $this->location->id, ['order_name' => 'Saved Walk-in', 'order_phone' => '0755014321']);

    $pos = Volt::test('pos.index')->call('requestOrder', $order->id)
        ->assertHasNoErrors()->assertSet('customer_id', '')->assertSee('Saved Walk-in')->assertSee('0755014321');
    if ($partial) {
        $pos->set('payments.0.amount', '5000')->call('addCreditBalance')->call('completeSale')->assertHasErrors('customer_id')
            ->call('openQuickCustomerModal')->assertSet('quick_customer_name', 'Saved Walk-in')->assertSet('quick_customer_phone', '0755014321')
            ->call('saveQuickCustomer')->assertHasNoErrors()->assertSet('payments.0.amount', '5000');
    }
    $pos->call('completeSale')->assertHasNoErrors();

    $sale = Sale::sole();
    expect($sale->source_order_id)->toBe($order->id)->and($order->refresh()->status)->toBe('completed')
        ->and($sale->paid_amount)->toBe($partial ? '5000.00' : '25000.00')
        ->and($sale->balance_amount)->toBe($partial ? '20000.00' : '0.00');
    if ($partial) {
        expect(Customer::findOrFail($sale->customer_id)->name)->toBe('Saved Walk-in');
    } else {
        expect($sale->customer_id)->toBeNull();
    }
})->with(['paid walk-in' => false, 'partial after registration' => true]);

test('ordinary staff cannot delete cancelled orders without dedicated permission', function (string $role) {
    $order = orderFixture($this);

    $this->orders->cancel(
        $this->staff,
        $order->id,
        'Duplicate request'
    );

    $actor = User::factory()->create([
        'company_id' => $this->staff->company_id,
        'branch_id' => $this->branch,
        'is_system_owner' => false,
    ]);

    if ($role === 'Order Observer') {
        Role::create([
            'company_id' => $actor->company_id,
            'name' => $role,
            'guard_name' => 'web',
        ])->givePermissionTo('sales_orders.view');
    }

    if ($role === 'Order Staff') {
        Role::create([
            'company_id' => $actor->company_id,
            'name' => $role,
            'guard_name' => 'web',
        ])->givePermissionTo(
            \App\Support\SalesOrderPermissions::DEFAULTS
        );
    }

    $actor->assignRole($role);

    expect($actor->fresh()->can('sales_orders.view'))
        ->toBeTrue()
        ->and($actor->fresh()->can('sales_orders.delete'))
        ->toBeFalse();

    $this->actingAs($actor)
        ->get(route('sales-orders.index'))
        ->assertOk()
        ->assertSee($order->reference)
        ->assertDontSee('data-testid="delete-sales-order"', false);

    $this->deleteJson(route('sales-orders.destroy', $order))
        ->assertForbidden();

    expect(fn () => $this->orders->delete($actor, $order->id))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);

    expect($order->fresh()->trashed())->toBeFalse()
        ->and($order->fresh()->deleted_by)->toBeNull();

})->with(['Cashier', 'Manager', 'Order Observer', 'Order Staff']);
