@extends('documents.quotations.layout')

@section('design')
.modern-head { border-top:2.3mm solid #0e627a; background:#eaf5f8; }
.modern-head td { padding:3.5mm; }
.modern-head h1 { font-size:20pt; color:#0a536b; }
.modern-head .company-name { color:#143847; }
.modern-details { border-bottom:1px solid #b7d5df; }
.modern-details .metadata td { padding:1.4mm 0; }
.items th { color:#fff; background:#0c6079; border-bottom-color:#0c6079; }
.items .alternate td { background:#f1f8fa; }
.summary .grand td { background:#0c6079; color:#fff; border-top:0; padding:3.5mm 2mm; }
.prepared { border-top-color:#b7d5df; }
@endsection

@section('content')
<table class="modern-head"><tr>
    <td style="width:52%">@include('documents.quotations.partials.company')</td>
    <td style="width:48%; text-align:right; vertical-align:middle"><h1>{{ __('quotation_document.pdf_title') }}</h1></td>
</tr></table>
<table class="brief modern-details"><tr>
    <td style="width:52%; padding:2.5mm 2mm">@include('documents.quotations.partials.customer')</td>
    <td style="width:48%; padding:2.5mm 2mm">@include('documents.quotations.partials.metadata')</td>
</tr></table>
@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.terms')
@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.prepared')
@endsection
