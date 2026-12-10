@foreach ($rows as $row)
    <tr>
        <td>{{ $row->transacted_at->locale(app()->getLocale())->translatedFormat('d M Y H:i') }}</td>
        <td>{{ $row->reference_number }}</td>
        <td>{{ \App\Support\UiText::label($row->transaction_type) }}</td>
        <td>{{ $row->description }}@if (filled($row->statementNotes()))<div class="notes">{{ $row->statementNotes() }}</div>@endif</td>
        <td class="amount">{{ (float) $row->credit_amount > 0 ? 'TZS '.\App\Support\NumberFormatter::money($row->credit_amount) : '–' }}</td>
        <td class="amount">{{ (float) $row->debit_amount > 0 ? 'TZS '.\App\Support\NumberFormatter::money($row->debit_amount) : '–' }}</td>
        <td class="amount">TZS {{ \App\Support\NumberFormatter::money($row->running_balance) }}</td>
        <td>{{ $row->actor?->name }}</td>
        <td>{{ $row->branch?->name }}</td>
    </tr>
@endforeach
