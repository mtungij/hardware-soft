<x-app-layout>
    <x-page-header :title="$order->reference" :translate-title="false" :description="__('sales_orders.'.$order->status)" :breadcrumbs="[__('sales_orders.title') => route('sales-orders.index'), $order->reference => null]">
        @can('sales_orders.print')
            <a href="{{ route('sales-orders.print', $order) }}" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sales_orders.reprint') }}</a>
        @endcan
        @if($order->status === 'awaiting_payment' && auth()->user()->can('sales_orders.convert') && auth()->user()->can('sales.create'))
            <a href="{{ route('pos.index', ['order' => $order->id]) }}" class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-bold text-white">{{ __('sales_orders.open') }}</a>
        @endif
        @if($showSale)
            <a href="{{ route('sales.show', $order->sale) }}" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sales_orders.sale') }}</a>
            @can('print receipt')
                <a href="{{ route('sales.receipt', $order->sale) }}" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sales_orders.receipt') }}</a>
            @endcan
        @endif
    </x-page-header>
    <div class="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <x-card :title="__('sales_orders.total').' · '.$order->currency.' '.\App\Support\NumberFormatter::moneyCompact($order->total_amount)">
            <ul class="divide-y">
                @foreach($lines as $line)
                    <li class="flex flex-wrap justify-between gap-2 py-2 text-sm">
                        <span class="min-w-0 break-words"><strong>{{ $line['product_name_snapshot'] }}</strong><br>
                            {{ \App\Support\NumberFormatter::quantity($line['transaction_quantity']) }} {{ $line['transaction_unit_name_snapshot'] }} × {{ \App\Support\NumberFormatter::moneyCompact($line['unit_price']) }}
                            <span class="block [overflow-wrap:anywhere]">{{ $line['stock_location_name_snapshot'] }}</span>
                        </span>
                        <strong>{{ \App\Support\NumberFormatter::moneyCompact($line['line_total']) }}</strong>
                    </li>
                @endforeach
            </ul>
        </x-card>
        <x-card :title="__('sales_orders.details')">
            <dl class="grid gap-2 text-sm">
                <div><dt>{{ __('sales_orders.date') }}</dt><dd class="font-semibold">{{ $order->created_at->format('d/m/Y H:i') }}</dd></div>
                <div><dt>{{ __('sales_orders.customer_name') }}</dt><dd class="break-words font-semibold">{{ filled($order->customer_name) ? $order->customer_name : '—' }}</dd></div>
                @if (filled($order->customer_phone))
                    <div><dt>{{ __('sales_orders.customer_phone') }}</dt><dd class="break-words font-semibold">{{ $order->customer_phone }}</dd></div>
                @endif
                @if ($order->notes !== null)
                    <div><dt>{{ __('sales_orders.notes') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $order->notes }}</dd></div>
                @endif
                <div><dt>{{ __('sales_orders.branch') }}</dt><dd class="font-semibold">{{ $order->branch->name }}</dd></div>
                <div><dt>{{ __('sales_orders.salesperson') }}</dt><dd class="break-words font-semibold">{{ $order->salesperson }}</dd></div>
                @if($order->cancelled_at)
                    <div><dt>{{ __('sales_orders.cancelled') }}</dt><dd>{{ $order->cancelled_at->format('d/m/Y H:i') }}</dd></div>
                    <div><dt>{{ __('sales_orders.cancel_reason') }}</dt><dd class="break-words">{{ $order->cancellation_reason }}</dd></div>
                @endif
            </dl>
            @if($order->status === 'awaiting_payment')
                @can('sales_orders.cancel')
                    <form method="post" action="{{ route('sales-orders.cancel', $order) }}" class="mt-4 space-y-2">
                        @csrf
                        <label class="erp-label">{{ __('sales_orders.cancel_reason') }}
                            <textarea name="reason" required minlength="3" maxlength="500" class="erp-input mt-1">{{ old('reason') }}</textarea>
                        </label>
                        @foreach($errors->all() as $error)<p role="alert" class="erp-error">{{ $error }}</p>@endforeach
                        <button class="rounded-lg border border-red-300 px-3 py-2 text-sm font-bold text-red-700 dark:text-red-300">{{ __('sales_orders.cancel') }}</button>
                    </form>
                @endcan
            @endif
        </x-card>
    </div>
</x-app-layout>
