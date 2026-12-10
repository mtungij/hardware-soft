<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceivingNote;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseCostType;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PurchaseCostBreakdownService;
use App\Support\InventorySettings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->branch = Branch::findOrFail($this->admin->branch_id);
    $this->actingAs($this->admin);
    $this->product = Product::query()->orderBy('id')->firstOrFail();
    $this->supplier = Supplier::create([
        'company_id' => $this->branch->company_id,
        'branch_id' => $this->branch->id,
        'name' => 'Synthetic Receiving Supplier',
        'phone' => '255700000301',
        'status' => 'active',
    ]);
    $this->inventory = app(InventoryService::class);
    $this->store = $this->inventory->getMainStoreLocation($this->branch->id);
    $this->counter = $this->inventory->getDispensingLocation($this->branch->id);
    $this->store->update(['can_receive_stock' => true, 'can_sell' => false, 'is_sellable' => false]);
});

function receiptIntegrityPurchaseForm(object $test, string $reference, int $quantity, int $paid = 0): object
{
    return Volt::test('purchases.create')
        ->set('supplier_id', (string) $test->supplier->id)
        ->call('selectProduct', 0, (string) $test->product->id)
        ->set('items.0.use_base_unit', true)
        ->set('items.0.ordered_quantity', (string) $quantity)
        ->set('items.0.cost_price', '100')
        ->set('paid_amount', (string) $paid)
        ->set('reference_number', $reference);
}

function receiptIntegrityStock(object $test, ?StockLocation $location = null): float
{
    return $test->inventory->getProductStock($test->product->id, ($location ?? $test->store)->id,
        $test->branch->id, $test->branch->company_id);
}

function receiptIntegrityMovements(Purchase $purchase)
{
    return StockMovement::query()->where('reference_type', GoodsReceivingNote::class)
        ->whereIn('reference_id', $purchase->goodsReceivingNotes()->select('id'))
        ->where('movement_type', 'purchase_receipt');
}

test('deferred receipt reconciles the selected location, POS and supplier balances', function (int $paid) {
    $reference = 'INVESTIGATION-DEFERRED';
    StockMovement::query()->create([
        'company_id' => $this->branch->company_id,
        'branch_id' => $this->branch->id,
        'stock_location_id' => $this->store->id,
        'product_id' => $this->product->id,
        'movement_type' => 'opening_stock',
        'quantity' => 100,
        'quantity_in' => 100,
        'quantity_out' => 0,
        'unit_cost' => 100,
        'created_by' => $this->admin->id,
        'movement_date' => today(),
    ]);
    $opening = receiptIntegrityStock($this);
    $counterOpening = receiptIntegrityStock($this, $this->counter);
    receiptIntegrityPurchaseForm($this, $reference, 50, $paid)
        ->set('save_status', 'ordered')->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', $reference)->firstOrFail();
    $item = $purchase->items()->sole();
    $financialBefore = $purchase->only(['total_amount', 'payment_status', 'paid_amount', 'balance_amount']);
    $paymentsBefore = SupplierPayment::where('purchase_id', $purchase->id)->count();
    expect($opening)->toBe(100.0)
        ->and(receiptIntegrityStock($this))->toBe(100.0)
        ->and($purchase->status)->toBe('ordered')
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(0)
        ->and($purchase->goodsReceivingNotes()->count())->toBe(0);
    $this->get(route('purchases.index'))->assertOk();
    $this->get(route('purchases.show', $purchase))->assertOk();
    $this->get(route('purchases.receive', $purchase))->assertOk();

    $first = Volt::test('purchases.receive', ['purchase' => $purchase])
        ->set('default_stock_location_id', (string) $this->store->id)
        ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
        ->set("lines.{$item->id}.quantity", '20');
    $first->call('postReceipt')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase));
    expect(receiptIntegrityStock($this))->toBe(120.0)
        ->and($purchase->fresh()->status)->toBe('ordered')
        ->and((float) $item->fresh()->base_received_quantity)->toBe(20.0);

    Volt::test('purchases.receive', ['purchase' => $purchase->fresh()])
        ->set('default_stock_location_id', (string) $this->store->id)
        ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
        ->set("lines.{$item->id}.quantity", '30')
        ->call('postReceipt')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase));
    expect(receiptIntegrityStock($this))->toBe(150.0)
        ->and(receiptIntegrityStock($this, $this->counter))->toBe($counterOpening)
        ->and($purchase->fresh()->status)->toBe('received')
        ->and((float) receiptIntegrityMovements($purchase)->sum('quantity_in'))->toBe(50.0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(2)
        ->and($purchase->goodsReceivingNotes()->where('status', 'posted')->count())->toBe(2)
        ->and($purchase->fresh()->only(array_keys($financialBefore)))->toBe($financialBefore)
        ->and(SupplierPayment::where('purchase_id', $purchase->id)->count())->toBe($paymentsBefore);
    $this->get(route('purchases.receive', $purchase))->assertForbidden();
    $this->get('/store-stock?search='.urlencode($this->product->name))
        ->assertOk()->assertSee($this->product->name)->assertSee('150');
    $this->get('/pos')->assertOk();
    expect(InventorySettings::posSaleLocations($this->admin, $this->branch->id)->contains('id', $this->store->id))
        ->toBeFalse();
})->with(['credit' => [0], 'partial payment' => [500], 'cash' => [5000]]);

test('a network retry of the same partial receipt is idempotent and a fresh form receives the remainder', function () {
    seedReceiptOpening($this);
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-PARTIAL-REPLAY', 50)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-PARTIAL-REPLAY')->sole();
    $item = $purchase->items()->sole();
    expect(receiptIntegrityStock($this))->toBe(100.0);

    $submission = (string) Str::uuid();
    $url = ['purchase' => $purchase, 'submission' => $submission];
    $page = $this->get(route('purchases.receive', $url))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $snapshots);
    $snapshot = collect($snapshots[1])->map(fn (string $value) => html_entity_decode($value, ENT_QUOTES))
        ->first(fn (string $value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === 'purchases.receive');
    expect($snapshot)->toBeString();
    $payload = ['components' => [[
        'snapshot' => $snapshot,
        'updates' => [
            "lines.{$item->id}.stock_location_id" => (string) $this->store->id,
            "lines.{$item->id}.quantity" => '20',
        ],
        'calls' => [['path' => '', 'method' => 'postReceipt', 'params' => []]],
    ]]];
    foreach (range(1, 2) as $attempt) {
        $this->postJson('/livewire/update', $payload, ['X-Livewire' => 'true'])
            ->assertOk()->assertJsonPath('components.0.effects.redirect', route('purchases.show', $purchase));
    }

    expect($purchase->fresh()->status)->toBe('ordered')
        ->and((float) $item->fresh()->received_quantity)->toBe(20.0)
        ->and($item->fresh()->remainingQuantity())->toBe(30.0)
        ->and($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1)
        ->and(receiptIntegrityStock($this))->toBe(120.0);
    $this->get(route('purchases.receive', $url))->assertRedirect(route('purchases.show', $purchase));

    Volt::test('purchases.receive', ['purchase' => $purchase->fresh()])
        ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
        ->call('receiveAll')->call('postReceipt')->assertHasNoErrors();
    expect($purchase->fresh()->status)->toBe('received')
        ->and($item->fresh()->remainingQuantity())->toBe(0.0)
        ->and($purchase->goodsReceivingNotes()->count())->toBe(2)
        ->and((float) receiptIntegrityMovements($purchase)->sum('quantity_in'))->toBe(50.0)
        ->and(receiptIntegrityStock($this))->toBe(150.0);
});

test('separate submissions can credit equal amounts and complete the remaining quantity', function () {
    seedReceiptOpening($this);
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-EQUAL-DELIVERIES', 50)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-EQUAL-DELIVERIES')->sole();
    $item = $purchase->items()->sole();
    foreach ([[20, 120, 30, 1], [20, 140, 10, 2], [10, 150, 0, 3]] as [$quantity, $stock, $remaining, $count]) {
        Volt::test('purchases.receive', ['purchase' => $purchase->fresh()])
            ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
            ->set("lines.{$item->id}.quantity", (string) $quantity)
            ->call('postReceipt')->assertHasNoErrors();
        expect(receiptIntegrityStock($this))->toBe((float) $stock)
            ->and($item->fresh()->remainingQuantity())->toBe((float) $remaining)
            ->and($purchase->goodsReceivingNotes()->count())->toBe($count)
            ->and(receiptIntegrityMovements($purchase)->count())->toBe($count);
    }
    expect($purchase->fresh()->status)->toBe('received')
        ->and($purchase->goodsReceivingNotes()->distinct()->count('submission_id'))->toBe(3);
});

function seedReceiptOpening(object $test): void
{
    StockMovement::create([
        'company_id' => $test->branch->company_id, 'branch_id' => $test->branch->id,
        'stock_location_id' => $test->store->id, 'product_id' => $test->product->id,
        'movement_type' => 'opening_stock', 'quantity' => 100, 'quantity_in' => 100,
        'quantity_out' => 0, 'unit_cost' => 100, 'created_by' => $test->admin->id, 'movement_date' => today(),
    ]);
}

test('a movement failure rolls the GRN and purchase changes back', function () {
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-ROLLBACK', 5)
        ->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-ROLLBACK')->firstOrFail();
    $item = $purchase->items()->sole();
    $opening = receiptIntegrityStock($this);
    $identity = (string) Str::uuid();
    $connection = DB::connection();
    $failNextMovement = true;
    $connection->beforeExecuting(function (string $query) use (&$failNextMovement) {
        if ($failNextMovement && str_starts_with(strtolower($query), 'insert into') && str_contains($query, 'stock_movements')) {
            $failNextMovement = false;
            throw new RuntimeException('Synthetic stock insertion failure');
        }
    });
    expect(fn () => $this->inventory->receivePurchase($purchase, [
        $item->id => ['quantity' => 5, 'stock_location_id' => $this->store->id],
    ], today()->toDateString(), $this->admin->id, submissionId: $identity))
        ->toThrow(RuntimeException::class, 'Synthetic stock insertion failure');
    expect($purchase->fresh()->status)->toBe('ordered')
        ->and((float) $item->fresh()->received_quantity)->toBe(0.0)
        ->and($purchase->goodsReceivingNotes()->count())->toBe(0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(0)
        ->and(receiptIntegrityStock($this))->toBe($opening);

    $receipt = $this->inventory->receivePurchase($purchase, [
        $item->id => ['quantity' => 5, 'stock_location_id' => $this->store->id],
    ], today()->toDateString(), $this->admin->id, submissionId: $identity);
    expect($receipt->status)->toBe('posted')
        ->and($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1)
        ->and(receiptIntegrityStock($this))->toBe($opening + 5);
});

test('draft GRN changes stock only when posted and cannot be posted again', function () {
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-DRAFT', 5)
        ->set('save_status', 'draft')->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-DRAFT')->firstOrFail();
    $item = $purchase->items()->sole();
    $opening = receiptIntegrityStock($this);
    $form = Volt::test('purchases.receive', ['purchase' => $purchase])
        ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
        ->set("lines.{$item->id}.quantity", '5');
    $form->call('saveDraft')->assertHasNoErrors();
    $form->call('postReceipt')->assertHasErrors('receipt')->assertNoRedirect();
    $receipt = $purchase->goodsReceivingNotes()->sole();
    expect($receipt->status)->toBe('draft')
        ->and($purchase->fresh()->status)->toBe('ordered')
        ->and(receiptIntegrityStock($this))->toBe($opening);
    Volt::test('goods-receipts.show', ['receipt' => $receipt])->call('postReceipt')->assertHasNoErrors();
    $form->call('saveDraft')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase));
    expect($receipt->fresh()->status)->toBe('posted')
        ->and($purchase->fresh()->status)->toBe('received')
        ->and(receiptIntegrityStock($this))->toBe($opening + 5)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1);
    expect(fn () => $this->inventory->postGoodsReceipt($receipt, $this->admin->id))
        ->toThrow(ValidationException::class);
});

test('receiving route checks staff role and assigned branch, and company-wide roles can post', function () {
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-AUTH', 8)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-AUTH')->firstOrFail();
    $item = $purchase->items()->sole();
    $opening = receiptIntegrityStock($this);
    $otherBranch = Branch::create([
        'company_id' => $this->branch->company_id, 'name' => 'Other Receiving Branch', 'code' => 'RCV-OTHER',
        'status' => 'active',
    ]);
    foreach ([['Cashier', $this->branch->id, 403], ['Manager', $otherBranch->id, 404],
        ['Manager', $this->branch->id, 200], ['Store Keeper', $this->branch->id, 200],
        ['Admin', null, 200], ['Super Admin', null, 200]] as [$role, $branchId, $status]) {
        $this->actingAs($this->admin);
        $actor = User::factory()->create([
            'company_id' => $this->branch->company_id, 'branch_id' => $branchId, 'status' => 'active',
        ]);
        $actor->assignRole($role);
        if ($status === 200) {
            $actor->stockLocations()->attach($this->store->id, [
                'company_id' => $this->branch->company_id, 'branch_id' => $this->branch->id,
                'can_view' => true, 'can_receive' => true,
            ]);
        }
        $this->actingAs($actor)->get(route('purchases.receive', $purchase))->assertStatus($status);
        if ($status === 200) {
            Volt::test('purchases.receive', ['purchase' => $purchase->fresh()])
                ->set('default_stock_location_id', (string) $this->store->id)
                ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
                ->set("lines.{$item->id}.quantity", '1')->call('postReceipt')->assertHasNoErrors();
        }
    }
    $this->actingAs($this->admin);
    expect(receiptIntegrityStock($this))->toBe($opening + 4)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(4);
});

test('creating through a generic or manipulated action rejects a received status', function () {
    $opening = receiptIntegrityStock($this);
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-DIRECT-STATUS', 5)
        ->call('savePurchase', 'received')->assertHasErrors('status');
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-MANIPULATED-STATUS', 5)
        ->set('save_status', 'received')->call('submitPurchase')->assertHasErrors('status')
        ->set('save_status', ['draft'])->call('submitPurchase')->assertHasErrors('status');
    expect(Purchase::whereIn('reference_number', ['INTEGRITY-DIRECT-STATUS', 'INTEGRITY-MANIPULATED-STATUS'])->count())->toBe(0)
        ->and(receiptIntegrityStock($this))->toBe($opening);
});

test('edit and generic model saves cannot mark a purchase received', function () {
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-EDIT-STATUS', 5)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INTEGRITY-EDIT-STATUS')->sole();
    Volt::test('purchases.edit', ['purchase' => $purchase])->call('savePurchase', 'received')->assertHasErrors('status');
    expect(fn () => $purchase->update(['status' => 'received']))->toThrow(ValidationException::class);
    expect($purchase->fresh()->status)->toBe('ordered')
        ->and($purchase->goodsReceivingNotes()->count())->toBe(0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(0);
});

test('a pending edit does not replace items after a receipt posts', function () {
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-STALE-EDIT', 5)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INTEGRITY-STALE-EDIT')->sole();
    $item = $purchase->items()->sole();
    $editor = Volt::test('purchases.edit', ['purchase' => $purchase]);
    $this->inventory->receivePurchase($purchase, [$item->id => 2], today()->toDateString(), $this->admin->id);
    $editor->call('savePurchase', 'ordered')->assertForbidden();
    expect($purchase->items()->sole()->id)->toBe($item->id)
        ->and((float) $item->fresh()->received_quantity)->toBe(2.0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1);
});

test('a historical status-only record is left unchanged by normal edits and receives', function () {
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-HISTORICAL-STATUS', 5)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INTEGRITY-HISTORICAL-STATUS')->sole();
    DB::table('purchases')->where('id', $purchase->id)->update(['status' => 'received']);
    $purchase->refresh();
    $header = $purchase->getAttributes();
    $item = $purchase->items()->sole();
    $this->get(route('purchases.edit', $purchase))->assertForbidden();
    expect(fn () => $this->inventory->receivePurchase($purchase, [$item->id => 5], today()->toDateString(), $this->admin->id))
        ->toThrow(ValidationException::class);
    expect($purchase->fresh()->getAttributes())->toBe($header)
        ->and((float) $item->fresh()->received_quantity)->toBe(0.0)
        ->and($purchase->goodsReceivingNotes()->count())->toBe(0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(0);
});

test('another company cannot reuse a purchase receipt identity', function () {
    receiptIntegrityPurchaseForm($this, 'INTEGRITY-COMPANY', 5)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INTEGRITY-COMPANY')->sole();
    $item = $purchase->items()->sole();
    $identity = (string) Str::uuid();
    $this->inventory->receivePurchase($purchase, [$item->id => 2], today()->toDateString(), $this->admin->id, submissionId: $identity);

    $company = Company::create(['company_name' => 'Receiving foreign tenant', 'business_type' => 'hardware',
        'phone' => '255700000999', 'whatsapp_number' => '255700000999']);
    $foreign = User::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'status' => 'active']);
    $foreign->assignRole('Admin');
    $this->actingAs($foreign)->get(route('purchases.receive', ['purchase' => $purchase, 'submission' => $identity]))->assertNotFound();
    expect(fn () => $this->inventory->receivePurchase($purchase, [$item->id => 2], today()->toDateString(), $foreign->id, submissionId: $identity))
        ->toThrow(ValidationException::class);
    $this->actingAs($this->admin);
    expect($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and((float) $item->fresh()->received_quantity)->toBe(2.0)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1);
});

test('a converted line and a base-unit line post only into their selected locations', function () {
    $warehouse = StockLocation::create([
        'company_id' => $this->branch->company_id, 'branch_id' => $this->branch->id,
        'name' => 'Receiving Investigation Warehouse', 'code' => 'RCV-INVESTIGATION',
        'type' => 'warehouse', 'status' => 'active', 'is_active' => true, 'can_receive_stock' => true,
    ]);
    $second = Product::query()->whereKeyNot($this->product->id)->orderBy('id')->firstOrFail();
    $purchaseForm = receiptIntegrityPurchaseForm($this, 'INVESTIGATION-MULTI', 5);
    $purchaseForm->call('addItem')->call('selectProduct', 1, (string) $second->id)
        ->set('items.1.use_base_unit', true)->set('items.1.ordered_quantity', '2')
        ->set('items.1.cost_price', '100')->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-MULTI')->sole();
    $firstItem = $purchase->items()->where('product_id', $this->product->id)->sole();
    $secondItem = $purchase->items()->where('product_id', $second->id)->sole();
    $secondItem->update(['purchase_conversion_factor' => 12, 'base_ordered_quantity' => 24]);
    $firstOpening = receiptIntegrityStock($this);
    $secondBalance = fn () => $this->inventory->getProductStock($second->id, $warehouse->id, $this->branch->id);
    expect($secondBalance())->toBe(0.0);
    Volt::test('purchases.receive', ['purchase' => $purchase])
        ->set('default_stock_location_id', (string) $this->store->id)
        ->set("lines.{$firstItem->id}.stock_location_id", (string) $this->store->id)
        ->set("lines.{$secondItem->id}.stock_location_id", (string) $warehouse->id)
        ->call('receiveAll')->call('postReceipt')->assertHasNoErrors();
    expect($purchase->fresh()->status)->toBe('received')
        ->and($purchase->goodsReceivingNotes()->sole()->items()->count())->toBe(2)
        ->and((float) $secondItem->fresh()->base_received_quantity)->toBe(24.0)
        ->and((float) receiptIntegrityMovements($purchase)->where('stock_location_id', $warehouse->id)->sum('quantity_in'))->toBe(24.0)
        ->and(receiptIntegrityStock($this))->toBe($firstOpening + 5)
        ->and($secondBalance())->toBe(24.0);
});

test('receipt reaches POS after a warehouse transfer into the assigned selling counter', function () {
    $this->withSession(['staff_locale' => 'en']);
    receiptIntegrityPurchaseForm($this, 'INVESTIGATION-POS-TRANSFER', 17)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'INVESTIGATION-POS-TRANSFER')->sole();
    $item = $purchase->items()->sole();
    $storeOpening = receiptIntegrityStock($this);
    expect(receiptIntegrityStock($this, $this->counter))->toBe(0.0);
    Volt::test('purchases.receive', ['purchase' => $purchase])
        ->set('default_stock_location_id', (string) $this->store->id)
        ->set("lines.{$item->id}.stock_location_id", (string) $this->store->id)
        ->call('receiveAll')->call('postReceipt')->assertHasNoErrors();
    expect(receiptIntegrityStock($this))->toBe($storeOpening + 17)
        ->and(receiptIntegrityStock($this, $this->counter))->toBe(0.0);
    $pos = Volt::test('pos.index')->call('requestStockLocationChange', $this->counter->id);
    $pos->call('addProduct', $this->product->id, $this->counter->id)->assertHasErrors('cart');

    $transfer = StockTransfer::create([
        'branch_id' => $this->branch->id, 'transfer_number' => 'INVESTIGATION-POS-TRANSFER',
        'from_location_id' => $this->store->id, 'to_location_id' => $this->counter->id,
        'transfer_date' => today(), 'status' => 'draft', 'created_by' => $this->admin->id,
    ]);
    $transfer->items()->create(['product_id' => $this->product->id, 'quantity' => 17]);
    $this->inventory->completeStockTransfer($transfer->id, $this->admin->id);
    $ledger = StockMovement::query()->where('reference_type', StockTransfer::class)->where('reference_id', $transfer->id);
    expect(receiptIntegrityStock($this))->toBe($storeOpening)
        ->and(receiptIntegrityStock($this, $this->counter))->toBe(17.0)
        ->and((float) (clone $ledger)->where('movement_type', 'transfer_out')->sum('quantity_out'))->toBe(17.0)
        ->and((float) (clone $ledger)->where('movement_type', 'transfer_in')->sum('quantity_in'))->toBe(17.0);
    Volt::test('pos.index')->call('requestStockLocationChange', $this->counter->id)
        ->call('addProduct', $this->product->id, $this->counter->id)
        ->call('changeLineUnit', 0, 'base')->assertHasNoErrors()
        ->assertSee('17 '.$this->product->unit->short_name)
        ->set('cart.0.quantity', '18')->assertHasErrors('cart.0.quantity');
});

test('replaying a committed submission with changed receipt data is rejected', function (string $change) {
    receiptIntegrityPurchaseForm($this, 'AUDIT-CHANGED-REPLAY', 50)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'AUDIT-CHANGED-REPLAY')->sole();
    $item = $purchase->items()->sole();
    $id = (string) Str::uuid();
    $date = today()->toDateString();
    $original = [$item->id => ['quantity' => 20, 'stock_location_id' => $this->store->id]];
    $grn = $this->inventory->receivePurchase($purchase, $original, $date, $this->admin->id, 'Delivery A', submissionId: $id);
    $retry = $this->inventory->receivePurchase($purchase, $original, $date, $this->admin->id, 'Delivery A', submissionId: $id);
    expect($retry->id)->toBe($grn->id);

    $lines = $original;
    $notes = 'Delivery A';
    $header = [];
    match ($change) {
        'quantity' => $lines[$item->id]['quantity'] = 25,
        'location' => $lines[$item->id]['stock_location_id'] = $this->counter->id,
        'notes' => $notes = 'Delivery B',
        'posting mode' => $header['status'] = 'draft',
        'received date' => $date = today()->subDay()->toDateString(),
        'batch' => $lines[$item->id]['batch_number'] = 'B-2',
        'expiry' => $lines[$item->id]['expiry_date'] = today()->addDay()->toDateString(),
        'line notes' => $lines[$item->id]['notes'] = 'Different line notes',
        'markup' => $lines[$item->id]['markup_percentage'] = '10',
        'header location' => $header['default_stock_location_id'] = $this->counter->id,
        'delivery note' => $header['supplier_delivery_note_number'] = 'DN-2',
        'invoice' => $header['supplier_invoice_number'] = 'INV-2',
        'GRN assignment' => $header['grn_number'] = 'MANUAL-2',
        'additional costs' => $header['additional_costs'] = [['type_id' => 1, 'amount' => '10.00']],
    };

    expect(fn () => $this->inventory->receivePurchase($purchase, $lines, $date, $this->admin->id, $notes, $header, $id))
        ->toThrow(ValidationException::class, __('purchases.receipt_payload_conflict'));
    expect($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and((float) receiptIntegrityMovements($purchase)->sum('quantity_in'))->toBe(20.0);
})->with(['quantity', 'location', 'notes', 'posting mode', 'received date', 'batch', 'expiry', 'line notes', 'markup',
    'header location', 'delivery note', 'invoice', 'GRN assignment', 'additional costs']);

test('equivalent receipt inputs replay after the accepted receipt has fulfilled the order', function () {
    $otherProduct = Product::query()->whereKeyNot($this->product->id)->orderBy('id')->firstOrFail();
    receiptIntegrityPurchaseForm($this, 'CANONICAL-REPLAY', 20, 500)
        ->call('addItem')->call('selectProduct', 1, (string) $otherProduct->id)
        ->set('items.1.use_base_unit', true)->set('items.1.ordered_quantity', '2')->set('items.1.cost_price', '100')
        ->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'CANONICAL-REPLAY')->sole();
    $items = $purchase->items()->orderBy('id')->get();
    [$item, $otherItem] = $items->all();
    $id = (string) Str::uuid();
    $date = today()->toDateString();
    app(PurchaseCostBreakdownService::class)->ensureDefaultTypes($purchase->company_id);
    $transport = PurchaseCostType::where('name', 'Transportation')->firstOrFail();
    $duty = PurchaseCostType::where('name', 'Import Duty')->firstOrFail();
    $header = [
        'grn_is_system_generated' => true, 'grn_number' => 'original preview', 'default_stock_location_id' => $this->store->id,
        'additional_costs' => [
            ['type_id' => $transport->id, 'amount' => '10.00', 'payee' => 'Driver'],
            ['type_id' => $duty->id, 'amount' => '25.00'],
        ],
    ];
    $lines = [$item->id => 20, $otherItem->id => 2];
    $first = $this->inventory->receivePurchase($purchase, $lines, $date, $this->admin->id, header: $header, submissionId: $id);
    $payments = SupplierPayment::where('purchase_id', $purchase->id)->get()->toArray();
    $financials = $purchase->fresh()->only(['total_amount', 'balance_amount', 'paid_amount']);
    $replayed = $this->inventory->receivePurchase($purchase, [
        99999 => ['quantity' => 0, 'notes' => 'Unused row'],
        $otherItem->id => '2.00',
        $item->id => ['stock_location_id' => (string) $this->store->id, 'quantity' => '20.0000', 'preview_selling_price' => '200'],
    ], $date, $this->admin->id, '', [
        'status' => 'posted', 'default_stock_location_id' => (string) $this->store->id,
        'grn_number' => 'different preview', 'grn_is_system_generated' => true,
        'additional_costs' => [
            ['type_id' => (string) $duty->id, 'amount' => 25],
            ['amount' => '', 'notes' => null],
            ['type_id' => (string) $transport->id, 'payee' => ' Driver ', 'amount' => '10'],
        ],
    ], $id, validateNewReceipt: fn () => throw new RuntimeException('A replay ran new-receipt validation.'));

    expect($replayed->id)->toBe($first->id)
        ->and($purchase->fresh()->status)->toBe('received')
        ->and($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(2)
        ->and((float) $replayed->additional_cost_total)->toBe(35.0)
        ->and($purchase->fresh()->only(array_keys($financials)))->toBe($financials)
        ->and(SupplierPayment::where('purchase_id', $purchase->id)->get()->toArray())->toBe($payments);
});

test('a legacy submission without its accepted fingerprint permits reload recovery but rejects POST replay', function () {
    receiptIntegrityPurchaseForm($this, 'UNVERIFIABLE-REPLAY', 20)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'UNVERIFIABLE-REPLAY')->sole();
    $item = $purchase->items()->sole();
    $id = (string) Str::uuid();
    $lines = [$item->id => 20];
    $grn = $this->inventory->receivePurchase($purchase, $lines, today()->toDateString(), $this->admin->id, submissionId: $id);
    DB::table('goods_receiving_notes')->where('id', $grn->id)->update(['submission_payload_hash' => null]);

    $this->get(route('purchases.receive', ['purchase' => $purchase, 'submission' => $id]))
        ->assertRedirect(route('purchases.show', $purchase));
    expect(fn () => $this->inventory->receivePurchase($purchase, $lines, today()->toDateString(), $this->admin->id, submissionId: $id))
        ->toThrow(ValidationException::class, __('purchases.receipt_replay_unverifiable'));
    expect($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and(receiptIntegrityMovements($purchase)->count())->toBe(1);
});

test('the receiving action cannot report success for a changed submission', function () {
    receiptIntegrityPurchaseForm($this, 'AUDIT-LIVEWIRE-CHANGED-REPLAY', 50)->call('submitPurchase')->assertHasNoErrors();
    $purchase = Purchase::where('reference_number', 'AUDIT-LIVEWIRE-CHANGED-REPLAY')->sole();
    $item = $purchase->items()->sole();
    $url = route('purchases.receive', ['purchase' => $purchase, 'submission' => (string) Str::uuid()]);
    $page = $this->get($url)->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $snapshots);
    $snapshot = collect($snapshots[1])->map(fn (string $value) => html_entity_decode($value, ENT_QUOTES))
        ->first(fn (string $value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === 'purchases.receive');
    expect($snapshot)->toBeString();

    $submission = fn (string $quantity) => ['components' => [[
        'snapshot' => $snapshot,
        'updates' => ["lines.{$item->id}.stock_location_id" => (string) $this->store->id, "lines.{$item->id}.quantity" => $quantity],
        'calls' => [['path' => '', 'method' => 'postReceipt', 'params' => []]],
    ]]];
    $this->postJson('/livewire/update', $submission('20'), ['X-Livewire' => 'true'])
        ->assertOk()->assertJsonPath('components.0.effects.redirect', route('purchases.show', $purchase));
    $this->postJson('/livewire/update', $submission('25'), ['X-Livewire' => 'true'])
        ->assertOk()->assertJsonMissingPath('components.0.effects.redirect')->assertSee(__('purchases.receipt_payload_conflict'));
    expect($purchase->goodsReceivingNotes()->count())->toBe(1)
        ->and((float) receiptIntegrityMovements($purchase)->sum('quantity_in'))->toBe(20.0);
});

test('submission lookup never returns a different purchase or actor receipt', function () {
    $id = (string) Str::uuid();
    $results = [];
    foreach (['AUDIT-REPLAY-PO-1', 'AUDIT-REPLAY-PO-2'] as $reference) {
        receiptIntegrityPurchaseForm($this, $reference, 50)->call('submitPurchase')->assertHasNoErrors();
        $purchase = Purchase::where('reference_number', $reference)->sole();
        $item = $purchase->items()->sole();
        expect($this->inventory->findPurchaseReceiptSubmission($purchase, $id, $this->admin))->toBeNull();
        $grn = $this->inventory->receivePurchase($purchase, [$item->id => 1], today()->toDateString(),
            $this->admin->id, submissionId: $id);
        expect((int) $grn->purchase_id)->toBe($purchase->id);
        $results[] = $grn->id;
    }
    expect($results[0])->not->toBe($results[1]);

    $manager = User::factory()->create([
        'company_id' => $purchase->company_id, 'branch_id' => $purchase->branch_id, 'status' => 'active',
    ]);
    $manager->assignRole('Manager');
    $this->actingAs($manager);
    expect(fn () => $this->inventory->findPurchaseReceiptSubmission($purchase, $id, $manager))
        ->toThrow(ValidationException::class);
    $this->actingAs($this->admin);
    expect($this->inventory->findPurchaseReceiptSubmission($purchase, $id, $this->admin)?->id)->toBe($results[1]);
});
