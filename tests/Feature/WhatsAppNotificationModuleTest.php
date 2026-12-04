<?php

use App\Jobs\SendWhatsAppNotification;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyWhatsAppSetting;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserStockLocation;
use App\Models\WhatsAppNotification;
use App\Models\WhatsAppRecipient;
use App\Observers\CustomerPaymentWhatsAppObserver;
use App\Observers\ProductionOrderWhatsAppObserver;
use App\Observers\SaleWhatsAppObserver;
use App\Services\Gowa;
use App\Services\WhatsAppDailySummaryService;
use App\Services\WhatsAppMessageFactory;
use App\Services\WhatsAppNotificationService;
use App\Services\WhatsAppQueueInspector;
use App\Services\WhatsAppStockAlertPdfService;
use App\Services\WhatsAppStockAlertService;
use App\Support\WhatsAppCategories;
use App\Support\WhatsAppPhone;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->withSession(['staff_locale' => 'en']);
    config()->set('gowa.url', 'https://notify.buildcore.site');
    config()->set('gowa.username', 'gowa-user');
    config()->set('gowa.password', 'gowa-secret');
    Cache::flush();
});

function whatsappCompany(): Company
{
    $companyId = User::withoutGlobalScopes()->where('email', 'admin@buildmart.test')->firstOrFail()->company_id;

    return Company::query()->findOrFail($companyId);
}

function whatsappSetting(Company $company, array $overrides = []): CompanyWhatsAppSetting
{
    return CompanyWhatsAppSetting::withoutGlobalScopes()->updateOrCreate(['company_id' => $company->id], array_merge([
        'enabled' => true, 'sending_paused' => false, 'device_id' => 'device-company-a',
        'timezone' => 'Africa/Dar_es_Salaam', 'enabled_categories' => CompanyWhatsAppSetting::DEFAULT_CATEGORIES,
        'last_device_state' => 'logged_in', 'last_checked_at' => now(), 'minimum_send_interval_seconds' => 5,
        'maximum_messages_per_minute' => 3, 'maximum_messages_per_hour' => 60,
    ], $overrides));
}

function whatsappRecipient(Company $company, array $overrides = []): WhatsAppRecipient
{
    return WhatsAppRecipient::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'name' => 'Owner', 'phone' => '255764123456',
        'scope' => 'company', 'active' => true, 'categories' => CompanyWhatsAppSetting::DEFAULT_CATEGORIES,
    ], $overrides));
}

function whatsappCreditSale(Company $company, Branch $branch, User $user, Customer $customer, array $overrides = []): Sale
{
    return Sale::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'sale_number' => 'WA-DEBT-'.str()->random(8), 'sale_date' => today(),
        'expected_payment_date' => today(), 'subtotal' => 500000, 'discount_amount' => 0, 'tax_amount' => 0,
        'total_amount' => 500000, 'paid_amount' => 0, 'balance_amount' => 500000, 'change_amount' => 0,
        'payment_status' => 'unpaid', 'status' => 'completed', 'created_by' => $user->id, 'sold_by' => $user->id,
    ], $overrides));
}

function whatsappStockAlertContext(int $products = 1): array
{
    $company = Company::query()->create([
        'company_name' => 'Stock Alert Hardware', 'business_type' => 'hardware',
        'phone' => '255700100100', 'whatsapp_number' => '255700100100',
        'timezone' => 'Africa/Dar_es_Salaam',
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Stock Main Branch',
        'code' => 'STOCK-'.str()->random(8), 'status' => 'active',
    ]);
    $user = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'active']);
    $category = Category::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'name' => 'Stock Alerts', 'code' => 'STA-'.str()->random(8), 'status' => 'active',
    ]);
    $unit = Unit::query()->firstOrFail();
    $location = StockLocation::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'name' => 'Alert Main Store', 'code' => 'ALERT-MAIN', 'type' => 'store',
        'status' => 'active', 'is_active' => true, 'can_receive_stock' => true,
        'can_issue_stock' => true, 'can_sell' => true,
    ]);
    $createdProducts = collect();
    for ($index = 1; $index <= $products; $index++) {
        $product = Product::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'category_id' => $category->id, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'name' => sprintf('Scoped Stock Product %02d', $index),
            'sku' => 'SSP-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT).'-'.$company->id,
            'buying_price' => 0, 'selling_price' => 0, 'reorder_level' => 5, 'status' => 'active',
        ]);
        $quantity = $index <= 40 ? 0 : 2.5;
        StockMovement::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'product_id' => $product->id, 'stock_location_id' => $location->id,
            'movement_type' => 'adjustment_in', 'quantity' => $quantity,
            'quantity_in' => $quantity, 'quantity_out' => 0,
            'created_by' => $user->id, 'movement_date' => today(),
        ]);
        $createdProducts->push($product);
    }

    return compact('company', 'branch', 'user', 'category', 'unit', 'location', 'createdProducts');
}

test('gowa sends text with basic auth and the explicit device header', function () {
    Http::fake(['*/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'MSG-1']])]);

    $response = app(Gowa::class)->sendText('device-a', '255764123456', 'Hello HARDEX');

    expect(data_get($response, 'results.message_id'))->toBe('MSG-1');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://notify.buildcore.site/send/message'
        && $request->header('X-Device-Id')[0] === 'device-a'
        && $request->header('Authorization')[0] === 'Basic '.base64_encode('gowa-user:gowa-secret')
        && $request['phone'] === '255764123456' && $request['message'] === 'Hello HARDEX');
});

test('gowa sends files using the documented multipart field and device isolation', function () {
    Storage::fake('local');
    Storage::disk('local')->put('reports/daily.pdf', '%PDF-test');
    Http::fake(['*/send/file' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'FILE-1']])]);

    app(Gowa::class)->sendFile('device-file', '255764123456', Storage::disk('local')->path('reports/daily.pdf'), 'Daily report');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/send/file')
        && $request->header('X-Device-Id')[0] === 'device-file'
        && str_contains($request->body(), 'name="file"')
        && str_contains($request->body(), 'Daily report'));
});

test('tanzania phone numbers normalize consistently and malformed numbers fail', function () {
    expect(WhatsAppPhone::normalize('0764 123 456'))->toBe('255764123456')
        ->and(WhatsAppPhone::normalize('+255-764-123-456'))->toBe('255764123456')
        ->and(WhatsAppPhone::normalize('255764123456'))->toBe('255764123456');

    WhatsAppPhone::normalize('1234');
})->throws(InvalidArgumentException::class);

test('outbox uses only the current company device and suppresses a missing device', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);

    $queued = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:10:cancelled', 'Cancelled');

    expect($queued)->toHaveCount(1)
        ->and($queued[0]->device_id)->toBe('device-company-a')
        ->and($queued[0]->company_id)->toBe($company->id)
        ->and($queued[0]->status)->toBe('queued');

    whatsappSetting($company, ['device_id' => null]);
    $suppressed = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:11:cancelled', 'Cancelled');
    expect($suppressed[0]->status)->toBe('suppressed')
        ->and($suppressed[0]->failure_reason)->toContain('Device ID');
});

test('outbox event idempotency prevents duplicate recipient messages', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);
    $service = app(WhatsAppNotificationService::class);

    $first = $service->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:88:cancelled', 'Cancelled');
    $second = $service->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:88:cancelled', 'Cancelled again');

    expect($first[0]->id)->toBe($second[0]->id)
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

test('delivery checks number availability then marks the outbox sent with message id', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);
    $notification = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:90:cancelled', 'Cancelled')[0];
    Http::fake([
        '*/user/check*' => Http::response(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'GOWA-90']]),
    ]);

    app(SendWhatsAppNotification::class, ['notificationId' => $notification->id])->handle(app(Gowa::class));

    expect($notification->refresh()->status)->toBe('sent')
        ->and($notification->message_id)->toBe('GOWA-90')
        ->and($notification->attempts)->toBe(1);
});

test('number not on whatsapp is suppressed without attempting a send', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);
    $notification = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:91:cancelled', 'Cancelled')[0];
    Http::fake(['*/user/check*' => Http::response(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => false]])]);

    (new SendWhatsAppNotification($notification->id))->handle(app(Gowa::class));

    expect($notification->refresh()->status)->toBe('suppressed')
        ->and($notification->failure_reason)->toContain('not registered');
    Http::assertSentCount(1);
});

test('disconnected device keeps notification pending and makes no send calls', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company, ['last_device_state' => 'disconnected']);
    whatsappRecipient($company);
    $notification = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:92:cancelled', 'Cancelled')[0];
    Http::fake();

    (new SendWhatsAppNotification($notification->id))->handle(app(Gowa::class));

    expect($notification->refresh()->status)->toBe('pending')
        ->and($notification->failure_reason)->toContain('not connected');
    Http::assertNothingSent();
});

test('quiet hours defer delivery instead of discarding the notification', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company, ['quiet_hours_start' => now()->subMinute()->format('H:i'), 'quiet_hours_end' => now()->addMinute()->format('H:i')]);
    whatsappRecipient($company);
    $notification = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:93:cancelled', 'Cancelled')[0];
    Http::fake();
    $job = (new SendWhatsAppNotification($notification->id))->withFakeQueueInteractions();

    $job->handle(app(Gowa::class));

    expect($notification->refresh()->status)->toBe('pending')
        ->and($notification->available_at)->not->toBeNull();
    $job->assertReleased();
    Http::assertNothingSent();
});

test('per device queue serialization middleware and retry backoff are configured', function () {
    $company = whatsappCompany();
    whatsappSetting($company);
    $recipient = whatsappRecipient($company);
    $notification = WhatsAppNotification::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'recipient_id' => $recipient->id, 'device_id' => 'device-company-a',
        'phone' => $recipient->phone, 'notification_type' => 'test', 'category' => 'system', 'message' => 'Test',
        'status' => 'queued', 'idempotency_key' => 'middleware-test',
    ]);
    $job = new SendWhatsAppNotification($notification->id);

    expect($job->backoff())->toBe([10, 60, 300])
        ->and($job->tries)->toBe(3)
        ->and($job->middleware())->toHaveCount(1)
        ->and($job->middleware()[0])->toBeInstanceOf(WithoutOverlapping::class);
});

test('daily summary hides financial details without permission and reveals them with permission', function () {
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $cashier = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'active']);
    $cashier->assignRole('Cashier');
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    $restricted = whatsappRecipient($company, ['phone' => '255764123457', 'user_id' => $cashier->id, 'branch_id' => $branch->id, 'scope' => 'branch']);
    $authorized = whatsappRecipient($company, ['phone' => '255764123458', 'user_id' => $admin->id]);
    $factory = app(WhatsAppMessageFactory::class);

    expect($factory->dailySummary($company, $restricted, today()))->not->toContain('Gross Profit')
        ->and($factory->dailySummary($company, $authorized, today()))->toContain('Gross Profit')->toContain('COGS');
});

test('branch recipients are excluded from another branch event', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->take(2)->get();
    if ($branches->count() < 2) {
        $branches->push(Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active']));
    }
    whatsappRecipient($company, ['branch_id' => $branches[0]->id, 'scope' => 'branch']);

    $rows = app(WhatsAppNotificationService::class)->queueForRecipients($company, 'security', 'sale_cancelled', 'sale:100:cancelled', 'Cancelled', $branches[1]->id);

    expect($rows)->toBeEmpty();
});

test('device health command stores state and resumes eligible pending notifications', function () {
    Queue::fake();
    // The queue fake cannot expose backend ready/delayed/reserved payloads.
    $this->mock(WhatsAppQueueInspector::class)->shouldReceive('pendingNotificationIds')->andReturn([]);
    $company = whatsappCompany();
    $setting = whatsappSetting($company, ['last_device_state' => 'disconnected']);
    $recipient = whatsappRecipient($company);
    $pending = WhatsAppNotification::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'recipient_id' => $recipient->id, 'device_id' => $setting->device_id,
        'phone' => $recipient->phone, 'notification_type' => 'test', 'category' => 'system', 'message' => 'Pending',
        'status' => 'pending', 'available_at' => now()->subMinute(), 'idempotency_key' => 'health-test',
    ]);
    Http::fake(['*/devices/*/status' => Http::response(['code' => 'SUCCESS', 'results' => ['is_connected' => true, 'is_logged_in' => true]])]);

    $this->artisan('whatsapp:check-devices', ['--company' => $company->id])->assertSuccessful();

    expect($setting->refresh()->last_device_state)->toBe('logged_in')
        ->and($pending->refresh()->status)->toBe('queued');
    Queue::assertPushed(SendWhatsAppNotification::class, fn ($job) => $job->notificationId === $pending->id);
});

test('whatsapp settings and retry log are permission protected', function () {
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $cashier = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'active']);
    $cashier->assignRole('Cashier');
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();

    $this->actingAs($cashier)->get(route('settings.whatsapp'))->assertForbidden();
    $this->actingAs($admin)->get(route('settings.whatsapp'))->assertOk()->assertSee('WhatsApp Notifications');
    $this->actingAs($admin)->get(route('settings.whatsapp.logs'))->assertOk()->assertSee('Notification Log');
});

test('business notification observers are explicitly after commit', function () {
    expect(app(SaleWhatsAppObserver::class))->toBeInstanceOf(ShouldHandleEventsAfterCommit::class)
        ->and(app(CustomerPaymentWhatsAppObserver::class))->toBeInstanceOf(ShouldHandleEventsAfterCommit::class)
        ->and(app(ProductionOrderWhatsAppObserver::class))->toBeInstanceOf(ShouldHandleEventsAfterCommit::class);
});

test('sale cancellation observer records an idempotent branch alert', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company);
    whatsappRecipient($company, ['branch_id' => $branch->id, 'scope' => 'branch']);
    $sale = Sale::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'sale_number' => 'WA-CANCEL-1',
        'sale_date' => today(), 'subtotal' => 50000, 'discount_amount' => 0, 'tax_amount' => 0,
        'total_amount' => 50000, 'paid_amount' => 50000, 'balance_amount' => 0, 'change_amount' => 0,
        'payment_status' => 'paid', 'status' => 'completed', 'created_by' => $admin->id,
    ]);
    $sale->update(['status' => 'cancelled', 'cancelled_by' => $admin->id, 'cancelled_at' => now()]);

    app(SaleWhatsAppObserver::class)->updated($sale);
    app(SaleWhatsAppObserver::class)->updated($sale);

    $alert = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'sale_cancelled')->firstOrFail();
    expect($alert->branch_id)->toBe($branch->id)
        ->and($alert->message)->toContain('WA-CANCEL-1')
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'sale_cancelled')->count())->toBe(1);
});

test('daily summary command queues one summary per recipient without duplicates', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);

    $this->artisan('whatsapp:daily-summary', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $this->artisan('whatsapp:daily-summary', ['--company' => $company->id, '--force' => true])->assertSuccessful();

    $summaries = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'daily_management_summary')->get();
    expect($summaries)->toHaveCount(1)
        ->and($summaries->first()->message)->toContain('HARDEX DAILY SUMMARY')->toContain('Transactions:');
});

test('low stock command aggregates products into a controlled recipient message', function () {
    Queue::fake();
    $company = whatsappCompany();
    whatsappSetting($company);
    whatsappRecipient($company);

    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();

    $alerts = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'low_stock_aggregate')->get();
    expect($alerts->count())->toBeLessThanOrEqual(1);
    if ($alerts->isNotEmpty()) {
        expect($alerts->first()->message)->toContain('HARDEX STOCK ALERT')->toContain('stock items require attention');
    }
});

test('45 stock rows queue one concise aggregate with a complete scoped pdf', function () {
    Queue::fake();
    Storage::fake('local');
    $context = whatsappStockAlertContext(45);
    $company = $context['company'];
    $recipient = whatsappRecipient($company);
    whatsappSetting($company, ['attach_stock_alert_pdf' => true]);

    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();
    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();

    $alerts = WhatsAppNotification::withoutGlobalScopes()->where('company_id', $company->id)
        ->where('notification_type', 'low_stock_aggregate')->get();
    expect($alerts)->toHaveCount(1);
    $alert = $alerts->first();
    expect($alert->message)
        ->toContain('45 stock items require attention.')
        ->toContain('Out of Stock: 40')
        ->toContain('Low Stock: 5')
        ->not->toContain('Scoped Stock Product 01')
        ->and($alert->attachment_type)->toBe('file')
        ->and($alert->metadata['total_count'])->toBe(45);
    Storage::disk('local')->assertExists($alert->attachment_path);

    $rows = app(WhatsAppStockAlertService::class)->rows($company, $recipient);
    $html = view('pdf.whatsapp-stock-alert', [
        'company' => $company, 'recipient' => $recipient->load('branch'),
        'generatedAt' => now(), 'rows' => $rows,
        'scopeLabel' => app(WhatsAppStockAlertService::class)->scopeLabel($company, $recipient),
    ])->render();
    expect($rows)->toHaveCount(45)
        ->and(substr_count($html, 'Scoped Stock Product'))->toBe(45)
        ->and($html)->toContain('OUT OF STOCK')->toContain('LOW STOCK')
        ->not->toContain('Buying Price')->not->toContain('Profit')->not->toContain('COGS');
});

test('stock alert attachment setting supports text only and existing gowa file delivery', function () {
    Queue::fake();
    Storage::fake('local');
    $context = whatsappStockAlertContext();
    $company = $context['company'];
    whatsappRecipient($company);
    whatsappSetting($company, ['attach_stock_alert_pdf' => false, 'minimum_send_interval_seconds' => 1]);

    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();
    $textOnly = WhatsAppNotification::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    expect($textOnly->attachment_type)->toBeNull()->and($textOnly->attachment_path)->toBeNull();

    WhatsAppNotification::withoutGlobalScopes()->whereKey($textOnly->id)->delete();
    whatsappSetting($company, ['attach_stock_alert_pdf' => true, 'minimum_send_interval_seconds' => 1]);
    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();
    $withPdf = WhatsAppNotification::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    Http::fake([
        '*/user/check*' => Http::response(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => true]]),
        '*/send/file' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'STOCK-PDF-1']]),
    ]);
    (new SendWhatsAppNotification($withPdf->id))->handle(app(Gowa::class));
    expect($withPdf->refresh()->status)->toBe('sent');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/send/file'));
});

test('stock alert rows enforce branch assigned location and company scope before rendering', function () {
    $context = whatsappStockAlertContext();
    $company = $context['company'];
    $branch = $context['branch'];
    $user = $context['user'];
    $service = app(WhatsAppStockAlertService::class);

    $otherBranch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Secret Other Branch',
        'code' => 'OTHER-'.str()->random(8), 'status' => 'active',
    ]);
    $otherLocation = StockLocation::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        'name' => 'Other Location', 'code' => 'OTHER-LOC', 'type' => 'store',
        'status' => 'active', 'is_active' => true, 'can_receive_stock' => true,
        'can_issue_stock' => true, 'can_sell' => true,
    ]);
    $product = $context['createdProducts']->first();
    StockMovement::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        'product_id' => $product->id, 'stock_location_id' => $otherLocation->id,
        'movement_type' => 'adjustment_in', 'quantity' => 0, 'quantity_in' => 0, 'quantity_out' => 0,
        'created_by' => $user->id, 'movement_date' => today(),
    ]);

    $branchRecipient = whatsappRecipient($company, ['phone' => '255764123457', 'scope' => 'branch', 'branch_id' => $branch->id]);
    expect($service->rows($company, $branchRecipient)->pluck('location')->all())->toBe(['Alert Main Store']);

    $user->assignRole('Cashier');
    UserStockLocation::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id,
        'stock_location_id' => $context['location']->id, 'can_view' => true,
    ]);
    $assignedRecipient = whatsappRecipient($company, ['phone' => '255764123458', 'user_id' => $user->id]);
    expect($service->rows($company, $assignedRecipient)->pluck('location')->all())->toBe(['Alert Main Store']);

    $otherContext = whatsappStockAlertContext();
    $otherContext['createdProducts']->first()->update(['name' => 'Other Company Secret Product']);
    expect($service->rows($company, $assignedRecipient)->pluck('name')->all())->not->toContain('Other Company Secret Product');
});

test('stock quantity display removes trailing zeros and preserves meaningful fractions', function () {
    $service = app(WhatsAppStockAlertService::class);
    expect($service->quantity('0.0000'))->toBe('0')
        ->and($service->quantity('2.0000'))->toBe('2')
        ->and($service->quantity('5.5000'))->toBe('5.5')
        ->and($service->quantity('12.2500'))->toBe('12.25');
});

test('stock pdf failure queues the summary without changing inventory', function () {
    Queue::fake();
    $context = whatsappStockAlertContext();
    $company = $context['company'];
    whatsappRecipient($company);
    whatsappSetting($company, ['attach_stock_alert_pdf' => true]);
    $before = StockMovement::withoutGlobalScopes()->where('company_id', $company->id)->get(['quantity_in', 'quantity_out'])->toArray();
    $this->mock(WhatsAppStockAlertPdfService::class)
        ->shouldReceive('generate')->once()->andThrow(new RuntimeException('PDF unavailable'));

    $this->artisan('whatsapp:stock-alerts', ['--company' => $company->id])->assertSuccessful();

    $notification = WhatsAppNotification::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    expect($notification->status)->toBe('queued')
        ->and($notification->attachment_path)->toBeNull()
        ->and($notification->message)->toContain('could not be attached')
        ->and($notification->metadata['pdf_generation_failure'])->not->toBeNull()
        ->and(StockMovement::withoutGlobalScopes()->where('company_id', $company->id)->get(['quantity_in', 'quantity_out'])->toArray())->toBe($before);
});

test('customer payment observer records an idempotent alert after payment creation', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    $customer = Customer::query()->firstOrFail();
    whatsappSetting($company);
    whatsappRecipient($company, ['branch_id' => $branch->id, 'scope' => 'branch']);
    $payment = CustomerPayment::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'receipt_number' => 'WA-PAY-1', 'amount' => 25000, 'payment_method' => 'cash',
        'payment_date' => today(), 'received_by' => $admin->id,
    ]);

    app(CustomerPaymentWhatsAppObserver::class)->created($payment);
    app(CustomerPaymentWhatsAppObserver::class)->created($payment);

    $alert = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'customer_payment_received')->firstOrFail();
    expect($alert->message)->toContain('WA-PAY-1')->toContain('25,000')
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'customer_payment_received')->count())->toBe(1);
});

test('terminal queue failure is recorded for manual retry', function () {
    $company = whatsappCompany();
    whatsappSetting($company);
    $recipient = whatsappRecipient($company);
    $notification = WhatsAppNotification::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'recipient_id' => $recipient->id, 'device_id' => 'device-company-a',
        'phone' => $recipient->phone, 'notification_type' => 'test', 'category' => 'system', 'message' => 'Failure',
        'status' => 'sending', 'attempts' => 3, 'idempotency_key' => 'failed-test',
    ]);

    (new SendWhatsAppNotification($notification->id))->failed(new RuntimeException('Temporary upstream failure'));

    expect($notification->refresh()->status)->toBe('failed')
        ->and($notification->failed_at)->not->toBeNull()
        ->and($notification->failure_reason)->toContain('Temporary upstream failure');
});

test('production completion observer records accepted and rejected output', function () {
    Queue::fake();
    $company = whatsappCompany();
    $company->update(['manufacturing_enabled' => true]);
    $branch = Branch::query()->firstOrFail();
    $product = Product::query()->firstOrFail();
    whatsappSetting($company);
    whatsappRecipient($company, ['branch_id' => $branch->id, 'scope' => 'branch']);
    $order = new ProductionOrder;
    $order->setRawAttributes([
        'id' => 99001, 'company_id' => $company->id, 'branch_id' => $branch->id,
        'product_id' => $product->id, 'order_number' => 'WA-PROD-1',
        'status' => ProductionOrder::STATUS_AWAITING_COMPLETION,
        'accepted_quantity' => '80.0000', 'rejected_quantity' => '5.0000',
    ], true);
    $order->exists = true;
    $order->status = ProductionOrder::STATUS_COMPLETED;
    $order->syncChanges();
    $order->setRelation('company', $company)->setRelation('branch', $branch)->setRelation('product', $product);

    app(ProductionOrderWhatsAppObserver::class)->updated($order);

    $alert = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'production_completed')->firstOrFail();
    expect($alert->message)->toContain('WA-PROD-1')->toContain('Accepted: 80.0000')->toContain('Rejected: 5.0000');
});

test('daily summary dataset never loads financial fields for cashier or phone only recipients', function () {
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $cashier = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'active']);
    $cashier->assignRole('Cashier');
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    $restricted = whatsappRecipient($company, ['phone' => '255764123470', 'user_id' => $cashier->id, 'branch_id' => $branch->id, 'scope' => 'branch']);
    $phoneOnly = whatsappRecipient($company, ['phone' => '255764123471']);
    $authorized = whatsappRecipient($company, ['phone' => '255764123472', 'user_id' => $admin->id]);
    $summaries = app(WhatsAppDailySummaryService::class);

    expect($summaries->build($company, $restricted, today()))->not->toHaveKeys(['financial', 'stock_valuation'])
        ->and($summaries->build($company, $phoneOnly, today()))->not->toHaveKeys(['financial', 'stock_valuation', 'receivables', 'purchases', 'stock'])
        ->and($summaries->build($company, $authorized, today()))->toHaveKeys(['financial', 'stock_valuation']);
});

test('daily summary respects own and branch sales scopes', function () {
    $company = whatsappCompany();
    $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->take(2)->get();
    if ($branches->count() < 2) {
        $branches->push(Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Second', 'code' => 'SECOND', 'status' => 'active']));
    }
    $cashier = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branches[0]->id, 'status' => 'active']);
    $cashier->assignRole('Cashier');
    $other = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branches[0]->id, 'status' => 'active']);
    $other->assignRole('Cashier');
    $manager = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branches[0]->id, 'status' => 'active']);
    $manager->assignRole('Manager');
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branches[0]->id, 'name' => 'Scoped Customer', 'phone' => '255764123473', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 0, 'status' => 'active']);
    whatsappCreditSale($company, $branches[0], $cashier, $customer, ['total_amount' => 100, 'balance_amount' => 0]);
    whatsappCreditSale($company, $branches[0], $other, $customer, ['total_amount' => 200, 'balance_amount' => 0]);
    whatsappCreditSale($company, $branches[1], $other, $customer, ['total_amount' => 400, 'balance_amount' => 0]);
    $ownRecipient = whatsappRecipient($company, ['phone' => '255764123474', 'user_id' => $cashier->id, 'branch_id' => $branches[0]->id, 'scope' => 'branch']);
    $branchRecipient = whatsappRecipient($company, ['phone' => '255764123475', 'user_id' => $manager->id, 'branch_id' => $branches[0]->id, 'scope' => 'branch']);
    $summaries = app(WhatsAppDailySummaryService::class);

    expect($summaries->build($company, $ownRecipient, today())['sales']['total'])->toBe(100.0)
        ->and($summaries->build($company, $branchRecipient, today())['sales']['total'])->toBe(300.0);
});

test('daily summary company isolation excludes another company before aggregation', function () {
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles')->firstOrFail();
    $recipient = whatsappRecipient($company, ['user_id' => $admin->id]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Company A', 'phone' => '255764123476', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 0, 'status' => 'active']);
    whatsappCreditSale($company, $branch, $admin, $customer, ['total_amount' => 125, 'balance_amount' => 0]);

    $otherCompany = Company::query()->create(['company_name' => 'Other Company Secret', 'business_type' => 'hardware', 'phone' => '255700000001', 'whatsapp_number' => '255700000001']);
    $otherBranch = Branch::withoutGlobalScopes()->create(['company_id' => $otherCompany->id, 'name' => 'Other Branch', 'code' => 'OTHER-SECRET', 'status' => 'active']);
    $otherUser = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'status' => 'active']);
    $otherCustomer = Customer::withoutGlobalScopes()->create(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'name' => 'Other Debtor Secret', 'phone' => '255764123477', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 999999, 'status' => 'active']);
    whatsappCreditSale($otherCompany, $otherBranch, $otherUser, $otherCustomer, ['total_amount' => 999999, 'balance_amount' => 0]);

    $data = app(WhatsAppDailySummaryService::class)->build($company, $recipient, today());
    expect($data['sales']['total'])->toBe(125.0)
        ->and(json_encode($data))->not->toContain('Other Company Secret')->not->toContain('Other Debtor Secret');
});

test('daily pdf is queued once and delivered through the existing gowa file endpoint', function () {
    Queue::fake();
    Storage::fake('local');
    $company = whatsappCompany();
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    whatsappSetting($company, ['attach_daily_summary_pdf' => true, 'minimum_send_interval_seconds' => 1]);
    whatsappRecipient($company, ['user_id' => $admin->id]);

    $this->artisan('whatsapp:daily-summary', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $this->artisan('whatsapp:daily-summary', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $notification = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'daily_management_summary')->firstOrFail();
    expect($notification->attachment_type)->toBe('file');
    Storage::disk('local')->assertExists($notification->attachment_path);

    Http::fake([
        '*/user/check*' => Http::response(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => true]]),
        '*/send/file' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'PDF-1']]),
    ]);
    (new SendWhatsAppNotification($notification->id))->handle(app(Gowa::class));
    expect($notification->refresh()->status)->toBe('sent');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/send/file'));
});

test('debt command creates one aggregate and customer specific due tomorrow today and overdue reminders', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true]);
    whatsappRecipient($company, ['user_id' => $admin->id]);
    foreach ([today()->addDay(), today(), today()->subDays(2)] as $index => $due) {
        $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Debt Customer '.$index, 'phone' => '25576412348'.$index, 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
        whatsappCreditSale($company, $branch, $admin, $customer, ['expected_payment_date' => $due]);
    }

    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();

    expect(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'management_debt_summary')->count())->toBe(1)
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_tomorrow')->count())->toBe(1)
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_today')->count())->toBe(1)
        ->and(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_overdue')->count())->toBe(1);
    $management = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'management_debt_summary')->firstOrFail();
    expect($management->message)->toContain('DUE TOMORROW')->toContain('DUE TODAY')->toContain('OVERDUE');
    WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'like', 'debt_%')->get()->each(function ($notification): void {
        expect($notification->message)->not->toContain('Highest Outstanding')->not->toContain('HARDEX CREDIT ALERT');
    });
});

test('phone only management recipient receives no debtor summary', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true]);
    whatsappRecipient($company);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Private Debtor', 'phone' => '255764123490', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
    whatsappCreditSale($company, $branch, $admin, $customer);

    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    expect(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'management_debt_summary')->count())->toBe(0);
});

test('branch management debt summary excludes another branch debtors', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->take(2)->get();
    if ($branches->count() < 2) {
        $branches->push(Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Debt Other', 'code' => 'DEBT-OTHER', 'status' => 'active']));
    }
    $manager = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branches[0]->id, 'status' => 'active']);
    $manager->assignRole('Manager');
    whatsappSetting($company, ['debt_reminders_enabled' => true]);
    whatsappRecipient($company, ['user_id' => $manager->id, 'branch_id' => $branches[0]->id, 'scope' => 'branch']);
    foreach ([[$branches[0], 'Allowed Debtor', '255764123491'], [$branches[1], 'Secret Debtor', '255764123492']] as [$branch, $name, $phone]) {
        $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => $name, 'phone' => $phone, 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
        whatsappCreditSale($company, $branch, $manager, $customer);
    }

    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $message = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'management_debt_summary')->firstOrFail()->message;
    expect($message)->toContain('Allowed Debtor')->not->toContain('Secret Debtor');
});

test('settled queued customer debt is suppressed before any gowa request', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true, 'minimum_send_interval_seconds' => 1]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Settled Customer', 'phone' => '255764123493', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
    $sale = whatsappCreditSale($company, $branch, $admin, $customer);
    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $notification = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_today')->firstOrFail();
    $sale->update(['balance_amount' => 0, 'paid_amount' => 500000, 'payment_status' => 'paid']);
    Http::fake();

    (new SendWhatsAppNotification($notification->id))->handle(app(Gowa::class));
    expect($notification->refresh()->status)->toBe('suppressed')->and($notification->failure_reason)->toContain('settled');
    Http::assertNothingSent();
});

test('partial payment refreshes the customer only message before delivery', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true, 'minimum_send_interval_seconds' => 1]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Partial Customer', 'phone' => '255764123494', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
    $sale = whatsappCreditSale($company, $branch, $admin, $customer);
    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $notification = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_today')->firstOrFail();
    $sale->update(['balance_amount' => 200000, 'paid_amount' => 300000, 'payment_status' => 'partial']);
    Http::fake([
        '*/user/check*' => Http::response(['code' => 'SUCCESS', 'results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'DEBT-PARTIAL']]),
    ]);

    (new SendWhatsAppNotification($notification->id))->handle(app(Gowa::class));
    expect($notification->refresh()->status)->toBe('sent')->and($notification->message)->toContain('200,000')->not->toContain('500,000');
});

test('customer debt opt out and invalid phones prevent unsafe delivery', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true]);
    $optedOut = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Opted Out', 'phone' => '255764123495', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active', 'whatsapp_debt_reminders_enabled' => false]);
    $invalid = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Invalid Phone', 'phone' => '1234', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
    whatsappCreditSale($company, $branch, $admin, $optedOut);
    whatsappCreditSale($company, $branch, $admin, $invalid);

    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    expect(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_today')->count())->toBe(1);
    $notification = WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_due_today')->firstOrFail();
    expect($notification->status)->toBe('suppressed')->and($notification->failure_reason)->not->toBeNull();
});

test('overdue reminder interval reuses one outbox entry throughout each cooldown cycle', function () {
    Queue::fake();
    $company = whatsappCompany();
    $branch = Branch::query()->firstOrFail();
    $admin = User::query()->where('company_id', $company->id)->firstOrFail();
    whatsappSetting($company, ['debt_reminders_enabled' => true, 'debt_overdue_interval_days' => 3]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Cooldown Customer', 'phone' => '255764123496', 'customer_type' => 'credit', 'opening_balance' => 0, 'balance_amount' => 500000, 'status' => 'active']);
    whatsappCreditSale($company, $branch, $admin, $customer, ['expected_payment_date' => today()->subDay()]);

    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    $this->travel(2)->days();
    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    expect(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_overdue')->count())->toBe(1);

    $this->travel(1)->day();
    $this->artisan('whatsapp:debt-reminders', ['--company' => $company->id, '--force' => true])->assertSuccessful();
    expect(WhatsAppNotification::withoutGlobalScopes()->where('notification_type', 'debt_overdue')->count())->toBe(2);
});

test('manufacturing categories follow the company flag in settings and log filters', function () {
    $company = whatsappCompany();
    $company->update(['manufacturing_enabled' => true]);
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    $this->actingAs($admin);
    $screen = Volt::test('settings.whatsapp')->assertSee('Production / Curing');
    $this->get(route('settings.whatsapp.logs'))->assertSee('Production / Curing');
    $recipient = whatsappRecipient($company, ['categories' => ['production', 'sales']]);
    expect($recipient->categories)->toContain('production');

    $company->update(['manufacturing_enabled' => false]);
    $screen->call('$refresh')->assertDontSee('Production / Curing')->assertDontSee('Production Completed');
    $this->get(route('settings.whatsapp.logs'))->assertDontSee('Production / Curing');
    foreach (WhatsAppCategories::LABELS as $category => $label) {
        if (! in_array($category, WhatsAppCategories::MANUFACTURING, true)) {
            $screen->assertSee($label);
        }
    }
    expect($recipient->categories)->toBe(['sales']);
    $recipient->save();
    expect(json_decode($recipient->getRawOriginal('categories'), true))->toBe(['sales']);
});

test('disabled manufacturing categories cannot be persisted or selected', function () {
    $company = whatsappCompany();
    $company->update(['manufacturing_enabled' => false]);
    $setting = whatsappSetting($company, ['enabled_categories' => ['production', 'sales']]);
    $recipient = whatsappRecipient($company, ['categories' => ['production', 'sales']]);
    expect(json_decode($setting->getRawOriginal('enabled_categories'), true))->toBe(['sales'])
        ->and(json_decode($recipient->getRawOriginal('categories'), true))->toBe(['sales'])
        ->and($setting->categoryEnabled('production'))->toBeFalse();
    $admin = User::query()->where('company_id', $company->id)->whereHas('roles', fn ($query) => $query->whereIn('name', ['Admin', 'Super Admin']))->firstOrFail();
    $this->actingAs($admin);
    Volt::test('settings.whatsapp')
        ->set('recipient_name', 'Injected subscription')->set('recipient_phone', '255764123499')
        ->set('recipient_categories', ['production'])->call('addRecipient')
        ->assertHasErrors(['recipient_categories.0']);
});

test('old manufacturing subscriptions and queued jobs cannot bypass a disabled module', function () {
    Queue::fake();
    Http::fake();
    $company = whatsappCompany();
    $company->update(['manufacturing_enabled' => true]);
    $setting = whatsappSetting($company);
    $recipient = whatsappRecipient($company);
    $service = app(WhatsAppNotificationService::class);
    $queued = $service->queueForRecipients($company, 'production', 'production_completed', 'manufacturing-before-toggle', 'Production completed')[0];
    $company->update(['manufacturing_enabled' => false]);
    // Raw legacy values remain in the database; runtime filtering must still protect delivery.
    expect(json_decode($recipient->getRawOriginal('categories'), true))->toContain('production')
        ->and($recipient->accepts('production', null))->toBeFalse()
        ->and($service->queueForRecipients($company, 'production', 'curing_damage', 'legacy-production', 'Damage'))->toBe([]);
    (new SendWhatsAppNotification($queued->id))->handle(app(Gowa::class));
    expect($queued->refresh()->status)->toBe('suppressed');
    Queue::fake();
    $service->retry($queued);
    expect($service->queueRecipient($company, $setting, $recipient, 'production', 'curing_release', 'direct-recipient', 'Release')->status)->toBe('suppressed')
        ->and($service->queuePhone($company, $setting, $recipient->phone, 'production', 'curing_damage', 'direct-phone', 'Damage')->status)->toBe('suppressed');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('manufacturing category policy uses the target company even with a different authenticated tenant', function () {
    Queue::fake();
    $hardware = whatsappCompany();
    $hardware->update(['manufacturing_enabled' => false]);
    whatsappSetting($hardware);
    whatsappRecipient($hardware);
    $manufacturer = Company::query()->create(['company_name' => 'Manufacturing tenant', 'business_type' => 'hardware', 'phone' => '255700000002', 'whatsapp_number' => '255700000002', 'manufacturing_enabled' => true]);
    whatsappSetting($manufacturer);
    $recipient = whatsappRecipient($manufacturer);
    $admin = User::query()->where('company_id', $hardware->id)->firstOrFail();
    $this->actingAs($admin);
    expect(WhatsAppCategories::available($hardware->id))->not->toHaveKey('production')
        ->and(WhatsAppCategories::available($manufacturer->id))->toHaveKey('production')
        ->and($recipient->accepts('production', null))->toBeTrue();
    auth()->logout(); // Dispatch as the background worker, without a web tenant.
    $service = app(WhatsAppNotificationService::class);
    $notifications = $service->queueForRecipients($manufacturer, 'production', 'production_completed', 'tenant-production', 'Completed');
    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->company_id)->toBe($manufacturer->id)
        ->and($notifications[0]->recipient_id)->toBe($recipient->id)
        ->and($service->queueForRecipients($hardware, 'production', 'production_completed', 'tenant-production', 'Completed'))->toBe([])
        ->and(WhatsAppCategories::available($hardware->id))->not->toHaveKey('production')
        ->and(WhatsAppCategories::available($manufacturer->id))->toHaveKey('production');
});
