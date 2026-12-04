<?php

// Run against a seeded, isolated MySQL test schema with the PDO guard configured.
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PosQuotationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expected = [getenv('TEST_SAFE_DB_DATABASE'), getenv('TEST_SAFE_DB_USERNAME'), getenv('TEST_SAFE_DB_SOCKET')];
[$database, $account, $socket] = $expected;
$connection = DB::connection();
if (! $app->environment('testing') || $connection->getDriverName() !== 'mysql'
    || ! str_ends_with((string) $database, '_test') || ! $account || strtolower($account) === 'root'
    || ! str_starts_with((string) $socket, '/tmp/')
    || [$connection->getDatabaseName(), $connection->getConfig('username'), $connection->getConfig('unix_socket')] !== $expected) {
    throw new RuntimeException('The isolated MySQL test configuration is required.');
}
$actual = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@socket AS socket');
if ([$actual->db, $actual->account, $actual->socket] !== [$database, $account.'@localhost', $socket]) {
    throw new RuntimeException('Unexpected authenticated MySQL connection.');
}

$staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
auth()->login($staff);
$quotes = app(PosQuotationService::class);
$inventory = app(InventoryService::class);

if (($argv[1] ?? '') === 'worker') {
    [$quoteId, $signal, $worker] = array_slice($argv, 2);
    $snapshot = $quotes->restore($staff, (int) $quoteId);
    $location = $snapshot['cart'][0]['stock_location_id'];
    $checkoutToken = $quotes->snapshotReviewToken($snapshot);
    touch($signal.'.'.$worker);
    $deadline = microtime(true) + 20;
    while (! is_file($signal.'.start')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for concurrent checkout.');
        }
        usleep(10000);
    }
    try {
        $sale = $inventory->completeSale($snapshot['cart'], [['payment_method' => 'cash', 'amount' => $snapshot['total_amount']]],
            null, $location, $staff->branch_id, $staff->id, idempotencyKey: (string) str()->uuid(),
            discountDetails: ['mode' => 'none'], sourceQuotationId: (int) $quoteId, quotationReview: $checkoutToken);
        echo json_encode(['sale' => $sale->id], JSON_THROW_ON_ERROR);
    } catch (ValidationException $exception) {
        echo json_encode(['errors' => $exception->errors()], JSON_THROW_ON_ERROR);
    }

    exit;
}

$product = Product::where('company_id', $staff->company_id)->where('branch_id', $staff->branch_id)->where('sku', 'BM-MAB-G28')->firstOrFail();
$location = $quotes->locations($staff, $staff->branch_id)->firstOrFail();
StockMovement::create([
    'company_id' => $staff->company_id, 'branch_id' => $staff->branch_id, 'product_id' => $product->id,
    'stock_location_id' => $location->id, 'movement_type' => 'direct_stock_in', 'quantity' => 100, 'quantity_in' => 100,
    'unit_cost' => $product->buying_price, 'created_by' => $staff->id, 'movement_date' => today(),
]);
$stock = fn () => $inventory->getProductStock($product->id, $location->id, $staff->branch_id);
$before = $stock();
$quote = $quotes->create($staff, $staff->branch_id, null, [[
    'product_id' => $product->id, 'stock_location_id' => $location->id, 'unit_selection' => 'default', 'quantity' => 2,
]], 'retail', ['mode' => 'none'], ['quote_name' => 'Concurrent checkout', 'quote_phone' => '0770000011', 'quote_date' => today()->toDateString()], (string) str()->uuid());

$signal = tempnam(sys_get_temp_dir(), 'quote-race-');
$jobs = [];
try {
    for ($index = 0; $index < 4; $index++) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __FILE__, 'worker', (string) $quote->id, $signal, (string) $index],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start checkout worker.');
        }
        $jobs[] = [$process, $pipes];
    }
    $deadline = microtime(true) + 20;
    while (count(glob($signal.'.[0-9]')) !== count($jobs)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Concurrent workers did not all become ready.');
        }
        usleep(10000);
    }
    touch($signal.'.start');
    $results = [];
    foreach ($jobs as $index => [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        unset($jobs[$index]);
        if ($status !== 0) {
            throw new RuntimeException('A checkout worker failed: '.$errors);
        }
        $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    $sales = Sale::where('source_quotation_id', $quote->id);
    $sale = $sales->sole();
    if (array_column($results, 'sale') !== [$sale->id]
        || count(array_filter($results, fn ($result) => isset($result['errors']['quotation']))) !== 3
        || $sale->payments()->count() !== 1
        || (int) Quotation::findOrFail($quote->id)->converted_sale_id !== (int) $sale->id
        || abs($stock() - $before + 2) > 0.00001) {
        throw new RuntimeException('Concurrent checkout failed to post exactly one linked sale, payment and stock deduction.');
    }
    echo "Four simultaneous checkout attempts posted one linked sale and payment and deducted 2 units.\n";
} finally {
    foreach ($jobs as [$process, $pipes]) {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
    foreach (glob($signal.'*') as $file) {
        unlink($file);
    }
}
