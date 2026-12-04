<?php

// Run after artisan migrate and db:seed on the disposable MySQL database.
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerAccount;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\User;
use Database\Seeders\HardwareCategorySeeder;
use Database\Seeders\HardwareUnitSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$config = config('database.connections.mysql');
if (! app()->environment('testing') || config('database.default') !== 'mysql'
    || $config['database'] !== 'hardex_backfill_validation'
    || $config['username'] !== 'hardex_backfill_test'
    || filled($config['url'])
    || $config['unix_socket'] !== '/home/james/hardex-mysql-ssd/mysql.sock') {
    throw new RuntimeException('The memory fixture requires the private MySQL validation database.');
}
$actual = DB::selectOne(
    'SELECT DATABASE() AS db, @@socket AS socket, CURRENT_USER() AS db_user'
);

if (
    $actual->db !== 'hardex_backfill_validation'
    || $actual->socket !== '/home/james/hardex-mysql-ssd/mysql.sock'
    || $actual->db_user !== 'hardex_backfill_test@localhost'
    || ! in_array('--sessions-only', $argv, true)
    || count($argv) !== 2
) {
    throw new RuntimeException('Unsafe benchmark fixture operation.');
}

$commerceOnly = in_array('--commerce-only', $argv, true);
$sessionsOnly = in_array('--sessions-only', $argv, true);
$options = getopt('', ['stock-movements:', 'grow-stock-movements:', 'commerce-only', 'sessions-only']);
$grow = isset($options['grow-stock-movements']);
$scale = $grow || isset($options['stock-movements']);
$target = filter_var($options['grow-stock-movements'] ?? $options['stock-movements'] ?? 240000, FILTER_VALIDATE_INT);
if (! $target || $target < 1 || $target > 1000000 || ($scale && ($commerceOnly || $sessionsOnly))) {
    throw new RuntimeException('Specify a target of 1 to 1,000,000 stock movements when seeding or growing the fixture.');
}

$insert = static function (string $table, int $size, Closure $buildRow, int $start = 0): void {
    $chunk = [];
    for ($i = $start; $i < $size; $i++) {
        $chunk[] = $buildRow($i);
        if (count($chunk) === 500 || $i === $size - 1) {
            DB::table($table)->insert($chunk);
            $chunk = [];
        }
    }
};
$createLocation = static fn (int $companyId, int $branchId): int => StockLocation::create([
    'company_id' => $companyId, 'branch_id' => $branchId, 'code' => 'MEM-'.$branchId,
    'name' => 'Memory Dispensing '.$branchId, 'type' => 'dispensing', 'status' => 'active',
    'is_active' => true, 'is_dispensing_location' => true, 'can_receive_stock' => true,
    'can_issue_stock' => true, 'can_sell' => true, 'is_sellable' => true,
])->id;

if (! $sessionsOnly && ! $commerceOnly && ! $grow) {
    if (DB::table('products')->where('sku', 'like', 'MEM-%')->exists()) {
        throw new RuntimeException('Create a fresh validation database before loading the fixture again.');
    }

    $owner = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $owner->forceFill(['is_system_owner' => false])->save();
    $companyId = $owner->company_id;
    $main = $owner->branch;
    $second = Branch::firstOrCreate(['company_id' => $companyId, 'code' => 'MEM2'], ['name' => 'Memory Second Branch']);
    $other = Company::firstOrCreate(['company_name' => 'Memory Other Company'], [
        'business_type' => 'Hardware Store',
        'phone' => '+255700123451', 'whatsapp_number' => '+255700123451',
    ]);
    Setting::firstOrCreate(['company_id' => $other->id], ['company_name' => $other->company_name]);
    $cashier = User::where('email', 'memory-cashier@example.test')->first() ?? User::factory()->create([
        'company_id' => $companyId, 'branch_id' => $second->id,
        'email' => 'memory-cashier@example.test', 'status' => 'active', 'sales_location_access' => 'both',
    ]);
    $cashier->assignRole('Cashier');

    $branches = [$main->id, $second->id];
    $locations = array_map(fn (int $branch): int => $createLocation($companyId, $branch), $branches);
    $first = DB::table('products')->where('company_id', $companyId)->first();
    $insert('products', 1200, fn (int $i) => [
        'company_id' => $companyId, 'branch_id' => $branches[$i % 2], 'sku' => 'MEM-'.$i,
        'category_id' => $first->category_id, 'unit_id' => $first->unit_id, 'name' => 'Memory Product '.$i,
        'buying_price' => 40, 'selling_price' => 75, 'reorder_level' => 40,
    ]);
    $products = DB::table('products')->where('sku', 'like', 'MEM-%')->orderBy('id')->pluck('id')->all();
    $insert('customers', 4000, fn (int $i) => [
        'company_id' => $companyId, 'branch_id' => $branches[$i % 2], 'name' => 'Memory Customer '.$i,
        'phone' => '+25578'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
    ]);
    $customers = DB::table('customers')->where('name', 'like', 'Memory Customer %')->orderBy('id')->pluck('id')->all();
    $account = CustomerAccount::create([
        'company_id' => $companyId, 'customer_id' => $customers[0], 'name' => 'Memory Customer 0',
        'email' => 'memory-customer@example.test', 'phone' => '+255780000000',
        'login_phone' => '+255780000000', 'password' => 'fixture-password', 'status' => 'active',
    ]);
    $now = now();
    $dates = array_map(fn (int $i) => $now->copy()->subDays($i)->toDateString(), range(0, 119));
    $insert('sales', 24000, fn (int $i) => [
        'company_id' => $companyId, 'branch_id' => $branches[$i % 2], 'customer_id' => $customers[$i % 4000],
        'created_by' => $i % 2 ? $cashier->id : $owner->id, 'sale_number' => 'MEM-SALE-'.$i,
        'sale_date' => $dates[intdiv($i, 2) % 120], 'subtotal' => 300, 'total_amount' => 300,
        'paid_amount' => 300, 'payment_status' => 'paid', 'created_at' => $now,
    ]);
    $sales = DB::table('sales')->where('sale_number', 'like', 'MEM-SALE-%')->orderBy('id')->pluck('id')->all();
    $insert('sale_items', 96000, fn (int $i) => [
        'company_id' => $companyId, 'sale_id' => $sales[intdiv($i, 4)],
        'product_id' => $products[(intdiv($i, 4) + ($i % 4) * 2) % 1200],
        'stock_location_id' => $locations[intdiv($i, 4) % 2],
        'quantity' => 1, 'unit_price' => 75, 'unit_cost' => 40, 'line_total' => 75,
        'sale_type' => $i % 4 === 0 ? 'wholesale' : 'retail',
    ]);

    if ($scale) {
        $branch = Branch::create(['company_id' => $other->id, 'code' => 'MEM-SCALE', 'name' => 'Memory Other Branch']);
        $actor = User::factory()->create([
            'company_id' => $other->id, 'branch_id' => $branch->id, 'email' => 'memory-other@example.test', 'status' => 'active',
        ]);
        $location = $createLocation($other->id, $branch->id);
        (new HardwareCategorySeeder($other->id, $branch->id))->run();
        (new HardwareUnitSeeder($other->id, $branch->id))->run();
        $tenant = ['company_id' => $other->id, 'branch_id' => $branch->id];
        $category = DB::table('categories')->where('company_id', $other->id)->first()->id;
        $unit = DB::table('units')->where('company_id', $other->id)->first()->id;
        $insert('products', 300, fn (int $i) => $tenant + [
            'sku' => 'MEM-OTHER-'.$i, 'category_id' => $category, 'unit_id' => $unit,
            'name' => 'Memory Other Product '.$i, 'buying_price' => 50, 'selling_price' => 90, 'reorder_level' => 30,
        ]);
        $otherProducts = DB::table('products')->where('company_id', $other->id)->orderBy('id')->pluck('id')->all();
        $insert('customers', 600, fn (int $i) => $tenant + [
            'name' => 'Other Memory Customer '.$i, 'phone' => '+25577'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
        ]);
        $otherCustomers = DB::table('customers')->where('company_id', $other->id)->orderBy('id')->pluck('id')->all();
        $insert('sales', 6000, fn (int $i) => $tenant + [
            'customer_id' => $otherCustomers[$i % 600], 'created_by' => $actor->id, 'sale_number' => 'MEM-SALE-OTHER-'.$i,
            'sale_date' => $dates[$i % 120], 'subtotal' => 180, 'total_amount' => 180, 'paid_amount' => 180,
            'payment_status' => 'paid', 'created_at' => $now,
        ]);
        $otherSales = DB::table('sales')->where('company_id', $other->id)->orderBy('id')->pluck('id')->all();
        $insert('sale_items', 12000, fn (int $i) => [
            'company_id' => $other->id, 'sale_id' => $otherSales[intdiv($i, 2)],
            'product_id' => $otherProducts[$i % 300], 'stock_location_id' => $location,
            'quantity' => 1, 'unit_price' => 90, 'unit_cost' => 50, 'line_total' => 90,
            'sale_type' => $i % 3 === 0 ? 'wholesale' : 'retail',
        ]);
    }
}

$owner = User::where('email', 'admin@buildmart.test')->firstOrFail();
$cashier = User::where('email', 'memory-cashier@example.test')->firstOrFail();
$account = CustomerAccount::where('email', 'memory-customer@example.test')->firstOrFail();
$locations = StockLocation::where('code', 'like', 'MEM-%')->orderBy('id')->get();
$otherActor = $scale ? User::where('email', 'memory-other@example.test')->firstOrFail() : null;

if (! $sessionsOnly && ! $commerceOnly) {
    $start = $grow ? DB::table('stock_movements')->whereIn('stock_location_id', $locations->modelKeys())->count() : 0;
    if ($target < $start) {
        throw new RuntimeException('Create a fresh fixture to benchmark a smaller stock ledger.');
    }
    $movementsByLocation = $locations->map(fn (StockLocation $location): array => [
        'company_id' => $location->company_id, 'branch_id' => $location->branch_id,
        'stock_location_id' => $location->id, 'created_by' => $location->company_id === $owner->company_id ? $owner->id : $otherActor->id,
    ])->all();
    $productsByLocation = $locations->map(fn (StockLocation $location): array => DB::table('products')
        ->where('company_id', $location->company_id)->where('branch_id', $location->branch_id)
        ->where('sku', 'like', 'MEM-%')->orderBy('id')->pluck('id')->all())->all();
    $notes = str_repeat('Synthetic inventory movement memo. ', 25);
    $dates = array_map(fn (int $offset) => today()->subDays($offset)->toDateString(), range(0, 119));
    $insert('stock_movements', $target, function (int $i) use ($movementsByLocation, $productsByLocation, $notes, $dates, $scale): array {
        $slot = $scale && $i % 5 === 4 ? 2 : $i % 2;
        $products = $productsByLocation[$slot];
        $incoming = $i % 7 !== 0;
        $quantity = $scale ? 1 + $i % 20 : 4;

        return $movementsByLocation[$slot] + [
            'product_id' => $products[intdiv($i, 2) % count($products)],
            'movement_type' => $incoming ? 'purchase_in' : 'sale_out',
            'quantity' => $quantity, 'unit_cost' => $scale ? 25 + $i % 50 : 40,
            'quantity_in' => $scale && $incoming && $i % 3 ? $quantity : 0,
            'quantity_out' => $scale && ! $incoming && $i % 3 ? $quantity : 0,
            'notes' => $scale && $i % 10 !== 0 ? substr($notes, 0, 35 * ($i % 4)) : $notes,
            'movement_date' => $dates[intdiv($i, 2) % 120],
        ];
    }, $start);
}

if (! $sessionsOnly && ! DB::table('purchases')->where('reference_number', 'like', 'MEM-PO-%')->exists()) {
    $actors = $otherActor ? [$owner, $cashier, $otherActor] : [$owner, $cashier];
    DB::transaction(function () use ($actors): void {
        foreach ($actors as $actor) {
            $tenant = ['company_id' => $actor->company_id, 'branch_id' => $actor->branch_id];
            $supplier = DB::table('suppliers')->insertGetId($tenant + [
                'name' => 'Memory Supplier '.$actor->branch_id,
                'phone' => '+25579000000'.$actor->branch_id,
            ]);
            $rows = [];
            for ($i = 0; $i < 600; $i++) {
                $rows[] = $tenant + [
                    'reference_number' => 'MEM-PO-'.$actor->branch_id.'-'.$i,
                    'supplier_id' => $supplier, 'created_by' => $actor->id,
                    'purchase_date' => today()->subDays($i % 120)->toDateString(),
                    'status' => $i % 11 ? 'received' : 'cancelled',
                    'payment_status' => $i % 3 ? 'partial' : 'paid',
                    'total_amount' => 420, 'paid_amount' => $i % 3 ? 120 : 420,
                    'balance_amount' => $i % 3 ? 300 : 0,
                    'created_at' => now(),
                ];
            }
            foreach (array_chunk($rows, 300) as $chunk) {
                DB::table('purchases')->insert($chunk);
            }
        }

        $payments = DB::table('sales')->where('sale_number', 'like', 'MEM-SALE-%')
            ->selectRaw("company_id, id, paid_amount, sale_date, created_by, 'cash'");
        DB::table('sale_payments')->insertUsing(
            ['company_id', 'sale_id', 'amount', 'payment_date', 'received_by', 'payment_method'],
            $payments,
        );
    });
}

// Populate real database sessions for requests that begin with unresolved guards.
$cookies = [];
$identities = ['staff' => ['web', $owner], 'cashier' => ['web', $cashier], 'customer' => ['customer', $account]];
if ($scale) {
    $identities += array_fill_keys(['staff2', 'staff3', 'staff4'], ['web', $owner]);
}
foreach ($identities as $name => [$guard, $identity]) {
    $session = app('session')->forgetDrivers()->driver();
    $session->setId(Str::random(40));
    $session->put(auth($guard)->getName(), $identity->getAuthIdentifier());
    $session->save();
    $cookie = $session->getName();
    $value = encrypt(CookieValuePrefix::create($cookie, app('encrypter')->getKey()).$session->getId(), false);
    $cookies[$name] = $cookie.'='.rawurlencode($value);
}
echo json_encode(['locations' => $locations->modelKeys(), 'cookies' => $cookies], JSON_THROW_ON_ERROR).PHP_EOL;
