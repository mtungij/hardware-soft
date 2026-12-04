<?php

use App\Services\Sms\SmsGatewayService;
use App\Services\Sms\SmsMessageFormatter;
use App\Services\Sms\SmsSegments;

use function Livewire\Volt\{computed, layout, mount, state};

layout('layouts.app');

state(['sms_phone' => '', 'sms_message' => '']);
state(['test_key' => '', 'test_id' => null])->locked();

$settings = computed(function () {
    abort_unless(auth()->user()->company_id && auth()->user()->can('sms.settings.view'), 403);

    return app(SmsGatewayService::class)->setting(auth()->user()->company_id);
});

mount(function (SmsMessageFormatter $formatter) {
    $user = auth()->user();
    abort_unless($user->company_id && $user->can('sms.settings.view'), 403);
    $this->test_key = (string) str()->uuid();
    $this->sms_message = $formatter->test($user->company, $this->settings?->default_language ?? 'sw');
});

$testStatus = computed(fn () => $this->test_id && auth()->user()->can('sms.test')
    ? app(SmsGatewayService::class)->visible(auth()->user())->where('user_id', auth()->id())->where('notification_type', 'test')->find($this->test_id)
    : null);

$sendTest = function (SmsGatewayService $gateway) {
    $user = auth()->user();
    abort_unless($user->can('sms.settings.view') && $user->can('sms.test'), 403);
    $this->validate(['sms_phone' => 'required|string|max:40', 'sms_message' => 'required|string|max:1600']);
    if ($this->testStatus && in_array($this->testStatus->status, ['queued', 'sending'], true)) {
        return;
    }
    $record = $gateway->queue($user, $user->branch_id, $this->sms_phone, $this->sms_message, 'test', $this->test_key);
    $this->test_id = $record->id;
    $this->test_key = (string) str()->uuid();
    unset($this->testStatus);
};
?>
<div>
    <x-page-header :title="__('sms.settings')" :description="__('sms.section')" :breadcrumbs="['Dashboard' => route('dashboard'), __('sms.settings') => null]">
        @can('sms.logs.view')
            <a wire:navigate href="{{ route('settings.sms.logs') }}" class="rounded-xl border px-4 py-2 text-sm font-bold">{{ __('sms.logs') }}</a>
        @endcan
    </x-page-header>
    @if(session('sms_feedback'))<p role="status" class="mb-4 rounded-xl bg-emerald-50 p-3 text-sm font-semibold text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('sms_feedback') }}</p>@endif
    @php($setting = $this->settings)
    <div class="grid min-w-0 items-start gap-4 xl:grid-cols-2">
        <x-card :title="__('sms.provider')">
            <div class="mb-5 flex flex-wrap items-center gap-2">
                <strong>Kadolab SMS Gateway</strong>
                <span data-testid="sms-token-state" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200">{{ __($setting?->configured() ? 'sms.configured' : 'sms.not_configured') }}</span>
            </div>
            @can('sms.settings.manage')
                <form method="post" action="{{ route('settings.sms.update') }}" autocomplete="off" class="space-y-4">
                    @csrf
                    <label class="flex items-center gap-2 text-sm font-bold">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $setting?->enabled)) class="rounded text-blue-700">
                        {{ __('sms.enable') }}
                    </label>
                    <div>
                        <label for="sms-api-token" class="erp-label">{{ __('sms.token') }}</label>
                        <input id="sms-api-token" name="sms_api_token" type="password" autocomplete="new-password" class="erp-input mt-1" maxlength="4096">
                        @error('sms_api_token')<p class="erp-error">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">{{ __('sms.token_hint') }}</p>
                    </div>
                    <label class="erp-label">{{ __('sms.language') }}
                        <select name="default_language" class="erp-input mt-1">
                            <option value="sw" @selected(old('default_language', $setting?->default_language ?? 'sw') === 'sw')>Kiswahili</option>
                            <option value="en" @selected(old('default_language', $setting?->default_language) === 'en')>English</option>
                        </select>
                    </label>
                    @error('default_language')<p class="erp-error">{{ $message }}</p>@enderror
                    <label class="erp-label">{{ __('sms.signature') }}
                        <input name="message_signature" value="{{ old('message_signature', $setting?->message_signature) }}" class="erp-input mt-1" maxlength="120">
                    </label>
                    @error('message_signature')<p class="erp-error">{{ $message }}</p>@enderror
                    <div class="flex flex-wrap gap-2">
                        <button class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white">{{ __('sms.save') }}</button>
                        @if($setting?->configured())
                            <button type="button" x-data x-on:click="$dispatch('open-modal', 'remove-sms-token')" class="rounded-lg border border-red-300 px-4 py-2 text-sm font-bold text-red-700 dark:text-red-200">{{ __('sms.remove_token') }}</button>
                        @endif
                    </div>
                </form>
            @else
                <dl class="grid gap-3 text-sm">
                    <div><dt>{{ __('sms.status') }}</dt><dd class="font-bold">{{ $setting?->ready() ? __('sms.configured') : __('sms.unavailable') }}</dd></div>
                    <div><dt>{{ __('sms.language') }}</dt><dd class="font-bold">{{ $setting?->default_language === 'en' ? 'English' : 'Kiswahili' }}</dd></div>
                    <div><dt>{{ __('sms.signature') }}</dt><dd class="break-words font-bold">{{ $setting?->message_signature ?: '—' }}</dd></div>
                </dl>
            @endcan
        </x-card>

        @can('sms.test')
            <x-card :title="__('sms.test')">
                <form wire:submit="sendTest" class="space-y-4">
                    <label class="erp-label">{{ __('sms.phone') }}
                        <input type="tel" wire:model="sms_phone" class="erp-input mt-1" autocomplete="off" maxlength="40" placeholder="+255712345678" required>
                    </label>
                    @error('sms_phone')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
                    <label class="erp-label">{{ __('sms.message') }}
                        <textarea wire:model.live.debounce.300ms="sms_message" rows="4" maxlength="1600" class="erp-input mt-1" required></textarea>
                    </label>
                    <p class="text-xs text-slate-600 dark:text-slate-300">{{ __('sms.count', SmsSegments::count(mb_substr(trim((string) $sms_message), 0, 1600))) }}</p>
                    @error('sms_message')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
                    @if(!$setting?->ready())<p class="text-sm text-amber-800 dark:text-amber-200">{{ __('sms.unavailable') }}</p>@endif
                    @php($test = $this->testStatus)
                    @php($pending = $test && in_array($test->status, ['queued', 'sending'], true))
                    @if($test)
                        <p @if($pending) wire:poll.3s @endif role="status" class="text-sm font-semibold">
                            {{ __('sms.statuses.'.$test->status) }}
                            @if($test->failure_reason) · {{ __('sms.reasons.'.$test->failure_reason) }} @endif
                        </p>
                    @endif
                    <button type="submit" wire:loading.attr="disabled" wire:target="sendTest" @disabled(!$setting?->ready() || $pending) class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50">
                        <span wire:loading.remove wire:target="sendTest">{{ __('sms.send_test') }}</span>
                        <span wire:loading wire:target="sendTest">{{ __('sms.sending_action') }}</span>
                    </button>
                </form>
            </x-card>
        @endcan
    </div>

    @can('sms.settings.manage')
        <x-modal centered name="remove-sms-token" maxWidth="md" focusable>
            <form method="post" action="{{ route('settings.sms.token.destroy') }}" class="space-y-4 p-5" role="dialog" aria-modal="true" aria-label="{{ __('sms.remove_token') }}">
                @csrf
                @method('DELETE')
                <h2 class="text-lg font-bold">{{ __('sms.remove_token') }}</h2>
                <p class="text-sm">{{ __('sms.remove_confirm') }}</p>
                <input type="hidden" name="confirm_removal" value="1">
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" x-on:click="$dispatch('close-modal', 'remove-sms-token')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sms.cancel') }}</button>
                    <button class="rounded-lg bg-red-700 px-3 py-2 text-sm font-bold text-white">{{ __('sms.remove_token') }}</button>
                </div>
            </form>
        </x-modal>
    @endcan
</div>
