<?php

use App\Models\Company;
use App\Support\QuotationTemplateRegistry;

use function Livewire\Volt\computed;
use function Livewire\Volt\layout;
use function Livewire\Volt\state;

layout('layouts.app');
state(['confirmation' => ''])->locked();

$company = computed(fn () => Company::findOrFail(auth()->user()->company_id));
$setDefault = function (string $key): void {
    $user = auth()->user();
    abort_unless($user && $user->company_id && $user->can('company-settings.update'), 403);
    $template = QuotationTemplateRegistry::require($key);
    Company::findOrFail($user->company_id)->update(['quotation_template_key' => $template['key']]);
    unset($this->company);
    $this->confirmation = __('quotation_document.default_saved', ['template' => $template['name']]);
};
?>
<div>
    <x-page-header :title="__('quotation_document.edition')" :description="__('quotation_document.intro')"
        :breadcrumbs="[__('application.settings_c7f73bb5') => route('settings.index'), __('quotation_document.edition') => null]" />
    @php($current = QuotationTemplateRegistry::saved($this->company->quotation_template_key))
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 dark:border-slate-700 dark:bg-navy-950">
        <strong class="min-w-0 break-words text-sm">{{ $this->company->company_name }}</strong>
        <p class="text-sm text-slate-600 dark:text-slate-300">{{ __('quotation_document.selected') }} <strong class="ml-1">{{ $current['name'] }}</strong></p>
    </div>
    @if ($confirmation)<p role="status" class="mb-4 text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ $confirmation }}</p>@endif
    @error('quotation_template_key')<p role="alert" class="mb-4 text-red-600">{{ $message }}</p>@enderror
    <div class="grid auto-rows-fr grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
        @foreach (QuotationTemplateRegistry::all() as $template)
            @php($selected = $current['key'] === $template['key'])
            @php($preview = route('settings.quotation-templates.preview', $template['key']))
            <article wire:key="template-{{ $template['key'] }}" data-template="{{ $template['key'] }}"
                @class(['flex min-w-0 flex-col overflow-hidden rounded-2xl border bg-white shadow-sm dark:bg-navy-950',
                    'border-build-orange ring-1 ring-build-orange' => $selected, 'border-slate-200 dark:border-slate-700' => !$selected])>
                <a href="{{ $preview }}" target="_blank" rel="noopener" aria-label="{{ __('quotation_document.preview') }} {{ $template['name'] }}"
                    class="relative block overflow-hidden bg-slate-100 px-3 pt-4 dark:bg-slate-800">
                    <div class="mx-auto h-[25rem] max-w-[18rem] overflow-hidden rounded-t-lg border border-slate-200 bg-white shadow-sm dark:border-slate-600">
                        <iframe title="{{ $template['name'] }} · {{ __('quotation_document.sample') }}" loading="lazy" sandbox="allow-same-origin" aria-hidden="true" tabindex="-1"
                            src="{{ route('settings.quotation-templates.preview', ['template' => $template['key'], 'card' => 1]) }}"
                            class="pointer-events-none h-full w-full border-0 bg-white"></iframe>
                    </div>
                </a>
                <div class="flex flex-1 flex-col p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <h2 class="text-base font-black">{{ $template['name'] }}</h2>
                        @if ($selected)<span class="badge-success">{{ __('quotation_document.selected') }}</span>@endif
                    </div>
                    <p class="mb-4 mt-2 flex-1 text-sm text-slate-600 dark:text-slate-300">{{ $template['description'] }}</p>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ $preview }}" target="_blank" rel="noopener" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-bold dark:border-slate-700">{{ __('quotation_document.preview') }}</a>
                        @unless ($selected)
                            <button type="button" wire:click="setDefault('{{ $template['key'] }}')" wire:loading.attr="disabled" wire:target="setDefault"
                                class="rounded-lg bg-build-orange px-3 py-2 text-sm font-bold text-white disabled:opacity-50">{{ __('quotation_document.set_default') }}</button>
                        @endunless
                    </div>
                </div>
            </article>
        @endforeach
    </div>
</div>
