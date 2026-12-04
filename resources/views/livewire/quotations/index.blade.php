<?php

use App\Models\Quotation;
use App\Services\PosQuotationService;
use App\Services\Sms\SmsGatewayService;
use App\Support\AuthorizationScope;
use App\Support\BranchAccess;
use App\Support\NumberFormatter;
use App\Support\UiText;

use function Livewire\Volt\computed;
use function Livewire\Volt\layout;
use function Livewire\Volt\mount;
use function Livewire\Volt\state;
use function Livewire\Volt\updated;
use function Livewire\Volt\usesPagination;

layout('layouts.app');
usesPagination();
state(['status' => '', 'source' => '', 'search' => '', 'customer_id' => '', 'branch' => '', 'from' => '', 'until' => '', 'delivery' => '']);

mount(function () {
    $this->customer_id = (string) filter_var(request()->query('customer_id'), FILTER_VALIDATE_INT);
});

updated([
    'search' => fn () => $this->resetPage(),
    'status' => fn () => $this->resetPage(),
    'source' => fn () => $this->resetPage(),
    'branch' => fn () => $this->resetPage(),
    'from' => fn () => $this->resetPage(),
    'until' => fn () => $this->resetPage(),
    'delivery' => fn () => $this->resetPage(),
]);

$branches = computed(fn () => BranchAccess::branches(auth()->user())->orderBy('name')->get(['id', 'name']));

$quotations = computed(function () {
    $user = auth()->user();
    abort_unless($user->can('quotations.view'), 403);
    $query = app(PosQuotationService::class)->visible(Quotation::withoutGlobalScopes(), $user)
        ->select('quotations.*')
        ->with(['customer', 'branch', 'creator', 'whatsappText', 'whatsappPdf'])
        ->withCount('items');
    if ($user->canAny(['sms.send', 'sms.logs.view', 'sms.logs.retry'])) {
        $query->addSelect(['sms_status' => app(SmsGatewayService::class)->visible($user)
            ->select('status')->where('related_model_type', 'quotation')
            ->whereColumn('related_model_id', 'quotations.id')->latest('id')->limit(1)]);
    }
    if (AuthorizationScope::scopeFor($user, 'report_scope', AuthorizationScope::BRANCH) !== AuthorizationScope::COMPANY) {
        $query->where(fn ($docs) => $docs->where('source_type', 'pos')->orWhere('quotations.branch_id', $user->branch_id));
    }

    $phrase = is_string($this->search) ? trim($this->search) : '';
    $search = '%'.mb_substr($phrase, 0, 100).'%';
    $validDate = fn ($date) => validator(['value' => $date], ['value' => ['required', 'date_format:Y-m-d']])->passes();
    $open = ['draft', 'sent', 'accepted'];
    $expired = fn ($rows) => $rows->whereIn('quotations.status', $open)->where('valid_until', '<', today()->toDateString());
    $query->when($this->source, fn ($rows) => $rows->where('source_type', $this->source))
        ->when($this->branch, fn ($rows) => $rows->where('quotations.branch_id', $this->branch))
        ->when($this->customer_id, fn ($rows) => $rows->where('customer_id', $this->customer_id))
        ->when($validDate($this->from), fn ($rows) => $rows->where('quotation_date', '>=', $this->from))
        ->when($validDate($this->until), fn ($rows) => $rows->where('quotation_date', '<=', $this->until))
        ->when($phrase, fn ($rows) => $rows->where(fn ($fields) => $fields
            ->where('quotation_number', 'like', $search)->orWhere('customer_name_snapshot', 'like', $search)->orWhere('recipient_phone', 'like', $search)
            ->orWhereHas('customer', fn ($customer) => $customer->where(fn ($fields) => $fields->where('name', 'like', $search)->orWhere('phone', 'like', $search)))));
    if ($this->status === 'expired') {
        $query->where(fn ($rows) => $rows->where('quotations.status', 'expired')->orWhere($expired));
    } elseif (in_array($this->status, Quotation::STATUSES, true)) {
        $query->where('quotations.status', $this->status);
        if (in_array($this->status, $open, true)) {
            $query->where(fn ($rows) => $rows->whereNull('valid_until')->orWhere('valid_until', '>=', today()->toDateString()));
        }
    }

    if ($this->delivery) {
        $query->leftJoin('whatsapp_notifications as wt', 'wt.id', '=', 'quotations.whatsapp_text_id')
            ->leftJoin('whatsapp_notifications as wp', 'wp.id', '=', 'quotations.whatsapp_pdf_id')
            ->whereRaw("CASE
                WHEN wt.id IS NULL AND wp.id IS NULL THEN 'none'
                WHEN wt.status = 'sending' OR wp.status = 'sending' THEN 'sending'
                WHEN wt.status IN ('queued','pending') OR wp.status IN ('queued','pending') THEN 'pending'
                WHEN COALESCE(wt.status,'sent') = 'sent' AND COALESCE(wp.status,'sent') = 'sent' THEN 'sent'
                ELSE 'failed' END = ?", [$this->delivery]);
    }

    return $query->orderByDesc('quotation_date')->orderByDesc('quotations.id')->paginate(20);
});

?>
<div>
    <x-page-header :title="__('pos_quotations.title')" :breadcrumbs="['Dashboard' => route('dashboard'), __('pos_quotations.title') => null]">
        @can('quotations.create')
            <a href="{{ route('quotations.create', ['type' => 'quotation']) }}" wire:navigate class="rounded-xl bg-build-orange px-4 py-2 font-black text-white">{{ __('application.new_quotation_cb9d9eb8') }}</a>
            <a href="{{ route('quotations.create', ['type' => 'proforma']) }}" wire:navigate class="rounded-xl border px-4 py-2 font-bold">{{ __('application.new_proforma_1a9b994a') }}</a>
        @endcan
    </x-page-header>

    <x-card :title="__('pos_quotations.filters')">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="erp-label">{{ __('pos_quotations.history_search') }}<input wire:model.live.debounce.300ms="search" class="erp-input mt-1" maxlength="100"></label>
            <label class="erp-label">{{ __('application.branch_1627510b') }}
                <select wire:model.live="branch" class="erp-input mt-1"><option value="">{{ __('pos_quotations.all_branches') }}</option>@foreach($this->branches as $choice)<option value="{{ $choice->id }}">{{ $choice->name }}</option>@endforeach</select>
            </label>
            <label class="erp-label">{{ __('pos_quotations.date_from') }}<input type="date" wire:model.live="from" class="erp-input mt-1"></label>
            <label class="erp-label">{{ __('pos_quotations.date_to') }}<input type="date" wire:model.live="until" class="erp-input mt-1"></label>
            <label class="erp-label">{{ __('application.status_bae7d5be') }}
                <select wire:model.live="status" class="erp-input mt-1">
                    <option value="">{{ __('application.all_statuses_6405179d') }}</option>
                    @foreach(Quotation::STATUSES as $value)<option value="{{ $value }}">{{ $value === 'sent' ? __('pos_quotations.sent_or_issued') : UiText::label($value) }}</option>@endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('pos_quotations.delivery_status') }}
                <select wire:model.live="delivery" class="erp-input mt-1">
                    <option value="">{{ __('pos_quotations.all_delivery') }}</option>
                    @foreach(['none', 'pending', 'sending', 'sent', 'failed'] as $value)<option value="{{ $value }}">{{ __('pos_quotations.delivery_'.$value) }}</option>@endforeach
                </select>
            </label>
            <label class="erp-label">{{ __('application.source_6da13add') }}
                <select wire:model.live="source" class="erp-input mt-1">
                    <option value="">{{ __('application.all_sources_c0e8e58c') }}</option>
                    <option value="pos">POS</option>
                    <option value="staff_created">{{ __('application.created_by_staff_481df1bb') }}</option>
                    <option value="customer_request">{{ __('application.customer_request_98f75b67') }}</option>
                </select>
            </label>
        </div>
    </x-card>

    <div class="mt-4 grid gap-3 md:hidden">
        @forelse($this->quotations as $quote)
            <x-card wire:key="quote-card-{{ $quote->id }}">
                <div class="flex flex-wrap justify-between gap-2">
                    <a href="{{ route('quotations.show', $quote) }}" wire:navigate class="font-black text-build-orange">{{ $quote->quotation_number }}</a>
                    <strong>{{ $quote->currency_snapshot ?: 'TZS' }} {{ NumberFormatter::money($quote->total_amount) }}</strong>
                </div>
                <p class="mt-2 break-words text-sm">{{ $quote->customer_name_snapshot ?? $quote->customer?->displayName() ?? __('application.walk_in_customer_90cd7712') }} · {{ $quote->recipient_phone ?? $quote->customer?->phone }}</p>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ $quote->quotation_date->format('d/m/Y') }} · {{ $quote->branch?->name }} · {{ $quote->creator?->name }} · {{ __('pos_quotations.items') }} {{ $quote->items_count }}</p>
                <p class="mt-1 text-sm font-bold">{{ $quote->isPos() && $quote->effectiveStatus() === 'sent' ? __('pos_quotations.issued') : UiText::label($quote->effectiveStatus()) }} @if($quote->isPos()) · {{ __('pos_quotations.delivery_'.$quote->whatsappStatus()) }} @endif</p>
                @if($quote->isPos() && auth()->user()->canAny(['sms.send', 'sms.logs.view', 'sms.logs.retry']))
                    <p class="mt-1 text-sm">{{ __('sms.status') }} · {{ __('sms.statuses.'.($quote->sms_status ?? 'none')) }}</p>
                @endif
            </x-card>
        @empty
            <x-card>{{ __('application.no_documents_found_57263852') }}</x-card>
        @endforelse
    </div>

    <div class="mt-4 hidden md:block">
        <x-table :headers="[__('application.document_e214b8a2'), __('application.date_eb9a4bc1'), __('application.customer_0e85749a'), __('pos_quotations.phone'), __('application.branch_1627510b'), __('pos_quotations.items'), __('pos_quotations.grand_total'), __('pos_quotations.created_by'), __('application.status_bae7d5be'), __('pos_quotations.delivery_status')]">
            @forelse($this->quotations as $quote)
                <tr wire:key="quote-row-{{ $quote->id }}">
                    <td class="px-3 py-3"><a href="{{ route('quotations.show', $quote) }}" wire:navigate class="font-bold text-build-orange">{{ $quote->quotation_number }}</a><span class="block text-xs">{{ UiText::label($quote->document_type) }}</span></td>
                    <td class="px-3 py-3">{{ $quote->quotation_date->format('d/m/Y') }}</td>
                    <td class="break-words px-3 py-3">{{ $quote->customer_name_snapshot ?? $quote->customer?->displayName() ?? __('application.walk_in_customer_90cd7712') }}</td>
                    <td class="px-3 py-3">{{ $quote->recipient_phone ?? $quote->customer?->phone }}</td>
                    <td class="px-3 py-3">{{ $quote->branch?->name }}</td>
                    <td class="px-3 py-3">{{ $quote->items_count }}</td>
                    <td class="px-3 py-3">{{ $quote->currency_snapshot ?: 'TZS' }} {{ NumberFormatter::money($quote->total_amount) }}</td>
                    <td class="px-3 py-3">{{ $quote->creator?->name }}</td>
                    <td class="px-3 py-3">{{ $quote->isPos() && $quote->effectiveStatus() === 'sent' ? __('pos_quotations.issued') : UiText::label($quote->effectiveStatus()) }}</td>
                    <td class="px-3 py-3">{{ $quote->isPos() ? __('pos_quotations.delivery_'.$quote->whatsappStatus()) : '—' }}
                        @if($quote->isPos() && auth()->user()->canAny(['sms.send', 'sms.logs.view', 'sms.logs.retry']))
                            <span class="mt-1 block text-xs">{{ __('sms.status') }} · {{ __('sms.statuses.'.($quote->sms_status ?? 'none')) }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="10" class="p-6 text-center text-slate-500">{{ __('application.no_documents_found_57263852') }}</td></tr>
            @endforelse
        </x-table>
    </div>
    <div class="mt-4">{{ $this->quotations->links() }}</div>
</div>
