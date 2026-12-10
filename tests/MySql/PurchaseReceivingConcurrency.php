<?php

// Run against an isolated migrated MySQL test schema after the feature suite.
use App\Models\GoodsReceivingNote;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
$test = new class('runTest') extends TestCase {};
$test->createApplication();
if (DB::getDriverName() !== 'mysql' || config('stock_projection.dashboard_reads')
    || (int) DB::selectOne('SELECT @@skip_networking AS offline')->offline !== 1
    || DB::table('migrations')->whereIn('migration', [
        '2026_11_25_000003_create_stock_balance_projection',
        '2026_11_25_000004_create_stock_projection_states',
    ])->exists()) {
    throw new RuntimeException('A private MySQL test schema with projection deferred is required.');
}

if (($argv[1] ?? '') === 'worker') {
    [, , $purchaseId, $itemId, $locationId, $quantity, $actorId, $submissionId] = $argv;
    Auth::guard('web')->setUser(User::findOrFail($actorId));
    $purchase = Purchase::findOrFail($purchaseId);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);

    try {
        $grn = app(InventoryService::class)->receivePurchase($purchase,
            [(int) $itemId => ['quantity' => (int) $quantity, 'stock_location_id' => (int) $locationId]],
            today()->toDateString(), (int) $actorId, null, [], $submissionId);
        echo json_encode(['grn' => $grn->id, 'requested_quantity' => (int) $quantity], JSON_THROW_ON_ERROR)."\n";
    } catch (ValidationException $error) {
        echo json_encode(['validation' => $error->errors()], JSON_THROW_ON_ERROR)."\n";
    }
    exit;
}

if (! User::where('email', 'admin@buildmart.test')->exists()) {
    if (Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]) !== 0) {
        throw new RuntimeException('Synthetic seed failed.');
    }
}
$actor = User::where('email', 'admin@buildmart.test')->sole();
Auth::guard('web')->setUser($actor);
$inventory = app(InventoryService::class);
$location = $inventory->getMainStoreLocation($actor->branch_id);
$product = Product::where('company_id', $actor->company_id)->orderBy('id')->firstOrFail();
$supplier = Supplier::create(['branch_id' => $actor->branch_id, 'name' => 'Receipt Concurrency Lab', 'phone' => '255700012345', 'status' => 'active']);
$locationStock = fn () => $inventory->getProductStock($product->id, $location->id, $actor->branch_id, $actor->company_id);

$cases = [
    'duplicate partial' => [[20, 20], true, 1, 0, 20],
    'conflicting partial' => [[20, 25], true, 1, 1, null],
    'distinct partial' => [[20, 20], false, 2, 0, 40],
    'distinct partial beyond remaining' => [[30, 30], false, 1, 1, 30],
    'distinct full' => [[50, 50], false, 1, 1, 50],
];

for ($iteration = 1; $iteration <= 5; $iteration++) {
    foreach ($cases as $name => [$quantities, $sameSubmission, $grnCount, $validationCount, $credit]) {
        $purchase = Purchase::create([
            'branch_id' => $actor->branch_id, 'supplier_id' => $supplier->id, 'created_by' => $actor->id,
            'purchase_date' => today(), 'reference_number' => 'RCV-C-'.Str::random(15),
            'total_amount' => 5000, 'balance_amount' => 5000, 'status' => 'ordered',
        ]);
        $item = $purchase->items()->create([
            'product_id' => $product->id, 'purchase_unit_id' => $product->unit_id, 'stock_unit_id' => $product->unit_id,
            'purchase_conversion_factor' => 1, 'ordered_quantity' => 50, 'base_ordered_quantity' => 50,
            'received_quantity' => 0, 'base_received_quantity' => 0, 'cost_price' => 100, 'line_total' => 5000,
        ]);
        $opening = $locationStock();
        $key = (string) Str::uuid();
        $keys = [$key, $sameSubmission ? $key : (string) Str::uuid()];
        $workers = [];

        DB::beginTransaction();
        try {
            Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            foreach ($keys as $index => $identity) {
                $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __FILE__, 'worker',
                    (string) $purchase->id, (string) $item->id, (string) $location->id,
                    (string) $quantities[$index], (string) $actor->id, $identity],
                    [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
                if (! is_resource($process)) {
                    throw new RuntimeException('Could not launch receipt worker.');
                }
                stream_set_timeout($pipes[1], 40);
                $workers[] = [$process, $pipes[1]];
            }
            foreach ($workers as [, $pipe]) {
                if (trim(fgets($pipe) ?: '') !== 'ready') {
                    throw new RuntimeException('Receipt worker failed before reaching the purchase lock.');
                }
            }
        } finally {
            DB::rollBack();
        }

        $results = [];
        foreach ($workers as [$process, $pipe]) {
            $output = stream_get_contents($pipe);
            fclose($pipe);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('Receipt worker exited with an error.');
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($credit === null) {
            $winner = collect($results)->first(fn ($row) => isset($row['grn']));
            $loser = collect($results)->first(fn ($row) => isset($row['validation']));
            if (! $winner || ($loser['validation']['receipt'][0] ?? null) !== __('purchases.receipt_payload_conflict')) {
                throw new RuntimeException('Expected a conflicting receipt submission to be rejected.');
            }
            $credit = $winner['requested_quantity'];
        }
        $receipts = $purchase->goodsReceivingNotes();
        $movement = StockMovement::where('reference_type', GoodsReceivingNote::class)
            ->whereIn('reference_id', $purchase->goodsReceivingNotes()->select('id'));
        $actual = [
            'grns' => $receipts->count(),
            'moves' => $movement->count(),
            'movement_credit' => (float) $movement->sum('quantity_in'),
            'ledger_delta' => $locationStock() - $opening,
            'received' => (float) $item->fresh()->received_quantity,
            'remaining' => $item->fresh()->remainingQuantity(),
            'status' => $purchase->fresh()->status,
            'rejections' => count(array_filter($results, fn ($row) => isset($row['validation']))),
            'distinct_successes' => count(array_unique(array_column($results, 'grn'))),
        ];
        $expected = [
            'grns' => $grnCount,
            'moves' => $grnCount,
            'movement_credit' => (float) $credit,
            'ledger_delta' => (float) $credit,
            'received' => (float) $credit,
            'remaining' => (float) (50 - $credit),
            'status' => $credit === 50 ? 'received' : 'ordered',
            'rejections' => $validationCount,
            'distinct_successes' => $grnCount,
        ];
        echo json_encode(['iteration' => $iteration, 'case' => $name, 'workers' => $results, ...$actual],
            JSON_THROW_ON_ERROR)."\n";
        if ($actual !== $expected) {
            throw new RuntimeException('Concurrent receipt expectations failed.');
        }
    }
}
