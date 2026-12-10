<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('customer_material_accounts.statement.title') }} · {{ $account->reference_number }}</title>
    <style>
        body { font: 14px system-ui, sans-serif; margin: 1.5rem; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #cbd5e1; padding: .55rem; text-align: left; vertical-align: top; }
        tr { break-inside: avoid; }
        .notes { white-space: pre-wrap; overflow-wrap: anywhere; }
        .amount { white-space: nowrap; text-align: right; }
        @media print { button { display: none; } }
    </style>
</head>
<body>
    <h1>{{ __('customer_material_accounts.statement.title') }}</h1>
    <p>{{ $account->reference_number }} · {{ $account->project_name }} · {{ $account->customer?->displayName() }}</p>
    <button onclick="window.print()">{{ __('application.print_5b221e9c') }}</button>
    <table>
        <thead>
            <tr>
                @foreach (['date', 'reference', 'type', 'description', 'deposit_credit', 'issue_refund', 'funded_balance', 'user', 'branch'] as $column)
                    <th>{{ __('customer_material_accounts.statement.'.$column) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
