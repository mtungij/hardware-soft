@php
    $money = fn ($value) => \App\Support\NumberFormatter::moneyCompact($value);
    $canSell = auth()->user()->can('sales.create');
    $ordersUrl = auth()->user()->can('sales_orders.view') ? route('sales-orders.index') : null;
    $returnUrl = $canSell ? route('pos.index') : ($ordersUrl ?? route('profile'));
    $priceType = ($order->pricing['sale_type'] ?? 'retail') === 'wholesale'
        ? __('application.wholesale_21c1aef4') : __('application.retail_925dd33f');
    $recordedAt = $order->created_at->clone()
        ->timezone($order->company->timezone ?: config('app.timezone'))
        ->locale(app()->getLocale())->translatedFormat('d M Y H:i');
@endphp

@component('layouts.print')
    <x-receipt.preview
        :paper-size="$paper"
        paper-route="sales-orders.print"
        :paper-parameters="['order' => $order]"
        :reference="$order->reference"
        :heading="__('sales_orders.preview')"
        :status="__('sales_orders.saved')"
        :width-label="__('sales_orders.paper_width')"
        :print-label="__('sales_orders.print')"
        :return-url="$returnUrl"
        :return-label="$canSell ? __('sales_orders.skip_to_pos') : __('sales_orders.skip_printing')"
        :secondary-url="$ordersUrl"
        :secondary-label="__('sales_orders.view_all')"
        :auto-print="request()->boolean('autoprint')"
        :order-document="true"
        :a4-printer-help="__('sales_orders.a4_printer_help')"
    >
        <x-receipt.company-header
            :company="$order->company"
            :settings="$settings"
            :title="__('sales_orders.notice')"
            :logo-src="$logo['src'] ?? null"
            :address-fallback="$brand['address']"
        />

        <div class="receipt-header my-[2mm] border-b border-dashed border-slate-500 pb-[2mm] text-left">
            <p><span class="font-bold">{{ __('sales_orders.reference') }}</span> {{ $order->reference }}</p>
            <p><span class="font-bold">{{ __('sales_orders.date') }}</span> {{ $recordedAt }}</p>
            <p><span class="font-bold">{{ __('sales_orders.salesperson') }}</span> {{ $order->salesperson }}</p>
            <p><span class="font-bold">{{ __('sales_orders.branch') }}</span> {{ $order->branch->name }}</p>
            @if (filled($order->customer_name))
                <p><span class="font-bold">{{ __('sales_orders.customer_name') }}</span> {{ $order->customer_name }}</p>
            @endif
            @if (filled($order->customer_phone))
                <p><span class="font-bold">{{ __('sales_orders.customer_phone') }}</span> {{ $order->customer_phone }}</p>
            @endif
            <p><span class="font-bold">{{ __('application.price_type_5fbd28cf') }}</span> {{ $priceType }}</p>
            <p><span class="font-bold">{{ __('sales_orders.status') }}</span> {{ __('sales_orders.'.$order->status) }}</p>
        </div>

        <div class="receipt-body">
            @foreach ($lines as $line)
                @php
                    $adjustments = array_filter([
                        (float) $line['discount_amount'] > 0 ? __('quotation_document.discount').' '.$money($line['discount_amount']) : null,
                        (float) $line['tax_amount'] > 0 ? __('quotation_document.vat').' '.$money($line['tax_amount']) : null,
                    ]);
                @endphp
                <x-receipt.item
                    :name="$line['product_name_snapshot']"
                    :sku="$line['sku_snapshot']"
                    :quantity="\App\Support\NumberFormatter::quantity($line['transaction_quantity'])"
                    :unit="$line['transaction_unit_name_snapshot']"
                    :unit-price="$money($line['unit_price'])"
                    :total="$money($line['line_total'])"
                    :location="$line['stock_location_name_snapshot']"
                    :adjustment="implode(' · ', $adjustments)"
                />
            @endforeach
        </div>

        <div class="receipt-summary py-[2mm]">
            <div class="summary-row"><span>{{ __('application.subtotal_97f7359e') }}</span><span>{{ $money($order->subtotal) }}</span></div>
            <div class="summary-row">
                <span>{{ ($order->pricing['mode'] ?? '') === 'order' ? __('terminology.order_discount_a4d87472') : __('application.discount_b524936d') }}</span>
                <span>{{ (float) $order->discount_amount > 0 ? '-' : '' }}{{ $money($order->discount_amount) }}</span>
            </div>
            <div class="summary-row"><span>{{ __('application.tax_vat_5b85846e') }}</span><span>{{ $money($order->tax_amount) }}</span></div>
            <div class="summary-row summary-total my-1 border-y py-1">
                <span>{{ __('application.total_5c6505ae') }}</span><span>{{ $order->currency }} {{ $money($order->total_amount) }}</span>
            </div>
        </div>

        @if (filled($order->notes))
            <p class="whitespace-pre-wrap"><strong>{{ __('sales_orders.notes') }}</strong> {{ $order->notes }}</p>
        @endif

        <div class="receipt-footer border-t border-dashed border-slate-500 pt-[2mm]">
            <img class="barcode" src="{{ $barcode['src'] }}" style="width:{{ $barcode['width_mm'] }}mm" alt="Code 128 {{ $order->reference }}">
            <p class="barcode-caption text-[0.9em]">{{ $order->reference }}</p>
        </div>
    </x-receipt.preview>
@endcomponent
