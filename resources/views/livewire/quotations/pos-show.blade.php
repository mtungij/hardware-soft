@php
    $status = $quote->effectiveStatus();
    $delivery = $quote->whatsappStatus();
    $pending = in_array($delivery, ['pending', 'sending'], true);
    $open = in_array($status, ['draft', 'sent', 'accepted'], true);
    $money = fn ($value) => $quote->currency_snapshot.' '.\App\Support\NumberFormatter::money($value);
    $user = auth()->user();
@endphp

<x-page-header :title="$quote->quotation_number" :translate-title="false" :description="$status === 'sent' ? __('pos_quotations.issued') : \App\Support\UiText::label($status)" :breadcrumbs="[__('pos_quotations.title') => route('quotations.index'), $quote->quotation_number => null]">
    @can('quotations.print')
    <a href="{{ route('quotations.preview', $quote) }}" target="_blank" rel="noopener" class="rounded-xl border px-4 py-2 font-bold">{{ __('application.print_5b221e9c') }}</a>
    <a href="{{ route('quotations.pdf', $quote) }}" class="rounded-xl border px-4 py-2 font-bold">{{ __('application.download_pdf_98e5ef06') }}</a>
    @endcan
</x-page-header>

<div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(15rem,24rem)]">
    <x-card :title="__('pos_quotations.summary')">
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-500 dark:text-slate-400">{{ __('pos_quotations.customer') }}</dt><dd class="break-words font-bold">{{ $quote->customer_name_snapshot ?? __('application.walk_in_customer_90cd7712') }}</dd></div>
            <div><dt class="text-slate-500 dark:text-slate-400">{{ __('pos_quotations.phone') }}</dt><dd class="font-bold">+{{ $quote->recipient_phone }}</dd></div>
            <div><dt class="text-slate-500 dark:text-slate-400">{{ __('pos_quotations.date') }}</dt><dd>{{ $quote->quotation_date->format('d/m/Y') }}</dd></div>
            @if($quote->valid_until)<div><dt class="text-slate-500 dark:text-slate-400">{{ __('application.valid_until_a144230d') }}</dt><dd>{{ $quote->valid_until->format('d/m/Y') }}</dd></div>@endif
        </dl>
        <ul class="mt-4 divide-y rounded-xl border text-sm dark:divide-slate-700 dark:border-slate-700">
            @foreach($quote->items as $item)
                <li class="grid gap-1 p-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                    <div class="min-w-0">
                        <strong class="block break-words">{{ $item->product_name_snapshot }}</strong>
                        <span>{{ \App\Support\NumberFormatter::quantity($item->transaction_quantity) }} {{ $item->transaction_unit_name_snapshot }} × {{ $money($item->unit_price) }}</span>
                    </div>
                    <strong class="break-words">{{ $money($item->line_total) }}</strong>
                </li>
            @endforeach
        </ul>
        <p class="mt-4 text-right text-lg font-black">{{ __('pos_quotations.grand_total') }} · {{ $money($quote->total_amount) }}</p>
        @if($quote->notes)<p class="mt-3 whitespace-pre-line break-words text-sm">{{ $quote->notes }}</p>@endif
    </x-card>

    <x-card :title="__('application.actions_c3cd636a')">
        <div @if($pending) wire:poll.5s="refreshPosDelivery" @endif role="status" class="mb-3 text-sm font-bold">
            {{ __('pos_quotations.delivery_status') }} · {{ __('pos_quotations.delivery_'.$delivery) }}
        </div>
        @if($delivery === 'failed' && (data_get($quote->whatsappText?->metadata, 'uncertain') || data_get($quote->whatsappPdf?->metadata, 'uncertain')))
            <p class="mb-3 text-sm text-amber-800 dark:text-amber-200">{{ __('pos_quotations.uncertain') }}</p>
        @endif
        @if (data_get($quote->whatsappPdf?->metadata, 'unsupported_document'))
            <p class="mb-3 text-sm text-amber-800 dark:text-amber-200">{{ __('pos_quotations.pdf_unsupported') }}</p>
        @endif
        @canany(['sms.send', 'sms.logs.view', 'sms.logs.retry'])
            @php($latestSms = $this->quotationSms)
            @php($smsPending = $latestSms && in_array($latestSms->status, ['queued', 'sending'], true))
            <div @if($smsPending) wire:poll.5s @endif role="status" class="mb-3 text-sm font-bold">
                {{ __('sms.status') }} · {{ __('sms.statuses.'.($latestSms?->status ?? 'none')) }}
                @if($latestSms?->failure_reason)<p class="mt-1 font-normal">{{ __('sms.reasons.'.$latestSms->failure_reason) }}</p>@endif
            </div>
            @error('sms_phone')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
        @endcanany
        <div class="grid gap-2">
            @if($open && !$pending && $user->can('quotations.send'))
                <button type="button" wire:click="openPosDelivery" wire:loading.attr="disabled" class="rounded-xl bg-emerald-700 px-3 py-2 font-bold text-white">{{ __($delivery === 'none' ? 'pos_quotations.send' : 'pos_quotations.resend') }}</button>
            @endif
            @if($open && !($smsPending ?? false) && $user->can('sms.send') && $user->can('quotations.send'))
                <button type="button" wire:click="openQuotationSms" wire:loading.attr="disabled" class="rounded-xl bg-blue-700 px-3 py-2 font-bold text-white">{{ __('sms.send') }}</button>
            @endif
            @if($open && ($latestSms ?? null)?->retryable())
                @can('sms.logs.retry')
                    <button type="button" wire:click="retryQuotationSms" wire:loading.attr="disabled" class="rounded-xl border px-3 py-2 font-bold">{{ __('sms.retry') }}</button>
                @endcan
            @endif
            @can('quotations.create')
                <button type="button" wire:click="duplicatePos" wire:loading.attr="disabled" class="rounded-xl border px-3 py-2 font-bold">{{ __('pos_quotations.duplicate') }}</button>
            @endcan
            @if($open && $user->can('quotations.convert') && $user->can('sales.create'))
                <a href="{{ route('pos.index', ['quotation' => $quote->id]) }}" wire:navigate class="rounded-xl border px-3 py-2 text-center font-bold">{{ __('pos_quotations.convert') }}</a>
            @endif
            @if($open && !$pending && $user->can('quotations.cancel'))
                <button type="button" x-data x-on:click="$dispatch('open-modal', 'cancel-pos-quotation')" class="rounded-xl border border-red-300 px-3 py-2 font-bold text-red-700 dark:text-red-300">{{ __('pos_quotations.cancel_action') }}</button>
            @endif
            @if($quote->convertedSale)
                <a href="{{ route('sales.show', $quote->convertedSale) }}" wire:navigate class="text-center font-bold text-build-orange">{{ $quote->convertedSale->sale_number }}</a>
            @endif
        </div>
    </x-card>
</div>

<x-modal centered name="quotation-delivery" maxWidth="lg" focusable>
    <section role="dialog" aria-modal="true" aria-labelledby="quotation-send-title" class="overflow-y-auto p-5">
        <h2 id="quotation-send-title" class="font-black">{{ __('pos_quotations.send') }} · {{ $quote->quotation_number }}</h2>
        <p class="mt-1 text-sm">+{{ $quote->recipient_phone }}</p>
        @include('livewire.quotations.send-format')
        @error('quotation')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
        @if($delivery === 'failed')<p class="mt-2 text-sm text-amber-800 dark:text-amber-200">{{ __('pos_quotations.uncertain') }}</p>@endif
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" x-on:click="$dispatch('close-modal', 'quotation-delivery')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.cancel') }}</button>
            @if($delivery === 'failed')
                <button type="button" wire:click="sendPos(true)" wire:loading.attr="disabled" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.retry') }}</button>
            @endif
            <button type="button" wire:click="sendPos" wire:loading.attr="disabled" class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-bold text-white">
                <span wire:loading.remove wire:target="sendPos">{{ __('pos_quotations.send') }}</span>
                <span wire:loading wire:target="sendPos">{{ __('pos_quotations.working') }}</span>
            </button>
        </div>
    </section>
</x-modal>

<x-modal centered name="cancel-pos-quotation" maxWidth="lg" focusable>
    <section role="dialog" aria-modal="true" aria-labelledby="quotation-cancel-title" class="overflow-y-auto p-5">
        <h2 id="quotation-cancel-title" class="font-black">{{ __('pos_quotations.cancel_title') }}</h2>
        <p class="mt-2 text-sm">{{ __('pos_quotations.cancel_confirmation') }}</p>
        @error('quotation')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" x-on:click="$dispatch('close-modal', 'cancel-pos-quotation')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('pos_quotations.cancel') }}</button>
            <button type="button" wire:click="cancelPos" wire:loading.attr="disabled" class="rounded-lg bg-red-700 px-3 py-2 text-sm font-bold text-white">{{ __('pos_quotations.cancel_action') }}</button>
        </div>
    </section>
</x-modal>

@if($user->can('sms.send') && $user->can('quotations.send'))
    @include('livewire.quotations.sms-modal')
@endif
