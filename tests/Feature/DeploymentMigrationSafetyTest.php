<?php

use App\Services\DashboardStockProjection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('normal and explicit migration paths leave deferred projection migrations pending', function () {
    $deferred = [
        '2026_11_25_000003_create_stock_balance_projection',
        '2026_11_25_000004_create_stock_projection_states',
    ];

    expect(DB::table('migrations')->whereIn('migration', $deferred)->count())->toBe(0)
        ->and(Schema::hasTable('stock_balances'))->toBeFalse()
        ->and(Schema::hasTable('stock_projection_states'))->toBeFalse()
        ->and(Schema::hasColumn('goods_receiving_notes', 'submission_payload_hash'))->toBeTrue()
        ->and(Schema::hasIndex('goods_receiving_notes', 'grn_purchase_submission_unique', 'unique'))->toBeTrue();

    $this->artisan('migrate', [
        '--path' => array_map(fn (string $migration) => "database/migrations/{$migration}.php", $deferred),
        '--force' => true,
    ])->assertSuccessful();

    expect(DB::table('migrations')->whereIn('migration', $deferred)->count())->toBe(0)
        ->and(Schema::hasTable('stock_balances'))->toBeFalse()
        ->and(Schema::hasTable('stock_projection_states'))->toBeFalse()
        ->and(app(DashboardStockProjection::class)->available())->toBeFalse();
});
