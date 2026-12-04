<?php

use App\Services\DashboardStockProjection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::selectOne(
    'SELECT DATABASE() AS db, @@socket AS socket,
     CURRENT_USER() AS db_user'
);

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

verify(
    $app->environment('testing')
    && $db->db === 'hardex_projection_recovery_test'
    && $db->socket === getenv('DB_SOCKET')
    && $db->db_user === 'hardex_recovery_test@localhost'
    && ! config('stock_projection.dashboard_reads'),
    'Unsafe database connection.'
);

echo "DATABASE SAFETY CHECK: PASS\n";

verify(
    DB::table('stock_movements')->count() === 4,
    'Unexpected baseline movements.'
);

$original = DB::table('stock_movements')
    ->orderBy('id')->get()->toJson();

$fixture = DB::table('stock_movements')
    ->orderBy('id')->first();

$key = [
    'company_id' => $fixture->company_id,
    'branch_id' => $fixture->branch_id,
    'stock_location_id' => $fixture->stock_location_id,
    'product_id' => $fixture->product_id,
];

$balance = fn () => DB::table('stock_balances')
    ->where($key)->first();

$metrics = [
    'signed_quantity',
    'incoming_quantity',
    'incoming_value',
    'acquisition_quantity',
    'acquisition_value',
    'movement_count',
];

$baseline = $balance();

$check = function (array $delta) use (
    $balance, $baseline, $metrics
): void {
    $actual = $balance();

    foreach ($metrics as $i => $field) {
        $expected = (float) $baseline->$field + $delta[$i];

        verify(
            abs((float) $actual->$field - $expected) < 0.000001,
            "Mismatch: $field, expected $expected, got "
            .$actual->$field
        );
    }
};

$positive = [
    'purchase_in',
    'purchase_receipt',
    'internal_sale_in',
    'transfer_in',
    'transfer_cancel_in',
    'adjustment_in',
    'return_in',
    'direct_stock_in',
    'opening_stock',
    'production_output',
    'curing_release_in',
];

$negative = [
    'sale_out',
    'internal_sale_out',
    'transfer_out',
    'transfer_cancel_out',
    'adjustment_out',
    'damage_out',
    'purchase_receipt_reversal',
    'production_consumption',
    'curing_release_out',
    'curing_damage',
];

$insert = fn (array $data) => DB::table('stock_movements')
    ->insertGetId(array_merge($key, [
        'created_by' => $fixture->created_by,
        'movement_date' => now()->toDateString(),
        'movement_type' => 'purchase_in',
        'quantity' => 2.5,
        'quantity_in' => 0,
        'quantity_out' => 0,
        'unit_cost' => 120,
        'location_acquisition_unit_cost' => 150,
    ], $data));

echo "\n========== ALL MOVEMENT TYPES ==========\n";

foreach (array_merge($positive, $negative) as $type) {
    DB::beginTransaction();

    try {
        $incoming = in_array($type, $positive, true);

        $id = $insert(['movement_type' => $type]);

        $check($incoming
            ? [2.5, 2.5, 300, 2.5, 375, 1]
            : [-2.5, 0, 0, 0, 0, 1]);

        DB::table('stock_movements')->where('id', $id)
            ->update(['quantity' => 4]);

        $check($incoming
            ? [4, 4, 480, 4, 600, 1]
            : [-4, 0, 0, 0, 0, 1]);

        DB::table('stock_movements')->where('id', $id)
            ->delete();

        $check([0, 0, 0, 0, 0, 0]);

        echo strtoupper($type).": INSERT/UPDATE/DELETE PASS\n";

    } finally {
        DB::rollBack();
    }
}

echo "MOVEMENT TYPES: 21/21 PASS\n";

echo "\n========== EDGE CASES ==========\n";

$cases = [
    'Explicit quantity in' => [
        ['quantity_in' => 1.25],
        [1.25, 2.5, 300, 2.5, 375, 1],
    ],
    'Explicit quantity out' => [
        ['movement_type' => 'sale_out', 'quantity_out' => 1.75],
        [-1.75, 0, 0, 0, 0, 1],
    ],
    'Both explicit quantities' => [
        ['quantity_in' => 3, 'quantity_out' => 1],
        [2, 2.5, 300, 2.5, 375, 1],
    ],
    'Null acquisition cost' => [
        ['location_acquisition_unit_cost' => null],
        [2.5, 2.5, 300, 2.5, 300, 1],
    ],
    'Null company cost' => [
        ['unit_cost' => null],
        [2.5, 0, 0, 2.5, 375, 1],
    ],
    'Both costs null' => [
        ['unit_cost' => null, 'location_acquisition_unit_cost' => null],
        [2.5, 0, 0, 2.5, 0, 1],
    ],
    'Zero acquisition cost' => [
        ['location_acquisition_unit_cost' => 0],
        [2.5, 2.5, 300, 2.5, 0, 1],
    ],
    'Zero company cost' => [
        ['unit_cost' => 0, 'location_acquisition_unit_cost' => null],
        [2.5, 2.5, 0, 2.5, 0, 1],
    ],
    'Zero quantity' => [
        ['quantity' => 0],
        [0, 0, 0, 0, 0, 1],
    ],
    'Fractional quantity' => [
        ['quantity' => 0.125],
        [0.125, 0.125, 15, 0.125, 18.75, 1],
    ],
];

foreach ($cases as $name => [$data, $expected]) {
    DB::beginTransaction();

    try {
        $insert($data);
        $check($expected);
        echo "$name: PASS\n";
    } finally {
        DB::rollBack();
    }

    $check([0, 0, 0, 0, 0, 0]);
}

echo "EDGE CASES: 10/10 PASS\n";

echo "\n========== READINESS PROTECTION ==========\n";

$reader = app(DashboardStockProjection::class);

$state = fn () => DB::table('stock_projection_states')
    ->where('name', 'stock_balances');

$rebuild = require __DIR__
    .'/../../database/migrations/'
    .'2026_11_25_000003_create_stock_balance_projection.php';

try {
    verify(! $reader->available(), 'Disabled flag ignored.');
    echo "FEATURE FLAG OFF: PASS\n";

    config(['stock_projection.dashboard_reads' => true]);

    verify(! $reader->available(), 'Unverified projection accepted.');
    echo "UNVERIFIED PROJECTION BLOCKED: PASS\n";

    $state()->update([
        'is_ready' => true,
        'verified_at' => null,
    ]);

    verify(! $reader->available(), 'Missing verification accepted.');
    echo "MISSING VERIFICATION BLOCKED: PASS\n";

    $state()->update(['verified_at' => now()]);

    verify($reader->available(), 'Valid projection unavailable.');
    echo "VERIFIED PROJECTION AVAILABLE: PASS\n";

    foreach ([
        'sb_after_insert',
        'sb_after_update',
        'sb_after_delete',
    ] as $trigger) {
        DB::unprepared("DROP TRIGGER IF EXISTS $trigger");

        verify(
            ! $reader->available(),
            "Missing trigger accepted: $trigger"
        );

        echo "MISSING $trigger BLOCKED: PASS\n";

        $rebuild->up();

        $state()->update([
            'is_ready' => true,
            'verified_at' => now(),
        ]);

        verify($reader->available(), 'Recovery activation failed.');
    }

} finally {
    config(['stock_projection.dashboard_reads' => false]);

    $state()->update([
        'is_ready' => false,
        'verified_at' => null,
    ]);

    $rebuild->up();
}

verify(! $reader->available(), 'Final projection not disabled.');

verify(
    DB::table('stock_movements')->orderBy('id')->get()->toJson()
        === $original,
    'Historical ledger changed.'
);

$check([0, 0, 0, 0, 0, 0]);

echo "\nREADINESS CHECKS: 7/7 PASS\n";
echo "HISTORICAL LEDGER UNCHANGED: PASS\n";
echo "FINAL PROJECTION SAFETY: PASS\n";
