@extends('documents.quotations.layout')
@section('design')
body { font-family: dejavusanscondensed, sans-serif; }
.top{border-bottom:2px solid #315d55}.top td{padding:3mm 1mm}.top h1{font-size:20pt;text-align:right;color:#315d55}.brief{background:#edf5f1}.items th{background:#315d55;color:white}.items .alternate td{background:#f0f6f3}.summary .grand td{background:#315d55;color:white;border:0;padding:3mm}.company-name{font-size:19pt}
@endsection
@section('content')
<table class="top"><tr><td style="width:60%">@include('documents.quotations.partials.company')</td><td><h1>{{ __('quotation_document.pdf_title') }}</h1><div class="reference" style="text-align:right">{{ $document['number'] }}</div></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
