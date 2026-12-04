@if ($document['company']['logo'])
    <img class="logo" src="{{ $document['company']['logo'] }}" alt="{{ __('quotation_document.logo') }}"
        style="width:{{ $document['company']['logo_width'] }}mm;height:{{ $document['company']['logo_height'] }}mm"><br>
@endif
<div class="company-name">{{ $document['company']['company_name'] }}</div>
<div class="contact">
    @if ($document['company']['address'])<div>{{ $document['company']['address'] }}</div>@endif
    @if ($document['company']['phones'])<div>{{ __('quotation_document.phone') }}: {{ implode(' · ', $document['company']['phones']) }}</div>@endif
    @if ($document['company']['email'])<div>{{ $document['company']['email'] }}</div>@endif
    @if ($document['company']['tin_number'] ?? null)<div>TIN: {{ $document['company']['tin_number'] }}</div>@endif
    @if ($document['company']['vrn_number'] ?? null)<div>VRN: {{ $document['company']['vrn_number'] }}</div>@endif
</div>
