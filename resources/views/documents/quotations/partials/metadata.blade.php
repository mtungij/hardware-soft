<table class="metadata">
    <tr><td>{{ __('quotation_document.reference') }}</td><td><b>{{ $document['number'] }}</b></td></tr>
    <tr><td>{{ __('quotation_document.date') }}</td><td>{{ $document['date'] }}</td></tr>
    @if ($document['valid_until'])<tr><td>{{ __('quotation_document.valid_until') }}</td><td>{{ $document['valid_until'] }}</td></tr>@endif
    @if ($document['branch'])<tr><td>{{ __('application.branch_1627510b') }}</td><td>{{ $document['branch'] }}</td></tr>@endif
</table>
