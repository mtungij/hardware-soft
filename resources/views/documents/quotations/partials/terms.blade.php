@if (filled($document['notes']))
    <div class="section"><h3>{{ __('quotation_document.notes') }}</h3><div class="prose">{{ $document['notes'] }}</div></div>
@endif
@if (filled($document['terms']))
    <div class="section"><h3>{{ __('quotation_document.terms') }}</h3><div class="prose">{{ $document['terms'] }}</div></div>
@endif
