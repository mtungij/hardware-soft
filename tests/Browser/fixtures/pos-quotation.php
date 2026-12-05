<?php

use App\Models\CompanyWhatsAppSetting;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

$_ENV['LARAVEL_STORAGE_PATH'] = getenv('LARAVEL_STORAGE_PATH');
require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_starts_with(config('database.connections.sqlite.database'), sys_get_temp_dir().'/hardex-pos-quotes-')) {
    throw new RuntimeException('Browser quotation fixtures require a private temporary SQLite database.');
}

if (($argv[1] ?? '') === 'deliver-sms') {
    Http::preventStrayRequests();
    Http::fake(['https://sms-api.kadolab.com/api/send-sms' => Http::response(['fixture' => true])]);
    $status = $app->make(Kernel::class)->call('queue:work', ['connection' => 'database', '--queue' => 'sms', '--once' => true]);
    Http::assertSentCount(1);

    exit($status);
}

if (($argv[1] ?? '') === 'deliver') {
    $reject = ($argv[2] ?? '') === 'reject';
    Http::preventStrayRequests();
    Http::fake([
        '*/user/check*' => Http::response(['results' => ['is_on_whatsapp' => true]]),
        '*/send/message' => Http::response(['results' => ['message_id' => 'BROWSER-TEXT']]),
        '*/send/file' => $reject ? Http::response(['message' => 'Test rejection'], 400)
            : Http::response(['results' => ['message_id' => 'BROWSER-PDF']]),
    ]);
    $exit = $app->make(Kernel::class)->call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--once' => true]);

    exit($exit);
}

$staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
auth()->login($staff);
$staff->company->update(['language' => 'en']);
if ($sampleLogo = getenv('QUOTE_BROWSER_LOGO_FILE')) {
    $logo = 'company-logos/quotation-browser.png';
    Storage::disk('public')->put($logo, file_get_contents($sampleLogo));
    $staff->company->update(['logo' => $logo]);
}
$branch = $staff->branch_id;
$location = StockLocation::where('branch_id', $branch)->where('type', 'dispensing')->firstOrFail();
$location->update(['status' => 'active', 'is_active' => true, 'can_sell' => true, 'is_sellable' => true]);
$product = Product::where('branch_id', $branch)->where('sku', 'BM-MAB-G28')->firstOrFail();
$product->update(['name' => 'Ceramic floor tiles', 'taxable' => true, 'selling_price' => 36000]);
$customer = Customer::create(['company_id' => $staff->company_id, 'branch_id' => $branch, 'name' => 'Amina Mbele',
    'phone' => '0764123456', 'customer_type' => 'cash', 'status' => 'active']);
CustomerAccount::create(['company_id' => $staff->company_id, 'customer_id' => $customer->id,
    'name' => $customer->name, 'phone' => '255764123456', 'login_phone' => '255764123456',
    'password' => 'browser-quote-test-password', 'status' => 'active', 'must_change_password' => false]);
Setting::where('company_id', $staff->company_id)->update(['tax_enabled' => true, 'show_receipt_after_sale' => false]);
StockMovement::create(['company_id' => $staff->company_id, 'branch_id' => $branch, 'product_id' => $product->id,
    'stock_location_id' => $location->id, 'movement_type' => 'direct_stock_in', 'quantity' => 100, 'quantity_in' => 100,
    'unit_cost' => 1000, 'created_by' => $staff->id, 'movement_date' => today()]);
CompanyWhatsAppSetting::updateOrCreate(['company_id' => $staff->company_id], ['enabled' => true,
    'sending_paused' => false, 'last_device_state' => 'logged_in', 'device_id' => 'browser-quotation-device',
    'enabled_categories' => ['quotations'], 'minimum_send_interval_seconds' => 1]);

$warehouseProduct = $warehouse = null;
$login = $staff->email;
if (getenv('QUOTE_BROWSER_MULTI_LOCATION') === '1') {
    $box = Unit::where('company_id', $staff->company_id)->where('short_name', 'box')->firstOrFail();
    $tiles = Product::where('company_id', $staff->company_id)->where('sku', 'BM-TIL-4040')->firstOrFail();
    $tiles->update(['unit_id' => $box->id, 'selling_unit_id' => $box->id, 'minimum_sale_quantity' => 1, 'quantity_step' => 1,
        'selling_price' => 36000, 'taxable' => false]);
    $warehouseProduct = $product->replicate()->fill(['branch_id' => null, 'name' => 'test', 'sku' => 'BROWSER-WAREHOUSE',
        'barcode' => null, 'selling_price' => 2000, 'taxable' => false]);
    $warehouseProduct->save();
    $warehouse = $location->replicate()->fill(['name' => 'MOMBASA GODWON', 'code' => 'BROWSER-MOMBASA',
        'type' => 'store', 'is_warehouse' => true, 'is_dispensing_location' => false, 'is_default' => false]);
    $warehouse->save();
    foreach ([[$tiles, $location, 75], [$warehouseProduct, $warehouse, 8]] as [$item, $source, $quantity]) {
        StockMovement::create(['company_id' => $staff->company_id, 'branch_id' => $branch, 'product_id' => $item->id,
            'stock_location_id' => $source->id, 'movement_type' => 'opening_stock', 'quantity' => $quantity,
            'quantity_in' => $quantity, 'unit_cost' => 10, 'created_by' => $staff->id, 'movement_date' => today()]);
    }
    $product = $tiles;
    $login = 'browser-pos-admin@example.test';
    $actor = User::create(['company_id' => $staff->company_id, 'name' => 'Browser Admin', 'email' => $login,
        'branch_id' => null, 'password' => 'password', 'status' => 'active', 'sales_location_access' => 'both']);
    $actor->assignRole('Admin');
    foreach ([$location, $warehouse] as $source) {
        $actor->stockLocations()->attach($source->id, ['company_id' => $staff->company_id, 'branch_id' => $branch,
            'can_view' => true, 'can_sell' => true]);
    }
    Setting::where('company_id', $staff->company_id)->update(['enable_warehouse' => true,
        'allow_sales_from_store' => false, 'allow_direct_stock_in' => false, 'tax_enabled' => false]);
}

if (getenv('ORDER_BROWSER') === '1') {
    $product->update(['selling_price' => 25000, 'buying_price' => 1000, 'taxable' => false]);
    Setting::where('company_id', $staff->company_id)->update(['tax_enabled' => false]);
}

if (getenv('QUOTE_BROWSER_LARGE') === '1') {
    $products = Product::where('company_id', $staff->company_id)->where('branch_id', $branch)
        ->whereNotIn('id', array_filter([$product->id, $warehouseProduct?->id]))->limit(20)->pluck('id')->all();
    for ($chunk = 0; $chunk < 240; $chunk++) {
        $entries = [];
        for ($line = 0; $line < 500; $line++) {
            $entries[] = [
                'company_id' => $staff->company_id, 'branch_id' => $branch, 'stock_location_id' => $location->id,
                'product_id' => getenv('ORDER_BROWSER') === '1' ? $product->id : $products[$line % count($products)], 'movement_type' => 'opening_stock', 'quantity' => 1,
                'quantity_in' => 1, 'unit_cost' => 1000, 'created_by' => $staff->id,
                'movement_date' => today()->subDays($chunk % 31)->toDateString(),
            ];
        }
        DB::table('stock_movements')->insert($entries);
    }
}

echo json_encode(['customer' => $customer->id, 'product' => $product->id, 'location' => $location->id,
    'login' => $login, 'warehouse_product' => $warehouseProduct?->id, 'warehouse' => $warehouse?->id], JSON_THROW_ON_ERROR);
