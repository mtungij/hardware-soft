<?php

use App\Models\Customer;
use App\Models\CustomerMaterialAccount;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CashbookTransactions;
use App\Services\CustomerMaterialAccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
(new class('runTest') extends TestCase {})->createApplication();
// Keep uncaught assertion failures visible to the shell and parent worker.
restore_exception_handler();

if (DB::getDriverName() !== 'mysql' || (int) DB::selectOne('SELECT @@skip_networking AS offline')->offline !== 1
    || config('stock_projection.dashboard_reads') || DB::table('migrations')->whereLike('migration', '%stock%projection%')->exists()) {
    throw new RuntimeException('A private migrated MySQL test schema with projection deferred is required.');
}

$actor = User::where('email', 'admin@buildmart.test')->sole();
Auth::guard('web')->setUser($actor);
$service = app(CustomerMaterialAccountService::class);

if (($argv[1] ?? null) === 'worker') {
    [, , $operation, $accountId, $amount, $key] = $argv;
    $account = CustomerMaterialAccount::findOrFail($accountId);
    echo "ready\n";
    fflush(STDOUT);
    try {
        $result = $service->{$operation}($account, ['amount' => $amount, 'payment_method' => 'cash', 'reason' => 'Test refund'], $actor->id, $key);
        echo json_encode(['id' => $result->id, 'amount' => (float) $result->amount], JSON_THROW_ON_ERROR)."\n";
    } catch (ValidationException $error) {
        echo json_encode(['validation' => $error->errors()], JSON_THROW_ON_ERROR)."\n";
    }
    exit;
}

$customer = Customer::create(['company_id' => $actor->company_id, 'branch_id' => $actor->branch_id, 'name' => 'Material Concurrency Lab',
    'phone' => '255700000888', 'customer_type' => 'cash', 'status' => 'active']);
$stockCount = StockMovement::count();
$date = today()->toDateString();
$ledger = app(CashbookTransactions::class);
$cashTotals = fn () => $ledger->query($actor, $actor->branch_id, $date, $date)
    ->selectRaw('COALESCE(SUM(cash_in), 0) AS cash_in, COALESCE(SUM(cash_out), 0) AS cash_out')->first();

$cases = [
    'matching deposit' => ['recordDeposit', [500, 500], true, 1, 0, 500, 0, 500],
    'conflicting deposit' => ['recordDeposit', [500, 600], true, 1, 1, null, 0, null],
    'distinct deposits' => ['recordDeposit', [500, 600], false, 2, 0, 1100, 0, 1100],
    'matching refund' => ['refund', [300, 300], true, 1, 0, 0, 300, 200],
    'competing refunds' => ['refund', [300, 300], false, 1, 1, 0, 300, 200],
];

for ($round = 1; $round <= 5; $round++) {
    foreach ($cases as $case => [$operation, $amounts, $sameToken, $expectedRows, $expectedRejections, $expectedIn, $expectedOut, $expectedBalance]) {
        $account = CustomerMaterialAccount::create([
            'company_id' => $actor->company_id, 'branch_id' => $actor->branch_id, 'customer_id' => $customer->id,
            'reference_number' => 'CMA-RACE-'.Str::random(16), 'project_name' => 'Concurrent material account', 'status' => 'active',
        ]);
        $refund = $operation === 'refund';
        if ($refund) {
            $service->recordDeposit($account, ['amount' => 500, 'payment_method' => 'cash'], $actor->id, (string) Str::uuid());
        }
        $before = $cashTotals();
        $workers = [];
        $key = (string) Str::uuid();
        DB::beginTransaction();
        try {
            CustomerMaterialAccount::query()->lockForUpdate()->findOrFail($account->id);
            foreach ($amounts as $offset => $amount) {
                $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __FILE__, 'worker', $operation, (string) $account->id,
                    (string) $amount, $offset === 0 || $sameToken ? $key : (string) Str::uuid()], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
                if (! is_resource($process)) {
                    throw new RuntimeException('Could not launch independent financial worker.');
                }
                stream_set_timeout($pipes[1], 40);
                $workers[] = [$process, $pipes[1]];
            }
            foreach ($workers as [, $pipe]) {
                if (trim(fgets($pipe) ?: '') !== 'ready') {
                    throw new RuntimeException('Financial worker did not reach the account lock.');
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
                throw new RuntimeException('Independent financial worker failed.');
            }
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($case === 'conflicting deposit') {
            $rejection = collect($results)->first(fn ($result) => isset($result['validation']));
            if (($rejection['validation']['idempotency_key'][0] ?? null) !== __('customer_material_accounts.deposit_conflict')) {
                throw new RuntimeException('Expected an explicit conflicting deposit rejection.');
            }
            $expectedIn = $expectedBalance = array_column($results, 'amount')[0];
        }
        $after = $cashTotals();
        $actual = [
            'cash_rows' => $account->cashTransactions()->where('transaction_type', $refund ? 'refund' : 'deposit')->count(),
            'statement_rows' => $account->transactions()->where('transaction_type', $refund ? 'deposit_refund' : 'deposit')->count(),
            'distinct_successes' => count(array_unique(array_column($results, 'id'))),
            'rejections' => count(array_filter($results, fn ($result) => isset($result['validation']))),
            'cash_in_delta' => (float) $after->cash_in - (float) $before->cash_in,
            'cash_out_delta' => (float) $after->cash_out - (float) $before->cash_out,
            'balance' => $account->availableFundedBalance(),
        ];
        $expected = [
            'cash_rows' => $expectedRows, 'statement_rows' => $expectedRows, 'distinct_successes' => $expectedRows,
            'rejections' => $expectedRejections, 'cash_in_delta' => (float) $expectedIn,
            'cash_out_delta' => (float) $expectedOut, 'balance' => (float) $expectedBalance,
        ];
        echo json_encode(['round' => $round, 'case' => $case, ...$actual, 'workers' => $results], JSON_THROW_ON_ERROR)."\n";
        if ($actual !== $expected || StockMovement::count() !== $stockCount) {
            throw new RuntimeException('Concurrent financial postings or stock differed from expectations.');
        }
    }
}
