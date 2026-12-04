@extends('documents.quotations.layout')
@section('design')
h1, .company-name { font-family: dejavuserif, serif; }
.letterhead{text-align:center;border-top:2px solid #795b62;border-bottom:1px solid #d8c9cd;padding:3mm}.company-name{font-size:21pt;color:#795b62}.title{text-align:center;font-size:22pt;font-weight:normal;color:#795b62;margin:3mm 0}.brief{background:#faf5f6}.items th{background:#795b62;color:#fff}.items .alternate td{background:#faf5f6}.summary .grand td{background:#f2e8eb;color:#62454d;border-top:2px solid #795b62}.prepared{text-align:center}
@endsection
@section('content')
<div class="letterhead">@include('documents.quotations.partials.company')</div><h1 class="title">{{ __('quotation_document.pdf_title') }}</h1><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
