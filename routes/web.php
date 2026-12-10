<?php

use App\Http\Controllers\B2bDocumentController;
use App\Http\Controllers\CompletePosReceiptController;
use App\Http\Controllers\CustomerPortal\CustomerFileDownloadController;
use App\Http\Controllers\GenericExportController;
use App\Http\Controllers\InternalSaleDocumentController;
use App\Http\Controllers\ProductionReportExportController;
use App\Http\Controllers\PurchaseOrderPdfController;
use App\Http\Controllers\PwaBrandingController;
use App\Http\Controllers\QuotationTemplatePreviewController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\StockLedgerPdfController;
use App\Http\Controllers\StockTransferNoteController;
use App\Http\Middleware\EnsureExpenseAccess;
use App\Models\UserOnboardingProgress;
use App\Models\UserPreference;
use App\Services\ProductionReportService;
use App\Support\ThemePreference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Volt\Volt;

Route::get('manifest.webmanifest', [PwaBrandingController::class, 'manifest'])->name('pwa.manifest');
Route::get('pwa/manifest.json', [PwaBrandingController::class, 'manifest'])->name('pwa.legacy-manifest');
Route::get('manifest.json', [PwaBrandingController::class, 'manifest'])->name('pwa.static-legacy-manifest');
Route::get('pwa/brand-icon/{size}.png', [PwaBrandingController::class, 'icon'])
    ->whereNumber('size')->name('pwa.brand-icon');

Route::get('pwa/icons/{filename}', function (string $filename) {
    abort_unless(preg_match('/^icon-(72|96|128|144|152|192|384|512)x\1\.png$/', $filename), 404);
    $path = public_path("icons/{$filename}");
    abort_unless(is_file($path), 404);

    return response()->file($path, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->name('pwa.icon');

Route::post('theme-preference', function (Request $request) {
    $data = $request->validate([
        'theme' => ['required', 'in:dark,light'],
    ]);

    $theme = ThemePreference::store($data['theme']);

    return response()->json([
        'theme' => $theme,
    ])->cookie('hardex_theme', $theme, 60 * 24 * 365, '/', null, $request->isSecure(), false, false, 'lax');
})->name('theme.preference');

Route::post('onboarding/progress', function (Request $request) {
    $data = $request->validate([
        'tour_name' => ['required', 'string', 'max:100'],
        'completed' => ['nullable', 'boolean'],
        'skipped' => ['nullable', 'boolean'],
        'last_step' => ['nullable', 'integer', 'min:0'],
        'checklist' => ['nullable', 'array'],
    ]);

    $customerAccount = Auth::guard('customer')->user();
    $staffUser = Auth::user();

    abort_unless($customerAccount || $staffUser, 403);

    $guard = $customerAccount ? 'customer' : 'web';

    UserOnboardingProgress::query()->updateOrCreate(
        [
            'guard' => $guard,
            'user_id' => $staffUser?->id,
            'customer_account_id' => $customerAccount?->id,
            'tour_name' => $data['tour_name'],
        ],
        [
            'completed' => (bool) ($data['completed'] ?? false),
            'completed_at' => ! empty($data['completed']) ? now() : null,
            'skipped' => (bool) ($data['skipped'] ?? false),
            'last_step' => (int) ($data['last_step'] ?? 0),
            'checklist' => $data['checklist'] ?? null,
        ]
    );

    return response()->json(['ok' => true]);
})->name('onboarding.progress');

Route::post('staff/language/{locale}', function (Request $request, string $locale) {
    abort_unless(in_array($locale, ['en', 'sw'], true), 404);

    $request->session()->put('staff_locale', $locale);

    if (auth()->check()) {
        try {
            if (Schema::hasTable('user_preferences')) {
                UserPreference::query()->updateOrCreate(
                    [
                        'guard' => 'web',
                        'user_id' => auth()->id(),
                        'key' => 'locale',
                    ],
                    ['value' => $locale]
                );
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    app()->setLocale($locale);

    return back()->withCookie(cookie('hardex_staff_locale', $locale, 60 * 24 * 365, '/', null, $request->isSecure(), false, false, 'lax'));
})->name('staff.language');

Route::get('/', function () {
    if (request()->getHost() === parse_url(config('app.customer_portal_url', env('CUSTOMER_PORTAL_URL', '')), PHP_URL_HOST)) {
        return auth('customer')->check()
            ? redirect()->route('customer.dashboard')
            : redirect()->route('customer.login');
    }

    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

Route::get('offline', function (Request $request) {
    $locale = $request->query('locale');
    if (in_array($locale, ['en', 'sw'], true)) {
        app()->setLocale($locale);
    }

    return response()->view('offline')->header('Cache-Control', 'public, max-age=0');
})->name('offline');
Volt::route('setup', 'setup.index')->name('setup');

Route::post('customer/language/{locale}', function (Request $request, string $locale) {
    abort_unless(in_array($locale, ['sw', 'en'], true), 404);

    $request->session()->put('customer_locale', $locale);

    if ($account = Auth::guard('customer')->user()) {
        $account->forceFill(['preferred_locale' => $locale])->save();
    }

    app()->setLocale($locale);

    return back()->withCookie(cookie('hardex_customer_locale', $locale, 60 * 24 * 365, '/', null, $request->isSecure(), false, false, 'lax'));
})->name('customer.language');

Route::middleware('customer.locale')->group(function () {
    Route::middleware('guest:customer')->group(function () {
        Volt::route('customer/login', 'customer.auth.login')->name('customer.login');
        Volt::route('customer/register', 'customer.auth.register')->name('customer.register');
        Volt::route('customer/forgot-password', 'customer.auth.forgot-password')->name('customer.forgot-password');
    });

    Route::middleware('auth:customer')->group(function () {
        Route::post('customer/logout', function () {
            Auth::guard('customer')->logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();

            return redirect()->route('customer.login');
        })->name('customer.logout');

        Volt::route('customer/pending', 'customer.pending')->name('customer.pending');
        Volt::route('customer/change-password', 'customer.auth.change-password')->name('customer.change-password');

        Route::middleware('customer.active')->group(function () {
            Volt::route('customer/products', 'customer.catalogue')->name('customer.products');
            Volt::route('customer/dashboard', 'customer.dashboard')->name('customer.dashboard');
            Volt::route('customer/debts', 'customer.debts.index')->name('customer.debts.index');
            Volt::route('customer/debts/{sale}', 'customer.debts.show')->name('customer.debts.show');
            Volt::route('customer/receipts', 'customer.receipts.index')->name('customer.receipts.index');
            Volt::route('customer/receipts/create', 'customer.receipts.create')->name('customer.receipts.create');
            Route::get('customer/receipts/{receipt}/download', [CustomerFileDownloadController::class, 'receipt'])->name('customer.receipts.download');
            Volt::route('customer/deposits', 'customer.deposits.index')->name('customer.deposits.index');
            Volt::route('customer/deposits/create', 'customer.deposits.create')->name('customer.deposits.create');
            Route::get('customer/deposits/{deposit}/download', [CustomerFileDownloadController::class, 'deposit'])->name('customer.deposits.download');
            Volt::route('customer/statement', 'customer.statement')->name('customer.statement');
            Volt::route('customer/notifications', 'customer.notifications.index')->name('customer.notifications.index');
            Volt::route('customer/profile', 'customer.profile')->name('customer.profile');
            Volt::route('customer/help-center', 'customer.help-center')->name('customer.help-center');
            Volt::route('customer/purchase-requests', 'customer.purchase-requests.index')->name('customer.purchase-requests.index');
            Volt::route('customer/purchase-requests/create', 'customer.purchase-requests.create')->name('customer.purchase-requests.create');
            Volt::route('customer/purchase-requests/{customerPurchaseRequest}', 'customer.purchase-requests.show')->name('customer.purchase-requests.show');
            Volt::route('customer/quotations', 'customer.quotations.index')->name('customer.quotations.index');
            Volt::route('customer/quotations/{quotation}', 'customer.quotations.show')->name('customer.quotations.show');
            Route::get('customer/quotations/{quotation}/pdf', [B2bDocumentController::class, 'quotation'])->name('customer.quotations.pdf');
            Volt::route('customer/invoices', 'customer.invoices.index')->name('customer.invoices.index');
            Route::get('customer/invoices/{invoice}/pdf', [B2bDocumentController::class, 'invoice'])->name('customer.invoices.pdf');
        });
    });
});

Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('dashboard', 'dashboard')->middleware('can:dashboard.view')->name('dashboard');
    Volt::route('help-center', 'help-center.index')->name('help-center.index');

    Volt::route('users', 'users.index')->middleware('can:users.view')->name('users.index');
    Volt::route('users/create', 'users.create')->middleware('can:users.create')->name('users.create');
    Volt::route('users/{user}/edit', 'users.edit')->middleware('can:users.edit')->name('users.edit');
    Volt::route('roles', 'roles.index')->middleware('can:roles.manage')->name('roles.index');
    Volt::route('settings', 'settings.index')->middleware('can:settings.manage')->name('settings.index');
    Volt::route('settings/inventory', 'settings.inventory')->middleware('can:settings.manage')->name('settings.inventory');
    Volt::route('settings/whatsapp', 'settings.whatsapp')->middleware('can:whatsapp.view_settings')->name('settings.whatsapp');
    Volt::route('settings/whatsapp/logs', 'settings.whatsapp-logs')->middleware('can:whatsapp.view_logs')->name('settings.whatsapp.logs');
    Volt::route('settings/sms', 'settings.sms')->middleware('can:sms.settings.view')->name('settings.sms');
    Route::post('settings/sms', [\App\Http\Controllers\CompanySmsSettingsController::class, 'update'])
        ->middleware('can:sms.settings.manage')->name('settings.sms.update');
    Route::delete('settings/sms/token', [\App\Http\Controllers\CompanySmsSettingsController::class, 'destroy'])
        ->middleware('can:sms.settings.manage')->name('settings.sms.token.destroy');
    Volt::route('settings/sms/logs', 'settings.sms-logs')->middleware('can:sms.logs.view')->name('settings.sms.logs');
    Volt::route('products', 'products.index')->middleware('can:products.view')->name('products.index');
    Volt::route('products/create', 'products.create')->middleware('can:products.create')->name('products.create');
    Volt::route('products/{product}/edit', 'products.edit')->middleware('can:products.edit')->name('products.edit');
    Volt::route('direct-stock-in', 'direct-stock-in.index')->middleware('can:stock.direct_stock_in')->name('direct-stock-in.index');
    Volt::route('opening-stock', 'opening-stock.index')->middleware(['warehouse.enabled', 'can:opening_stock.view'])->name('opening-stock.index');
    Volt::route('opening-stock/create', 'opening-stock.create')->middleware(['warehouse.enabled', 'can:opening_stock.create'])->name('opening-stock.create');
    Volt::route('opening-stock/{openingStock}', 'opening-stock.show')->middleware(['warehouse.enabled', 'can:opening_stock.view'])->name('opening-stock.show');
    Volt::route('pos', 'pos.index')->middleware('can:sales.create')->name('pos.index');
    Route::get('sales-orders', [\App\Http\Controllers\SalesOrderController::class, 'index'])->name('sales-orders.index');
    Route::get('sales-orders/{order}', [\App\Http\Controllers\SalesOrderController::class, 'show'])->whereNumber('order')->name('sales-orders.show');
    Route::get('sales-orders/{order}/print', [\App\Http\Controllers\SalesOrderController::class, 'print'])->whereNumber('order')->name('sales-orders.print');
    Route::post('sales-orders/{order}/cancel', [\App\Http\Controllers\SalesOrderController::class, 'cancel'])->whereNumber('order')->name('sales-orders.cancel');
    Route::delete('sales-orders/{order}', [\App\Http\Controllers\SalesOrderController::class, 'destroy'])->whereNumber('order')->middleware('can:sales_orders.delete')->name('sales-orders.destroy');
    Volt::route('sales', 'sales.index')->middleware('can:sales.view')->name('sales.index');
    Volt::route('sales/{sale}', 'sales.show')->middleware('can:sales.view')->name('sales.show');
    Volt::route('sales/{sale}/receipt', 'sales.receipt')->middleware(['can:sales.view', 'can:print receipt'])->name('sales.receipt');
    Route::get('sales/{sale}/receipt/complete', CompletePosReceiptController::class)->middleware(['can:sales.view', 'can:print receipt'])->name('sales.receipt.complete');
    Volt::route('sales/{sale}/checkout-receipt', 'sales.receipt')->middleware('can:sales.create')->name('sales.receipt.checkout');
    Route::get('sales/{sale}/checkout-receipt/complete', CompletePosReceiptController::class)->middleware('can:sales.create')->name('sales.receipt.checkout.complete');
    Route::get('customer-payments/{payment}/receipt', \App\Http\Controllers\CustomerPaymentReceiptController::class)
        ->whereNumber('payment')->name('customer-payments.receipt');
    Volt::route('sales/{sale}/payments', 'sales.payments')->middleware('can:sales.view')->name('sales.payments');
    Volt::route('sales/{sale}/cancel', 'sales.cancel')->middleware('can:sales.cancel')->name('sales.cancel');
    Volt::route('customer-requests', 'customer-requests.index')->middleware('can:customer_requests.view')->name('customer-requests.index');
    Volt::route('customer-requests/{customerPurchaseRequest}', 'customer-requests.show')->middleware('can:customer_requests.view')->name('customer-requests.show');
    Volt::route('quotations', 'quotations.index')->middleware('can:quotations.view')->name('quotations.index');
    Volt::route('quotations/create', 'quotations.create')->middleware('can:quotations.create')->name('quotations.create');
    Volt::route('quotations/{quotation}', 'quotations.show')->middleware('can:quotations.view')->name('quotations.show');
    Route::get('quotations/{quotation}/preview', [B2bDocumentController::class, 'quotationPreview'])->middleware('can:quotations.view')->name('quotations.preview');
    Route::get('quotations/{quotation}/pdf', [B2bDocumentController::class, 'quotation'])->middleware('can:quotations.view')->name('quotations.pdf');
    Volt::route('direct-customer-sales/create', 'direct-sales.create')->middleware(['can:sales.create', 'can:invoices.send'])->name('direct-sales.create');
    Volt::route('invoices', 'invoices.index')->middleware('can:invoices.view')->name('invoices.index');
    Route::get('invoices/{invoice}/pdf', [B2bDocumentController::class, 'invoice'])->middleware('can:invoices.view')->name('invoices.pdf');
    Volt::route('store-stock', 'store-stock.index')->middleware(['warehouse.enabled', 'can:stock.view'])->name('store-stock.index');
    Route::get('store-stock/{product}/{location}/ledger/pdf', StockLedgerPdfController::class)->middleware(['warehouse.enabled', 'can:stock.view'])->name('store-stock.ledger.pdf');
    Volt::route('dispensing-stock', 'dispensing-stock.index')->middleware('can:stock.view')->name('dispensing-stock.index');
    Volt::route('inventory-summary', 'inventory-summary.index')->middleware('can:stock.view')->name('inventory-summary.index');
    Volt::route('stock-movements', 'stock-movements.index')->middleware('can:stock.view')->name('stock-movements.index');
    Volt::route('location-pricing', 'location-pricing.index')->middleware('can:location_prices.view')->name('location-pricing.index');
    Volt::route('internal-sales', 'internal-sales.index')->middleware('can:internal_sales.view')->name('internal-sales.index');
    Volt::route('internal-sales/create', 'internal-sales.create')->middleware('can:internal_sales.create')->name('internal-sales.create');
    Volt::route('internal-sales/{internalSale}/edit', 'internal-sales.create')->middleware('can:internal_sales.create')->name('internal-sales.edit');
    Route::get('internal-sales/{internalSale}/delivery-note', [InternalSaleDocumentController::class, 'printDelivery'])->name('internal-sales.delivery-note.print');
    Route::get('internal-sales/{internalSale}/delivery-note/pdf', [InternalSaleDocumentController::class, 'pdfDelivery'])->name('internal-sales.delivery-note.pdf');
    Route::get('internal-sales/{internalSale}/value-note', [InternalSaleDocumentController::class, 'printValue'])->name('internal-sales.value-note.print');
    Route::get('internal-sales/{internalSale}/value-note/pdf', [InternalSaleDocumentController::class, 'pdfValue'])->name('internal-sales.value-note.pdf');
    Volt::route('internal-sales/{internalSale}', 'internal-sales.show')->middleware('can:internal_sales.view')->name('internal-sales.show');

    Volt::route('reports/sales', 'reports.sales')->middleware('can:reports.sales')->name('reports.sales');
    Volt::route('reports/purchases', 'reports.purchases')->middleware(['can:reports.purchases'])->name('reports.purchases');
    Volt::route('reports/expenses', 'reports.expenses')->middleware('can:reports.expenses')->name('reports.expenses');
    Volt::route('reports/stock-valuation', 'reports.stock-valuation')->middleware(['can:reports.stock', 'can:stock.view_value'])->name('reports.stock-valuation');
    Volt::route('reports/profit-loss', 'reports.profit-loss')->middleware('can:reports.profit')->name('reports.profit-loss');
    Volt::route('reports/location-margins', 'reports.location-margins')->middleware(['can:reports.location_margins', 'can:stock.view_value', 'can:internal_sales.view_margin'])->name('reports.location-margins');
    Volt::route('reports/internal-sales', 'reports.internal-sales')->name('reports.internal-sales');
    Volt::route('reports/cashbook', 'reports.cashbook')->middleware('can:accounting.cashflow')->name('reports.cashbook');
    Route::get('reports/{report}/export/{format}', ReportExportController::class)->name('reports.export');
    Route::get('exports/{export}/{format}', GenericExportController::class)->where('export', '.*')->name('exports.download');

    Route::prefix('customer-material-accounts')->middleware('can:customer_material_accounts.view')->group(function () {
        Volt::route('/', 'customer-material-accounts.index')->name('customer-material-accounts.index');
        Volt::route('create', 'customer-material-accounts.create')->middleware('can:customer_material_accounts.create')->name('customer-material-accounts.create');
        Volt::route('reports', 'customer-material-accounts.reports')->middleware('can:customer_material_accounts.reports')->name('customer-material-accounts.reports');
        Route::get('{customerMaterialAccount}/statement', \App\Http\Controllers\CustomerMaterialStatementController::class)->name('customer-material-accounts.statement');
        Volt::route('{customerMaterialAccount}/edit-plan', 'customer-material-accounts.edit-plan')->middleware('can:customer_material_accounts.edit')->name('customer-material-accounts.edit-plan');
        Volt::route('{customerMaterialAccount}', 'customer-material-accounts.show')->name('customer-material-accounts.show');
    });
    Volt::route('customer-material-deposits/{cashTransaction}/receipt', 'customer-material-accounts.deposit-receipt')->middleware('can:customer_material_accounts.view')->name('customer-material-accounts.deposit-receipt');
    Volt::route('customer-material-issues/{materialIssue}/document', 'customer-material-accounts.issue-document')->middleware('can:customer_material_accounts.view')->name('customer-material-accounts.issue-document');

    Route::prefix('production')->middleware('production.access:production.view')->group(function () {
        Volt::route('/', 'production.overview')->name('production.index');
        Volt::route('setup-checklist', 'production.setup-checklist')->name('production.setup-checklist');
        Volt::route('product-families', 'production.product-families.index')
            ->middleware('production.access:production.view_product_families,production.manage_product_families')
            ->name('production.product-families.index');
        Volt::route('moulds', 'production.moulds.index')
            ->middleware('production.access:production.view_moulds,production.manage_moulds')
            ->name('production.moulds.index');
        Volt::route('machines', 'production.machines.index')->name('production.machines.index');
        Volt::route('schedule', 'production.schedule.index')->name('production.schedule.index');
    });

    Route::prefix('production/reports')->middleware('production.access:production.view_reports')->group(function () {
        Volt::route('/', 'production.reports.index')->name('production.reports.index');
        foreach (array_keys(ProductionReportService::REPORTS) as $report) {
            Volt::route($report, 'production.reports.report')->defaults('report', $report)
                ->name('production.reports.'.str_replace('-', '_', $report));
        }
        Volt::route('batch-traceability', 'production.reports.batch-traceability')
            ->middleware('production.access:production.view_batch_traceability')
            ->name('production.reports.batch_traceability');
        Route::get('{report}/export/{format}', ProductionReportExportController::class)
            ->middleware('production.access:production.export_reports')->name('production.reports.export');
    });

    Route::prefix('production/recipes')
        ->middleware('production.access:production.view_recipes,production.manage_recipes')
        ->group(function () {
            Volt::route('/', 'production.recipes.index')->name('production.recipes.index');
            Volt::route('create', 'production.recipes.form')->name('production.recipes.create');
            Volt::route('{recipe}/edit', 'production.recipes.form')->name('production.recipes.edit');
            Volt::route('{recipe}', 'production.recipes.show')->name('production.recipes.show');
        });

    Route::prefix('production/orders')
        ->middleware('production.access:production.view_orders,production.create_orders,production.execute_orders,production.complete_orders,production.cancel_orders')
        ->group(function () {
            Volt::route('/', 'production.orders.index')->name('production.orders.index');
            Volt::route('create', 'production.orders.create')->name('production.orders.create');
            Volt::route('{order}', 'production.orders.show')->name('production.orders.show');
            Volt::route('{order}/execute', 'production.orders.execute')->name('production.orders.execute');
        });

    Route::prefix('production/curing')
        ->middleware('production.access:production.view_curing,production.manage_curing,production.release_curing')
        ->group(function () {
            Volt::route('/', 'production.curing.index')->name('production.curing.index');
            Volt::route('{batch}', 'production.curing.show')->name('production.curing.show');
        });

    Route::prefix('production/costing')
        ->middleware('production.access:production.view_costing,production.manage_costing,production.finalize_costing')
        ->group(function () {
            Volt::route('/', 'production.costing.index')->name('production.costing.index');
            Volt::route('{costing}', 'production.costing.show')->name('production.costing.show');
        });

    Route::prefix('production/quality')
        ->middleware('production.access:production.view_quality,production.manage_quality_plans,production.perform_quality_inspections,production.approve_quality,production.manage_quality_holds')
        ->group(function () {
            Volt::route('inspections', 'production.quality.inspections.index')->name('production.quality.inspections.index');
            Volt::route('inspections/create', 'production.quality.inspections.form')->name('production.quality.inspections.create');
            Volt::route('inspections/{inspection}', 'production.quality.inspections.show')->name('production.quality.inspections.show');
            Volt::route('plans', 'production.quality.plans.index')->name('production.quality.plans.index');
            Volt::route('plans/create', 'production.quality.plans.form')->name('production.quality.plans.create');
            Volt::route('plans/{plan}', 'production.quality.plans.show')->name('production.quality.plans.show');
            Volt::route('plans/{plan}/edit', 'production.quality.plans.form')->name('production.quality.plans.edit');
            Volt::route('holds', 'production.quality.holds.index')->name('production.quality.holds.index');
        });

    Route::view('profile', 'profile')->name('profile');

    Route::middleware('role.any:Super Admin,Admin')->group(function () {
        Volt::route('suppliers/create', 'suppliers.create')->name('suppliers.create');
        Volt::route('suppliers/{supplier}/edit', 'suppliers.edit')->name('suppliers.edit');
        Volt::route('customers/create', 'customers.create')->name('customers.create');
        Volt::route('customers/{customer}/edit', 'customers.edit')->name('customers.edit');

        Volt::route('purchases/{purchase}/edit', 'purchases.edit')->name('purchases.edit');
        Volt::route('stock-adjustments/approve', 'stock-adjustments.approve')->name('stock-adjustments.approve');
        Volt::route('stock-transfers/{stockTransfer}/edit', 'stock-transfers.edit')->middleware('warehouse.enabled')->name('stock-transfers.edit');
    });

    Volt::route('settings/customer-portal', 'settings.customer-portal')->name('settings.customer-portal');
    Volt::route('settings/company', 'settings.company')
        ->middleware('company-settings.update')
        ->name('settings.company');
    Volt::route('settings/document-templates/quotations', 'settings.quotation-templates')->middleware('company-settings.update')->name('settings.quotation-templates');
    Route::get('settings/document-templates/quotations/{template}/preview', QuotationTemplatePreviewController::class)->middleware('company-settings.update')->name('settings.quotation-templates.preview');
    Volt::route('settings/payments/payment-methods', 'settings.payment-methods')->middleware('can:payment_methods.view')->name('settings.payment-methods');
    Volt::route('settings/commercial-documents', 'settings.commercial-documents')
        ->middleware('can:payment_methods.view')
        ->name('settings.commercial-documents');

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper')->group(function () {
        Volt::route('purchases/create', 'purchases.create')->name('purchases.create');
        Volt::route('purchases/{purchase}/receive', 'purchases.receive')->name('purchases.receive');
        Route::get('purchases/{purchase}/purchase-order-pdf', PurchaseOrderPdfController::class)->name('purchases.purchase-order-pdf');
        Volt::route('stock-adjustments/create', 'stock-adjustments.create')->name('stock-adjustments.create');
        Volt::route('stock-transfers/create', 'stock-transfers.create')->middleware('warehouse.enabled')->name('stock-transfers.create');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager')->group(function () {
        Volt::route('branches', 'branches.index')->name('branches.index');
        Volt::route('branches/create', 'branches.create')->name('branches.create');
        Volt::route('branches/{branch}/edit', 'branches.edit')->name('branches.edit');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper,Cashier,Accountant')->group(function () {
        Volt::route('categories', 'categories.index')->name('categories.index');
        Volt::route('product-sizes', 'product-sizes.index')->name('product-sizes.index');
        Volt::route('units', 'units.index')->name('units.index');
        Volt::route('suppliers', 'suppliers.index')->name('suppliers.index');
        Volt::route('customers', 'customers.index')->name('customers.index');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper,Accountant')->group(function () {
        Volt::route('purchases', 'purchases.index')->name('purchases.index');
        Volt::route('purchases/{purchase}', 'purchases.show')->name('purchases.show');
    });

    Volt::route('expenses', 'expenses.index')->middleware(EnsureExpenseAccess::class)->name('expenses.index');

    Route::middleware('role.any:Super Admin,Admin,Manager,Accountant')->group(function () {
        Volt::route('expense-categories', 'expense-categories.index')->name('expense-categories.index');
        Volt::route('supplier-balances', 'supplier-balances.index')->name('supplier-balances.index');
        Volt::route('supplier-balances/{supplier}', 'supplier-balances.show')->name('supplier-balances.show');
        Volt::route('supplier-payments/create', 'supplier-payments.create')->name('supplier-payments.create');
        Volt::route('reports/customers', 'reports.customers')->name('reports.customers');
        Volt::route('reports/customer-payments', 'reports.customer-payments')->name('reports.customer-payments');
        Volt::route('reports/suppliers', 'reports.suppliers')->name('reports.suppliers');
        Volt::route('email-settings', 'email-settings.index')->name('email-settings.index');
        Volt::route('purchase-email-logs', 'purchase-email-logs.index')->name('purchase-email-logs.index');
        Volt::route('customer-accounts', 'admin.customer-accounts.index')->name('customer-accounts.index');
        Volt::route('admin/customer-accounts', 'admin.customer-accounts.index')->name('admin.customer-accounts.index');
        Volt::route('admin/customer-portal-users', 'admin.customer-accounts.index')->name('admin.customer-portal-users.index');
        Volt::route('admin/customer-accounts/{customerAccount}', 'admin.customer-accounts.show')->name('admin.customer-accounts.show');
        Volt::route('admin/customer-receipts', 'admin.customer-receipts.index')->name('admin.customer-receipts.index');
        Volt::route('admin/customer-receipts/{customerReceipt}', 'admin.customer-receipts.show')->name('admin.customer-receipts.show');
        Route::get('admin/customer-receipts/{receipt}/download', [CustomerFileDownloadController::class, 'receipt'])->name('admin.customer-receipts.download');
        Volt::route('admin/customer-deposits', 'admin.customer-deposits.index')->name('admin.customer-deposits.index');
        Volt::route('admin/customer-deposits/{customerDeposit}', 'admin.customer-deposits.show')->name('admin.customer-deposits.show');
        Route::get('admin/customer-deposits/{deposit}/download', [CustomerFileDownloadController::class, 'deposit'])->name('admin.customer-deposits.download');
        Volt::route('admin/customer-statements/{customer}', 'admin.customer-statements.show')->name('admin.customer-statements.show');
        Volt::route('admin/customer-notifications', 'admin.customer-notifications.index')->name('admin.customer-notifications.index');
        Volt::route('admin/announcements', 'admin.announcements.index')->name('admin.announcements.index');
        Volt::route('admin/customer-messages', 'admin.customer-messages.index')->name('admin.customer-messages.index');
        Volt::route('admin/message-templates', 'admin.message-templates.index')->name('admin.message-templates.index');
        Volt::route('admin/sent-messages', 'admin.sent-messages.index')->name('admin.sent-messages.index');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Accountant,Cashier')->group(function () {
        Volt::route('customer-balances', 'customer-balances.index')->name('customer-balances.index');
        Volt::route('customer-balances/{customer}', 'customer-balances.show')->name('customer-balances.show');
        Volt::route('customer-payments/create', 'customer-payments.create')->name('customer-payments.create');
        Volt::route('cashbook', 'cashbook.index')->name('cashbook.index');
        Volt::route('cashbook/{cashbookSession}', 'cashbook.show')->name('cashbook.show');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper,Cashier')->group(function () {
        Volt::route('stock-locations', 'stock-locations.index')->name('stock-locations.index');
        Volt::route('goods-receipts/{receipt}', 'goods-receipts.show')->name('goods-receipts.show');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper')->group(function () {
        Volt::route('stock-adjustments', 'stock-adjustments.index')->name('stock-adjustments.index');
    });

    Route::middleware('role.any:Super Admin,Admin,Manager,Store Keeper,Accountant')->group(function () {
        Route::get('stock-transfers/{stockTransfer}/note/print', [StockTransferNoteController::class, 'print'])->middleware('warehouse.enabled')->name('stock-transfers.note.print');
        Route::get('stock-transfers/{stockTransfer}/note/pdf', [StockTransferNoteController::class, 'pdf'])->middleware('warehouse.enabled')->name('stock-transfers.note.pdf');
        Volt::route('stock-transfers', 'stock-transfers.index')->middleware('warehouse.enabled')->name('stock-transfers.index');
        Volt::route('stock-transfers/{stockTransfer}', 'stock-transfers.show')->middleware('warehouse.enabled')->name('stock-transfers.show');
    });
});

require __DIR__.'/auth.php';
