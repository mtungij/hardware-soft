<?php

use App\Models\SmsNotification;
use App\Services\Sms\SmsGatewayService;
use App\Support\BranchAccess;
use Illuminate\Support\Carbon;

use function Livewire\Volt\{computed, layout, state, updated, usesPagination};

layout('layouts.app');
usesPagination();
state(['from' => '', 'until' => '', 'branch' => '', 'phone' => '', 'type' => '', 'status' => '']);
state(['selected' => null])->locked();

updated([
    'from' => fn () => $this->resetPage(), 'until' => fn () => $this->resetPage(),
    'branch' => fn () => $this->resetPage(), 'phone' => fn () => $this->resetPage(),
    'type' => fn () => $this->resetPage(), 'status' => fn () => $this->resetPage(),
]);

$logs = computed(function () {
    $user = auth()->user();
    abort_unless($user->can('sms.logs.view'), 403);
    $date = fn ($value) => is_string($value) && validator(['date' => $value], ['date' => 'required|date_format:Y-m-d'])->passes();
    $phone = is_string($this->phone) ? preg_replace('/[^0-9]/', '', substr($this->phone, 0, 40)) : '';
    if (preg_match('/^0[67]/D', $phone)) {
        $phone = '255'.substr($phone, 1);
    }

    return app(SmsGatewayService::class)->visible($user)->with('branch:id,name')
        ->when($date($this->from), fn ($query) => $query->where('created_at', '>=', $this->from.' 00:00:00'))
        ->when($date($this->until), fn ($query) => $query->where('created_at', '<', Carbon::parse($this->until)->addDay()->startOfDay()))
        ->when(filter_var($this->branch, FILTER_VALIDATE_INT), fn ($query) => $query->where('branch_id', (int) $this->branch))
        ->when($phone !== '', fn ($query) => $query->where('recipient_phone', 'like', '%'.$phone.'%'))
        ->when(in_array($this->type, SmsNotification::TYPES, true), fn ($query) => $query->where('notification_type', $this->type))
        ->when(in_array($this->status, SmsNotification::STATUSES, true), fn ($query) => $query->where('status', $this->status))
        ->latest('created_at')->latest('id')->simplePaginate(20);
});

$branches = computed(fn () => BranchAccess::branches(auth()->user())->orderBy('name')->get(['id', 'name']));

$detail = computed(function () {
    abort_unless(auth()->user()->can('sms.logs.view'), 403);

    return $this->selected ? app(SmsGatewayService::class)->visible(auth()->user())->with('branch:id,name')->findOrFail($this->selected) : null;
});

$viewDetails = function (int $id, SmsGatewayService $gateway) {
    abort_unless(auth()->user()->can('sms.logs.view'), 403);
    $record = $gateway->visible(auth()->user())->find($id);
    abort_unless($record, 404);
    $this->selected = $record->id;
    unset($this->detail);
    $this->resetErrorBag('sms_phone');
    $this->dispatch('open-modal', 'sms-log-detail');
};

$retrySms = function (SmsGatewayService $gateway) {
    abort_unless(auth()->user()->can('sms.logs.view') && $this->selected, 403);
    $gateway->retry(auth()->user(), $this->selected);
    unset($this->detail, $this->logs);
};
?>
<div>
    <x-page-header :title="__('sms.logs')" :description="__('sms.acceptance_note')" :breadcrumbs="['Dashboard' => route('dashboard'), __('sms.logs') => null]">
        @can('sms.settings.view')
            <a wire:navigate href="{{ route('settings.sms') }}" class="rounded-xl border px-4 py-2 text-sm font-bold">{{ __('sms.settings') }}</a>
        @endcan
    </x-page-header>
    <x-card>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
            <label class="erp-label min-w-0">{{ __('sms.from') }}<input type="date" wire:model.live="from" class="erp-input mt-1 min-w-0"></label>
            <label class="erp-label min-w-0">{{ __('sms.until') }}<input type="date" wire:model.live="until" class="erp-input mt-1 min-w-0"></label>
            <label class="erp-label">{{ __('sms.branch') }}
                <select wire:model.live="branch" class="erp-input mt-1"><option value="">{{ __('sms.all') }}</option>
                    @foreach($this->branches as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('sms.phone') }}<input type="tel" wire:model.live.debounce.350ms="phone" class="erp-input mt-1" maxlength="40"></label>
            <label class="erp-label">{{ __('sms.type') }}
                <select wire:model.live="type" class="erp-input mt-1"><option value="">{{ __('sms.all') }}</option>
                    @foreach(SmsNotification::TYPES as $option)<option value="{{ $option }}">{{ __('sms.types.'.$option) }}</option>@endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('sms.status') }}
                <select wire:model.live="status" class="erp-input mt-1"><option value="">{{ __('sms.all') }}</option>
                    @foreach(SmsNotification::STATUSES as $option)<option value="{{ $option }}">{{ __('sms.statuses.'.$option) }}</option>@endforeach
                </select>
            </label>
        </div>
    </x-card>

    <div class="mt-4 min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900">
        @php($columns = ['date', 'recipient', 'type', 'message', 'branch', 'status', 'attempts', 'sent_at', 'failure'])
        <table data-testid="sms-log-table" class="block w-full text-left text-sm xl:table xl:table-fixed">
            <thead class="hidden bg-slate-50 text-xs dark:bg-slate-800 xl:table-header-group">
                <tr>
                    @php($columnWidths = ['w-[10%]', 'w-[13%]', 'w-[8%]', 'w-[17%]', 'w-[8%]', 'w-[11%]', 'w-[7%]', 'w-[10%]', 'w-[8%]'])
                    @foreach($columns as $index => $column)
                        <th scope="col" class="break-words p-2 {{ $columnWidths[$index] }}">{{ __('sms.'.$column) }}</th>
                    @endforeach
                    <th scope="col" class="w-[8%] p-2"><span class="sr-only">{{ __('sms.details') }}</span></th>
                </tr>
            </thead>
            <tbody class="block divide-y divide-slate-200 dark:divide-slate-700 xl:table-row-group">
                @forelse($this->logs as $log)
                    @php($values = [$log->created_at->format('d/m/Y H:i'), $log->recipient_phone, __('sms.types.'.$log->notification_type), \Illuminate\Support\Str::limit($log->message, 75), $log->branch?->name ?? '—', __('sms.statuses.'.$log->status), $log->attempts, $log->sent_at?->format('d/m/Y H:i') ?? '—', $log->failure_reason ? __('sms.reasons.'.$log->failure_reason) : '—'])
                    <tr wire:key="sms-log-{{ $log->id }}" class="block p-3 xl:table-row xl:p-0">
                        @foreach($values as $index => $value)
                            <td class="grid min-w-0 grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-2 py-1.5 xl:table-cell xl:p-2">
                                <span class="text-xs font-semibold text-slate-600 dark:text-slate-300 xl:hidden">{{ __('sms.'.$columns[$index]) }}</span>
                                <span class="min-w-0 break-words {{ $columns[$index] === 'status' ? 'font-bold' : '' }}">{{ $value }}</span>
                            </td>
                        @endforeach
                        <td class="block pt-2 xl:table-cell xl:p-2">
                            <button type="button" wire:click="viewDetails({{ $log->id }})" wire:loading.attr="disabled" class="break-words text-sm font-bold text-blue-700 dark:text-blue-300">{{ __('sms.details') }}</button>
                        </td>
                    </tr>
                @empty
                    <tr class="block xl:table-row"><td colspan="10" class="block p-5 text-center xl:table-cell">{{ __('sms.no_logs') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $this->logs->links() }}</div>

    <x-modal centered name="sms-log-detail" maxWidth="lg" focusable>
        <section class="overflow-y-auto p-5" role="dialog" aria-modal="true" aria-labelledby="sms-details-title">
            <h2 id="sms-details-title" class="font-black">{{ __('sms.details') }}</h2>
            @if($log = $this->detail)
                <div @if(in_array($log->status, ['queued', 'sending'], true)) wire:poll.3s @endif>
                    <dl class="my-3 grid gap-2 text-sm sm:grid-cols-2">
                        <div><dt>{{ __('sms.recipient') }}</dt><dd class="font-bold">{{ $log->recipient_phone }}</dd></div>
                        <div><dt>{{ __('sms.status') }}</dt><dd class="font-bold">{{ __('sms.statuses.'.$log->status) }}</dd></div>
                        <div><dt>{{ __('sms.attempts') }}</dt><dd class="font-bold">{{ $log->attempts }}</dd></div>
                        @if($log->provider_http_status)<div><dt>{{ __('sms.http_status') }}</dt><dd class="font-bold">{{ $log->provider_http_status }}</dd></div>@endif
                        @if($log->failure_reason)<div><dt>{{ __('sms.failure') }}</dt><dd class="font-bold">{{ __('sms.reasons.'.$log->failure_reason) }}</dd></div>@endif
                    </dl>
                    <div class="whitespace-pre-wrap break-words rounded-lg bg-slate-100 p-3 text-sm dark:bg-slate-800">{{ $log->message }}</div>
                </div>
            @endif
            @error('sms_phone')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
            @error('sms_message')<p role="alert" class="erp-error">{{ $message }}</p>@enderror
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="button" x-on:click="$dispatch('close-modal', 'sms-log-detail')" class="rounded-lg border px-3 py-2 text-sm font-bold">{{ __('sms.close') }}</button>
                @if(isset($log) && $log?->retryable())
                    @can('sms.logs.retry')
                        <button type="button" wire:click="retrySms" wire:loading.attr="disabled" class="rounded-lg bg-blue-700 px-3 py-2 text-sm font-bold text-white">{{ __('sms.retry') }}</button>
                    @endcan
                @endif
            </div>
        </section>
    </x-modal>
</div>
