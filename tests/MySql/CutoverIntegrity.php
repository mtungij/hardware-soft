<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$config = config('database.connections.mysql');
if (! app()->environment('testing') || config('database.default') !== 'mysql' || filled($config['url'])
    || $config['database'] !== 'hardex_cutover_validation'
    || ! str_starts_with($config['unix_socket'], '/tmp/hardex-mysql-validation/')) {
    throw new RuntimeException('Cutover checks require the private synthetic MySQL database.');
}

if (($argv[1] ?? '') === '--seed') {
    if (DB::table('sales')->exists()) {
        throw new RuntimeException('Seed only an empty synthetic transaction ledger.');
    }
    DB::transaction(function (): void {
        $user = DB::table('users')->whereNotNull('company_id')->first();
        $branch = DB::table('branches')->where('company_id', $user->company_id)->first();
        $product = DB::table('products')->where('company_id', $user->company_id)->first();
        $location = DB::table('stock_locations')->where('branch_id', $branch->id)->where('type', 'dispensing')->first();
        $tenant = ['company_id' => $user->company_id, 'branch_id' => $branch->id];
        $customer = DB::table('customers')->insertGetId($tenant + ['name' => 'Cutover Customer', 'phone' => '255700000018']);
        $supplier = DB::table('suppliers')->insertGetId($tenant + ['name' => 'Cutover Supplier', 'phone' => '255700000019']);
        $date = today()->toDateString();
        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        $sale = DB::table('sales')->insertGetId($tenant + $timestamps + [
            'sale_number' => 'CUTOVER-SALE', 'status' => 'completed', 'sale_date' => $date, 'customer_id' => $customer,
            'subtotal' => 140, 'total_amount' => 140, 'paid_amount' => 40, 'balance_amount' => 100,
            'payment_status' => 'partial', 'created_by' => $user->id,
        ]);
        DB::table('sale_items')->insert($timestamps + [
            'company_id' => $user->company_id, 'sale_id' => $sale, 'product_id' => $product->id,
            'stock_location_id' => $location->id, 'quantity' => 2, 'unit_price' => 70, 'unit_cost' => 35, 'line_total' => 140,
        ]);
        DB::table('sale_payments')->insert($timestamps + [
            'company_id' => $user->company_id, 'sale_id' => $sale, 'payment_method' => 'cash',
            'amount' => 40, 'reference_number' => 'CUTOVER-CASH', 'received_by' => $user->id, 'payment_date' => $date,
        ]);
        $purchase = DB::table('purchases')->insertGetId($tenant + $timestamps + [
            'reference_number' => 'CUTOVER-PURCHASE', 'status' => 'received', 'purchase_date' => $date, 'supplier_id' => $supplier,
            'total_amount' => 350, 'paid_amount' => 60, 'balance_amount' => 290, 'payment_status' => 'partial', 'created_by' => $user->id,
        ]);
        DB::table('purchase_items')->insert($timestamps + [
            'company_id' => $user->company_id, 'purchase_id' => $purchase, 'product_id' => $product->id,
            'ordered_quantity' => 10, 'received_quantity' => 10, 'cost_price' => 35, 'line_total' => 350,
        ]);
        foreach ([['purchase_in', 10, 10, 0], ['sale_out', 2, 0, 2]] as [$type, $quantity, $in, $out]) {
            DB::table('stock_movements')->insert($tenant + $timestamps + [
                'product_id' => $product->id, 'stock_location_id' => $location->id, 'movement_type' => $type,
                'movement_date' => $date, 'quantity' => $quantity, 'quantity_in' => $in, 'quantity_out' => $out,
                'unit_cost' => 35, 'created_by' => $user->id,
            ]);
        }
    });
}

$columns = [
    'companies' => ['id', 'company_name'],
    'branches' => ['id', 'company_id', 'code'],
    'users' => ['id', 'company_id', 'branch_id', 'status'],
    'customers' => ['id', 'company_id', 'branch_id'],
    'suppliers' => ['id', 'company_id', 'branch_id'],
    'products' => ['id', 'company_id', 'sku', 'buying_price'],
    'sales' => ['id', 'company_id', 'branch_id', 'customer_id', 'status', 'total_amount', 'paid_amount', 'balance_amount'],
    'sale_items' => ['id', 'sale_id', 'product_id', 'quantity', 'unit_cost', 'line_total'],
    'sale_payments' => ['id', 'sale_id', 'payment_method', 'amount', 'reference_number'],
    'purchases' => ['id', 'company_id', 'branch_id', 'supplier_id', 'status', 'total_amount', 'paid_amount', 'balance_amount'],
    'purchase_items' => ['id', 'purchase_id', 'product_id', 'ordered_quantity', 'received_quantity', 'cost_price', 'line_total'],
    'stock_movements' => ['id', 'product_id', 'stock_location_id', 'movement_type', 'quantity', 'quantity_in', 'quantity_out', 'unit_cost'],
];
$snapshot = [];
foreach ($columns as $table => $selected) {
    $rows = DB::table($table)->orderBy('id')->get($selected);
    $snapshot[$table] = ['count' => $rows->count(), 'sha256' => hash('sha256', $rows->toJson())];
}
$roles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
    ->orderBy('model_id')->orderBy('roles.name')->get(['model_id', 'roles.name'])->unique()->values();
$permissions = DB::table('model_has_roles')->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'model_has_roles.role_id')
    ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
    ->orderBy('model_id')->orderBy('permissions.name')->get(['model_id', 'permissions.name'])
    ->map(fn ($row) => $row->model_id.':'.$row->name)->unique()->values();

if (($argv[1] ?? '') === '--compare') {
    $before = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    if ($before['records'] !== $snapshot || $before['roles'] !== $roles->map(fn ($role) => (array) $role)->all()
        || array_diff($before['permissions'], $permissions->all())) {
        throw new RuntimeException('Selected records, roles or permissions did not reconcile after upgrade.');
    }
}

echo json_encode([
    'migrations' => DB::table('migrations')->count(),
    'records' => $snapshot,
    'roles' => $roles,
    'permissions' => $permissions,
], JSON_THROW_ON_ERROR).PHP_EOL;
