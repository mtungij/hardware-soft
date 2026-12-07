<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\CompanyRoleService;
use App\Support\AdminRolePermissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    private string $guard = 'web';

    private array $newTemplates = [];

    private function newTemplateRole(string $name): ?Role
    {
        return $this->newTemplates[$name] ?? null;
    }

    public function run(): void
    {
        $this->newTemplates = [];
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $groups = [
            'dashboard',
            'users',
            'roles',
            'branches',
            'settings',
            'categories',
            'units',
            'products',
            'suppliers',
            'customers',
            'purchases',
            'store stock',
            'stock movements',
            'stock transfers',
            'dispensing stock',
            'direct stock in',
            'inventory summary',
            'sales',
            'expenses',
            'expense categories',
            'customer balances',
            'supplier balances',
            'cashbook',
            'financial reports',
            'announcements',
            'customer messages',
            'message templates',
            'sent messages',
        ];
        $actions = ['view', 'create', 'edit', 'delete', 'export', 'approve'];

        foreach ($groups as $group) {
            foreach ($actions as $action) {
                Permission::query()->firstOrCreate(['name' => "{$action} {$group}", 'guard_name' => $this->guard]);
            }
        }

        foreach (['view user stock locations', 'manage user stock locations', 'assign selling locations', 'assign transfer locations', 'assign receiving locations', 'assign default stock location', 'view all stock locations', 'sell from multiple locations', 'manage cross branch stock locations', 'receive purchases', 'edit draft goods receipts', 'post goods receipts', 'cancel goods receipts', 'adjust purchase receiving cost', 'adjust store stock', 'approve stock adjustment', 'complete stock transfers', 'cancel stock transfers', 'access pos', 'sell from store', 'sell from dispensing', 'create credit sales', 'create unassigned credit sales', 'view unassigned credit sales', 'assign unassigned credit customer', 'receive credit payments', 'view customer balances', 'customer-balances.view', 'receive sale payments', 'print receipt', 'receive customer payments', 'customer-payments.view', 'customer-payments.create', 'customer-payments.print', 'customer-payment-reports.view', 'manage customer portal', 'approve customer accounts', 'approve customer receipts', 'approve customer deposits', 'view customer statements', 'customer-statements.view', 'customer-statements.export', 'view customer notifications', 'manage customer communications', 'publish announcements', 'send customer messages', 'pay suppliers', 'manage cashbook', 'export reports', 'export pdf', 'export excel', 'print reports', 'view stock valuation', 'view sales profit', 'send purchase emails', 'resend purchase emails', 'view email logs', 'manage email settings', 'company-settings.update', 'production.view', 'production.view_product_families', 'production.manage_product_families', 'production.view_moulds', 'production.manage_moulds', 'production.manage_machines', 'production.manage_schedule', 'production.view_recipes', 'production.manage_recipes', 'production.view_orders', 'production.create_orders', 'production.execute_orders', 'production.complete_orders', 'production.cancel_orders', 'production.override_default_locations', 'production.manage_location_defaults'] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        foreach (['production.view_curing', 'production.manage_curing', 'production.release_curing'] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        foreach (['production.view_costing', 'production.manage_costing', 'production.finalize_costing'] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        foreach (['production.view_quality', 'production.manage_quality_plans', 'production.perform_quality_inspections', 'production.approve_quality', 'production.manage_quality_holds', 'production.record_qc_result', 'production.approve_qc', 'production.manage_qc_plans', 'production.override_qc_separation'] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        foreach (['production.view_reports', 'production.export_reports', 'production.view_cost_reports', 'production.view_batch_traceability'] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        foreach ([
            'internal_sales.view', 'internal_sales.create', 'internal_sales.complete',
            'internal_sales.cancel', 'internal_sales.override_price',
            'location_prices.view', 'location_prices.manage',
            'reports.internal_sales', 'reports.internal_acquisitions', 'reports.location_margins',
            'internal_sales.print_delivery_note', 'internal_sales.print_value_note',
            'internal_sales.view_cost', 'internal_sales.view_margin',
        ] as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $professionalPermissions = [
            'dashboard.view', 'dashboard.sales_summary', 'dashboard.purchase_summary', 'dashboard.stock_summary',
            'dashboard.stock_value', 'dashboard.profit', 'dashboard.expenses', 'dashboard.receivables',
            'sales.create', 'sales.view', 'sales.edit', 'sales.cancel', 'sales.refund', 'sales.discount',
            'sales.view_cost', 'sales.view_profit', 'sales.export',
            'products.view', 'products.create', 'products.edit', 'products.delete',
            'products.view_buying_price', 'products.view_selling_price',
            'products.edit_buying_price', 'products.edit_selling_price',
            'purchases.view', 'purchases.create', 'purchases.edit', 'purchases.approve',
            'purchases.receive', 'purchases.view_cost', 'purchases.export',
            'stock.view', 'stock.adjust', 'stock.transfer', 'stock.receive', 'stock.view_value', 'stock.direct_stock_in',
            'opening_stock.view', 'opening_stock.create',
            'reports.sales', 'reports.stock', 'reports.purchases', 'reports.profit', 'reports.expenses',
            'reports.receivables', 'reports.export',
            'accounting.view', 'accounting.expenses', 'accounting.profit_loss', 'accounting.cashflow',
            'users.view', 'users.create', 'users.edit', 'users.delete', 'roles.manage', 'settings.manage',
        ];

        foreach ($professionalPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $materialAccountPermissions = [
            'customer_material_accounts.view',
            'customer_material_accounts.create',
            'customer_material_accounts.edit',
            'customer_material_accounts.record_deposit',
            'customer_material_accounts.issue_material',
            'customer_material_accounts.refund',
            'customer_material_accounts.cancel',
            'customer_material_accounts.override_price',
            'customer_material_accounts.reports',
        ];
        foreach ($materialAccountPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $whatsAppPermissions = [
            'whatsapp.view_settings', 'whatsapp.manage_settings', 'whatsapp.view_logs',
            'whatsapp.retry_failed', 'whatsapp.manage_recipients', 'whatsapp.manage_templates',
        ];
        foreach ($whatsAppPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $smsPermissions = ['sms.settings.view', 'sms.settings.manage', 'sms.test', 'sms.send', 'sms.logs.view', 'sms.logs.retry'];
        foreach ($smsPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $orderPermissions = ['sales_orders.view', 'sales_orders.create', 'sales_orders.print', 'sales_orders.convert', 'sales_orders.cancel'];
        foreach ($orderPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        $b2bPermissions = [
            'sales.backdate',
            'customer_requests.view', 'customer_requests.review', 'customer_requests.create_quotation', 'customer_requests.convert_to_sale',
            'quotations.view', 'quotations.create', 'quotations.print', 'quotations.edit', 'quotations.send', 'quotations.cancel', 'quotations.convert',
            'invoices.view', 'invoices.send', 'invoices.export',
            'payment_methods.view', 'payment_methods.manage',
            'additional_charge_types.view', 'additional_charge_types.manage', 'commercial_charges.apply',
        ];
        foreach ($b2bPermissions as $permissionName) {
            Permission::query()->firstOrCreate(['name' => $permissionName, 'guard_name' => $this->guard]);
        }

        Permission::query()->firstOrCreate(['name' => 'customers.manage_portal_access', 'guard_name' => $this->guard]);

        $roles = CompanyRoleService::STANDARD_ROLES;

        $scopeDefaults = [
            'Super Admin' => ['company', 'company', 'company'],
            'Admin' => ['company', 'company', 'company'],
            'Manager' => ['branch', 'branch', 'branch'],
            'Cashier' => ['own', 'assigned_locations', 'own'],
            'Store Keeper' => ['own', 'assigned_locations', 'branch'],
            'Accountant' => ['company', 'company', 'company'],
            'Quality Manager' => ['branch', 'branch', 'branch'],
            'Quality Inspector' => ['own', 'assigned_locations', 'branch'],
            'Production Manager' => ['branch', 'branch', 'branch'],
            'Production Operator' => ['own', 'assigned_locations', 'branch'],
        ];

        foreach ($roles as $roleName) {
            $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => $this->guard, 'company_id' => null]);

            if ($role->wasRecentlyCreated) {
                $this->newTemplates[$roleName] = $role;
            }

            if ($role->wasRecentlyCreated && isset($scopeDefaults[$roleName])) {
                [$salesScope, $stockScope, $reportScope] = $scopeDefaults[$roleName];
                $role->forceFill([
                    'sales_scope' => $salesScope,
                    'stock_scope' => $stockScope,
                    'report_scope' => $reportScope,
                ])->save();
            }
        }

        foreach (['Super Admin' => 'Admin', 'Admin' => 'Super Admin'] as $name => $counterpart) {
            if ($role = $this->newTemplateRole($name)) {
                // Use the catalog defaults only on a fresh install. Creating a missing
                // template on an upgraded installation must respect its existing peer.
                $permissions = $this->newTemplateRole($counterpart)
                    ? Permission::where('guard_name', $this->guard)->get()
                    : Role::query()->whereNull('company_id')->where('guard_name', $this->guard)
                        ->where('name', $counterpart)->firstOrFail()->permissions->where('guard_name', $this->guard);
                $role->syncPermissions($permissions);
            }
        }
        $this->newTemplateRole('Manager')?->syncPermissions(Permission::where('guard_name', $this->guard)->get());
        $this->newTemplateRole('Manager')?->revokePermissionTo('company-settings.update');
        $this->newTemplateRole('Manager')?->revokePermissionTo('production.manage_machines');
        $this->newTemplateRole('Manager')?->revokePermissionTo('production.finalize_costing');
        $this->newTemplateRole('Manager')?->revokePermissionTo(['production.manage_quality_plans', 'production.approve_quality']);
        $this->newTemplateRole('Manager')?->revokePermissionTo('production.view_cost_reports');
        $this->newTemplateRole('Manager')?->revokePermissionTo(['production.override_default_locations', 'production.manage_location_defaults']);
        $this->newTemplateRole('Manager')?->revokePermissionTo([
            'users.view', 'users.create', 'users.edit', 'users.delete', 'roles.manage', 'settings.manage',
            'view users', 'create users', 'edit users', 'delete users',
            'view roles', 'edit roles', 'view settings', 'edit settings',
        ]);
        $this->newTemplateRole('Production Manager')?->givePermissionTo([
            'view dashboard', 'dashboard.view', 'dashboard.stock_summary', 'stock.view', 'products.view',
            'production.view', 'production.view_moulds', 'production.manage_moulds',
            'production.manage_machines', 'production.manage_schedule', 'production.view_recipes',
            'production.manage_recipes', 'production.view_orders', 'production.create_orders',
            'production.execute_orders', 'production.complete_orders', 'production.cancel_orders',
            'production.override_default_locations',
        ]);
        $this->newTemplateRole('Production Operator')?->givePermissionTo([
            'view dashboard', 'dashboard.view', 'production.view', 'production.view_orders',
            'production.create_orders', 'production.execute_orders',
        ]);
        $this->newTemplateRole('Quality Manager')?->syncPermissions(['view dashboard', 'dashboard.view', 'production.view', 'production.view_quality', 'production.manage_quality_plans', 'production.perform_quality_inspections', 'production.approve_quality', 'production.manage_quality_holds', 'production.record_qc_result', 'production.approve_qc', 'production.manage_qc_plans']);
        $this->newTemplateRole('Quality Inspector')?->syncPermissions(['view dashboard', 'dashboard.view', 'production.view', 'production.view_quality', 'production.perform_quality_inspections', 'production.record_qc_result']);
        $inventoryViewPermissions = [
            'view categories',
            'view units',
            'view products',
            'view suppliers',
            'view customers',
        ];

        $storeKeeperPermissions = [
            ...$inventoryViewPermissions,
            'view purchases',
            'create purchases',
            'receive purchases',
            'edit draft goods receipts',
            'post goods receipts',
            'view store stock',
            'view stock movements',
            'view stock transfers',
            'create stock transfers',
            'complete stock transfers',
            'view dispensing stock',
            'view inventory summary',
            'view direct stock in',
            'create direct stock in',
            'send purchase emails',
        ];

        $this->newTemplateRole('Cashier')?->syncPermissions([
            'customer_requests.view', 'customer_requests.review', 'customer_requests.create_quotation', 'customer_requests.convert_to_sale',
            'quotations.view', 'quotations.create', 'quotations.print', 'quotations.send', 'quotations.convert', 'invoices.view',
            'view dashboard',
            'dashboard.view',
            'dashboard.sales_summary',
            ...$inventoryViewPermissions,
            'products.view',
            'products.view_selling_price',
            'stock.view',
            'sales.create',
            'sales.view',
            'view store stock',
            'view dispensing stock',
            'view inventory summary',
            'access pos',
            'view sales',
            'create sales',
            'create credit sales',
            'create unassigned credit sales',
            'print receipt',
            'print reports',
            'sell from dispensing',
            'receive sale payments',
            'receive credit payments',
            'view customer balances',
            'receive customer payments',
            'view cashbook',
            'customer_material_accounts.view',
            'customer_material_accounts.create',
            'customer_material_accounts.record_deposit',
        ]);
        $this->newTemplateRole('Store Keeper')?->syncPermissions(['view dashboard', 'dashboard.view', 'dashboard.stock_summary', 'products.view', 'products.view_buying_price', 'products.view_selling_price', 'purchases.view', 'purchases.create', 'purchases.receive', 'purchases.view_cost', 'stock.view', 'stock.adjust', 'stock.transfer', 'stock.receive', 'stock.direct_stock_in', 'opening_stock.view', 'opening_stock.create', ...$storeKeeperPermissions, 'view sales', 'sales.view', 'sell from store', 'customer_material_accounts.view', 'customer_material_accounts.issue_material', 'internal_sales.view', 'internal_sales.create', 'internal_sales.complete', 'location_prices.view', 'reports.internal_sales', 'reports.internal_acquisitions', 'internal_sales.print_delivery_note']);
        $this->newTemplateRole('Store Keeper')?->givePermissionTo('view stock valuation');
        $this->newTemplateRole('Store Keeper')?->givePermissionTo(['export pdf', 'export excel', 'print reports']);
        $this->newTemplateRole('Accountant')?->syncPermissions([
            'view dashboard',
            'dashboard.view', 'dashboard.sales_summary', 'dashboard.purchase_summary', 'dashboard.stock_summary',
            'dashboard.stock_value', 'dashboard.profit', 'dashboard.expenses', 'dashboard.receivables',
            'sales.view', 'sales.view_cost', 'sales.view_profit', 'sales.export',
            'products.view', 'products.view_buying_price', 'products.view_selling_price',
            'purchases.view', 'purchases.view_cost', 'purchases.export', 'stock.view', 'stock.view_value',
            'reports.sales', 'reports.stock', 'reports.purchases', 'reports.profit', 'reports.expenses',
            'reports.receivables', 'reports.export', 'accounting.view', 'accounting.expenses',
            'accounting.profit_loss', 'accounting.cashflow',
            'export dashboard',
            ...$inventoryViewPermissions,
            'view purchases',
            'view stock movements',
            'view stock transfers',
            'view inventory summary',
            'view sales',
            'receive sale payments',
            'view expenses',
            'create expenses',
            'edit expenses',
            'delete expenses',
            'view expense categories',
            'create expense categories',
            'edit expense categories',
            'delete expense categories',
            'view customer balances',
            'receive customer payments',
            'manage customer portal',
            'approve customer accounts',
            'approve customer receipts',
            'approve customer deposits',
            'view customer statements',
            'view customer notifications',
            'manage customer communications',
            'publish announcements',
            'send customer messages',
            'view announcements',
            'create announcements',
            'edit announcements',
            'delete announcements',
            'view customer messages',
            'create customer messages',
            'edit customer messages',
            'delete customer messages',
            'view message templates',
            'create message templates',
            'edit message templates',
            'delete message templates',
            'view sent messages',
            'view supplier balances',
            'pay suppliers',
            'view cashbook',
            'manage cashbook',
            'view financial reports',
            'production.view_costing',
            'production.finalize_costing',
            'export reports',
            'export pdf',
            'export excel',
            'print reports',
            'view stock valuation',
            'send purchase emails',
            'resend purchase emails',
            'view email logs',
            'manage email settings',
            'customer_material_accounts.view',
            'customer_material_accounts.record_deposit',
            'customer_material_accounts.refund',
            'customer_material_accounts.reports',
            'internal_sales.view', 'location_prices.view', 'reports.internal_sales', 'reports.internal_acquisitions', 'reports.location_margins', 'internal_sales.print_delivery_note', 'internal_sales.print_value_note', 'internal_sales.view_cost', 'internal_sales.view_margin',
        ]);

        foreach (array_diff($roles, ['Admin', 'Super Admin']) as $roleName) {
            $this->newTemplateRole($roleName)?->givePermissionTo('create expenses');
        }
        $this->newTemplateRole('Manager')?->revokePermissionTo(['sms.settings.view', 'sms.settings.manage', 'sms.test']);
        $this->newTemplateRole('Cashier')?->givePermissionTo('sms.send');

        $this->newTemplateRole('Cashier')?->givePermissionTo(['sales_orders.view', 'sales_orders.create', 'sales_orders.print', 'sales_orders.convert']);
        $this->newTemplateRole('Store Keeper')?->givePermissionTo('sales_orders.view');
        $this->newTemplateRole('Accountant')?->givePermissionTo('sales_orders.view');
        if ($manager = $this->newTemplateRole('Manager')) {
            if (! $manager->hasPermissionTo('sales.cancel')) {
                $manager->revokePermissionTo('sales_orders.cancel');
            }
        }

        // Existing Admin grants and scope settings stay as configured.
        AdminRolePermissions::synchronize(null, $this->guard);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
