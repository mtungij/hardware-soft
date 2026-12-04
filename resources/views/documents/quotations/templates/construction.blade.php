@extends('documents.quotations.layout')
@section('design')
body { font-family: dejavusanscondensed, sans-serif; }
.project-title{border-left:3mm solid #c48720;padding-left:4mm;margin-bottom:3mm}.project-title h1{font-size:20pt;color:#40382b}.brief{border-top:1px solid #c48720;border-bottom:1px solid #c48720;background:#faf5e9}.items th{background:#40382b;color:#fff;border-bottom:2px solid #c48720}.items .alternate td{background:#faf7ef}.summary .grand td{background:#f4e5c6;color:#40382b;border-top:2px solid #c48720}.prepared{border-top-color:#c48720}
@endsection
@section('content')
<table><tr><td style="width:55%">@include('documents.quotations.partials.company')</td><td><div class="project-title"><h1>{{ __('quotation_document.pdf_title') }}</h1></div></td></tr></table><table class="brief"><tr><td>@include('documents.quotations.partials.customer')</td><td>@include('documents.quotations.partials.metadata')</td></tr></table>@include('documents.quotations.partials.items')@include('documents.quotations.partials.totals')@include('documents.quotations.partials.terms')<div class="closing">@include('documents.quotations.partials.payments')@include('documents.quotations.partials.prepared')</div>
@endsection
