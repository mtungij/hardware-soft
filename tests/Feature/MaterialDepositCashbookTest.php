<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerMaterialAccount;
use App\Models\CustomerMaterialCashTransaction;
use App\Models\CustomerMaterialTransaction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\CashbookService;
use App\Services\CashbookTransactions;
use App\Services\CustomerMaterialAccountService;
use App\Services\InventoryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->actor = User::where('email', 'admin@buildmart.test')->sole();
    $this->actingAs($this->actor)->withSession(['staff_locale' => 'en']);
    $this->branch = Branch::where('company_id', $this->actor->company_id)->where('code', 'MAIN')->sole();
    $this->customer = Customer::create([
        'company_id' => $this->branch->company_id, 'branch_id' => $this->branch->id,
        'name' => 'Depositing Customer', 'phone' => '0715230011', 'customer_type' => 'cash', 'status' => 'active',
    ]);
    $this->inventory = app(InventoryService::class);
    $this->location = $this->inventory->getDispensingLocation($this->branch->id);
    $this->location->update(['is_active' => true, 'status' => 'active', 'can_sell' => true, 'is_sellable' => true, 'can_issue_stock' => true]);
    $this->product = Product::where('sku', 'BM-PLU-PVC1')->firstOrFail();
    $this->product->update(['selling_price' => 100000, 'buying_price' => 6000]);
    StockMovement::create([
        'company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id,
        'stock_location_id' => $this->location->id, 'product_id' => $this->product->id,
        'movement_type' => 'opening_stock', 'quantity' => 200, 'quantity_in' => 200, 'quantity_out' => 0,
        'unit_cost' => 6000, 'created_by' => $this->actor->id, 'movement_date' => today(),
    ]);
    $this->materials = app(CustomerMaterialAccountService::class);
    $this->account = $this->materials->create([
        'company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id, 'project_name' => 'Advance Materials Project', 'status' => 'active',
    ], [['product_id' => $this->product->id, 'planned_quantity' => 100, 'agreed_unit_price' => 10000]], $this->actor->id);
    $this->ledger = app(CashbookTransactions::class);
    $this->date = today()->toDateString();
});

test('POS posts a material deposit with an empty or populated cart and replays the same deposit once', function (bool $hasCart) {
    $movements = StockMovement::count();
    $component = Volt::test('pos.index')->set('stock_location_id', (string) $this->location->id);
    if ($hasCart) {
        $component->call('addProduct', $this->product->id, $this->location->id);
        expect($component->get('cart'))->toHaveCount(1);
    }
    $cart = $component->get('cart');
    $cash = PaymentMethod::where('company_id', $this->actor->company_id)->where('legacy_code', 'cash')->sole();
    $component->assertSee('Material Deposit')->call('openMaterialDeposit')
        ->set('material_deposit_search', '0715230011')->assertSee('Depositing Customer')
        ->set('material_deposit_account_id', (string) $this->account->id)
        ->set('material_deposit_amount', '500000')
        ->set('material_deposit_method', 'method:'.$cash->id)
        ->set('material_deposit_reference', 'POS-ADVANCE-1')
        ->set('material_deposit_notes', 'Keep for phase two')
        ->call('recordMaterialDeposit')->assertHasNoErrors()
        ->assertSee('500,000')->assertSee('View deposit receipt')->assertSet('cart', $cart)
        ->call('recordMaterialDeposit')->assertHasNoErrors()->assertSet('cart', $cart);
    $receipt = CustomerMaterialCashTransaction::sole();
    expect($receipt->payment_method_id)->toBe($cash->id)
        ->and($receipt->payment_reference)->toBe('POS-ADVANCE-1')
        ->and($receipt->received_by)->toBe($this->actor->id)
        ->and($receipt->branch_id)->toBe($this->branch->id)
        ->and($receipt->notes)->toBe('Keep for phase two')
        ->and($this->account->availableFundedBalance())->toBe(500000.0)
        ->and(CustomerMaterialTransaction::count())->toBe(1)
        ->and(Sale::count())->toBe(0)->and(SaleItem::count())->toBe(0)
        ->and(StockMovement::count())->toBe($movements)
        ->and($this->customer->fresh()->balance_amount)->toEqual(0)
        ->and($this->ledger->query($this->actor, $this->branch->id, $this->date, $this->date)->count())->toBe(1);
    $component->set('material_deposit_amount', '600000')->call('recordMaterialDeposit')->assertHasErrors('material_deposit');
    $this->get(route('customer-material-accounts.deposit-receipt', $receipt))->assertOk()->assertSee('Keep for phase two');
})->with([false, true]);

test('cashbook reconciles funded issues refunds POS sale expenses and partial supplier payments', function () {
    $cashbook = app(CashbookService::class);
    $session = $cashbook->openSession($this->branch->id, $this->date, 0, $this->actor->id);
    $deposit = $this->materials->recordDeposit($this->account, ['amount' => 500000, 'payment_method' => 'cash', 'notes' => '<b>Deposit details</b>'], $this->actor->id, 'reconcile-deposit');
    expect($this->account->availableFundedBalance())->toBe(500000.0)
        ->and($cashbook->totals($this->branch->id, $this->date)['cash_in'])->toBe(500000.0);
    $stock = $this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch->id);
    $issue = $this->materials->issue($this->account, [['plan_line_id' => $this->account->planLines()->sole()->id, 'quantity' => 20]], $this->location->id, ['notes' => 'Collected for foundation'], $this->actor->id, 'reconcile-issue');
    expect($this->account->availableFundedBalance())->toBe(300000.0)
        ->and($this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch->id))->toBe($stock - 20)
        ->and($cashbook->totals($this->branch->id, $this->date)['cash_in'])->toBe(500000.0);

    $refundInput = ['amount' => 50000, 'payment_method' => 'cash', 'notes' => 'Refund to original payer', 'reason' => 'Reduced plan'];
    $refund = $this->materials->refund($this->account, $refundInput, $this->actor->id, 'reconcile-refund');
    expect($this->materials->refund($this->account, $refundInput, $this->actor->id, 'reconcile-refund')->id)->toBe($refund->id)
        ->and($this->account->availableFundedBalance())->toBe(250000.0)
        ->and($this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch->id))->toBe($stock - 20)
        ->and(fn () => $this->materials->refund($this->account, [...$refundInput, 'amount' => 250001], $this->actor->id, 'overdraft'))->toThrow(ValidationException::class);

    $this->inventory->completeSale([['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 100000]],
        [['payment_method' => 'cash', 'amount' => 100000]], null, $this->location->id, $this->branch->id, $this->actor->id);
    Expense::create(['company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id,
        'expense_category_id' => ExpenseCategory::where('name', 'Rent')->firstOrFail()->id, 'amount' => 30000,
        'payment_method' => 'cash', 'reference_number' => 'PAID-EXPENSE', 'expense_date' => $this->date, 'paid_by' => $this->actor->id]);
    $supplier = Supplier::create(['company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id, 'name' => 'Materials Supplier', 'phone' => '0715230012', 'status' => 'active']);
    $purchase = Purchase::create(['company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
        'purchase_date' => $this->date, 'reference_number' => 'UNPAID-REST', 'status' => 'ordered',
        'payment_status' => 'unpaid', 'total_amount' => 200000, 'paid_amount' => 0, 'balance_amount' => 200000, 'created_by' => $this->actor->id]);
    expect($cashbook->totals($this->branch->id, $this->date)['cash_out'])->toBe(80000.0);
    app(AccountingService::class)->paySupplier($supplier, [
        'branch_id' => $this->branch->id, 'amount' => 120000, 'payment_method' => 'cash',
        'reference_number' => 'SUPPLIER-PARTIAL', 'payment_date' => $this->date,
    ], $this->actor->id);
    expect($purchase->fresh()->balance_amount)->toEqual(80000);

    $entries = $this->ledger->query($this->actor, $this->branch->id, $this->date, $this->date);
    expect($entries->count())->toBe(5)
        ->and($this->ledger->summary($this->actor, $this->branch->id, $this->date, '', $entries))
        ->toBe(['opening' => 0.0, 'cash_in' => 600000.0, 'cash_out' => 200000.0, 'closing' => 400000.0])
        ->and($cashbook->refreshSession($session)->expected_cash)->toEqual(400000);
    $this->get(route('reports.cashbook'))->assertOk()->assertSee('600,000')->assertSee('200,000')->assertSee('400,000')->assertSee('SUPPLIER-PARTIAL');
    $this->get(route('customer-material-accounts.show', $this->account))->assertOk()
        ->assertSee('<b>Deposit details</b>')->assertDontSee('<b>Deposit details</b>', false)
        ->assertSee('Refund to original payer')->assertSee('Collected for foundation');
    $this->get(route('customer-material-accounts.deposit-receipt', $deposit))->assertOk()->assertSee('<b>Deposit details</b>');
    $this->get(route('customer-material-accounts.deposit-receipt', $refund))->assertOk()->assertSee('Refund to original payer');
    $this->get(route('customer-material-accounts.issue-document', $issue))->assertOk()->assertSee('Collected for foundation');

    DB::table('customer_material_transactions')->where('source_id', $refund->id)
        ->where('transaction_type', 'deposit_refund')->update(['notes' => $refund->reason]);
    $this->get(route('customer-material-accounts.show', $this->account))->assertOk()->assertSee('Refund to original payer');
    $statement = $this->get(route('customer-material-accounts.statement', $this->account))->assertOk()->streamedContent();
    expect($statement)->toContain('Refund to original payer', '&lt;b&gt;Deposit details&lt;/b&gt;', 'Collected for foundation');
});

test('a material issue checks shared stock across all submitted plan lines', function () {
    $account = $this->materials->create([
        'company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id, 'project_name' => 'Shared stock project', 'status' => 'active',
    ], array_fill(0, 2, ['product_id' => $this->product->id, 'planned_quantity' => 150, 'agreed_unit_price' => 10]), $this->actor->id);
    $this->materials->recordDeposit($account, ['amount' => 3000, 'payment_method' => 'cash'], $this->actor->id, 'shared-stock-deposit');
    $stock = $this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch->id);
    $rows = $account->planLines()->get()->map(fn ($line) => ['plan_line_id' => $line->id, 'quantity' => 120])->all();

    expect(fn () => $this->materials->issue($account, $rows, $this->location->id, [], $this->actor->id, 'shared-stock-issue'))
        ->toThrow(ValidationException::class)
        ->and($account->issues()->count())->toBe(0)
        ->and($account->availableFundedBalance())->toBe(3000.0)
        ->and($this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch->id))->toBe($stock);
});

test('cashbook filters real movements before aggregation and preserves payment type and branch access', function () {
    $other = Branch::create(['company_id' => $this->actor->company_id, 'name' => 'Branch Two', 'code' => 'CASHBOOK-TWO', 'status' => 'active']);
    $bank = PaymentMethod::where('company_id', $this->actor->company_id)->where('legacy_code', 'bank')->sole();
    $this->materials->recordDeposit($this->account, ['amount' => 50, 'payment_method' => 'cash', 'transacted_at' => today()->subDay()], $this->actor->id, 'historical-no-notes');
    $this->materials->recordDeposit($this->account, ['amount' => 75, 'payment_method' => 'method:'.$bank->id, 'notes' => 'Bank transfer'], $this->actor->id, 'bank-only');
    $this->materials->recordDeposit($this->account, ['amount' => 65, 'payment_method' => 'mobile_money'], $this->actor->id, 'mobile-only');
    $otherCustomer = Customer::create([
        'company_id' => $this->actor->company_id, 'branch_id' => $other->id, 'name' => 'Only Other Branch',
        'phone' => '0715230013', 'customer_type' => 'cash', 'status' => 'active',
    ]);
    $otherAccount = CustomerMaterialAccount::create([
        'company_id' => $this->actor->company_id, 'branch_id' => $other->id, 'customer_id' => $otherCustomer->id,
        'reference_number' => 'CMA-BRANCH-TWO', 'project_name' => 'Other Project', 'status' => 'active',
    ]);
    $this->materials->recordDeposit($otherAccount, ['amount' => 95, 'payment_method' => 'cash'], $this->actor->id, 'other-branch');
    expect(CustomerMaterialCashTransaction::where('idempotency_key', 'historical-no-notes')->sole()->notes)->toBeNull()
        ->and(app(CashbookService::class)->totals($this->branch->id, $this->date)['cash_in'])->toBe(0.0)
        ->and($this->ledger->query($this->actor, null, $this->date, $this->date)->sum('cash_in'))->toEqual(235)
        ->and($this->ledger->query($this->actor, $this->branch->id, $this->date, $this->date, 'method:'.$bank->id)->sum('cash_in'))->toEqual(75);
    $this->get(route('customer-material-accounts.show', $this->account))->assertOk();
    $admin = User::factory()->create(['company_id' => $this->actor->company_id, 'branch_id' => null]);
    $admin->assignRole('Admin');
    $this->actingAs($admin);
    expect($this->ledger->query($admin, null, $this->date, $this->date)->sum('cash_in'))->toEqual(235);
    Volt::test('reports.cashbook')->set('date_from', $this->date)->set('date_to', $this->date)
        ->set('branch_id', (string) $this->branch->id)->set('payment_method', 'method:'.$bank->id)
        ->assertSee('Bank transfer')->assertDontSee('Only Other Branch');

    $cashier = User::factory()->create(['company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id]);
    $cashier->assignRole('Cashier');
    $this->actingAs($cashier);
    expect($this->ledger->query($cashier, null, $this->date, $this->date)->sum('cash_in'))->toEqual(140)
        ->and(fn () => $this->ledger->query($cashier, $other->id, $this->date, $this->date))->toThrow(ValidationException::class);
    $this->get(route('reports.cashbook'))->assertOk()->assertDontSee('Only Other Branch');
    Volt::test('pos.index')->call('openMaterialDeposit')->set('material_deposit_account_id', (string) $otherAccount->id)
        ->set('material_deposit_amount', '12')->call('recordMaterialDeposit')->assertHasErrors('material_deposit_account_id');
    expect(fn () => $this->materials->refund($this->account, ['amount' => 1, 'payment_method' => 'cash', 'reason' => 'Forbidden'], $cashier->id, 'forbidden-refund'))->toThrow(HttpException::class);

    $salesOnly = User::factory()->create(['company_id' => $this->actor->company_id, 'branch_id' => $this->branch->id]);
    $salesOnly->givePermissionTo('sales.create');
    $this->actingAs($salesOnly);
    Volt::test('pos.index')->assertDontSee('Material Deposit')->call('openMaterialDeposit')->assertForbidden();
    $this->get(route('reports.cashbook'))->assertForbidden();
});

test('cashbook page totals and exports cover every filtered row', function () {
    $cash = PaymentMethod::where('company_id', $this->actor->company_id)->where('legacy_code', 'cash')->sole();
    $this->materials->recordDeposit($this->account, ['amount' => 100, 'payment_method' => 'cash', 'transacted_at' => today()->subDay()], $this->actor->id, 'opening-entry');
    for ($index = 1; $index <= 26; $index++) {
        $this->materials->recordDeposit($this->account, ['amount' => 100, 'payment_method' => 'cash', 'notes' => "Export memo {$index}."], $this->actor->id, "export-entry-{$index}");
    }
    $this->materials->recordDeposit($this->account, ['amount' => 75, 'payment_method' => 'bank', 'notes' => 'Excluded bank deposit'], $this->actor->id, 'export-excluded');

    $component = Volt::test('reports.cashbook')
        ->set('date_from', $this->date)->set('date_to', $this->date)->set('payment_method', 'method:'.$cash->id);
    $component->assertSee('2,600')->assertSee('2,700')->assertDontSee('Excluded bank deposit')->assertDontSee('Export memo 1.');
    $component->call('setPage', 2, 'cashbookEntries')->assertSee('Export memo 1.')->assertSee('2,600')->assertDontSee('Export memo 26.');

    $filters = ['branch_id' => $this->branch->id, 'date_from' => $this->date, 'date_to' => $this->date, 'payment_method' => 'method:'.$cash->id];
    $excel = $this->get(route('exports.download', ['export' => 'reports.cashbook', 'format' => 'excel'] + $filters))->assertOk();
    expect($excel->streamedContent())->toContain('Export memo 1.', 'Export memo 26.', '2,600')->not->toContain('Excluded bank deposit');
    $pdf = $this->get(route('exports.download', ['export' => 'reports.cashbook', 'format' => 'pdf'] + $filters))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
});

test('deposit rejects forged payments and rolls back on failure between the cash record and statement', function () {
    $otherCompany = Company::create(['company_name' => 'External Deposit Business', 'business_type' => 'Hardware Store', 'phone' => '255721100001', 'whatsapp_number' => '255721100001']);
    $externalBank = PaymentMethod::withoutGlobalScopes()->where('company_id', $otherCompany->id)->where('legacy_code', 'bank')->sole();
    Volt::test('pos.index')->call('openMaterialDeposit')->set('material_deposit_account_id', (string) $this->account->id)
        ->set('material_deposit_amount', '0')->call('recordMaterialDeposit')->assertHasErrors('material_deposit_amount')
        ->set('material_deposit_amount', '100')->set('material_deposit_method', 'method:'.$externalBank->id)
        ->call('recordMaterialDeposit')->assertHasErrors('material_deposit_method');
    $externalUser = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);
    $externalUser->assignRole('Cashier');
    $this->actingAs($externalUser);
    expect(fn () => $this->materials->recordDeposit($this->account, ['amount' => 100, 'payment_method' => 'cash'], $externalUser->id, 'cross-company'))
        ->toThrow(HttpException::class);
    $this->actingAs($this->actor);
    $events = CustomerMaterialTransaction::getEventDispatcher();
    $original = DB::connection()->transactionLevel();
    $isolated = clone $events;
    CustomerMaterialTransaction::setEventDispatcher($isolated);
    try {
        CustomerMaterialTransaction::creating(fn () => throw new RuntimeException('Injected statement failure'));
        expect(fn () => $this->materials->recordDeposit($this->account, ['amount' => 100, 'payment_method' => 'cash'], $this->actor->id, 'rollback-deposit'))
            ->toThrow(RuntimeException::class, 'Injected statement failure');
    } finally {
        CustomerMaterialTransaction::setEventDispatcher($events);
    }
    expect(DB::connection()->transactionLevel())->toBe($original)
        ->and(CustomerMaterialCashTransaction::count())->toBe(0)
        ->and(CustomerMaterialTransaction::count())->toBe(0)
        ->and($this->account->availableFundedBalance())->toBe(0.0);
});
