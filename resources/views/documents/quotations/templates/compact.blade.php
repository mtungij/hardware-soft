@extends('documents.quotations.layout')
@section('design')
body { font-family: dejavusanscondensed, sans-serif; }
.compact-head{border-bottom:2px solid #17645e}.compact-head td{width:50%;padding:2mm}.compact-head h1{font-size:18pt;color:#17645e;margin-bottom:2mm}.company-name{font-size:17pt}.brief{margin:2mm 0}.items th{background:#17645e;color:white;padding:2mm 1.5mm}.items td{padding:1.7mm 1.5mm}.items .alternate td{background:#f0f7f6}.summary .grand td{background:#17645e;color:white;border:0;padding:2.5mm}.prepared{margin-top:2mm}
@endsection
@section('content')
<table class="compact-head"><tr><td>@include('documents.quotations.partials.company')</td><td><h1>{{ __('quotation_document.pdf_title') }}</h1>@include('documents.quotations.partials.metadata')</td></tr></table><div class="brief">@include('documents.quotations.partials.customer')</div>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
