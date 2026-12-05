<?php

namespace App\Services;

use App\Models\CompanyPaymentMethod;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\Scopes\CompanyScope;
use App\Support\QuotationPresentation;
use App\Support\QuotationTemplateRegistry;
use App\Support\UiText;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class B2bDocumentPdfService
{
    public function quotation(Quotation $quotation, ?string $locale = null): string
    {
        if ($quotation->document_type === 'quotation') {
            $documents = app(QuotationDocumentService::class);
            $locale ??= $documents->locale($quotation);

            return UiText::withLocale($locale, function () use ($quotation, $documents, $locale): string {
                $key = QuotationTemplateRegistry::saved($quotation->quotation_template_key)['key'];
                $document = $documents->buildDocumentData($quotation);
                $html = $documents->html($document, $key);
                $fingerprint = substr(hash('sha256', $html), 0, 32);
                $path = "documents/{$quotation->company_id}/quotations/{$locale}/{$fingerprint}/".QuotationPresentation::filename($quotation);
                $disk = Storage::disk('local');
                if ($disk->exists($path)) {
                    return $path;
                }

                $temporary = $path.'.'.Str::uuid().'.tmp';
                try {
                    if (! $disk->put($temporary, $documents->renderPdf($document, $html)) || ! $disk->move($temporary, $path)) {
                        throw new \RuntimeException('Could not store the quotation PDF.');
                    }
                } finally {
                    $disk->delete($temporary);
                }

                return $path;
            });
        }

        $quotation->loadMissing(['company', 'branch', 'customer', 'creator', 'items', 'additionalCharges']);
        $paymentMethods = CompanyPaymentMethod::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $quotation->company_id)
            ->forDocument($quotation->document_type, $quotation->branch_id)
            ->get();
        $path = 'documents/'.$quotation->company_id.'/quotations/'.$quotation->quotation_number.'-'.app()->getLocale().'.pdf';
        $this->write('pdf.b2b-quotation', compact('quotation', 'paymentMethods'), $path, $quotation->quotation_number);

        return $path;
    }

    public function invoice(SalesInvoice $invoice): string
    {
        $invoice->loadMissing(['company', 'customer', 'quotation', 'sale.branch', 'sale.createdBy', 'sale.checkoutPayments', 'sale.sourceOrder', 'sale.items.product', 'sale.additionalCharges']);
        $paymentMethods = CompanyPaymentMethod::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $invoice->company_id)
            ->forDocument('invoice', $invoice->sale?->branch_id)
            ->get();
        $path = 'documents/'.$invoice->company_id.'/invoices/'.$invoice->invoice_number.'-'.app()->getLocale().'.pdf';
        $this->write('pdf.b2b-sales-invoice', compact('invoice', 'paymentMethods'), $path, $invoice->invoice_number);

        return $path;
    }

    private function write(string $view, array $data, string $path, string $title): void
    {
        Storage::disk('local')->makeDirectory(dirname($path));
        Storage::disk('local')->makeDirectory('mpdf-temp');
        $pdf = new Mpdf(['tempDir' => Storage::disk('local')->path('mpdf-temp')]);
        $pdf->SetTitle($title);
        $pdf->SetAuthor('HARDEX');
        $pdf->SetHTMLFooter('<div style="font-size:8px;color:#64748b;text-align:center">'.e(__('exports.footer', ['brand' => 'HARDEX POS'])).'</div>');
        $pdf->WriteHTML(view($view, $data)->render());
        $pdf->Output(Storage::disk('local')->path($path), Destination::FILE);
    }
}
