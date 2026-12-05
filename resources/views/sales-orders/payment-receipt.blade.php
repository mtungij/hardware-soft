<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('sales_orders.payment_receipt') }} · {{ $payment->receipt_number }}</title>
    <style>
        body { margin: 1rem; background: #edf2f7; color: #101828; font: 14px/1.5 system-ui, sans-serif }
        main { box-sizing: border-box; margin: 1rem auto; max-width: 36rem; border: 1px solid #d0d5dd; border-radius: .75rem; padding: 1.2rem; background: #fff; overflow-wrap: anywhere }
        h1 { font-size: 1.4rem; margin-bottom: .3rem }
        dt { font-weight: 700 }
        dd { margin: 0 0 .6rem }
        nav { text-align: center }
        @media print { body { margin: 0; background: #fff } main { border: 0; margin: auto; max-width: 100% } nav { display: none } }
    </style>
</head>
<body>
    <nav><button type="button" onclick="window.print()">{{ __('application.print_receipt_4e896ec2') }}</button></nav>
    <main>
        <header>
            <strong>{{ $payment->company?->company_name }}</strong>
            <p>{{ $payment->branch?->name }}</p>
            <h1>{{ __('sales_orders.payment_receipt') }}</h1>
            <p>{{ $payment->receipt_number }}</p>
        </header>
        <dl>
            <dt>{{ __('sales_orders.customer') }}</dt><dd>{{ $payment->customer?->name }}</dd>
            <dt>{{ __('sales_orders.date') }}</dt><dd>{{ $payment->payment_date?->format('d/m/Y') }}</dd>
            <dt>{{ __('sales_orders.amount_paid') }}</dt><dd>{{ $payment->company?->currency ?: 'TZS' }} {{ \App\Support\NumberFormatter::moneyCompact($payment->amount) }}</dd>
            <dt>{{ __('application.payment_method_f383f6a2') }}</dt><dd>{{ $payment->paymentMethodLabel() }}</dd>
            @if($references->isNotEmpty())
                <dt>{{ __('application.sale_number_1b4a02ea') }}</dt><dd>{{ $references->join(', ') }}</dd>
            @endif
            <dt>{{ __('sales_orders.salesperson') }}</dt><dd>{{ $payment->receivedBy?->name }}</dd>
        </dl>
    </main>
</body>
</html>
