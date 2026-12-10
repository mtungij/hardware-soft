<x-modal name="pos-material-deposit" maxWidth="lg" :close-on-backdrop="false" centered>
    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4 dark:border-slate-700">
        <h2 class="text-lg font-black">{{ __('customer_material_accounts.pos_deposit') }}</h2>
        <button type="button" x-on:click="$dispatch('close-modal', 'pos-material-deposit')" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-bold dark:border-slate-700">{{ __('customer_material_accounts.close_deposit') }}</button>
    </div>
    @if ($material_deposit_receipt)
        <div class="space-y-4 overflow-y-auto p-5">
            <p role="status" class="font-bold text-emerald-700 dark:text-emerald-300">{{ __('customer_material_accounts.deposit_recorded', ['reference' => $material_deposit_receipt['reference']]) }}</p>
            <p>{{ __('customer_material_accounts.summary.funded_balance') }}
                <strong>TZS {{ \App\Support\NumberFormatter::money($material_deposit_receipt['balance']) }}</strong>
            </p>
            @can('customer_material_accounts.view')
                <a href="{{ route('customer-material-accounts.deposit-receipt', $material_deposit_receipt['id']) }}" target="_blank" rel="noopener" class="inline-flex rounded-lg border border-slate-200 px-3 py-2 text-sm font-bold text-build-orange dark:border-slate-700">{{ __('customer_material_accounts.view_deposit_receipt') }}</a>
            @endcan
        </div>
    @elseif ($material_deposit_key)
        @php
            $selectedId = filter_var($material_deposit_account_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $selected = $selectedId
                ? $this->materialDepositAccounts()->with('customer:id,name')->find($selectedId)
                : null;
        @endphp
        <form wire:submit="recordMaterialDeposit" class="space-y-4 overflow-y-auto p-5">
            <label class="erp-label">{{ __('customer_material_accounts.search_deposit_customer') }}
                <input type="search" wire:model.live.debounce.300ms="material_deposit_search" maxlength="100" class="erp-input mt-1">
            </label>
            <label class="erp-label">{{ __('customer_material_accounts.select_deposit_account') }}
                <select wire:model.live="material_deposit_account_id" class="erp-input mt-1" required>
                    <option value="">{{ __('customer_material_accounts.select_deposit_account') }}</option>
                    @foreach ($this->materialDepositMatches as $account)
                        <option value="{{ $account->id }}">{{ $account->customer->name }} · {{ $account->project_name }} · {{ $account->reference_number }}</option>
                    @endforeach
                    @if ($selected && ! $this->materialDepositMatches->contains($selected->id))
                        <option value="{{ $selected->id }}">{{ $selected->customer->name }} · {{ $selected->project_name }} · {{ $selected->reference_number }}</option>
                    @endif
                </select>
            </label>
            @error('material_deposit_account_id') <p class="erp-error" role="alert">{{ $message }}</p> @enderror
            @if ($selected)
                <p class="rounded-lg bg-slate-100 p-3 text-sm dark:bg-slate-800">{{ __('customer_material_accounts.summary.funded_balance') }}
                    <strong>TZS {{ \App\Support\NumberFormatter::money($selected->availableFundedBalance()) }}</strong>
                </p>
            @endif
            <label class="erp-label">{{ __('application.amount_43dc8532') }}
                <input type="number" inputmode="decimal" min="0.01" step="0.01" wire:model="material_deposit_amount" class="erp-input mt-1" required>
            </label>
            @error('material_deposit_amount') <p class="erp-error" role="alert">{{ $message }}</p> @enderror
            <label class="erp-label">{{ __('application.payment_method_f383f6a2') }}
                <select wire:model="material_deposit_method" class="erp-input mt-1" required>
                    <option value="">{{ __('application.payment_method_f383f6a2') }}</option>
                    <x-payment-method-options :branch-id="(int) $branch_id" />
                </select>
            </label>
            @error('material_deposit_method') <p class="erp-error" role="alert">{{ $message }}</p> @enderror
            <x-form-input :label="__('application.payment_reference_80e69501')" name="material_deposit_reference" wire:model="material_deposit_reference" maxlength="255" />
            <label class="erp-label">{{ __('application.notes_70440046') }}
                <textarea wire:model="material_deposit_notes" maxlength="1000" class="erp-input mt-1" rows="3"></textarea>
            </label>
            @error('material_deposit_notes') <p class="erp-error" role="alert">{{ $message }}</p> @enderror
            @error('material_deposit') <p class="erp-error" role="alert">{{ $message }}</p> @enderror
            <button type="submit" wire:loading.attr="disabled" wire:target="recordMaterialDeposit" class="rounded-lg bg-build-orange px-4 py-2 text-sm font-bold text-white disabled:opacity-60">{{ __('customer_material_accounts.confirm_deposit') }}</button>
        </form>
    @endif
</x-modal>
