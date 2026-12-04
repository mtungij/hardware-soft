<label class="erp-label mt-4">
    {{ __('pos_quotations.send_format') }}
    <select wire:model="quote_format" class="erp-input mt-1">
        @if(config('gowa.quotation_documents'))
            <option value="both">{{ __('pos_quotations.both') }}</option>
            <option value="pdf">{{ __('pos_quotations.pdf') }}</option>
        @endif
        <option value="text">{{ __('pos_quotations.text') }}</option>
    </select>
</label>
@if (!config('gowa.quotation_documents'))
    <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ __('pos_quotations.pdf_unsupported') }}</p>
@endif
@error('quote_format')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
