@extends('documents.quotations.layout')
@section('design')
.company-name{font-size:19pt;color:#222b36}.top td{width:50%;padding-bottom:3mm}.top h1{font-size:21pt;font-weight:normal;text-align:right}.brief{margin:4mm 0;border-top:1px solid #d4dbe2;border-bottom:1px solid #d4dbe2}.items th{background:#f3f5f7;border-bottom:1px solid #64748b}.items td{padding:2.5mm 1.5mm}.summary td{border:0;padding:2mm}.summary .grand td{border-top:2px solid #222b36;background:#f3f5f7}.prepared{margin-top:3mm}
@endsection
@section('content')
<table class="top"><tr><td>@include('documents.quotations.partials.company')</td><td><h1>{{ __('quotation_document.pdf_title') }}</h1></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
