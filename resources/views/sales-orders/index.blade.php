<x-app-layout>
    <div x-data="{ orderToDelete: null }">
    <x-page-header :title="__('sales_orders.title')" :breadcrumbs="['Dashboard' => route('dashboard'), __('sales_orders.title') => null]"/>
    @error('order')
        <p role="alert" class="mb-3 rounded-lg bg-red-50 p-3 text-sm font-semibold text-red-800 dark:bg-red-950 dark:text-red-200">{{ $message }}</p>
    @enderror
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach(\App\Models\SalesOrder::STATUSES as $status)
            <x-card :title="__('sales_orders.'.$status)"><p data-order-count="{{ $status }}" class="text-xl font-black">{{ number_format($stats->get($status)->count ?? 0) }}</p></x-card>
        @endforeach
        <x-card :title="__('sales_orders.awaiting_value')"><p class="break-words text-xl font-black">{{ auth()->user()->company?->currency ?: 'TZS' }} {{ \App\Support\NumberFormatter::moneyCompact($stats->get('awaiting_payment')->amount ?? 0) }}</p></x-card>
    </div>

    <x-card class="mt-4">
        <form method="get" action="{{ route('sales-orders.index') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach(['reference' => ['reference', 64], 'customer' => ['customer_name', 255], 'phone' => ['customer_phone', 30], 'salesperson' => ['salesperson', 100]] as $field => [$label, $length])
                <label class="erp-label min-w-0">{{ __('sales_orders.'.$label) }}
                    <input name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" maxlength="{{ $length }}" class="erp-input mt-1 w-full">
                </label>
            @endforeach
            <label class="erp-label">{{ __('sales_orders.branch') }}
                <select name="branch" class="erp-input mt-1"><option value="">{{ __('sales_orders.all') }}</option>
                    @foreach($branches as $branch)<option value="{{ $branch->id }}" @selected(($filters['branch'] ?? '') == $branch->id)>{{ $branch->name }}</option>@endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('sales_orders.status') }}
                <select name="status" class="erp-input mt-1"><option value="">{{ __('sales_orders.all') }}</option>
                    @foreach(\App\Models\SalesOrder::STATUSES as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ __('sales_orders.'.$status) }}</option>@endforeach
                </select>
            </label>
            @foreach(['from', 'to'] as $field)
                <label class="erp-label min-w-0">{{ __('sales_orders.'.$field) }}
                    <input type="date" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" class="erp-input mt-1 min-w-0">
                </label>
            @endforeach
            <button class="self-end rounded-lg bg-blue-700 px-3 py-2 text-sm font-bold text-white">{{ __('sales_orders.find') }}</button>
        </form>
    </x-card>

    @php($columns = ['reference', 'date', 'customer', 'branch', 'salesperson', 'total', 'status'])
    <table class="mt-4 block w-full rounded-xl border text-left text-sm lg:table lg:table-fixed">
        <thead class="hidden lg:table-header-group"><tr>
            @foreach($columns as $column)<th scope="col" class="break-words p-2">{{ __('sales_orders.'.$column) }}</th>@endforeach
            <th scope="col" class="p-2">{{ __('sales_orders.actions') }}</th>
        </tr></thead>
        <tbody class="block divide-y lg:table-row-group">
            @forelse($page as $order)
                @php($data = [$order->reference, $order->created_at->format('d/m/Y H:i'), filled($order->customer_name) ? $order->customer_name : '—', $order->branch?->name, $order->salesperson, $order->currency.' '.\App\Support\NumberFormatter::moneyCompact($order->total_amount), __('sales_orders.'.$order->status)])
                <tr class="block bg-white p-3 dark:bg-slate-900 lg:table-row">
                    @foreach($data as $index => $value)
                        <td class="grid grid-cols-2 gap-2 py-1 lg:table-cell lg:p-2">
                            <span class="font-semibold lg:hidden">{{ __('sales_orders.'.$columns[$index]) }}</span>
                            <span class="min-w-0 break-words">
                                @if($columns[$index] === 'customer')
                                    <span data-testid="order-list-customer-name" class="line-clamp-2 [overflow-wrap:anywhere]">{{ $value }}</span>
                                @else
                                    {{ $value }}
                                @endif
                                @if($columns[$index] === 'customer' && filled($order->customer_phone))
                                    <span class="block text-xs text-slate-600 dark:text-slate-300">{{ $order->customer_phone }}</span>
                                @endif
                            </span>
                        </td>
                    @endforeach
                    <td class="block p-2 lg:table-cell">
                        <div class="flex flex-col items-start gap-2 text-xs font-bold text-blue-700 dark:text-blue-300">
                            <a href="{{ route('sales-orders.show', $order) }}">{{ __('sales_orders.details') }}</a>
                            @can('sales_orders.print')<a href="{{ route('sales-orders.print', $order) }}">{{ __('sales_orders.reprint') }}</a>@endcan
                            @if(auth()->user()->can('sales_orders.delete') && $order->status === 'cancelled' && ! $order->has_linked_sale)
                                <button type="button" data-testid="delete-sales-order"
                                    x-on:click="orderToDelete = @js(['action' => route('sales-orders.destroy', $order), 'reference' => $order->reference]); $dispatch('open-modal', 'delete-sales-order')"
                                    class="inline-flex items-center gap-1.5 text-left text-red-700 hover:underline dark:text-red-300">
                                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m5 4v6m4-6v6" />
                                    </svg>
                                    {{ __('sales_orders.delete') }}
                                </button>
                            @endif
                            @if($order->status === 'awaiting_payment' && auth()->user()->can('sales_orders.convert') && auth()->user()->can('sales.create'))
                                <a href="{{ route('pos.index', ['order' => $order->id]) }}">{{ __('sales_orders.open') }}</a>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr class="block lg:table-row"><td colspan="8" class="block p-4 lg:table-cell">{{ __('sales_orders.none') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="mt-4">{{ $page->links() }}</div>
    @can('sales_orders.delete')
    <x-modal centered name="delete-sales-order" maxWidth="md" focusable>
        <form method="post" x-bind:action="orderToDelete?.action" role="dialog" aria-modal="true" aria-labelledby="delete-sales-order-title" aria-describedby="delete-sales-order-question delete-sales-order-reference" class="p-5">
            @csrf
            @method('DELETE')
            <h2 id="delete-sales-order-title" class="text-lg font-black">{{ __('sales_orders.delete') }}</h2>
            <p id="delete-sales-order-question" class="mt-2 text-sm">{{ __('sales_orders.delete_confirmation') }}</p>
            <p id="delete-sales-order-reference" class="mt-2 break-words text-sm font-bold" x-text="orderToDelete?.reference"></p>
            <div class="mt-5 flex flex-wrap justify-end gap-2">
                <button type="button" x-on:click="$dispatch('close-modal', 'delete-sales-order')" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-bold dark:border-slate-600">{{ __('sales_orders.delete_back') }}</button>
                <button type="submit" x-bind:disabled="!orderToDelete" class="rounded-lg bg-red-700 px-3 py-2 text-sm font-bold text-white hover:bg-red-800 disabled:opacity-50">{{ __('sales_orders.delete') }}</button>
            </div>
        </form>
    </x-modal>
    @endcan
    </div>
</x-app-layout>
