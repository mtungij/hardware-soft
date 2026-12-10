<?php

use App\Models\CashbookSession;
use App\Models\PaymentMethod;
use App\Services\CashbookTransactions;
use App\Support\BranchAccess;
use App\Support\NumberFormatter;
use Livewire\WithPagination;

use function Livewire\Volt\layout;
use function Livewire\Volt\mount;
use function Livewire\Volt\state;
use function Livewire\Volt\updated;
use function Livewire\Volt\uses;

layout('layouts.app');
uses([WithPagination::class]);
state(['branch_id' => '', 'date_from' => '', 'date_to' => '', 'payment_method' => '']);

mount(function () {
    $actor = auth()->user();
    $this->branch_id = BranchAccess::restricted($actor) ? (string) $actor->branch_id : '';
    $this->date_from = now()->startOfMonth()->toDateString();
    $this->date_to = today()->toDateString();
});

$resetCashbookPages = function () {
    $this->resetPage('cashbookEntries');
    $this->resetPage('cashbookSessions');
};
updated(array_fill_keys(['branch_id', 'date_from', 'date_to', 'payment_method'], $resetCashbookPages));

?>

<div>
    @php
        $actor = auth()->user();
        abort_unless($actor?->company_id && $actor->can('accounting.cashflow'), 403);
        $ledger = app(CashbookTransactions::class);
        $valid = validator([
            'branch_id' => $branch_id ?: null, 'date_from' => $date_from ?: null,
            'date_to' => $date_to ?: null, 'payment_method' => $payment_method ?: null,
        ], [
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', 'string', 'max:30'],
        ]);
        $money = fn ($amount) => 'TZS '.NumberFormatter::money($amount);
    @endphp

    <x-page-header title="{{ __('application.cashbook_report_e9f0cb72') }}" description="{{ __('cashbook.report_description') }}" :breadcrumbs="['Dashboard' => route('dashboard'), 'Reports' => null, 'Cashbook' => null]">
        @if ($valid->passes())
            <x-export-actions export="reports.cashbook" :params="compact('branch_id', 'date_from', 'date_to', 'payment_method')" />
        @endif
    </x-page-header>

    <x-card>
        <div class="grid gap-3 md:grid-cols-4">
            <label class="erp-label">{{ __('application.branch_1627510b') }}
                <select wire:model.live="branch_id" class="erp-input mt-1" @disabled(BranchAccess::restricted($actor))>
                    <option value="">{{ __('application.all_branches_25c23746') }}</option>
                    @foreach (BranchAccess::branches($actor)->orderBy('name')->get(['id', 'name']) as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('cashbook.date_from') }}<input wire:model.live="date_from" type="date" class="erp-input mt-1"></label>
            <label class="erp-label">{{ __('cashbook.date_to') }}<input wire:model.live="date_to" type="date" class="erp-input mt-1"></label>
            <label class="erp-label">{{ __('application.payment_method_f383f6a2') }}
                <select wire:model.live="payment_method" class="erp-input mt-1">
                    <option value="">{{ __('cashbook.all_methods') }}</option>
                    <optgroup label="{{ __('cashbook.payment_types') }}">
                        @foreach (PaymentMethod::TYPES as $type)
                            <option value="{{ $type }}">{{ \App\Support\UiText::label($type) }}</option>
                        @endforeach
                    </optgroup>
                    <optgroup label="{{ __('cashbook.registered_methods') }}">
                        @foreach ($ledger->paymentOptions($actor, (int) $branch_id ?: null) as $id => $name)
                            <option value="method:{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </optgroup>
                </select>
            </label>
        </div>
    </x-card>

    @if ($valid->fails())
        <p role="alert" class="erp-error mt-4">{{ $valid->errors()->first() }}</p>
    @else
        @php
            $branch = BranchAccess::resolve($actor, (int) $branch_id ?: null);
            $movements = $ledger->query($actor, $branch, $date_from ?: null, $date_to ?: null, $payment_method ?: '');
            $summary = $ledger->summary($actor, $branch, $date_from ?: null, $payment_method ?: '', $movements);
            $entries = $ledger->ordered($movements)->paginate(25, pageName: 'cashbookEntries');
            $sessions = CashbookSession::query()->where('company_id', $actor->company_id)->with('branch')
                ->when($branch, fn ($query) => $query->where('branch_id', $branch))
                ->when($date_from, fn ($query) => $query->where('session_date', '>=', $date_from))
                ->when($date_to, fn ($query) => $query->where('session_date', '<=', $date_to))
                ->orderByDesc('session_date')->orderByDesc('id')->paginate(12, pageName: 'cashbookSessions');
        @endphp
        <div class="mt-4 grid gap-4 sm:grid-cols-4">
            @foreach (['opening', 'cash_in', 'cash_out', 'closing'] as $metric)
                <x-card><p class="text-sm text-slate-500">{{ __('cashbook.'.$metric) }}</p><p class="text-xl font-black" data-cashbook-total="{{ $metric }}">{{ $money($summary[$metric]) }}</p></x-card>
            @endforeach
        </div>
        <x-card class="mt-4" :title="__('cashbook.transactions')">
            <x-table :headers="[__('application.date_eb9a4bc1'), __('application.reference_db1c7845'), __('cashbook.source'), __('cashbook.party'), __('application.notes_9c3befe7'), __('application.payment_method_f383f6a2'), __('application.branch_1627510b'), __('cashbook.cash_in'), __('cashbook.cash_out')]">
                @forelse ($entries as $entry)
                    <tr>
                        <td class="whitespace-nowrap px-4 py-3">{{ \Illuminate\Support\Carbon::parse($entry->transaction_date)->toDateString() }}</td>
                        <td class="px-4 py-3">{{ $entry->reference ?: '–' }}</td>
                        <td class="px-4 py-3">{{ __('cashbook.sources.'.$entry->source) }}</td>
                        <td class="px-4 py-3">{{ $entry->party ?: '–' }}</td>
                        <td class="min-w-40 whitespace-pre-wrap break-words px-4 py-3">{{ $entry->notes }}</td>
                        <td class="px-4 py-3">{{ CashbookTransactions::paymentLabel($entry) }}</td>
                        <td class="px-4 py-3">{{ $entry->branch_name }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">{{ $entry->cash_in > 0 ? $money($entry->cash_in) : '–' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">{{ $entry->cash_out > 0 ? $money($entry->cash_out) : '–' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-4 py-8 text-center text-slate-500">{{ __('application.no_records_found_7cd1d44b') }}</td></tr>
                @endforelse
            </x-table>
            <div class="mt-4 print:hidden">{{ $entries->links() }}</div>
        </x-card>

        <x-card class="mt-4" :title="__('cashbook.drawer_sessions')">
            <x-table :headers="[__('application.date_eb9a4bc1'), __('application.branch_1627510b'), __('application.opening_56e44065'), __('cashbook.cash_in'), __('cashbook.cash_out'), __('application.expected_6ac87f34'), __('application.actual_7bb2ee60'), __('application.difference_b16f1f66')]">
                @foreach ($sessions as $session)
                    <tr>
                        <td class="px-4 py-3">{{ $session->session_date->toDateString() }}</td>
                        <td class="px-4 py-3">{{ $session->branch?->name }}</td>
                        @foreach (['opening_cash', 'cash_in', 'cash_out', 'expected_cash', 'actual_cash', 'difference'] as $field)
                            <td class="whitespace-nowrap px-4 py-3 text-right">{{ $session->{$field} === null ? '–' : $money($session->{$field}) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </x-table>
            <div class="mt-4 print:hidden">{{ $sessions->links() }}</div>
        </x-card>
    @endif
</div>
