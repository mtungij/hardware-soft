<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

$db = DB::selectOne(
    'SELECT DATABASE() AS db, @@socket AS socket,
    CURRENT_USER() AS db_user'
);

if (
    ! $app->environment('testing')
    || $db->db !== 'hardex_projection_recovery_test'
    || $db->socket !== getenv('DB_SOCKET')
    || $db->db_user !== 'hardex_recovery_test@localhost'
    || config('stock_projection.dashboard_reads')
) {
    throw new RuntimeException('Unsafe database connection.');
}

echo "DATABASE SAFETY CHECK: PASS\n";

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$baseline = DB::table('stock_movements')
    ->orderBy('id')
    ->get()
    ->toJson();

verify(
    DB::table('stock_movements')->count() === 4,
    'Unexpected historical movement count.'
);

$balanceMigration = require __DIR__
    .'/../../database/migrations/'
    .'2026_11_25_000003_create_stock_balance_projection.php';

$stateMigration = require __DIR__
    .'/../../database/migrations/'
    .'2026_11_25_000004_create_stock_projection_states.php';

$validate = function () use ($baseline): void {
    verify(
        DB::table('stock_movements')
            ->orderBy('id')->get()->toJson() === $baseline,
        'Historical ledger changed.'
    );

    verify(
        DB::table('stock_balances')->count() === 1,
        'Unexpected projection count.'
    );

    $row = DB::table('stock_balances')->first();

    verify((float) $row->signed_quantity === 115.0,
        'Signed quantity mismatch.');

    verify((float) $row->incoming_quantity === 150.0,
        'Incoming quantity mismatch.');

    verify((float) $row->incoming_value === 2400000.0,
        'Incoming value mismatch.');

    verify((float) $row->acquisition_quantity === 150.0,
        'Acquisition quantity mismatch.');

    verify((float) $row->acquisition_value === 2400000.0,
        'Acquisition value mismatch.');

    verify((int) $row->movement_count === 4,
        'Movement count mismatch.');

    $triggers = DB::table('information_schema.triggers')
        ->whereRaw('trigger_schema = DATABASE()')
        ->where('event_object_table', 'stock_movements')
        ->whereIn('trigger_name', [
            'sb_after_insert',
            'sb_after_update',
            'sb_after_delete',
        ])
        ->count();

    verify($triggers === 3, 'Missing projection triggers.');

    $state = DB::table('stock_projection_states')
        ->where('name', 'stock_balances')
        ->first();

    verify(
        $state !== null
        && (int) $state->is_ready === 0
        && $state->verified_at === null,
        'Projection readiness was not reset.'
    );
};

$validate();

echo "INITIAL BASELINE: PASS\n";

// Scenario 1: Projection table exists without triggers.

DB::unprepared('DROP TRIGGER IF EXISTS sb_after_insert');
DB::unprepared('DROP TRIGGER IF EXISTS sb_after_update');
DB::unprepared('DROP TRIGGER IF EXISTS sb_after_delete');

DB::table('stock_balances')->delete();

$balanceMigration->up();
$stateMigration->up();

$validate();

echo "SCENARIO 1 - TABLE WITHOUT TRIGGERS: PASS\n";

// Scenario 2: Interrupted trigger installation.

DB::unprepared('DROP TRIGGER IF EXISTS sb_after_update');
DB::unprepared('DROP TRIGGER IF EXISTS sb_after_delete');

$balanceMigration->up();
$stateMigration->up();

$validate();

echo "SCENARIO 2 - PARTIAL TRIGGER INSTALLATION: PASS\n";

// Scenario 3: Incomplete historical backfill.

DB::table('stock_balances')->update([
    'signed_quantity' => 999,
    'incoming_quantity' => 999,
    'incoming_value' => 999,
    'movement_count' => 1,
]);

DB::table('stock_projection_states')
    ->where('name', 'stock_balances')
    ->update([
        'is_ready' => true,
        'verified_at' => now(),
    ]);

$balanceMigration->up();

$validate();

$stateMigration->up();

$validate();

echo "SCENARIO 3 - INCOMPLETE BACKFILL: PASS\n";

// Scenario 4: Repeated migration recovery.

$balanceMigration->up();
$stateMigration->up();

$validate();

echo "SCENARIO 4 - REPEATED RECOVERY: PASS\n";

// Scenario 5: State table exists without a readiness row.

DB::table('stock_projection_states')
    ->where('name', 'stock_balances')
    ->delete();

$stateMigration->up();

$validate();

echo "SCENARIO 5 - MISSING READINESS ROW: PASS\n";

echo "HISTORICAL LEDGER UNCHANGED: PASS\n";
echo "MIGRATION RECOVERY: 5/5 PASS\n";
