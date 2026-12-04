<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\DashboardStockProjection;
use App\Services\FinancialReportService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;

test('dashboard summaries aggregate the ledger before fetching results', function () {
    $this->seed(DatabaseSeeder::class);
    $staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $staff->forceFill(['is_system_owner' => false])->save();
    $product = Product::where('company_id', $staff->company_id)->firstOrFail();
    $product->update(['name' => 'AAA Ledger Memory Fixture', 'reorder_level' => 5000]);
    $location = StockLocation::where('company_id', $staff->company_id)
        ->where('branch_id', $staff->branch_id)->where('type', 'dispensing')->firstOrFail();

    $movement = [
        'company_id' => $staff->company_id, 'branch_id' => $staff->branch_id,
        'stock_location_id' => $location->id, 'product_id' => $product->id,
        'created_by' => $staff->id, 'movement_date' => today()->toDateString(),
        'quantity_in' => 0, 'quantity_out' => 0, 'unit_cost' => 5,
        'notes' => str_repeat('Synthetic receiving record. ', 30),
    ];
    // Cover legacy rows that derive the sign from the movement type and explicit in/out rows.
    DB::table('stock_movements')->insert(array_fill(0, 250, $movement + [
        'movement_type' => 'purchase_in', 'quantity' => 8,
    ]));
    DB::table('stock_movements')->insert(array_replace($movement, [
        'movement_type' => 'sale_out', 'quantity' => 12, 'quantity_out' => 2,
    ]));
    DB::table('stock_movements')->insert($movement + ['movement_type' => 'damage_out', 'quantity' => 3]);

    $this->actingAs($staff)->withoutExceptionHandling();
    $summary = app(FinancialReportService::class)->stockValueByLocation($staff->branch_id)
        ->firstWhere('stock_location_id', $location->id);
    expect($summary['quantity'])->toEqual(1995)
        ->and($summary['value'])->toEqual(9975);

    $unboundedLedgerReads = 0;
    DB::listen(function ($query) use (&$unboundedLedgerReads): void {
        if (preg_match('/^select \* from [`"]stock_movements[`"]/i', $query->sql)) {
            $unboundedLedgerReads++;
        }
    });

    $this->get(route('dashboard'))->assertOk()->assertSee('AAA Ledger Memory Fixture');
    Volt::test('inventory-summary.index')
        ->set('statusFilter', 'low_stock')->assertSee('AAA Ledger Memory Fixture')
        ->set('statusFilter', 'out_of_stock')->assertDontSee('AAA Ledger Memory Fixture');
    expect($unboundedLedgerReads)->toBe(0);

    for ($i = 1; $i <= 27; $i++) {
        $number = sprintf('%02d', $i);
        $duplicate = $product->replicate(['barcode']);
        $duplicate->fill(['name' => 'Pagination Fixture '.$number, 'sku' => 'MEM-PG-'.$number])->save();
        if ($i === 27) {
            $duplicate->delete();
        }
    }
    Volt::test('inventory-summary.index')->set('search', 'Pagination Fixture')->set('statusFilter', 'out_of_stock')
        ->assertSeeInOrder(['Pagination Fixture 01', 'Pagination Fixture 25'])
        ->assertDontSee('Pagination Fixture 26')
        ->call('nextPage')->assertSee('Pagination Fixture 26')
        ->assertDontSee('Pagination Fixture 01')->assertDontSee('Pagination Fixture 27')
        ->set('search', 'MEM-PG-01')->assertSee('Pagination Fixture 01')->assertDontSee('Pagination Fixture 26');
});

test('grouped dashboard sales preserve branch dates and financial amounts', function () {
    $this->seed(DatabaseSeeder::class);
    $staff = User::where('email', 'admin@buildmart.test')->firstOrFail();
    $staff->forceFill(['is_system_owner' => false])->save();
    $product = Product::where('company_id', $staff->company_id)->firstOrFail();
    $location = StockLocation::where('branch_id', $staff->branch_id)->where('type', 'dispensing')->firstOrFail();
    $otherBranch = Branch::create([
        'company_id' => $staff->company_id, 'name' => 'Dashboard Reconciliation Branch', 'code' => 'DASH-RECON',
    ]);
    $this->travelTo(Carbon::parse('2026-03-31 12:00:00'));

    $sales = [
        ['2026-03-31', 'retail', 'completed', $staff->branch_id, 100, 25],
        ['2026-03-01', 'wholesale', 'completed', $staff->branch_id, 260, 80],
        ['2026-02-28', 'retail', 'completed', $staff->branch_id, 90, 20],
        ['2026-03-31', 'retail', 'cancelled', $staff->branch_id, 2000, 50],
        ['2026-03-31', 'wholesale', 'refunded', $staff->branch_id, 3000, 50],
        ['2026-04-01', 'retail', 'completed', $staff->branch_id, 5000, 50],
        ['2026-03-31', 'retail', 'completed', $otherBranch->id, 700, null],
    ];
    foreach ($sales as $index => [$date, $type, $status, $branch, $revenue, $cost]) {
        $id = DB::table('sales')->insertGetId([
            'company_id' => $staff->company_id, 'branch_id' => $branch, 'sale_number' => 'DASH-RECON-'.$index,
            'sale_date' => $date.' 00:00:00', 'status' => $status, 'subtotal' => $revenue, 'total_amount' => $revenue,
            'created_by' => $staff->id, 'payment_status' => 'paid',
            'created_at' => $date.' 10:00:00', 'updated_at' => $date.' 10:00:00',
        ]);
        DB::table('sale_items')->insert([
            'company_id' => $staff->company_id, 'sale_id' => $id, 'product_id' => $product->id,
            'stock_location_id' => $location->id, 'sale_type' => $type, 'quantity' => 2,
            'unit_price' => $revenue / 2, 'line_total' => $revenue, 'unit_cost' => $cost,
        ]);
    }
    $tenant = ['company_id' => $staff->company_id, 'branch_id' => $staff->branch_id];
    $supplier = DB::table('suppliers')->insertGetId($tenant + ['name' => 'Dashboard Supplier', 'phone' => '255700000021']);
    foreach (['received' => 190, 'cancelled' => 900] as $status => $amount) {
        DB::table('purchases')->insert($tenant + [
            'reference_number' => 'DASH-PO-'.$status, 'supplier_id' => $supplier, 'created_by' => $staff->id,
            'purchase_date' => '2026-03-31', 'status' => $status, 'total_amount' => $amount,
            'balance_amount' => $amount, 'created_at' => now(),
        ]);
    }
    $category = DB::table('expense_categories')->insertGetId([
        'company_id' => $staff->company_id, 'name' => 'Dashboard operating expenses',
    ]);
    DB::table('expenses')->insert($tenant + [
        'expense_category_id' => $category, 'expense_date' => '2026-03-31', 'amount' => 27,
        'payment_method' => 'cash', 'paid_by' => $staff->id, 'created_at' => now(),
    ]);

    $this->actingAs($staff);
    $dashboard = Volt::test('dashboard')->set('branchFilter', (string) $staff->branch_id);
    expect($dashboard->get('todaySales'))->toBe(100.0)
        ->and($dashboard->get('monthlySales'))->toBe(360.0);
    $breakdown = $dashboard->get('salesBreakdown');
    expect((float) $breakdown['retail_today'])->toBe(100.0)
        ->and((float) $breakdown['wholesale_month'])->toBe(260.0)
        ->and((float) $breakdown['profit_today'])->toBe(50.0)
        ->and((float) $breakdown['profit_month'])->toBe(150.0);
    $monthly = $dashboard->get('monthlyRevenueExpenseChart');
    expect($monthly[4]['sales'])->toBe(90.0)
        ->and($monthly[5]['sales'])->toBe(360.0)
        ->and($monthly[5]['purchases'])->toBe(190.0)
        ->and($monthly[5]['expenses'])->toBe(27.0);

    $productSales = $dashboard->get('topSellingProducts')->firstWhere('product_id', $product->id);
    $wholesale = $dashboard->get('topWholesaleProducts')->firstWhere('product_id', $product->id);
    expect((float) $productSales->quantity_sold)->toBe(8.0)
        ->and((float) $productSales->total_sales)->toBe(5450.0)
        ->and((float) $wholesale->wholesale_quantity)->toBe(2.0)
        ->and((float) $wholesale->wholesale_total)->toBe(260.0);

    $dashboard->set('branchFilter', (string) $otherBranch->id);
    expect((float) $dashboard->get('salesBreakdown')['profit_month'])->toBe(700.0);
});

test('dashboard stock projection matches the original ledger', function () {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('MySQL projection required.');
    }

    $this->seed(DatabaseSeeder::class);

    $staff = User::where('email', 'admin@buildmart.test')
        ->firstOrFail();

    $staff->forceFill(['is_system_owner' => false])->save();

    $product = Product::where('company_id', $staff->company_id)
        ->firstOrFail();

    $product->update([
        'name' => 'AAA Projection Parity Fixture',
        'reorder_level' => 5000,
    ]);

    $location = StockLocation::where('company_id', $staff->company_id)
        ->where('branch_id', $staff->branch_id)
        ->where('type', 'dispensing')
        ->firstOrFail();

    $movement = [
        'company_id' => $staff->company_id,
        'branch_id' => $staff->branch_id,
        'stock_location_id' => $location->id,
        'product_id' => $product->id,
        'created_by' => $staff->id,
        'movement_date' => today()->toDateString(),
        'quantity_in' => 0,
        'quantity_out' => 0,
        'unit_cost' => 5,
    ];

    DB::table('stock_movements')->insert(
        array_fill(0, 250, $movement + [
            'movement_type' => 'purchase_in',
            'quantity' => 8,
        ])
    );

    DB::table('stock_movements')->insert(
        array_replace($movement, [
            'movement_type' => 'sale_out',
            'quantity' => 12,
            'quantity_out' => 2,
        ])
    );

    DB::table('stock_movements')->insert(
        $movement + [
            'movement_type' => 'damage_out',
            'quantity' => 3,
        ]
    );

    $this->actingAs($staff)->withoutExceptionHandling();

    config(['stock_projection.dashboard_reads' => false]);

    $ledger = Volt::test('dashboard');

    $expectedSummary = $ledger->get('inventorySummary');
    $expectedDistribution = $ledger->get('stockDistributionChart');
    $expectedLowStock = $ledger->get('lowStockProducts');
    $expectedLocationValues = $ledger->get('stockLocationValues');

    $expectedValuation = app(FinancialReportService::class)
        ->stockValueByLocation($staff->branch_id);

    expect((float) $expectedValuation->sum('value'))
        ->toBe(9975.0);

    DB::table('stock_projection_states')
        ->where('name', 'stock_balances')
        ->update([
            'is_ready' => true,
            'verified_at' => now(),
        ]);

    config(['stock_projection.dashboard_reads' => true]);

    $reader = app(DashboardStockProjection::class);

    expect($reader->available())->toBeTrue();

    $projectionReads = 0;

    DB::listen(function ($query) use (&$projectionReads): void {
        if (preg_match('/\bfrom\s+[`"]?stock_balances\b/i', $query->sql)) {
            $projectionReads++;
        }
    });

    $projection = Volt::test('dashboard');

    expect($projection->get('inventorySummary'))
        ->toEqual($expectedSummary)
        ->and($projection->get('stockDistributionChart'))
        ->toEqual($expectedDistribution)
        ->and($projection->get('lowStockProducts'))
        ->toEqual($expectedLowStock)
        ->and($projectionReads)->toBeGreaterThan(0);

    $projection->assertSee('AAA Projection Parity Fixture');

    $readsBeforeValuation = $projectionReads;

    $projectedValuation = app(FinancialReportService::class)
        ->stockValueByLocation($staff->branch_id);

    expect($projectedValuation)
        ->toEqual($expectedValuation)
        ->and((float) $projectedValuation->sum('quantity'))
        ->toBe(1995.0)
        ->and((float) $projectedValuation->sum('value'))
        ->toBe(9975.0)
        ->and($projection->get('stockLocationValues'))
        ->toEqual($expectedLocationValues)
        ->and($projectionReads)->toBeGreaterThan($readsBeforeValuation);

    $balance = DB::table('stock_balances')
        ->where('company_id', $staff->company_id)
        ->where('branch_id', $staff->branch_id)
        ->where('stock_location_id', $location->id)
        ->where('product_id', $product->id)
        ->first();

    expect((float) $balance->signed_quantity)->toBe(1995.0)
        ->and((float) $balance->incoming_value)->toBe(10000.0)
        ->and((int) $balance->movement_count)->toBe(252);

    config(['stock_projection.dashboard_reads' => false]);

    expect($reader->available())->toBeFalse();

    config(['stock_projection.dashboard_reads' => true]);

    DB::table('stock_projection_states')
        ->where('name', 'stock_balances')
        ->update([
            'is_ready' => false,
            'verified_at' => null,
        ]);

    expect($reader->available())->toBeFalse();

    $readsBeforeFallback = $projectionReads;

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('AAA Projection Parity Fixture');

    $fallback = Volt::test('dashboard');

    expect($fallback->get('inventorySummary'))
        ->toEqual($expectedSummary)
        ->and($fallback->get('stockDistributionChart'))
        ->toEqual($expectedDistribution)
        ->and($fallback->get('lowStockProducts'))
        ->toEqual($expectedLowStock)
        ->and($fallback->get('stockLocationValues'))
        ->toEqual($expectedLocationValues)
        ->and($projectionReads)->toBe($readsBeforeFallback);

    config(['stock_projection.dashboard_reads' => false]);
});
