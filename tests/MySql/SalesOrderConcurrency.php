<?php

use App\Models\Customer;
use App\Models\CustomerPaymentAllocation;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryService;
use App\Services\PosQuotationService;
use App\Services\SalesOrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = getenv('TEST_SAFE_DB_DATABASE');
$account = getenv('TEST_SAFE_DB_USERNAME');
$socket = getenv('TEST_SAFE_DB_SOCKET');
$connection = DB::connection();
if (! $app->environment('testing') || $connection->getDriverName() !== 'mysql'
    || ! str_ends_with((string) $database, '_test') || ! $account || strtolower($account) === 'root' || ! str_starts_with((string) $socket, '/tmp/')
    || [$connection->getDatabaseName(), $connection->getConfig('username'), $connection->getConfig('unix_socket')] !== [$database, $account, $socket]) {
    throw new RuntimeException('Private MySQL test connection required.');
}
$actual = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@socket AS socket');
if ([$actual->db, $actual->account, $actual->socket] !== [$database, $account.'@localhost', $socket]) {
    throw new RuntimeException('Unexpected authenticated MySQL connection.');
}
Queue::fake();
Http::preventStrayRequests();
$staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
auth()->login($staff);
$orders = app(SalesOrderService::class);
$stock = app(InventoryService::class);
$ledger = app(AccountingService::class);

if (($argv[1] ?? '') === 'worker') {
    [$phase, $id, $signal, $worker] = array_slice($argv, 2);
    if ($phase === 'checkout') {
        $order = $orders->find($staff, (int) $id, 'sales_orders.convert');
        $snapshot = $orders->restore($staff, $order);
    } else {
        $sale = Sale::findOrFail($id);
    }
    touch($signal.'.'.$worker);
    $deadline = microtime(true) + 20;
    while (! file_exists($signal.'.start')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Worker timed out while waiting for its peers.');
        }
        usleep(10000);
    }
    try {
        $key = (string) str()->uuid();
        if ($phase === 'checkout') {
            $created = $stock->completeSale($snapshot['cart'], [['payment_method' => 'cash', 'amount' => '10000'], ['payment_method' => 'credit', 'amount' => '0']],
                $order->customer_id, $order->stock_location_id, $order->branch_id, $staff->id, idempotencyKey: $key, discountDetails: ['mode' => 'none'],
                sourceOrderId: $order->id, orderReview: SalesOrderService::snapshotToken($snapshot));
        } else {
            $created = $ledger->receiveCustomerPayment($sale->customer, [
                'branch_id' => $sale->branch_id, 'sale_id' => $sale->id, 'amount' => '10000', 'payment_method' => 'cash',
                'payment_date' => today()->toDateString(), 'payment_submission_key' => $key,
            ], $staff->id);
        }
        echo json_encode(['success' => $created->id], JSON_THROW_ON_ERROR);
    } catch (ValidationException $exception) {
        echo json_encode(['errors' => array_keys($exception->errors())], JSON_THROW_ON_ERROR);
    }

    exit;
}

function race(string $phase, int $id): array
{
    $signal = tempnam(sys_get_temp_dir(), 'order-race-');
    $jobs = [];
    try {
        for ($index = 0; $index < 4; $index++) {
            $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __FILE__, 'worker', $phase, (string) $id, $signal, (string) $index],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start worker.');
            }
            $jobs[] = [$process, $pipes];
        }
        $deadline = microtime(true) + 20;
        while (count(glob($signal.'.[0-9]')) < count($jobs)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Workers did not become ready.');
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
            $code = proc_close($process);
            unset($jobs[$index]);
            if ($code !== 0) {
                throw new RuntimeException($errors ?: $output);
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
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
}

$branch = $staff->branch_id;
$location = app(PosQuotationService::class)->locations($staff, $branch)->firstOrFail();
$product = Product::where('sku', 'BM-MAB-G28')->firstOrFail();
$product->update(['selling_price' => 25000, 'buying_price' => 1000, 'taxable' => false]);
Setting::where('company_id', $staff->company_id)->update(['tax_enabled' => false]);
$customer = Customer::create([
    'company_id' => $staff->company_id, 'branch_id' => $branch, 'name' => 'Order concurrency',
    'phone' => '2557'.random_int(10000000, 99999999), 'status' => 'active', 'customer_type' => 'credit', 'credit_limit' => 100000,
]);
StockMovement::create([
    'company_id' => $staff->company_id, 'branch_id' => $branch, 'product_id' => $product->id,
    'stock_location_id' => $location->id, 'movement_type' => 'direct_stock_in', 'quantity' => 10,
    'quantity_in' => 10, 'unit_cost' => 1000, 'created_by' => $staff->id, 'movement_date' => today(),
]);
$before = $stock->getProductStock($product->id, $location->id, $branch);
$order = $orders->create($staff, $branch, $customer->id, [['product_id' => $product->id, 'stock_location_id' => $location->id, 'quantity' => 1]],
    'retail', ['mode' => 'none'], (string) str()->uuid(), $location->id);
$checkout = race('checkout', $order->id);
$sale = Sale::where('source_order_id', $order->id)->sole();
if (array_column($checkout, 'success') !== [$sale->id] || array_column($checkout, 'errors') !== array_fill(0, 3, ['order'])
    || $order->refresh()->status !== 'completed' || $sale->balance_amount !== '15000.00'
    || $sale->payments()->count() !== 1 || $stock->getProductStock($product->id, $location->id, $branch) !== $before - 1) {
    throw new RuntimeException('Order checkout was not atomic.');
}
$repayments = race('repay', $sale->id);
if (count(array_column($repayments, 'success')) !== 1 || array_column($repayments, 'errors') !== array_fill(0, 3, ['amount'])
    || $sale->refresh()->balance_amount !== '5000.00' || $customer->refresh()->balance_amount !== '5000.00'
    || CustomerPaymentAllocation::where('sale_id', $sale->id)->count() !== 1 || (float) $sale->payments()->sum('amount') !== 20000.0
    || $stock->getProductStock($product->id, $location->id, $branch) !== $before - 1) {
    throw new RuntimeException('Concurrent repayment over-allocated the sale.');
}
echo json_encode(['checkout_workers' => $checkout, 'repayment_workers' => $repayments, 'final_balance' => $sale->balance_amount,
    'stock_deduction' => 1, 'memory_limit' => ini_get('memory_limit')], JSON_THROW_ON_ERROR).PHP_EOL;
