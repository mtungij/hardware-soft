<x-modal centered name="quotation-sms" maxWidth="lg" focusable>
    <section data-testid="quotation-sms-modal" role="dialog" aria-modal="true" aria-labelledby="quotation-sms-title" class="min-h-0 overflow-y-auto p-4 sm:p-5">
        <h2 id="quotation-sms-title" class="text-lg font-black">{{ __('sms.send') }}</h2>
        @php($preview = $sms_previews[$sms_mode] ?? null)
        @if($preview)
            <form wire:submit="sendQuotationSms" class="mt-3 space-y-3">
                <div class="rounded-lg bg-blue-50 p-3 text-sm text-blue-900 dark:bg-blue-950 dark:text-blue-100">
                    {{ __('sms.quote_total') }} <strong class="ml-1">{{ $preview['total'] }}</strong>
                </div>
                <label class="erp-label">{{ __('sms.phone') }}
                    <input type="tel" wire:model="sms_phone" autocomplete="off" maxlength="40" required class="erp-input mt-1" placeholder="+255712345678">
                </label>
                @error('sms_phone')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
                <label class="erp-label">{{ __('sms.mode') }}
                    <select wire:model.live="sms_mode" class="erp-input mt-1">
                        <option value="detailed">{{ __('sms.detailed') }}</option>
                        <option value="summary">{{ __('sms.summary') }}</option>
                    </select>
                </label>
                <div>
                    <p class="erp-label mb-1">{{ __('sms.message') }}</p>
                    <div data-testid="quotation-sms-preview" class="max-h-56 overflow-y-auto whitespace-pre-wrap break-words rounded-lg border bg-slate-50 p-3 text-sm dark:border-slate-700 dark:bg-slate-800">{{ $preview['message'] }}</div>
                    <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">{{ __('sms.count', $preview) }}</p>
                </div>
                @if($preview['segments'] > config('sms.max_segments'))<p role="alert" class="erp-error">{{ __('sms.message_limit', ['max' => config('sms.max_segments')]) }}</p>@endif
                @error('sms_message')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
                @error('quotation')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" x-on:click="$dispatch('close-modal', 'quotation-sms')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sms.cancel') }}</button>
                    <button type="submit" wire:loading.attr="disabled" @disabled($preview['segments'] > config('sms.max_segments')) class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-bold text-white disabled:opacity-50">
                        <span wire:loading.remove wire:target="sendQuotationSms">{{ __('sms.send') }}</span>
                        <span wire:loading wire:target="sendQuotationSms">{{ __('sms.sending_action') }}</span>
                    </button>
                </div>
            </form>
        @else
            @foreach($errors->all() as $message)<p role="alert" class="erp-error mt-2">{{ $message }}</p>@endforeach
            <div class="mt-4 flex justify-end"><button type="button" x-on:click="$dispatch('close-modal', 'quotation-sms')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sms.close') }}</button></div>
        @endif
    </section>
</x-modal>
