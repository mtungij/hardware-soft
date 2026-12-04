@if (array_filter($document['customer']))
    <div class="label">{{ __('quotation_document.customer') }}</div>
    @if (filled($document['customer']['name']))<div class="customer-name">{{ $document['customer']['name'] }}</div>@endif
    @foreach (['address', 'phone', 'email'] as $field)
        @if (filled($document['customer'][$field] ?? null))
            <div class="customer-field">{{ __('quotation_document.'.$field) }}: {{ $document['customer'][$field] }}</div>
        @endif
    @endforeach
@endif
