<?php

use App\Models\Sale;
use App\Support\InventorySettings;
use App\Support\SaleReceiptAccess;

use function Livewire\Volt\hydrate;
use function Livewire\Volt\layout;
use function Livewire\Volt\mount;
use function Livewire\Volt\state;

layout('layouts.print');

state(['sale' => null, 'settings' => null, 'checkoutReceipt' => false])->locked();

hydrate(function () {
    SaleReceiptAccess::authorize(auth()->user(), $this->sale, $this->checkoutReceipt);
});

mount(function (Sale $sale) {
    $this->checkoutReceipt = request()->routeIs('sales.receipt.checkout');
    SaleReceiptAccess::authorize(auth()->user(), $sale, $this->checkoutReceipt);
    $this->sale = $sale->load([
        'customer',
        'company',
        'createdBy',
        'soldBy',
        'items' => fn ($items) => $items->withHistoricalProductName(),
        'items.product.sellingUnit',
        'items.product.unit',
        'items.product.size',
        'items.productSize',
        'items.sellingUnit',
        'items.stockLocation',
        'checkoutPayments',
        'sourceOrder',
    ]);
    $this->settings = InventorySettings::forCompany($sale->company_id);
});

?>

@php
    $paperSize = InventorySettings::receiptPaperSize($settings, request()->query('paper'));
    $customerName = $sale->temporary_customer_name ?: $sale->customer?->name ?: 'Walk-in Customer';
    $footerMessage = $settings?->receipt_footer_message;
    $receiptRoute = $checkoutReceipt ? 'sales.receipt.checkout' : 'sales.receipt';
    $returnUrl = route($receiptRoute.'.complete', $sale);
    $canSell = auth()->user()->can('sales.create');
@endphp

<x-receipt.preview
    :paper-size="$paperSize"
    :paper-route="$receiptRoute"
    :paper-parameters="['sale' => $sale]"
    :reference="$sale->sale_number"
    :heading="__('application.receipt_preview_a00475b4')"
    :status="__('application.sale_completed_4c0886f4')"
    :print-label="__('application.print_receipt_4e896ec2')"
    :return-url="$returnUrl"
    :return-label="$canSell ? __('application.skip_printing_back_to_pos_4276cdd7') : __('application.sale_details_be513b66')"
    :secondary-url="$canSell ? $returnUrl : null"
    :secondary-label="__('application.start_new_sale_0d6972da')"
>
    <x-receipt.company-header :company="$sale->company" :settings="$settings" title="SALES RECEIPT" />

    <div class="receipt-header my-[2mm] border-b border-dashed border-slate-500 pb-[2mm] text-left">
        <p><span class="font-bold">{{ __('application.receipt_ba12c1fa') }}</span> {{ $sale->sale_number }}</p>
        <p><span class="font-bold">{{ __('sale_dates.label') }}</span> {{ $sale->sale_date?->locale(app()->getLocale())->translatedFormat('d M Y') }}</p>
        <p><span class="font-bold">{{ __('sale_dates.recorded_at') }}</span> {{ $sale->created_at?->clone()->timezone(app(\App\Support\PosSaleDate::class)->timezone($sale->company_id))->locale(app()->getLocale())->translatedFormat('d M Y H:i') }}</p>
        <p><span class="font-bold">{{ __('application.cashier_aff2c1b1') }}</span> {{ $sale->soldBy?->name ?: $sale->createdBy?->name }}</p>
        <p><span class="font-bold">{{ __('application.customer_5e0d7363') }}</span> {{ $customerName }}</p>
        <p><span class="font-bold">{{ __('application.sale_type_567bc6b0') }}</span> {{ $sale->saleTypeLabel() }}</p>
    </div>

    <div class="receipt-body">
        @foreach ($sale->items as $item)
            @php
                $discountPerUnit = (float) ($item->discount_per_unit ?? 0);
                $sellingUnit = $item->selling_unit_code_snapshot
                    ?: $item->selling_unit_name_snapshot
                    ?: $item->sellingUnit?->short_name
                    ?: $item->product?->sellingUnit?->short_name
                    ?: $item->product?->unit?->short_name;
                $location = $item->sold_from_label ?: ($item->stockLocation ? \App\Support\InventorySettings::stockLocationLabel($item->stockLocation) : null);
                $adjustment = (float) $item->allocated_order_discount > 0
                    ? __('application.order_discount_allocation_52c25130').' '.\App\Support\NumberFormatter::money($item->allocated_order_discount)
                    : ($discountPerUnit > 0
                        ? __('application.discount_811474dc').' '.\App\Support\NumberFormatter::money($discountPerUnit).' '.__('application.each_b32f279e')
                        : null);
            @endphp
            <x-receipt.item
                :name="$item->productDisplayNameWithSize()"
                :quantity="\App\Support\NumberFormatter::quantity($item->quantity)"
                :unit="$sellingUnit"
                :unit-price="\App\Support\NumberFormatter::money($item->unit_price)"
                :total="\App\Support\NumberFormatter::money($item->line_total)"
                :location="$location"
                :adjustment="$adjustment"
            />
        @endforeach
    </div>

    <div class="receipt-summary py-[2mm]">
        <div class="summary-row"><span>{{ __('application.subtotal_97f7359e') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->subtotal) }}</span></div>
        @if ((float) $sale->discount_amount > 0)
            <div class="summary-row"><span>{{ $sale->discount_mode === 'order' ? __('terminology.order_discount_a4d87472') : __('application.discount_b524936d') }}</span><span>-{{ \App\Support\NumberFormatter::money($sale->discount_amount) }}</span></div>
        @endif
        @if ((float) $sale->tax_amount > 0)
            <div class="summary-row"><span>{{ __('application.tax_vat_5b85846e') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->tax_amount) }}</span></div>
        @endif
        <div class="summary-row summary-total my-1 border-y py-1"><span>{{ __('application.total_5c6505ae') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->total_amount) }}</span></div>
        @php($paidAtCheckout = $sale->checkoutPayments->sum('amount'))
        @if($sale->sourceOrder)
            <div class="summary-row"><span>{{ __('sales_orders.reference') }}</span><span>{{ $sale->sourceOrder->reference }}</span></div>
        @endif
        @foreach($sale->checkoutPayments as $payment)
            <div class="summary-row"><span>{{ $payment->paymentMethodLabel() }}</span><span>{{ \App\Support\NumberFormatter::money($payment->amount) }}</span></div>
        @endforeach
        <div class="summary-row"><span>{{ __('sales_orders.checkout_paid') }}</span><span>{{ \App\Support\NumberFormatter::money($paidAtCheckout) }}</span></div>
        @if((float) $sale->paid_amount > $paidAtCheckout)
            <div class="summary-row"><span>{{ __('sales_orders.repayments') }}</span><span>{{ \App\Support\NumberFormatter::money((float) $sale->paid_amount - $paidAtCheckout) }}</span></div>
        @endif
        <div class="summary-row"><span>{{ __('sales_orders.amount_paid') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->paid_amount) }}</span></div>
        <div class="summary-row font-bold"><span>{{ __('sales_orders.outstanding') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->balance_amount) }}</span></div>
        <div class="summary-row"><span>{{ __('sales_orders.payment_status') }}</span><span>{{ __('sales_orders.'.$sale->payment_status) }}</span></div>
        @if($sale->expected_payment_date)<div class="summary-row"><span>{{ __('sales_orders.due') }}</span><span>{{ $sale->expected_payment_date->format('d/m/Y') }}</span></div>@endif
        @if((float) $sale->change_amount > 0)<div class="summary-row"><span>{{ __('sales_orders.change') }}</span><span>{{ \App\Support\NumberFormatter::money($sale->change_amount) }}</span></div>@endif

    </div>

    @if (filled($footerMessage))
        <div class="receipt-footer whitespace-pre-line border-t border-dashed border-slate-500 pt-[2mm] text-center text-[0.9em]">{{ $footerMessage }}</div>
    @endif
</x-receipt.preview>
