@extends('documents.quotations.layout')
@section('design')
h1, .company-name { font-family: dejavuserif, serif; }
.premium-head{border-bottom:1px solid #a88b53}.premium-head td{padding:3mm 0}.premium-head .title-cell{border-left:2mm solid #a88b53;padding-left:4mm;width:42%}.premium-head h1{font-size:20pt;color:#67502e;letter-spacing:0}.company-name{font-size:21pt;color:#67502e}.brief{background:#f8f5ee;margin:3mm 0}.items th{background:#67502e;color:white}.items .alternate td{background:#faf7f0}.summary .grand td{background:#67502e;color:white;border:0;padding:3mm;font-size:13pt}.prepared{border-color:#a88b53;text-align:right}
@endsection
@section('content')
<table class="premium-head"><tr><td>@include('documents.quotations.partials.company')</td><td class="title-cell"><h1>{{ __('quotation_document.pdf_title') }}</h1><div class="reference">{{ $document['number'] }}</div></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
