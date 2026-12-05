@if (auth()->user()->can('sales_orders.create') && auth()->user()->can('sales_orders.print'))
    <x-modal centered name="print-sales-order" maxWidth="3xl" closeOnBackdrop="false" focusable>
        <form wire:submit="printOrder" aria-labelledby="print-order-title" aria-modal="true" role="dialog"
            class="flex min-h-0 flex-col" data-testid="pos-print-order-modal">
            <header class="border-b border-slate-200 px-4 py-3 dark:border-slate-700 sm:px-6">
                <h2 id="print-order-title" class="text-xl font-black text-slate-900 dark:text-white">{{ __('sales_orders.print') }}</h2>
            </header>
            <div class="min-h-0 space-y-4 overflow-y-auto px-4 py-4 sm:px-6">
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="erp-label min-w-0">{{ __('sales_orders.customer_name') }}
                        <input wire:model="order_name" required maxlength="255" autocomplete="name" class="erp-input mt-1 w-full">
                        @error('order_name') <span role="alert" class="erp-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="erp-label min-w-0">{{ __('sales_orders.customer_phone') }}
                        <input wire:model="order_phone" type="tel" maxlength="30" autocomplete="tel" class="erp-input mt-1 w-full">
                        @error('order_phone') <span role="alert" class="erp-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="erp-label min-w-0">{{ __('sales_orders.order_date') }}
                        <input type="date" value="{{ $order_date }}" readonly class="erp-input mt-1 w-full min-w-0">
                    </label>
                    <label class="erp-label min-w-0">{{ __('sales_orders.paper_size') }}
                        <select wire:model="order_paper" class="erp-input mt-1 w-full">
                            @foreach (\App\Support\InventorySettings::RECEIPT_PAPER_SIZES as $paperSize)
                                <option value="{{ $paperSize }}">{{ $paperSize === 'a4' ? 'A4' : $paperSize.' mm' }}</option>
                            @endforeach
                        </select>
                        @error('order_paper') <span role="alert" class="erp-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="erp-label min-w-0 sm:col-span-2">{{ __('sales_orders.notes') }}
                        <textarea wire:model="order_notes" maxlength="2000" rows="2" class="erp-input mt-1 w-full"></textarea>
                        @error('order_notes') <span role="alert" class="erp-error">{{ $message }}</span> @enderror
                    </label>
                </div>

                @if ($order_preview)
                    @php($money = fn ($value) => \App\Support\NumberFormatter::moneyCompact($value))
                    @php($currency = auth()->user()->company?->currency ?: 'TZS')
                    <section aria-labelledby="print-order-summary" class="rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-800/70 sm:p-4">
                        <h3 id="print-order-summary" class="font-bold">{{ __('sales_orders.cart_summary') }}</h3>
                        <ul class="mt-2 divide-y divide-slate-200 dark:divide-slate-700">
                            @foreach ($order_preview['items'] as $line)
                                <li class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1 py-2">
                                    <div class="min-w-0 max-w-full break-words">
                                        <strong>{{ $line['product_name_snapshot'] }}</strong>
                                        <p>{{ \App\Support\NumberFormatter::quantity($line['transaction_quantity']) }} {{ $line['transaction_unit_name_snapshot'] }} × {{ $currency }} {{ $money($line['unit_price']) }}</p>
                                        <p class="[overflow-wrap:anywhere]">{{ $line['stock_location_name_snapshot'] }}</p>
                                        <p class="text-xs text-slate-600 dark:text-slate-300">{{ __('quotation_document.discount') }} {{ $money($line['discount_amount']) }} · {{ __('quotation_document.vat') }} {{ $money($line['tax_amount']) }}</p>
                                    </div>
                                    <strong>{{ $currency }} {{ $money($line['line_total']) }}</strong>
                                </li>
                            @endforeach
                        </ul>
                        <dl class="space-y-1 border-t border-slate-200 pt-2 dark:border-slate-700">
                            @foreach (['subtotal' => 'subtotal', 'discount_amount' => 'discount', 'tax_amount' => 'vat'] as $amount => $label)
                                <div class="flex flex-wrap justify-between gap-x-3"><dt>{{ __('quotation_document.'.$label) }}</dt><dd>{{ $currency }} {{ $money($order_preview[$amount]) }}</dd></div>
                            @endforeach
                            <div class="flex flex-wrap justify-between gap-x-3 pt-1 font-black"><dt>{{ __('sales_orders.total') }}</dt><dd>{{ $currency }} {{ $money($order_preview['total_amount']) }}</dd></div>
                        </dl>
                    </section>
                @endif
                @foreach (collect($errors->get('cart.*'))->flatten()->merge($errors->get('cart'))->merge($errors->get('order_preview'))->unique() as $message)
                    <p role="alert" class="erp-error">{{ $message }}</p>
                @endforeach
            </div>
            <footer class="flex flex-wrap justify-end gap-2 border-t border-slate-200 px-4 py-3 dark:border-slate-700 sm:px-6">
                <button type="button" x-on:click="$dispatch('close-modal', 'print-sales-order')" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold dark:border-slate-600">{{ __('sales_orders.dismiss') }}</button>
                <button type="submit" data-testid="pos-save-print-order" wire:loading.attr="disabled" wire:target="printOrder"
                    x-bind:disabled="!$wire.order_preview.items?.length || !String($wire.order_name ?? '').trim().length"
                    class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-50">
                    {{ __('sales_orders.save_print') }}
                </button>
            </footer>
        </form>
    </x-modal>
@endif

@can('sales_orders.convert')
    <x-modal centered name="find-sales-order" maxWidth="lg" focusable>
        <section role="dialog" aria-modal="true" aria-label="{{ __('sales_orders.find') }}" class="min-h-0 overflow-y-auto p-4">
            <h2 class="text-lg font-black">{{ __('sales_orders.find') }}</h2>
            <input wire:model.live.debounce.300ms="order_search" class="erp-input mt-3" maxlength="100"
                aria-label="{{ __('sales_orders.search') }}" placeholder="{{ __('sales_orders.search') }}">
            <ul class="my-3 space-y-2">
                @forelse($this->orderMatches as $match)
                    <li wire:key="order-match-{{ $match->id }}">
                        <button type="button" wire:click="requestOrder({{ $match->id }})" class="w-full break-words rounded-lg border p-2 text-left text-sm">
                            <strong>{{ $match->reference }}</strong> {{ $match->customer_name }}
                            @if (filled($match->customer_phone))<span class="block">{{ $match->customer_phone }}</span>@endif
                            <span class="block">{{ $match->currency }} {{ \App\Support\NumberFormatter::money($match->total_amount) }}</span>
                        </button>
                    </li>
                @empty
                    @if(mb_strlen(trim($order_search)) >= 2)<li class="text-sm">{{ __('sales_orders.none') }}</li>@endif
                @endforelse
            </ul>
            <button type="button" x-on:click="$dispatch('close-modal', 'find-sales-order')" class="rounded-lg border px-3 py-2 text-sm">{{ __('sales_orders.close') }}</button>
        </section>
    </x-modal>
    <x-modal centered name="review-sales-order" :show="!empty($order_review)" maxWidth="2xl" focusable>
        <section role="dialog" aria-modal="true" aria-labelledby="order-review-title" class="min-h-0 overflow-y-auto p-4 sm:p-5">
            <h2 id="order-review-title" class="text-lg font-black">{{ __('sales_orders.review') }} · {{ $order_reference }}</h2>
            <p class="my-2 text-sm">{{ __('sales_orders.review_required') }}</p>
            @if($order_review)
                <p role="status" class="my-2 rounded-lg bg-amber-50 p-3 text-sm font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-100">{{ __('sales_orders.changed') }}</p>
                @foreach ($order_review['warnings'] ?? [] as $warning)
                    <p class="my-2 text-sm text-amber-900 dark:text-amber-100">{{ $warning }}</p>
                @endforeach
                @php($fmt = fn ($v) => \App\Support\NumberFormatter::moneyCompact($v))
                @php($quantity = fn ($v) => \App\Support\NumberFormatter::quantity($v))
                @foreach(['saved' => 'previous', 'items' => 'current'] as $key => $label)
                    <h3 class="mt-3 font-bold">{{ __('sales_orders.'.$label) }}</h3>
                    <ul class="divide-y text-sm">
                        @foreach($order_review[$key] as $line)
                            <li class="break-words py-1.5">
                                <strong>{{ $line['product_name_snapshot'] }}</strong>
                                <span class="block">{{ $quantity($line['transaction_quantity']) }} {{ $line['transaction_unit_name_snapshot'] }} × {{ $fmt($line['unit_price']) }} · {{ __('quotation_document.discount') }} {{ $fmt($line['discount_amount']) }} · VAT {{ $fmt($line['tax_amount']) }} · {{ $fmt($line['line_total']) }}</span>
                                <span class="block [overflow-wrap:anywhere]">{{ $line['stock_location_name_snapshot'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-1 font-bold">{{ __('sales_orders.total') }} {{ $order_review['currency'] }} {{ $fmt($order_review[$key === 'saved' ? 'saved_total' : 'total_amount']) }}</p>
                @endforeach
                @foreach($order_review['shortages'] as $warning)
                    <p class="mt-2 text-sm text-amber-800 dark:text-amber-200">{{ $warning }}</p>
                @endforeach
            @endif
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="button" x-on:click="$dispatch('close-modal', 'review-sales-order')" class="rounded-lg border px-3 py-2 text-sm">{{ __('sales_orders.back') }}</button>
                <button type="button" wire:click="acceptSalesOrderReview" wire:loading.attr="disabled" class="rounded-lg bg-blue-700 px-3 py-2 text-sm text-white">{{ __('sales_orders.confirm') }}</button>
            </div>
        </section>
    </x-modal>
@endcan
