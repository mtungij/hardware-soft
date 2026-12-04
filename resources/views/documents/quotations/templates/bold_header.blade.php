@extends('documents.quotations.layout')
@section('design')
body { font-family: dejavusanscondensed, sans-serif; }
.banner{background:#a63f20;padding:4mm 5mm;border-bottom:0}.banner h1{font-size:24pt;color:#fff;letter-spacing:0}.reference-band{background:#faeee8;color:#82361d;font-size:11pt;padding:2mm 5mm}.company-name{font-size:19pt}.items th{background:#a63f20;color:#fff}.items .alternate td{background:#fcf5f1}.summary .grand td{background:#a63f20;color:#fff;border:0;padding:3mm;font-size:13pt}
@endsection
@section('content')
<div class="banner"><h1>{{ __('quotation_document.pdf_title') }}</h1></div><div class="reference-band">{{ $document['number'] }}</div><table><tr><td style="width:55%">@include('documents.quotations.partials.company')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table><div class="brief">@include('documents.quotations.partials.customer')</div>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
