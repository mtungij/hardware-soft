@php($grossTable = $document['gross_table'] ?? false)
<div class="currency">{{ __('quotation_document.amounts_in', ['currency' => $document['currency']]) }}</div>
<table class="items">
    <thead><tr>
        <th style="width:5%">#</th>
        <th style="width:43%">{{ __('quotation_document.product') }}</th>
        <th style="width:18%">{{ __('quotation_document.quantity') }}</th>
        <th style="width:16%" class="numeric">{{ __('quotation_document.price') }}</th>
        <th style="width:18%" class="numeric">{{ __($grossTable ? 'quotation_document.gross_amount' : 'quotation_document.line_total') }}</th>
    </tr></thead>
    <tbody>
    @foreach ($document['items'] as $item)
        <tr @class(['alternate' => $loop->odd])>
            <td>{{ $loop->iteration }}</td>
            <td>{{ $item['product'] }}</td>
            <td>{{ \App\Support\QuotationPresentation::quantityWithUnit($item['quantity'], $item['unit']) }}</td>
            <td class="numeric">{{ $item['price'] }}</td>
            <td class="numeric">{{ $grossTable ? $item['gross'] : $item['total'] }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@php($modified = collect($document['items'])->filter(fn ($item) => $item['adjustment'] !== null || (! $grossTable && ($item['discount'] !== null || $item['vat'] !== null))))
@if ($modified->isNotEmpty())
    <div class="line-breakdown">
        <h3>{{ __('quotation_document.line_breakdown') }}</h3>
        <table class="reconciliation">
            <thead><tr><th>#</th><th class="numeric">{{ __('quotation_document.discount') }}</th><th class="numeric">{{ __('quotation_document.vat') }}</th><th class="numeric">{{ __('quotation_document.line_adjustment') }}</th><th class="numeric">{{ __('quotation_document.line_total') }}</th></tr></thead>
            <tbody>
            @foreach ($modified as $index => $item)
                <tr><td>{{ $index + 1 }}</td><td class="numeric">{{ $item['discount'] ?? '—' }}</td><td class="numeric">{{ $item['vat'] ?? '—' }}</td><td class="numeric">{{ $item['adjustment'] ?? '—' }}</td><td class="numeric">{{ $item['total'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
