@extends('documents.quotations.layout')

@section('design')
@php($accent = $document['company']['accent'] ?: '#233653')
.company-name { color:{{ $accent }}; }
.corporate-identity { padding-bottom:3mm; }
.corporate-title { background:{{ $accent }}; }
.corporate-title td { padding:3mm 4mm; }
.corporate-title h1 { font-size:21pt; color:#fff; }
.corporate-details { background:#f2f4f7; }
.items th { background:#dce3ec; color:#1c2d42; border-bottom-color:#75869a; }
.items .alternate td { background:#f4f6f9; }
.summary .grand td { border-top:2px solid {{ $accent }}; background:#e9edf3; color:{{ $accent }}; }
.prepared { border-top:1px solid {{ $accent }}; }
@endsection

@section('content')
<div class="corporate-identity">@include('documents.quotations.partials.company')</div>
<table class="corporate-title"><tr><td><h1 style="color:#ffffff">{{ __('quotation_document.pdf_title') }}</h1></td></tr></table>
<table class="brief corporate-details"><tr>
    <td style="width:53%; padding:3mm">@include('documents.quotations.partials.customer')</td>
    <td style="width:47%; padding:3mm">@include('documents.quotations.partials.metadata')</td>
</tr></table>
@include('documents.quotations.partials.items')
@include('documents.quotations.partials.totals')
@include('documents.quotations.partials.payments')
@include('documents.quotations.partials.terms')
@include('documents.quotations.partials.prepared')
@endsection
