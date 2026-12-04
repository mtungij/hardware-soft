<?php

use App\Jobs\SendWhatsAppNotification;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyWhatsAppSetting;
use App\Models\Customer;
use App\Models\MeasurementType;
use App\Models\Product;
use App\Models\ProductUnitConversion;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsAppNotification;
use App\Services\Gowa;
use App\Services\InventoryService;
use App\Services\PosQuotationDelivery;
use App\Services\PosQuotationService;
use App\Services\QuotationDocumentService;
use App\Services\QuotationWhatsAppMessage;
use App\Support\QuotationPresentation;
use App\Support\WhatsAppPhone;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $this->actingAs($this->admin)->withSession(['staff_locale' => 'en']);
    $this->company = $this->admin->company;
    $this->branch = $this->admin->branch_id;
    $this->location = StockLocation::where('company_id', $this->company->id)->where('branch_id', $this->branch)
        ->where('type', 'dispensing')->firstOrFail();
    $this->location->update(['status' => 'active', 'is_active' => true, 'is_sellable' => true, 'can_sell' => true]);
    $this->settings = Setting::where('company_id', $this->company->id)->firstOrFail();
    $this->settings->update(['tax_enabled' => true, 'show_receipt_after_sale' => false]);
    $this->product = Product::where('company_id', $this->company->id)->where('branch_id', $this->branch)->where('sku', 'BM-MAB-G28')->firstOrFail();
    $this->product->update(['buying_price' => 10, 'selling_price' => 100, 'wholesale_price' => 80, 'taxable' => true]);
    StockMovement::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch, 'product_id' => $this->product->id,
        'stock_location_id' => $this->location->id, 'movement_type' => 'direct_stock_in', 'quantity' => 100,
        'quantity_in' => 100, 'quantity_out' => 0, 'unit_cost' => 10, 'created_by' => $this->admin->id, 'movement_date' => today(),
    ]);
    $this->customer = Customer::create([
        'branch_id' => $this->branch, 'company_id' => $this->company->id, 'name' => 'Quotation Customer',
        'phone' => '0764123456', 'customer_type' => 'cash', 'status' => 'active',
    ]);
    $this->quoteService = app(PosQuotationService::class);
    $this->delivery = app(PosQuotationDelivery::class);
    $this->inventory = app(InventoryService::class);
    $this->cart = [[
        'product_id' => $this->product->id, 'stock_location_id' => $this->location->id, 'quantity' => 2,
        'unit_price' => 1, 'tax_amount' => 900000, 'name' => 'FORGED NAME',
    ]];
    $this->details = [
        'quote_name' => 'Walk-in Teddy', 'quote_phone' => '0661234567', 'quote_date' => today()->toDateString(),
        'quote_notes' => 'Quotation test notes',
    ];
    $this->whatsApp = CompanyWhatsAppSetting::query()->updateOrCreate(['company_id' => $this->company->id], [
        'enabled' => true, 'sending_paused' => false, 'device_id' => 'quote-test-device', 'last_device_state' => 'logged_in',
        'enabled_categories' => ['quotations'], 'minimum_send_interval_seconds' => 1,
        'maximum_messages_per_minute' => 100, 'maximum_messages_per_hour' => 1000,
    ]);
    config(['gowa.url' => 'https://gowa.test', 'gowa.username' => 'test', 'gowa.password' => 'test', 'gowa.quotation_documents' => true]);
    Storage::fake('local');
    Http::preventStrayRequests();
    Queue::fake();
});

function makePosQuote($test, array $change = [], ?string $key = null, ?int $customer = null): Quotation
{
    return $test->quoteService->create($test->admin, $test->branch, $customer, $test->cart, 'retail',
        ['mode' => 'none'], $change + $test->details, $key ?? (string) str()->uuid());
}

function quoteFinancialState(): array
{
    $tables = [
        'stock_movements', 'stock_balances', 'stock_projection_states', 'stock_reservations', 'stock_ledgers',
        'sales', 'sale_items', 'sale_payments', 'customers', 'customer_payments', 'customer_payment_allocations',
        'cashbook_sessions', 'customer_material_cash_transactions', 'customer_deposits', 'customer_deposit_usages',
        'expenses', 'customer_receipts', 'sales_invoices', 'journals', 'journal_entries', 'vat_transactions',
    ];

    return collect($tables)->filter(fn ($table) => Schema::hasTable($table))->mapWithKeys(function ($table) {
        $order = Schema::hasColumn($table, 'id') ? ['id'] : Schema::getColumnListing($table);
        $rows = DB::table($table);
        foreach ($order as $column) {
            $rows->orderBy($column);
        }

        return [$table => $rows->get()->toJson()];
    })->all();
}

function performQuoteJob(?int $id): void
{
    expect($id)->not->toBeNull();
    Cache::forget('whatsapp:last-send:'.hash('sha256', 'quote-test-device'));
    (new SendWhatsAppNotification($id))->handle(app(Gowa::class));
}

test('POS saves a registered or walk-in quotation with authoritative prices and keeps the cart intact', function () {
    $before = quoteFinancialState();
    $pos = Volt::test('pos.index')->call('openQuote')->assertHasErrors(['cart'])
        ->call('addProduct', $this->product->id, $this->location->id)
        ->set('customer_id', (string) $this->customer->id)
        ->call('openQuote')->assertHasNoErrors()
        ->assertSet('quote_name', 'Quotation Customer')->assertSet('quote_phone', '0764123456')
        ->set('quote_phone', '+44 7700 900123');
    $cart = $pos->get('cart');
    $pos->call('storeQuote')->assertHasNoErrors()->assertSet('cart', $cart)
        ->call('storeQuote')->assertSet('cart', $cart);

    $quote = Quotation::where('source_type', 'pos')->sole();
    expect($quote->customer_id)->toBe($this->customer->id)
        ->and($quote->recipient_phone)->toBe('447700900123')
        ->and($this->customer->refresh()->phone)->toBe('0764123456')
        ->and($quote->total_amount)->toBe('118.00')
        ->and($quote->valid_until)->toBeNull();
    $walkIn = makePosQuote($this);
    expect($walkIn->customer_id)->toBeNull()->and($walkIn->recipient_phone)->toBe('255661234567')
        ->and($walkIn->items()->sole()->unit_price)->toBe('100.00')
        ->and($walkIn->items()->sole()->product_name_snapshot)->not->toBe('FORGED NAME');
    expect(quoteFinancialState())->toBe($before);
});

test('fractional quantity and a whole-unit conversion use current wholesale prices and VAT with order discount', function () {
    $unit = Unit::where('company_id', $this->company->id)->whereKeyNot($this->product->unit_id)->firstOrFail();
    $this->product->update(['measurement_type_id' => MeasurementType::where('code', 'length')->value('id'), 'allow_fractional_sale' => true, 'minimum_sale_quantity' => .25, 'quantity_step' => .25]);
    $conversion = ProductUnitConversion::create([
        'company_id' => $this->company->id, 'product_id' => $this->product->id, 'unit_id' => $unit->id,
        'conversion_factor' => 4, 'retail_price' => 510, 'wholesale_price' => 450, 'can_sell' => true, 'active' => true,
    ]);
    $cart = $this->cart;
    $cart[0]['quantity'] = 1.25;
    $cart[0]['unit_selection'] = (string) $conversion->id;
    $quote = $this->quoteService->create($this->admin, $this->branch, null, $cart, 'wholesale',
        ['mode' => 'order', 'type' => 'percentage', 'value' => 10], $this->details, (string) str()->uuid());
    $item = $quote->items()->sole();
    expect($item->transaction_quantity)->toBe('1.2500')->and($item->base_quantity)->toBe('5.0000')
        ->and($item->unit_price)->toBe('450.00')->and($item->tax_amount)->toBe('101.25')
        ->and($quote->discount_amount)->toBe('56.25')->and($quote->total_amount)->toBe('607.50');
    $conversion->update(['wholesale_price' => 520]);
    $this->product->update(['name' => 'Updated product']);
    expect($item->refresh()->unit_price)->toBe('450.00')->and($item->product_name_snapshot)->not->toContain('Updated product');
});

test('quotation creation, text and PDF send, resend, expiry, print and cancellation leave financial state identical', function (bool $warehouse) {
    $this->settings->update(['enable_warehouse' => $warehouse]);
    $before = quoteFinancialState();
    $key = (string) str()->uuid();
    $quote = makePosQuote($this, ['quote_until' => today()->addDay()->toDateString()], $key);
    expect(makePosQuote($this, [], $key)->id)->toBe($quote->id);
    expect($this->delivery->send($this->admin, $quote->id, 'both', $key))->toBe('pending');
    expect($this->delivery->send($this->admin, $quote->id, 'both', $key))->toBe('pending');
    expect(WhatsAppNotification::where('notification_type', 'like', 'pos_quotation_%')->count())->toBe(2);
    $quote->refresh();
    Storage::disk('local')->assertExists($quote->whatsappPdf->attachment_path);
    expect(Storage::disk('local')->get($quote->whatsappPdf->attachment_path))->toStartWith('%PDF');
    Http::fake([
        '*/user/check*' => Http::response(['results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['results' => ['message_id' => 'TEXT-ACCEPTED']]),
        '*/send/file' => Http::response(['results' => ['message_id' => 'PDF-ACCEPTED']]),
    ]);
    performQuoteJob($quote->whatsapp_text_id);
    performQuoteJob($quote->whatsapp_pdf_id);
    performQuoteJob($quote->whatsapp_pdf_id);
    expect($quote->refresh()->whatsappStatus())->toBe('sent')->and($quote->whatsappPdf->message_id)->toBe('PDF-ACCEPTED');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send/message')
        && $request->hasHeader('X-Device-Id', 'quote-test-device')
        && str_contains($request['message'], $quote->quotation_number) && ! str_contains($request['message'], $this->location->name));
    Http::assertSentCount(3);

    $this->get(route('quotations.preview', $quote))->assertOk()->assertSee('This is a price quotation, not a payment receipt.');
    $this->get(route('quotations.pdf', $quote))->assertOk()->assertDownload($quote->quotation_number.'.pdf');
    $this->get(route('quotations.show', $quote))->assertOk()->assertSee('Accepted by WhatsApp provider');
    $this->get(route('quotations.index'))->assertOk()->assertSee($quote->quotation_number);
    expect($this->delivery->send($this->admin, $quote->id, 'text', (string) str()->uuid()))->toBe('pending');
    performQuoteJob($quote->refresh()->whatsapp_text_id);

    $copy = $this->quoteService->duplicate($this->admin, $quote->id, (string) str()->uuid());
    $this->quoteService->cancel($this->admin, $copy->id);
    expect($copy->refresh()->effectiveStatus())->toBe('cancelled');
    $this->travel(2)->days();
    expect($quote->refresh()->effectiveStatus())->toBe('expired');
    expect(fn () => $this->delivery->send($this->admin, $quote->id, 'text', (string) str()->uuid()))->toThrow(ValidationException::class);
    expect(quoteFinancialState())->toBe($before);
})->with([true, false]);

test('provider timeout holds for an explicit retry and a successful sibling message is not resent', function () {
    $quote = makePosQuote($this);
    $this->delivery->send($this->admin, $quote->id, 'both', (string) str()->uuid());
    $quote->refresh();
    Http::fake([
        '*/user/check*' => Http::response(['results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['results' => ['message_id' => 'TEXT-ACCEPTED']]),
        '*/send/file' => Http::sequence()->pushFailedConnection()->push(['results' => ['message_id' => 'PDF-RETRY']]),
    ]);
    performQuoteJob($quote->whatsapp_text_id);
    performQuoteJob($quote->whatsapp_pdf_id);
    performQuoteJob($quote->whatsapp_pdf_id);
    expect($quote->refresh()->whatsappStatus())->toBe('failed')
        ->and($quote->whatsappPdf->metadata['uncertain'])->toBeTrue()->and($quote->whatsappPdf->attempts)->toBe(1);
    $textId = $quote->whatsapp_text_id;
    $this->delivery->send($this->admin, $quote->id, 'retry', (string) str()->uuid());
    performQuoteJob($quote->refresh()->whatsapp_pdf_id);
    expect($quote->refresh()->whatsappStatus())->toBe('sent')->and($quote->whatsapp_text_id)->toBe($textId);
    expect(WhatsAppNotification::where('notification_type', 'pos_quotation_text')->count())->toBe(1);
});

test('disconnected and text-only configurations keep the saved quotation and cart', function () {
    $this->whatsApp->update(['last_device_state' => 'disconnected']);
    $pos = Volt::test('pos.index')->call('addProduct', $this->product->id, $this->location->id)->call('openQuote')
        ->set('quote_phone', '0755000000');
    $cart = $pos->get('cart');
    $pos->call('storeQuote', true)->assertHasErrors('quote_format')->assertSet('cart', $cart);
    $quote = Quotation::where('source_type', 'pos')->sole();
    expect($quote->status)->toBe('draft');
    Http::assertNothingSent();

    $this->whatsApp->update(['last_device_state' => 'logged_in']);
    config(['gowa.quotation_documents' => false]);
    expect(fn () => $this->delivery->send($this->admin, $quote->id, 'pdf', (string) str()->uuid()))->toThrow(ValidationException::class);
    expect($this->delivery->send($this->admin, $quote->id, 'text', (string) str()->uuid()))->toBe('pending');
    Http::fake([
        '*/user/check*' => Http::response(['results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['error' => 'rejected'], 400),
    ]);
    performQuoteJob($quote->refresh()->whatsapp_text_id);
    expect($quote->refresh()->whatsappStatus())->toBe('failed');
});

test('quotation permissions, company, branch and assigned selling location are enforced', function () {
    $quote = makePosQuote($this);
    $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Other test branch', 'code' => 'QUOTE-BRANCH', 'status' => 'active']);
    $otherLocation = $this->location->replicate();
    $otherLocation->fill(['code' => 'QUOTE-OTHER', 'name' => 'Other dispensing', 'is_default' => false])->save();
    $otherCompany = Company::create(['company_name' => 'Other Tenant', 'business_type' => 'hardware', 'phone' => '255700010001', 'whatsapp_number' => '255700010001']);
    $foreignBranch = Branch::withoutEvents(fn () => Branch::create([
        'company_id' => $otherCompany->id, 'name' => 'Foreign test branch', 'code' => 'MAIN', 'status' => 'active',
    ]));
    Setting::withoutEvents(fn () => Setting::create(['company_id' => $otherCompany->id, 'company_name' => $otherCompany->company_name]));
    foreach ([[$this->company->id, $branch->id], [$otherCompany->id, $foreignBranch->id], [$this->company->id, $this->branch]] as $index => [$company, $branchId]) {
        $staff = User::withoutEvents(fn () => User::factory()->create(['company_id' => $company, 'branch_id' => $branchId]));
        $staff->givePermissionTo('quotations.view', 'quotations.print', 'quotations.create', 'quotations.cancel', 'quotations.send', 'quotations.convert', 'sales.create');
        if ($index === 2) {
            $staff->stockLocations()->attach($otherLocation, ['company_id' => $company, 'branch_id' => $branchId, 'can_view' => true, 'can_sell' => true]);
        }
        $this->actingAs($staff);
        expect($this->get(route('quotations.pdf', $quote))->status())->toBe(404, 'Tenant, branch or location case '.$index);
        $history = $this->get(route('quotations.index'));
        expect($history->status())->toBe(200, 'Tenant, branch or location history case '.$index);
        $history->assertDontSee($quote->quotation_number);
        expect(fn () => $this->delivery->send($staff, $quote->id, 'text', (string) str()->uuid()))->toThrow(ModelNotFoundException::class);
        expect(fn () => $this->quoteService->restore($staff, $quote->id))->toThrow(ModelNotFoundException::class);
        expect(fn () => $this->quoteService->cancel($staff, $quote->id))->toThrow(ModelNotFoundException::class);
    }

    $staff = User::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->branch]);
    $staff->givePermissionTo('quotations.view');
    $this->actingAs($staff);
    $this->get(route('quotations.pdf', $quote))->assertForbidden();
    expect(fn () => $this->delivery->send($staff, $quote->id, 'text', (string) str()->uuid()))->toThrow(HttpException::class);
    expect(fn () => $this->quoteService->cancel($staff, $quote->id))->toThrow(HttpException::class);
});

test('conversion reviews changed prices and VAT and only POS checkout posts stock and payment once', function () {
    $quote = makePosQuote($this, customer: $this->customer->id);
    $start = quoteFinancialState();
    $this->product->update(['selling_price' => 120]);
    $this->settings->update(['tax_enabled' => false]);
    $loaded = $this->quoteService->restore($this->admin, $quote->id);
    expect($loaded['items'][0]['unit_price'])->toBe(120.0)
        ->and($loaded['tax_amount'])->toBe(0.0)
        ->and($quote->refresh()->status)->toBe('draft');
    expect(quoteFinancialState())->toBe($start);
    $stock = fn () => $this->inventory->getProductStock($this->product->id, $this->location->id, $this->branch);
    $before = $stock();

    $pos = Volt::test('pos.index', ['quotation' => $quote->id])
        ->assertSet('source_quote_id', $quote->id)->assertSee('Quoted unit price')->assertSee('Current unit price')
        ->call('completeSale')->assertHasErrors('quotation')
        ->call('acceptQuotationReview')->assertHasNoErrors();
    $this->product->update(['selling_price' => 130]);
    $pos->call('completeSale')->assertHasErrors('quotation');
    expect($quote->refresh()->converted_sale_id)->toBeNull()->and($stock())->toBe($before);
    $pos->call('openQuotationReview')->call('acceptQuotationReview')->assertHasNoErrors()
        ->call('completeSale')->assertHasNoErrors();
    $sale = Sale::where('source_quotation_id', $quote->id)->sole();
    expect($sale->total_amount)->toBe('260.00')->and($sale->payments()->count())->toBe(1)
        ->and($quote->refresh()->converted_sale_id)->toBe($sale->id)->and($stock())->toBe($before - 2);
    expect(fn () => $this->quoteService->restore($this->admin, $quote->id))->toThrow(ValidationException::class);
    expect(Sale::where('source_quotation_id', $quote->id)->count())->toBe(1);
});

test('insufficient stock is displayed at requested quantity and checkout rolls back', function () {
    $this->cart[0]['quantity'] = 10000;
    $quote = makePosQuote($this);
    $restored = $this->quoteService->restore($this->admin, $quote->id);
    expect($restored['shortages'])->not->toBeEmpty()->and($restored['cart'][0]['quantity'])->toBe('10000');
    $before = quoteFinancialState();
    Volt::test('pos.index', ['quotation' => $quote->id])->call('acceptQuotationReview')
        ->call('completeSale')->assertHasErrors('cart.0.quantity');
    expect(quoteFinancialState())->toBe($before)->and($quote->refresh()->converted_sale_id)->toBeNull();
});

test('Tanzanian and international phones are normalized without accepting malformed numbers', function () {
    foreach (['0764123456', '255764123456', '+255 764 123 456'] as $input) {
        expect(WhatsAppPhone::normalizeInternational($input))->toBe('255764123456');
    }
    expect(WhatsAppPhone::normalizeInternational('0661234567'))->toBe('255661234567');
    expect(WhatsAppPhone::normalizeInternational('+1 (202) 555-0190'))->toBe('12025550190');
    foreach (['hello1234567890', '0745', '255123456789', '+1234567890123456'] as $input) {
        expect(fn () => WhatsAppPhone::normalizeInternational($input))->toThrow(InvalidArgumentException::class);
    }
});

test('the POS queues a quote directly and rejects a forged product or selling location', function () {
    $before = quoteFinancialState();
    $component = Volt::test('pos.index')
        ->call('addProduct', $this->product->id, $this->location->id)
        ->call('openQuote')->set('quote_phone', '0770123456')->set('quote_format', 'text');
    $cart = $component->get('cart');
    $component->call('storeQuote', true)->assertHasNoErrors()->assertSet('cart', $cart);
    $quote = Quotation::where('source_type', 'pos')->sole();
    expect($quote->whatsappStatus())->toBe('pending');
    $this->cart[0]['product_id'] = PHP_INT_MAX;
    expect(fn () => makePosQuote($this))->toThrow(ValidationException::class);
    $this->cart[0]['product_id'] = $this->product->id;
    $this->cart[0]['stock_location_id'] = PHP_INT_MAX;
    expect(fn () => makePosQuote($this))->toThrow(ValidationException::class);
    expect(quoteFinancialState())->toBe($before);
});

test('a large A4 quotation paginates with the captured names and prices', function () {
    $this->product->update(['name' => str_repeat('Ceramic floor tile ', 11)]);
    $this->cart = array_fill(0, 100, $this->cart[0]);
    $quote = makePosQuote($this);
    $documents = app(QuotationDocumentService::class);
    $document = $documents->buildDocumentData($quote);
    $pdf = $documents->pdf($document, 'classic');
    expect(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBeGreaterThan(1)
        ->and($document['items'])->toHaveCount(100)
        ->and($document['notice'])->toContain('not a payment receipt')
        ->and($document['payments'])->toBeEmpty();
});

test('a company-wide Admin can quote and sell the reported dispensing and warehouse cart', function () {
    $store = $this->location->replicate()->fill([
        'name' => 'MOMBASA GODWON', 'code' => 'MOMBASA-QUOTE', 'type' => 'store',
        'is_warehouse' => true, 'is_dispensing_location' => false, 'is_default' => false,
    ]);
    $store->save();
    $actor = User::factory()->create([
        'company_id' => $this->company->id, 'branch_id' => null, 'sales_location_access' => 'both', 'status' => 'active',
    ]);
    $actor->assignRole('Admin');
    $actor->stockLocations()->sync(collect([$this->location, $store])->mapWithKeys(fn ($location) => [
        $location->id => ['company_id' => $this->company->id, 'branch_id' => $this->branch, 'can_view' => true, 'can_sell' => true],
    ])->all());
    $this->settings->update(['enable_warehouse' => true, 'allow_sales_from_store' => false, 'allow_direct_stock_in' => false, 'tax_enabled' => false]);
    $box = Unit::where('company_id', $this->company->id)->where('short_name', 'box')->firstOrFail();
    $tiles = Product::where('company_id', $this->company->id)->where('sku', 'BM-TIL-4040')->firstOrFail();
    $tiles->update(['unit_id' => $box->id, 'selling_unit_id' => $box->id, 'minimum_sale_quantity' => 1, 'quantity_step' => 1,
        'selling_price' => 36000, 'wholesale_price' => 34000, 'taxable' => false]);
    $warehouseProduct = $this->product->replicate()->fill([
        'branch_id' => null, 'name' => 'test', 'sku' => 'WAREHOUSE-QUOTE', 'barcode' => null,
        'selling_price' => 2000, 'wholesale_price' => 1800, 'taxable' => false,
    ]);
    $warehouseProduct->save();
    $seedStock = fn ($product, $location, $quantity) => StockMovement::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch, 'product_id' => $product->id,
        'stock_location_id' => $location->id, 'movement_type' => 'opening_stock', 'quantity' => $quantity,
        'quantity_in' => $quantity, 'unit_cost' => 10, 'created_by' => $actor->id, 'movement_date' => today(),
    ]);
    $seedStock($tiles, $this->location, 75);
    $seedStock($warehouseProduct, $store, 8);
    $seedStock($warehouseProduct, $this->location, 1);
    $mainStock = fn () => $this->inventory->getProductStock($warehouseProduct->id, $this->location->id, $this->branch);
    $this->actingAs($actor);
    $before = quoteFinancialState();
    $pos = Volt::test('pos.index')->assertSet('stock_location_id', '')
        ->assertSee('Ceramic Floor Tiles 40x40')->assertSee('WAREHOUSE-QUOTE')->assertSee('MOMBASA GODWON')
        ->call('addProduct', $tiles->id, $this->location->id)
        ->call('addProduct', $warehouseProduct->id, $store->id)
        ->assertSet('cart.0.stock_location_id', $this->location->id)->assertSet('cart.1.stock_location_id', $store->id)
        ->assertSee('38,000')
        ->call('openQuote')->assertHasNoErrors();
    $cart = $pos->get('cart');
    $pos->set('quote_phone', '0764123456')->call('storeQuote')->assertHasNoErrors()->assertSet('cart', $cart);
    $quote = Quotation::where('source_type', 'pos')->sole();
    expect($quote->total_amount)->toBe('38000.00');
    expect($this->quoteService->prepare($actor, $this->branch, $cart, 'wholesale', ['mode' => 'none'])['total_amount'])->toBe(35800.0);
    $this->settings->update(['allow_direct_stock_in' => true]);
    expect($this->quoteService->prepare($actor, $this->branch, $cart, 'retail', ['mode' => 'none'])['total_amount'])->toBe(38000.0);
    $this->settings->update(['allow_direct_stock_in' => false]);
    $this->delivery->send($actor, $quote->id, 'text', (string) str()->uuid());
    Http::fake([
        '*/user/check*' => Http::response(['results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['results' => ['message_id' => 'MULTI-LOCATION-ACCEPTED']]),
    ]);
    performQuoteJob($quote->refresh()->whatsapp_text_id);
    expect($quote->refresh()->whatsappStatus())->toBe('sent');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/send/message') && str_contains($request['message'], '38,000'));
    $this->get(route('quotations.pdf', $quote))->assertOk()->assertDownload($quote->quotation_number.'.pdf');
    expect(quoteFinancialState())->toBe($before);

    $conversion = Volt::test('pos.index', ['quotation' => $quote->id])
        ->assertSet('pending_quote_id', $quote->id)
        ->assertSet('source_quote_id', null)
        ->call('loadQuotation')
        ->assertSet('source_quote_id', $quote->id)
        ->assertSet('cart.0.stock_location_id', $this->location->id)
        ->assertSet('cart.1.stock_location_id', $store->id)
        ->call('acceptQuotationReview')->assertHasNoErrors();
    expect(quoteFinancialState())->toBe($before);
    $conversion->call('completeSale')->assertHasNoErrors();
    $sale = Sale::where('source_quotation_id', $quote->id)->sole();
    expect($sale->total_amount)->toBe('38000.00')->and($sale->payments()->sole()->amount)->toBe('38000.00')
        ->and($sale->items()->count())->toBe(2)
        ->and($this->inventory->getProductStock($tiles->id, $this->location->id, $this->branch))->toBe(74.0)
        ->and($this->inventory->getProductStock($warehouseProduct->id, $store->id, $this->branch))->toBe(7.0)
        ->and($mainStock())->toBe(1.0);
    expect(StockMovement::where('reference_type', Sale::class)->where('reference_id', $sale->id)->where('movement_type', 'sale_out')->count())->toBe(2);
});

test('POS quotation errors distinguish unavailable products, unauthorized locations, and invalid units', function () {
    $store = $this->location->replicate()->fill(['name' => 'Restricted Store', 'code' => 'QUOTE-NO-SALE',
        'type' => 'store', 'is_dispensing_location' => false, 'is_default' => false]);
    $store->save();
    $actor = User::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->branch, 'sales_location_access' => 'both']);
    $actor->givePermissionTo('sales.create', 'quotations.create');
    foreach ([$this->location, $store] as $location) {
        $actor->stockLocations()->attach($location, ['company_id' => $actor->company_id, 'branch_id' => $this->branch,
            'can_view' => true, 'can_sell' => $location->id === $this->location->id]);
    }
    $this->actingAs($actor);
    app()->setLocale('en');
    $prepare = fn ($fields) => $this->quoteService->prepare($actor, $this->branch, [$fields + $this->cart[0]], 'retail', ['mode' => 'none']);
    expect(fn () => $prepare(['product_id' => PHP_INT_MAX]))->toThrow(ValidationException::class, 'The product on line 1 is unavailable.');
    expect(fn () => $prepare(['stock_location_id' => PHP_INT_MAX]))->toThrow(ValidationException::class, 'selected selling location');
    expect(fn () => $prepare(['stock_location_id' => $store->id]))->toThrow(ValidationException::class, 'You cannot sell');
    expect(fn () => $prepare(['unit_selection' => '9999999']))->toThrow(ValidationException::class, 'selling unit');
    $this->product->update(['status' => 'inactive']);
    expect(fn () => $prepare([]))->toThrow(ValidationException::class, 'is inactive');
});

test('new POS quotes capture the company template and deliver the branded PDF and text in the saved language', function () {
    Storage::fake('public');
    $logo = imagecreatetruecolor(720, 180);
    imagealphablending($logo, false);
    imagesavealpha($logo, true);
    imagefill($logo, 0, 0, imagecolorallocatealpha($logo, 255, 255, 255, 127));
    imagefilledrectangle($logo, 6, 6, 710, 130, imagecolorallocate($logo, 13, 94, 103));
    Storage::disk('public')->makeDirectory('company-logos');
    imagepng($logo, Storage::disk('public')->path('company-logos/premium-fixture.png'));

    $this->company->update(['logo' => 'company-logos/premium-fixture.png', 'quotation_template_key' => 'modern_blue',
        'address' => 'Ilomba Ilomba', 'phone' => '255700100200', 'alternate_phone' => '0700100200', 'currency' => 'TZS']);
    $this->settings->update(['tax_enabled' => false]);
    $this->whatsApp->update(['whatsapp_notification_language' => 'sw']);
    $quote = makePosQuote($this, ['quote_name' => '']);
    expect($quote->quotation_template_key)->toBe('modern_blue')->and($quote->customer_name_snapshot)->toBeNull();
    $this->company->update(['quotation_template_key' => 'corporate']);
    expect(makePosQuote($this)->quotation_template_key)->toBe('corporate');
    $before = quoteFinancialState();

    $this->delivery->send($this->admin, $quote->id, 'both', (string) str()->uuid());
    $quote->refresh();
    $pdfLog = $quote->whatsappPdf;
    $text = $quote->whatsappText;
    $pdf = Storage::disk('local')->get($pdfLog->attachment_path);
    expect($text->message)->toContain('TAARIFA YA GHARAMA ZA BIDHAA', 'Habari, hizi hapa gharama', '*JUMLA: TSh 200*', 'Eneo: Ilomba', 'Simu: 0700100200')
        ->not->toContain('Ilomba Ilomba', 'Punguzo:', 'VAT:', 'Walk-in Customer')
        ->and($pdfLog->metadata['quotation_locale'])->toBe('sw')->and($text->metadata['quotation_locale'])->toBe('sw')
        ->and($pdfLog->message)->toContain('Taarifa kamili ya gharama')
        ->and(basename($pdfLog->attachment_path))->toBe(QuotationPresentation::filename($quote))
        ->and($pdf)->toContain('/Subtype /Image', '/SMask');
    $this->whatsApp->update(['whatsapp_notification_language' => 'en']);
    expect(app(QuotationDocumentService::class)->locale($quote))->toBe('sw')
        ->and($quote->fresh()->quotation_template_key)->toBe('modern_blue');
    $this->get(route('quotations.preview', $quote))->assertOk()->assertSee(__('quotation_document.pdf_title', [], 'sw'));
    $this->get(route('quotations.pdf', $quote))->assertOk()->assertDownload($quote->quotation_number.'.pdf');
    expect(quoteFinancialState())->toBe($before);
});

test('quotation message equations show snapshot discount, VAT, decimal quantities and custom units', function () {
    $quote = makePosQuote($this, customer: $this->customer->id);
    $quote->update(['currency_snapshot' => 'USD', 'subtotal' => 125.50, 'discount_amount' => 10,
        'tax_amount' => 20.79, 'total_amount' => 136.29]);
    $quote->items()->sole()->update(['transaction_quantity' => 1.25, 'transaction_unit_name_snapshot' => 'Trade coil',
        'unit_price' => 100.40, 'discount_amount' => 10, 'tax_amount' => 20.79, 'line_total' => 136.29]);
    $quote->unsetRelation('items');
    $messages = app(QuotationWhatsAppMessage::class);
    expect($messages->text($quote, 'en'))->toContain('Hello Quotation Customer,', '1.25 Trade coil × 100.40 = 125.50',
        'Discount: 10', 'VAT: 20.79', 'Total: 136.29', '*TOTAL: USD 136.29*')
        ->and($messages->text($quote, 'sw'))->toContain('Habari Quotation Customer,', 'Trade coil 1.25 × 100.40 = 125.50',
            'Jumla kabla ya punguzo: USD 125.50', '*JUMLA: USD 136.29*');
});

it('queues registered and walk-in POS quotation SMS with precise saved totals and no stock or financial writes', function (bool $warehouse, bool $registered, string $language) {
    $this->settings->update(['enable_warehouse' => $warehouse, 'allow_sales_from_store' => $warehouse]);
    $this->admin->update(['sales_location_access' => 'both']);
    $selling = $this->location;
    if ($warehouse) {
        $selling = $this->location->replicate()->fill(['name' => 'SMS warehouse', 'code' => 'SMS-WH', 'type' => 'store', 'is_warehouse' => true, 'is_dispensing_location' => false, 'is_default' => false]);
        $selling->save();
    }
    $box = Unit::where('company_id', $this->company->id)->where('short_name', 'box')->firstOrFail();
    $product = $this->product->replicate()->fill([
        'branch_id' => $warehouse ? null : $this->branch, 'name' => 'SMS ceramic tiles', 'sku' => 'SMS-TILES',
        'barcode' => null, 'unit_id' => $box->id, 'selling_unit_id' => $box->id,
    ]);
    $product->save();
    StockMovement::create([
        'company_id' => $this->company->id, 'branch_id' => $this->branch, 'product_id' => $product->id,
        'stock_location_id' => $selling->id, 'movement_type' => 'direct_stock_in', 'quantity' => 25,
        'quantity_in' => 25, 'quantity_out' => 0, 'unit_cost' => 10, 'created_by' => $this->admin->id, 'movement_date' => today(),
    ]);
    \App\Models\CompanySmsSetting::create([
        'company_id' => $this->company->id, 'api_token' => 'fake-quote-company-token', 'enabled' => true, 'default_language' => $language,
    ]);
    Http::fake(['https://sms-api.kadolab.com/api/send-sms' => $registered ? Http::response(['fixture' => true]) : Http::response('', 401)]);
    $before = quoteFinancialState();
    $component = Volt::test('pos.index')->call('addProduct', $product->id, $selling->id)
        ->set('cart.0.quantity', '2')->set('discount_mode', 'order')->set('order_discount_value', '10');
    if ($registered) {
        $component->set('customer_id', (string) $this->customer->id);
    }
    $cart = $component->get('cart');
    $component->call('openQuotationSms')->assertHasNoErrors()->assertSet('sms_phone', $registered ? $this->customer->phone : '')
        ->assertSee($language === 'sw' ? 'TAARIFA YA BEI' : 'PRICE QUOTATION');
    if (! $registered) {
        $component->set('sms_phone', '+44 7700 900123')->set('sms_mode', 'summary');
    }
    $component->call('sendQuotationSms')->assertHasNoErrors()->assertSet('cart', $cart);
    $component->call('sendQuotationSms')->assertHasNoErrors()->assertSet('cart', $cart);
    expect(\App\Models\SmsNotification::count())->toBe(1)->and(Quotation::count())->toBe(1);
    $quote = Quotation::firstOrFail();
    $line = $quote->items()->firstOrFail();
    $row = \App\Models\SmsNotification::firstOrFail();
    expect($row->related_model_id)->toBe($quote->id)->and($quote->customer_id)->toBe($registered ? $this->customer->id : null)
        ->and($quote->whatsappStatus())->toBe('none')->and($quote->status)->toBe('draft')
        ->and($row->message)->toContain($this->company->company_name, $quote->quotation_number, $registered ? 'VAT: 36' : 'VAT: TZS 36', \App\Support\NumberFormatter::moneyCompact($quote->total_amount));
    expect($row->message)->toContain($language === 'sw' ? 'Punguzo:' : 'Discount:');
    if ($registered) {
        expect($row->recipient_phone)->toBe('+255764123456')->and($row->message)->toContain(
            $line->product_name_snapshot, '2 Boksi x 100 = 200', 'Punguzo: 10', 'Jumla: TSh 226', 'Hii si risiti ya malipo.');
    } else {
        expect($row->recipient_phone)->toBe('+447700900123')->and($row->message)->toContain('Items: 1', 'Total: TZS 226')
            ->not->toContain($line->product_name_snapshot);
    }
    app(\App\Services\Sms\SmsGatewayService::class)->deliver($row->id);
    expect($row->refresh()->status)->toBe($registered ? 'accepted' : 'failed')
        ->and($quote->refresh()->whatsappStatus())->toBe('none')->and(quoteFinancialState())->toBe($before);
    $this->get(route('quotations.show', $quote))->assertOk()->assertSee($registered ? 'Accepted by gateway' : 'Token rejected');
    $this->get(route('quotations.index'))->assertOk()->assertSee($registered ? 'Accepted by gateway' : 'Failed');
    Http::assertSentCount(1);
})->with(['registered in warehouse' => [true, true, 'sw'], 'walk-in without warehouse' => [false, false, 'en']]);

it('keeps WhatsApp status independent and retains nonzero charges in both SMS formats', function () {
    $setting = \App\Models\CompanySmsSetting::create([
        'company_id' => $this->company->id, 'api_token' => 'fake-quote-company-token', 'enabled' => true, 'default_language' => 'en', 'message_signature' => 'Buildmart',
    ]);
    $quote = makePosQuote($this);
    $quote->update(['additional_charge_amount' => 25, 'total_amount' => (float) $quote->total_amount + 25]);
    $this->delivery->send($this->admin, $quote->id, 'text', (string) str()->uuid());
    $before = $quote->refresh()->only(['whatsapp_text_id', 'whatsapp_pdf_id', 'delivery_key', 'status', 'sent_at']);
    $formatter = app(\App\Services\Sms\SmsMessageFormatter::class);
    foreach (['detailed', 'summary'] as $mode) {
        expect($formatter->saved($quote, $setting, $mode)['message'])->toContain('Other charges: TZS 25', 'Buildmart')->not->toContain('Discount:');
    }
    $new = app(\App\Services\Sms\QuotationSmsDelivery::class)->send($this->admin, $quote->id, '+255661234567', 'summary', (string) str()->uuid());
    Http::fake(['https://sms-api.kadolab.com/api/send-sms' => Http::response(['fixture' => true])]);
    app(\App\Services\Sms\SmsGatewayService::class)->deliver($new->id);
    expect($quote->refresh()->only(array_keys($before)))->toEqual($before);
    expect($new->refresh()->status)->toBe('accepted');
    Queue::assertPushed(\App\Jobs\SendSmsNotification::class, 1);
});
