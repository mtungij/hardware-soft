@extends('documents.quotations.layout')

@section('design')
.company-name { color:#242a31; }
.classic-heading { border-top:1px solid #333d47; margin-top:3mm; padding-top:3mm; }
.classic-heading h1 { font-size:23pt; color:#242a31; }
.classic-details { margin:2.5mm 0; background:#f6f7f8; }
.classic-details > tbody > tr > td { padding:3mm; }
.items th { background:#edeff1; border-bottom:1px solid #68727c; color:#27313b; }
.summary .grand td { border-top:2px solid #37414a; background:#f1f3f5; color:#242a31; }
@endsection

@section('content')
@include('documents.quotations.partials.company')
<div class="classic-heading"><h1>{{ __('quotation_document.pdf_title') }}</h1></div>
<table class="brief classic-details" style="background-color:#f6f7f8"><tr>
    <td style="padding:3mm; width:53%">@include('documents.quotations.partials.customer')</td>
    <td style="padding:3mm; width:47%">@include('documents.quotations.partials.metadata')</td>
</tr></table>
@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')
@endsection
