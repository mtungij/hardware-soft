<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('quotation_document.pdf_title') }} {{ $document['number'] }}</title>
<style>
@page { footer: html_quotationFooter; margin-top: 14mm; margin-right: 14mm; margin-bottom: 18mm; margin-left: 14mm; }
body { font-family: dejavusans, sans-serif; font-size: 10pt; color: #243247; background: #fff; line-height: 1.24; }
.document { max-width: 182mm; margin: 0 auto; }
table { border-collapse: collapse; width: 100%; }
td { vertical-align: top; }
h1,h2,h3,p { margin: 0; }
h1 { font-size: 25pt; letter-spacing: 1px; line-height: 1.2; }
h2 { font-size: 17pt; line-height: 1.3; }
h3,.label { font-size: 8pt; text-transform: uppercase; letter-spacing: 1px; font-weight: bold; }
.muted { color: #526174; }
.logo { max-height: 18mm; max-width: 40mm; margin-bottom: 2mm; }
.company-name { overflow-wrap:anywhere; font-size: 19pt; font-weight: bold; line-height: 1.3; }
.contact { overflow-wrap:anywhere; font-size: 9pt; margin-top: 2mm; }
.title { margin: 6mm 0; }
.reference { font-weight: bold; font-size: 12pt; margin-top: 2mm; }
.brief { margin: 2.5mm 0; }
.brief td { padding: 2mm; width: 50%; }
.metadata td { padding: 1mm 0; font-size: 9pt; }
.metadata td:first-child { width: 56%; color: #526174; }
.customer-name { font-size: 12pt; font-weight: bold; margin: 1.5mm 0; }
.items { table-layout: fixed; margin-top: 2mm; font-size: 10pt; }
.items th { text-align: left; padding: 2.5mm 1.5mm; background: #edf1f5; border-bottom: 1px solid #9aa7b5; font-size: 9pt; }
.items td { padding: 1.6mm 1.5mm; border-bottom: 1px solid #d8dee6; overflow-wrap: anywhere; word-wrap: break-word; }
.items .numeric { text-align: right; }
.items .alternate td { background:#f5f7fa; }
.customer-field { overflow-wrap:anywhere; }
.items .sku { font-size: 8pt; color: #526174; margin-top: 1mm; }
thead { display: table-header-group; } tr { page-break-inside: avoid; }
.currency { font-size: 9pt; text-align: right; color: #526174; margin-top: 3mm; }
.summary { width: 53%; margin: 2mm 0 2mm auto; page-break-inside: avoid; }
.summary td { padding: 1.3mm; border-bottom: 1px solid #e2e8f0; }
.summary .amount { text-align: right; white-space: nowrap; }
.summary .grand td { border-top: 2px solid #243247; border-bottom: 0; font-size: 14pt; font-weight: bold; padding-top: 3mm; }
.section { margin-top: 2mm; page-break-inside: avoid; }
.section h3 { margin-bottom: 1mm; }
.prose { white-space: pre-wrap; overflow-wrap: anywhere; }
.closing { page-break-inside: avoid; }
.payment { margin-top: 3mm; page-break-inside: avoid; }
.payment p { font-size: 8pt; }
.prepared { margin-top: 2mm; border-top: 1px solid #cbd5e1; padding-top: 2mm; font-size: 8pt; page-break-inside: avoid; }
.sample { font-size: 8pt; font-weight: bold; letter-spacing: 1px; color: #526174; margin-bottom: 3mm; }
.preview-toolbar { max-width:182mm; margin:0 auto 8mm; padding:4mm; background:#edf1f5; font-family:sans-serif; } .preview-toolbar a,.preview-toolbar button{margin-left:4mm;}
@media print { .preview-toolbar{display:none} body { margin: 0; } .document { max-width: none; } }
.document-notice { margin-top:2mm; padding-top:1.7mm; border-top:1px solid #dce2e9; font-size:8.5pt; color:#445569; }
@media screen { body { margin: 14px; } }
@if (!empty($document['card']))
@media screen {
    body { margin: 0; overflow: hidden; }
    .document { width:182mm; max-width:none; margin:0 auto; padding:8mm; box-sizing:content-box; zoom:.35; }
}
@media screen and (max-width:265px) { .document { zoom:.30; } }
@media screen and (max-width:225px) { .document { zoom:.25; } }
@endif
@yield('design')
@if (!empty($document['company']['logo']))
@media screen { .document { position: relative; isolation: isolate; } .document::before { content: ''; position: absolute; inset: 0; background: url('{{ $document['company']['logo'] }}') center / 55% auto no-repeat; opacity: .045; pointer-events: none; z-index: -1; } }
@endif
/* Shared compact, readable table: template colours remain authoritative. */
.items { font-size: 10pt; }
.items th { padding: 2.2mm 1.5mm; font-size: 9pt; border-bottom: 0; }
.items td { padding: 1.7mm 1.5mm; vertical-align: middle; border-bottom: 0; font-weight: normal; }
.items td:first-child, .items th:first-child { text-align: center; }
.items .numeric, .reconciliation .numeric { text-align: right; }
.line-breakdown { margin-top: 3mm; }
.line-breakdown h3 { font-size: 8pt; letter-spacing: 0; margin-bottom: 1mm; }
.reconciliation { font-size: 8.5pt; width: 100%; }
.reconciliation th, .reconciliation td { padding: 1mm 1.5mm; border-bottom: 1px solid #e2e8f0; }
.reconciliation th { text-align: left; color: #526174; }
.summary { width: 57%; margin-top: 3mm; }
.summary td { padding: 1.5mm 1.5mm; }
.summary .grand td { font-size: 13pt; }

</style>
</head>
<body>
@if (isset($document['preview']))
<nav class="preview-toolbar"><b>{{ $document['preview']['name'] }}</b><a href="{{ $document['preview']['back'] }}">{{ __('application.back_b52b36b7') }}</a><button onclick="window.print()">{{ __('application.print_5b221e9c') }}</button><a href="{{ $document['preview']['download'] }}">{{ __('application.download_pdf_98e5ef06') }}</a></nav>
@endif
<main class="document">
@if ($document['sample'])<div class="sample">{{ mb_strtoupper(__('quotation_document.sample')) }}</div>@endif
@yield('content')
<div class="document-notice"><b>{{ $document['notice'] }}</b><br>{{ __('quotation_document.availability') }}<br>{{ __('quotation_document.thanks') }}</div>
</main></body></html>
