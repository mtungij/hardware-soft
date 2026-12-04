@extends('documents.quotations.layout')
@section('design')
.outer-head{border:1px solid #536b80}.outer-head td{padding:4mm}.outer-head h1{font-size:19pt;color:#304b63}.brief{background:#f2f6f8;margin:3mm 0}.brief td{padding:2mm}.metadata td{padding:1mm 0}.items th,.items td{border:1px solid #c1cdd6}.items th{background:#536b80;color:#fff}.summary{border:1px solid #c1cdd6}.summary .grand td{background:#e8f0f5;color:#304b63;border-top:2px solid #536b80}
@endsection
@section('content')
<table class="outer-head"><tr><td style="width:60%">@include('documents.quotations.partials.company')</td><td><h1>{{ __('quotation_document.pdf_title') }}</h1></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
<div class="closing">@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')</div>
@endsection
