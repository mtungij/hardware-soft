<?php

use App\Models\Branch;
use App\Models\Sale;
use App\Models\StockLocation;
use App\Support\AuthorizationScope;
use App\Support\InventorySettings;

use Livewire\WithPagination;

use function Livewire\Volt\layout;
use function Livewire\Volt\mount;
use function Livewire\Volt\state;
use function Livewire\Volt\uses;

layout('layouts.app');
uses([WithPagination::class]);
state(['branch_id' => (\App\Support\BranchAccess::restricted() ? (string) auth()->user()->branch_id : ''), 'date_from' => '', 'date_to' => '', 'search' => '', 'sale_type' => '', 'stock_location_id' => '']);
mount(function () {
    $this->branch_id = (string) (\App\Support\BranchAccess::resolve(auth()->user(), request('branch_id', $this->branch_id) ? (int) request('branch_id', $this->branch_id) : null) ?? '');
    $this->date_from = request('date_from', now()->startOfMonth()->toDateString());
    $this->date_to = request('date_to', today()->toDateString());
    $this->search = request('search', $this->search);
    $this->sale_type = request('sale_type', $this->sale_type);
    $this->stock_location_id = request('stock_location_id', $this->stock_location_id);
});

?>

<div>
    <x-page-header title="{{ __('application.sales_report_0f89ab2f') }}" description="{{ __('application.revenue_payment_status_cashier_and_customer_sales_analysis_3baac651') }}" :breadcrumbs="['Dashboard' => route('dashboard'), 'Reports' => null, 'Sales' => null]">
        <x-export-actions export="reports.sales" :params="compact('branch_id', 'date_from', 'date_to', 'search', 'sale_type', 'stock_location_id')" />
    </x-page-header>
    @php
        $canViewCost = auth()->user()->can('sales.view_cost');
        $canViewProfit = auth()->user()->can('sales.view_profit');
        $query = AuthorizationScope::reports(Sale::query(), auth()->user())->with(['branch', 'customer', 'soldBy', 'createdBy', 'items' => fn ($items) => $items->withHistoricalProductName(), 'items.stockLocation', 'items.product.size', 'items.productSize', 'items.sellingUnit', 'items.baseUnit'])->whereDate('sale_date', '>=', $date_from)->whereDate('sale_date', '<=', $date_to)->when($branch_id, fn ($q) => $q->where('branch_id', $branch_id))->when($sale_type, fn ($q) => $q->where('sale_type', $sale_type))->when($stock_location_id, fn ($q) => $q->whereHas('items', fn ($itemQuery) => $itemQuery->where('stock_location_id', $stock_location_id)))->when($search, fn ($q) => $q->where(fn ($results) => $results->where('sale_number', 'like', "%{$search}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"))));
        $completed = (clone $query)->where('status', 'completed');
        $salesIds = (clone $completed)->select('sales.id')->toBase();
        $summary = (clone $completed)->selectRaw('COUNT(*) AS sales, COALESCE(SUM(total_amount), 0) AS revenue, COALESCE(SUM(balance_amount), 0) AS balance')->first();
        $payments = \App\Models\SalePayment::query()->whereIn('sale_id', $salesIds)->where('payment_method', '!=', 'credit');
        $methods = (clone $payments)->selectRaw('payment_method, payment_method_name_snapshot, SUM(amount) AS collected')
            ->groupBy('payment_method', 'payment_method_name_snapshot')->orderByDesc('collected')->limit(50)->get();
        $checkout = (clone $payments)->whereNull('customer_payment_id')->whereNull('payment_submission_key');
        $paidAtCheckout = (clone $checkout)->sum('amount');
        $collections = (clone $payments)->sum('amount');
        $checkoutSummary = $checkout->selectRaw('sale_id, SUM(amount) AS paid')->groupBy('sale_id')->toBase();
        $types = (clone $completed)->leftJoinSub($checkoutSummary, 'checkout', 'checkout.sale_id', '=', 'sales.id')
            ->selectRaw('SUM(CASE WHEN COALESCE(checkout.paid, 0) >= total_amount THEN 1 ELSE 0 END) AS full, SUM(CASE WHEN COALESCE(checkout.paid, 0) = 0 AND total_amount > 0 THEN 1 ELSE 0 END) AS credit, SUM(CASE WHEN checkout.paid > 0 AND checkout.paid < total_amount THEN 1 ELSE 0 END) AS partial')->first();
        $saleItems = \App\Models\SaleItem::query()->whereIn('sale_id', $salesIds)
            ->when($stock_location_id, fn ($q) => $q->where('stock_location_id', $stock_location_id))
            ->selectRaw('sale_type, SUM(line_total) AS sales'.($canViewProfit ? ', SUM(line_total - quantity * unit_cost) AS profit' : ''))
            ->groupBy('sale_type')->get()->keyBy('sale_type');
        $retailTotal = $saleItems->get('retail')->sales ?? 0;
        $wholesaleTotal = $saleItems->get('wholesale')->sales ?? 0;
        $retailProfit = $saleItems->get('retail')->profit ?? 0;
        $wholesaleProfit = $saleItems->get('wholesale')->profit ?? 0;
        $rows = $query->latest()->paginate(15);
    @endphp
    <x-card><div class="grid gap-3 md:grid-cols-6"><select wire:model.live="branch_id" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950" @disabled(\App\Support\BranchAccess::restricted())><option value="">{{ __('application.all_branches_25c23746') }}</option>@foreach (Branch::orderBy('name')->get() as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select><select wire:model.live="sale_type" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950"><option value="">{{ __('application.all_sales_31b1b3bd') }}</option><option value="retail">{{ __('application.retail_925dd33f') }}</option><option value="wholesale">{{ __('application.wholesale_21c1aef4') }}</option></select><select wire:model.live="stock_location_id" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950"><option value="">{{ __('application.all_stock_locations_2c8b6e53') }}</option>@foreach (StockLocation::whereIn('id', AuthorizationScope::stockLocationIds(auth()->user(), 'can_view'))->where('can_sell', true)->where('is_sellable', true)->where('status', 'active')->where('is_active', true)->with('branch')->orderBy('name')->get() as $location)<option value="{{ $location->id }}">{{ $location->branch?->name }} · {{ InventorySettings::stockLocationLabel($location) }}</option>@endforeach</select><input wire:model.live="date_from" type="date" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950"><input wire:model.live="date_to" type="date" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950"><input wire:model.live.debounce.300ms="search" class="rounded-lg border px-3 py-2 text-sm dark:bg-navy-950" placeholder="{{ __('application.search_bce06414') }}"></div></x-card>
    <div class="mt-4 grid gap-4 sm:grid-cols-4"><x-card><p class="text-sm text-slate-500">{{ __('application.sales_d0edfb6e') }}</p><p class="text-2xl font-black">{{ $summary->sales }}</p></x-card><x-card><p class="text-sm text-slate-500">{{ __('application.revenue_35cf82f9') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($summary->revenue) }}</p></x-card><x-card><p class="text-sm text-slate-500">{{ __('application.paid_dc9d4584') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($collections) }}</p></x-card><x-card><p class="text-sm text-slate-500">{{ __('application.balance_90eef613') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($summary->balance) }}</p></x-card></div>
    <div class="mt-4 grid gap-4 sm:grid-cols-4"><x-card><p class="text-sm text-slate-500">{{ __('application.retail_sales_total_5cbcf0c3') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($retailTotal) }}</p></x-card><x-card><p class="text-sm text-slate-500">{{ __('application.wholesale_sales_total_ef739372') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($wholesaleTotal) }}</p></x-card>@if ($canViewProfit)<x-card><p class="text-sm text-slate-500">{{ __('application.retail_profit_a23e4b1d') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($retailProfit) }}</p></x-card><x-card><p class="text-sm text-slate-500">{{ __('application.wholesale_profit_95b2adeb') }}</p><p class="text-2xl font-black">TZS {{ \App\Support\NumberFormatter::money($wholesaleProfit) }}</p></x-card>@endif</div>
    <div class="my-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <x-card :title="__('sales_orders.checkout_paid')">
            <p class="font-bold">TZS {{ \App\Support\NumberFormatter::moneyCompact($paidAtCheckout) }}</p>
            <p class="text-sm">{{ __('sales_orders.repayments') }} · TZS {{ \App\Support\NumberFormatter::moneyCompact($collections - $paidAtCheckout) }}</p>
        </x-card>
        <x-card :title="__('sales_orders.checkout_breakdown')">
            @foreach(['full' => 'paid', 'partial' => 'partial', 'credit' => 'unpaid'] as $field => $label)
                <p class="text-sm">{{ __('sales_orders.'.$label) }} · {{ $types->{$field} ?? 0 }}</p>
            @endforeach
        </x-card>
        <x-card :title="__('sales_orders.collections_by_method')">
            @foreach($methods as $method)
                <p class="break-words text-sm">{{ $method->paymentMethodLabel() }} · TZS {{ \App\Support\NumberFormatter::moneyCompact($method->collected) }}</p>
            @endforeach
        </x-card>
    </div>
    <x-card class="mt-4">
        <x-table :headers="array_values(array_filter([__('application.sale_number_1b4a02ea'), __('terminology.products_transaction_qty_4696c4d0'), __('terminology.base_qty_sold_d266573b'), __('application.user_9f8a2389'), __('application.stock_location_50e3c4fe'), __('application.sale_type_76caf1bd'), __('terminology.sales_total_1679ef25'), $canViewCost ? __('application.cogs_7e86884c') : null, $canViewProfit ? __('application.gross_profit_11f53e51') : null, __('application.date_eb9a4bc1'), __('application.customer_0e85749a'), __('application.branch_1627510b')]))">
            @foreach ($rows as $sale)
                @php($saleCogs = ($canViewCost || $canViewProfit) ? $sale->items->sum(fn ($item) => $item->base_unit_cost !== null ? (float) $item->base_quantity * (float) $item->base_unit_cost : (float) $item->quantity * (float) $item->unit_cost) : 0)
                <tr>
                    <td class="px-4 py-3 font-bold">{{ $sale->sale_number }}</td>
                    <td class="px-4 py-3">@foreach($sale->items as $item)<div>{{ $item->productDisplayNameWithSize() }}: {{ \App\Support\NumberFormatter::quantity($item->quantity) }} {{ $item->selling_unit_code_snapshot ?: $item->sellingUnit?->short_name }}</div>@endforeach</td>
                    <td class="px-4 py-3">@foreach($sale->items as $item)<div>{{ \App\Support\NumberFormatter::quantity($item->base_quantity ?: $item->quantity) }} {{ $item->base_unit_code_snapshot ?: $item->baseUnit?->short_name }}</div>@endforeach</td>
                    <td class="px-4 py-3">{{ $sale->soldBy?->name ?? $sale->createdBy?->name }}</td><td class="px-4 py-3">{{ $sale->stockLocationLabel() }}</td><td class="px-4 py-3">{{ $sale->saleTypeLabel() }}</td>
                    <td class="px-4 py-3 text-right">TZS {{ \App\Support\NumberFormatter::money($sale->total_amount) }}</td>@if ($canViewCost)<td class="px-4 py-3 text-right">TZS {{ \App\Support\NumberFormatter::money($saleCogs) }}</td>@endif @if ($canViewProfit)<td class="px-4 py-3 text-right">TZS {{ \App\Support\NumberFormatter::money((float) $sale->total_amount - $saleCogs) }}</td>@endif
                    <td class="px-4 py-3">{{ $sale->sale_date?->locale(app()->getLocale())->translatedFormat('M d, Y') }}</td><td class="px-4 py-3">{{ $sale->customer?->displayName() ?? __('application.walk_in_801d866b') }}</td><td class="px-4 py-3">{{ $sale->branch?->name }}</td>
                </tr>
            @endforeach
        </x-table>
        <div class="mt-4">{{ $rows->links() }}</div>
    </x-card>
</div>
