@php
    $quoteMoney = fn ($value, $currency) => $currency.' '.\App\Support\NumberFormatter::moneyCompact($value);
    $quoteCurrency = \App\Support\QuotationPresentation::currency(auth()->user()->company?->currency);
@endphp

<x-modal centered name="pos-quote" maxWidth="2xl" focusable :closeOnBackdrop="false">
    <section role="dialog" aria-modal="true" aria-labelledby="pos-quote-title" class="flex min-h-0 flex-col">
        <div class="min-h-0 overflow-y-auto p-4 sm:p-6">
        <h2 id="pos-quote-title" class="text-xl font-black">{{ __('pos_quotations.modal_title') }}</h2>
        <p class="mt-3 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-950 dark:bg-emerald-950 dark:text-emerald-100">{{ __('pos_quotations.notice') }}</p>

        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <x-form-input :label="__('pos_quotations.customer')" name="quote_name" wire:model="quote_name" maxlength="255" :readonly="(bool) $customer_id || (bool) $quote_saved_id" />
            <x-form-input :label="__('pos_quotations.phone')" name="quote_phone" type="tel" wire:model="quote_phone" autocomplete="tel" maxlength="32" :readonly="(bool) $quote_saved_id" />
            <x-form-input :label="__('pos_quotations.date')" name="quote_date" type="date" wire:model="quote_date" :readonly="(bool) $quote_saved_id" />
            <x-form-input :label="__('pos_quotations.until')" name="quote_until" type="date" wire:model="quote_until" :readonly="(bool) $quote_saved_id" />
            <label class="erp-label sm:col-span-2">
                {{ __('pos_quotations.notes') }}
                <textarea rows="2" wire:model="quote_notes" maxlength="2000" @readonly($quote_saved_id) class="erp-input mt-1"></textarea>
                @error('quote_notes')<span class="erp-error">{{ $message }}</span>@enderror
            </label>
        </div>

        @if ($quote_preview)
            <div class="mt-4 rounded-xl border p-3 dark:border-slate-700">
                <h3 class="font-bold">{{ __('pos_quotations.summary') }}</h3>
                <ul class="mt-2 divide-y text-sm dark:divide-slate-700">
                    @foreach ($quote_preview['items'] as $item)
                        <li class="grid gap-1 py-2 sm:grid-cols-[minmax(0,1fr)_auto]">
                            <span class="break-words">{{ $item['product_name_snapshot'] }} <span class="text-slate-500 dark:text-slate-400">· {{ \App\Support\QuotationPresentation::quantityWithUnit(\App\Support\NumberFormatter::quantity($item['transaction_quantity']), \App\Support\QuotationPresentation::unit($item['transaction_unit_name_snapshot'], $item['transaction_quantity'])) }}</span></span>
                            <span class="font-semibold">{{ $quoteMoney($item['line_total'], $quoteCurrency) }}</span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-2 break-words border-t pt-2 text-right font-black dark:border-slate-700">{{ __('pos_quotations.grand_total') }} · {{ $quoteMoney($quote_preview['total_amount'], $quoteCurrency) }}</p>
            </div>
            @foreach ($quote_preview['shortages'] as $warning)
                <p class="mt-2 text-sm font-bold text-amber-800 dark:text-amber-200">{{ $warning }}</p>
            @endforeach
        @endif

        @can('quotations.send')
            @include('livewire.quotations.send-format')
        @endcan
        @error('quotation')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
        @error('cart')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
        @if ($quote_saved_id && $quote_feedback)
            <p role="status" class="mt-2 text-sm font-bold">{{ $quote_feedback }}</p>
        @endif

        </div>
        <div class="flex shrink-0 flex-wrap justify-end gap-2 border-t p-3 dark:border-slate-700 sm:px-6">
            <button type="button" x-on:click="$dispatch('close-modal', 'pos-quote')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.cancel') }}</button>
            <button type="button" wire:click="storeQuote" wire:loading.attr="disabled" wire:target="storeQuote" @disabled($quote_saved_id) class="rounded-lg border px-3 py-2 text-sm font-bold disabled:opacity-60">{{ __('pos_quotations.save') }}</button>
            @can('quotations.send')
                <button type="button" wire:click="storeQuote(true)" wire:loading.attr="disabled" wire:target="storeQuote" @disabled($quote_saved_id) class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-bold text-white disabled:opacity-60">
                    <span wire:loading.remove wire:target="storeQuote">{{ __('pos_quotations.send') }}</span>
                    <span wire:loading wire:target="storeQuote">{{ __('pos_quotations.working') }}</span>
                </button>
            @endcan
        </div>
    </section>
</x-modal>

<x-modal centered name="replace-pos-cart" maxWidth="lg" :show="(bool) $pending_quote_id" :closeOnBackdrop="false">
    <section role="dialog" aria-modal="true" aria-labelledby="replace-pos-title" class="overflow-y-auto p-5">
        <h2 id="replace-pos-title" class="text-lg font-black">{{ __('pos_quotations.replace_title') }}</h2>
        <p class="mt-2 text-sm">{{ __('pos_quotations.replace_body') }}</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="cancelQuoteReplacement" wire:loading.attr="disabled" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.cancel') }}</button>
            <button type="button" wire:click="loadQuotation" wire:loading.attr="disabled" class="rounded-lg bg-build-orange px-3 py-2 text-sm font-bold text-white">{{ __('pos_quotations.replace') }}</button>
        </div>
    </section>
</x-modal>

<x-modal centered name="quotation-price-review" maxWidth="2xl" :show="(bool) $source_quote_id && !$pending_quote_id && !empty($quote_review) && !$reviewed_quote_token" :closeOnBackdrop="false">
    <section id="quotation-price-review" role="dialog" aria-modal="true" aria-labelledby="quotation-price-title" class="overflow-y-auto p-4 sm:p-6">
        <h2 id="quotation-price-title" class="text-lg font-black">{{ __('pos_quotations.review_action') }}</h2>
        @if ($quote_review)
            <p class="mt-2 text-sm">{{ __('pos_quotations.review_required') }}</p>
            <ul class="mt-3 divide-y text-sm dark:divide-slate-700">
                @foreach ($quote_review['items'] as $item)
                    @php
                        $old = collect($quote_review['saved'])->first(fn ($row) => $row['product_id'] === $item['product_id'] && $row['transaction_unit_id'] === $item['transaction_unit_id'] && $row['stock_location_id'] === $item['stock_location_id'])
                            ?? collect($quote_review['saved'])->first(fn ($row) => $row['product_id'] === $item['product_id'] && $row['transaction_unit_id'] === $item['transaction_unit_id']);
                    @endphp
                    <li class="grid gap-1 py-2 sm:grid-cols-2">
                        <strong class="break-words sm:col-span-2">{{ $item['product_name_snapshot'] }} · {{ $item['transaction_unit_name_snapshot'] }}</strong>
                        @if ($old)<span>{{ __('pos_quotations.saved_price') }} · {{ $quoteMoney($old['unit_price'], $quote_review['currency']) }}</span>@endif
                        <span>{{ __('pos_quotations.current_price') }} · {{ $quoteMoney($item['unit_price'], $quote_review['current_currency']) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-2 grid gap-1 rounded-xl border p-3 text-sm dark:border-slate-700 sm:grid-cols-2">
                <p>{{ __('pos_quotations.quoted_vat') }} · {{ $quoteMoney($quote_review['saved_vat'], $quote_review['currency']) }}</p>
                <p>{{ __('pos_quotations.current_vat') }} · {{ $quoteMoney($quote_review['tax_amount'], $quote_review['current_currency']) }}</p>
                <p class="font-bold">{{ __('pos_quotations.quoted_total') }} · {{ $quoteMoney($quote_review['saved_total'], $quote_review['currency']) }}</p>
                <p class="font-bold">{{ __('pos_quotations.current_total') }} · {{ $quoteMoney($quote_review['total_amount'], $quote_review['current_currency']) }}</p>
            </div>
            @foreach ($quote_review['shortages'] as $warning)<p class="mt-2 text-sm text-amber-800 dark:text-amber-200">{{ $warning }}</p>@endforeach
            @error('quotation_review')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="button" x-on:click="$dispatch('close-modal', 'quotation-price-review')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.cancel') }}</button>
                <button type="button" wire:click="acceptQuotationReview" wire:loading.attr="disabled" class="rounded-lg bg-build-orange px-3 py-2 text-sm font-bold text-white">{{ __('pos_quotations.review_accept') }}</button>
            </div>
        @endif
    </section>
</x-modal>
