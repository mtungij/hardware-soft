@extends('documents.quotations.layout')
@section('design')
.executive-head{border-top:3mm solid #273d59;border-bottom:1px solid #273d59}.executive-head td{width:50%;padding:3mm}.executive-head h1{font-size:20pt;text-align:right;color:#273d59}.company-name{font-size:20pt}.brief{background:#eef2f7}.items th{background:#273d59;color:white}.summary .grand td{background:#273d59;color:white;border:0;padding:3mm}.prepared{text-align:right;border-top-color:#273d59}
@endsection
@section('content')
<table class="executive-head"><tr><td>@include('documents.quotations.partials.company')</td><td><h1>{{ __('quotation_document.pdf_title') }}</h1></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
