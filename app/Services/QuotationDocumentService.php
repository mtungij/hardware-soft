<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyPaymentMethod;
use App\Models\Quotation;
use App\Models\Scopes\CompanyScope;
use App\Models\Setting;
use App\Support\NumberFormatter;
use App\Support\QuotationPresentation;
use App\Support\QuotationTemplateRegistry;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class QuotationDocumentService
{
    public function __construct(private QuotationLogo $logos, private WhatsAppLocalization $localization) {}

    public function locale(Quotation $quotation): string
    {
        if ($quotation->isPos() && ($quotation->whatsapp_text_id || $quotation->whatsapp_pdf_id)) {
            $quotation->loadMissing(['whatsappText', 'whatsappPdf']);
            foreach ([$quotation->whatsappText, $quotation->whatsappPdf] as $notification) {
                if ($notification && (int) $notification->company_id === (int) $quotation->company_id) {
                    $locale = $notification->metadata['quotation_locale'] ?? null;
                    if (in_array($locale, ['en', 'sw'], true)) {
                        return $locale;
                    }
                    if (preg_match('~/(en|sw)/[^/]+/[^/]+\.pdf$|-(en|sw)\.pdf$~D', $notification->attachment_path ?? '', $matches)) {
                        return $matches[1] ?: $matches[2];
                    }
                }
            }
        }
        if (preg_match('~/(en|sw)/[^/]+/[^/]+\.pdf$|-(en|sw)\.pdf$~D', $quotation->pdf_path ?? '', $matches)) {
            return $matches[1] ?: $matches[2];
        }

        return $this->localization->language($quotation->company);
    }

    public function buildDocumentData(Quotation $quotation, bool $forMessage = false): array
    {
        $quotation->loadMissing(['company', 'branch', 'customer', 'creator', 'items', 'additionalCharges']);
        $company = $quotation->company;
        abort_unless($company && (int) $company->id === (int) $quotation->company_id
            && ($quotation->isPos() || $quotation->customer) && $quotation->branch, 404);
        foreach (collect([$quotation->customer, $quotation->branch, $quotation->creator])->merge($quotation->items)->merge($quotation->additionalCharges)->filter() as $record) {
            abort_unless((int) $record->company_id === (int) $quotation->company_id, 404);
        }

        $currency = QuotationPresentation::currency($quotation->currency_snapshot ?: $company->currency);
        $name = QuotationPresentation::customerName($quotation);
        $customer = [
            'name' => $name,
            'phone' => QuotationPresentation::phone($quotation->isPos() ? $quotation->recipient_phone : $quotation->customer?->phone),
            'address' => $quotation->customer?->address,
            'email' => $quotation->customer?->email,
        ];
        $methods = $quotation->isPos() || $forMessage ? collect() : CompanyPaymentMethod::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $quotation->company_id)->forDocument('quotation', $quotation->branch_id)->get();

        $items = $quotation->items->sortBy('id')->map(fn ($item) => $this->line(
            $item->product_name_snapshot, $item->sku_snapshot, $item->transaction_unit_name_snapshot,
            $item->transaction_quantity, $item->unit_price, $item->discount_amount, $item->tax_amount, $item->line_total,
        ))->values()->all();
        $charges = $quotation->additionalCharges->filter(fn ($charge) => (float) $charge->amount !== 0.0)->map(fn ($charge) => [
            'label' => $charge->charge_name_snapshot, 'description' => $charge->description_snapshot,
            'value' => $currency.' '.NumberFormatter::moneyCompact($charge->amount),
        ])->values()->all();
        $chargeTotal = (float) $quotation->additionalCharges->sum('amount');

        return [
            'company' => $this->companyData($company, logo: ! $forMessage),
            'number' => $quotation->quotation_number,
            'date' => $quotation->quotation_date->format('d/m/Y'),
            'valid_until' => $quotation->valid_until?->format('d/m/Y'),
            'branch' => $quotation->isPos() ? null : $quotation->branch->name,
            'customer' => $customer,
            'items' => $items, 'currency' => $currency, 'charges' => $charges,
            'gross_table' => abs(array_sum($quotation->items->map(fn ($item) => round((float) $item->transaction_quantity * (float) $item->unit_price, 2))->all()) - (float) $quotation->subtotal) < 0.005,
            'notice' => __('quotation_document.notice'),
            'totals' => $this->totals($currency, $quotation->subtotal, $quotation->discount_amount, $quotation->tax_amount, $chargeTotal, $quotation->total_amount),
            'grand_total' => $currency.' '.NumberFormatter::moneyCompact($quotation->total_amount),
            'notes' => $quotation->notes, 'terms' => $quotation->terms,
            'payments' => $methods->map(fn ($method) => $method->only(['display_name', 'provider', 'bank_name', 'account_name', 'account_number', 'phone_or_business_number', 'branch_name', 'instructions']))->all(),
            'prepared_by' => $quotation->creator?->name,
            'sample' => false,
        ];
    }

    public function sample(Company $company, int $lineCount = 3): array
    {
        $currency = QuotationPresentation::currency($company->currency);
        $examples = [
            ['Porcelain floor tiles, matte finish 40 × 40 cm', 'TIL-040', 'Box', 2, 36000, 2000, 12600, 82600],
            ['High-strength reinforcement bar for structural concrete, 12 m', 'REB-012', 'Piece', 6, 18000, 0, 0, 108000],
            ['Galvanized roofing fasteners with weatherproof washers', 'FIX-020', 'Box', 1.25, 15000, 0, 0, 18750],
        ];
        $items = [];
        $subtotal = $discount = $vat = $grand = 0.0;
        for ($i = 0; $i < $lineCount; $i++) {
            $example = $examples[$i % count($examples)];
            $items[] = $this->line(...$example);
            $subtotal += $example[3] * $example[4];
            $discount += $example[5];
            $vat += $example[6];
            $grand += $example[7];
        }
        $transport = 12000;

        return [
            'company' => $this->companyData($company), 'number' => 'QT-SAMPLE-0001',
            'date' => '04/12/2026', 'valid_until' => '18/12/2026', 'branch' => null,
            'customer' => ['name' => __('quotation_document.sample_customer'), 'phone' => null, 'email' => null, 'address' => __('quotation_document.sample_address')],
            'items' => $items, 'currency' => $currency, 'gross_table' => true, 'notice' => __('quotation_document.notice'),
            'totals' => $this->totals($currency, $subtotal, $discount, $vat, $transport, $grand + $transport),
            'charges' => [['label' => __('feedback.transport'), 'description' => null, 'value' => $currency.' '.NumberFormatter::moneyCompact($transport)]],
            'grand_total' => $currency.' '.NumberFormatter::moneyCompact($grand + $transport),
            'notes' => __('quotation_document.sample_notes'), 'terms' => __('quotation_document.sample_terms'),
            'payments' => [], 'prepared_by' => __('feedback.sample_preparer'), 'sample' => true,
        ];
    }

    private function line(string $name, ?string $sku, ?string $unit, string|float $quantity, string|float $price, string|float $discount, string|float $vat, string|float $total): array
    {
        $gross = round((float) $quantity * (float) $price, 2);
        $adjustment = round((float) $total - ($gross - (float) $discount + (float) $vat), 2);

        return [
            'product' => $name, 'sku' => $sku,
            'unit' => QuotationPresentation::unit($unit ?? '', $quantity),
            'quantity' => NumberFormatter::quantity($quantity),
            'price' => NumberFormatter::moneyCompact($price), 'gross' => NumberFormatter::moneyCompact($gross),
            'discount' => (float) $discount === 0.0 ? null : NumberFormatter::moneyCompact($discount),
            'vat' => (float) $vat === 0.0 ? null : NumberFormatter::moneyCompact($vat),
            'adjustment' => $adjustment === 0.0 ? null : NumberFormatter::moneyCompact($adjustment),
            'total' => NumberFormatter::moneyCompact($total),
        ];
    }

    private function totals(string $currency, string|float $subtotal, string|float $discount, string|float $tax, float $charges, string|float $grand): array
    {
        $adjustment = round((float) $grand - ((float) $subtotal - (float) $discount + (float) $tax + $charges), 2);
        if ((float) $discount === 0.0 && (float) $tax === 0.0 && $charges === 0.0 && $adjustment === 0.0) {
            return [];
        }
        $subtotalKey = (float) $discount !== 0.0 ? 'before_discount' : 'subtotal';
        $rows = [$subtotalKey => $subtotal, 'discount' => $discount, 'vat' => $tax, 'adjustment' => $adjustment];
        $totals = [];
        foreach ($rows as $label => $value) {
            if ($label === $subtotalKey || (float) $value !== 0.0) {
                $totals[] = ['label' => __('quotation_document.'.$label), 'value' => $currency.' '.NumberFormatter::moneyCompact($value)];
            }
        }

        return $totals;
    }

    public function html(array $document, string $key): string
    {
        $template = QuotationTemplateRegistry::require($key);

        return view($template['view'], compact('document', 'template'))->render();
    }

    public function pdf(array $document, string $key): string
    {
        return $this->renderPdf($document, $this->html($document, $key));
    }

    public function renderPdf(array $document, string $html): string
    {
        $temp = 'mpdf-temp/quotation-documents';
        Storage::disk('local')->makeDirectory($temp);
        $fonts = (new FontVariables)->getDefaults()['fontdata'];
        // The English and Swahili document layouts use the existing Latin DejaVu fonts.
        $fonts['dejavusans']['useOTL'] = 0;
        $fonts['dejavusanscondensed']['useOTL'] = 0;
        if (isset($fonts['dejavuserif'])) {
            $fonts['dejavuserif']['useOTL'] = 0;
        }
        $pdf = new Mpdf([
            'format' => 'A4', 'tempDir' => Storage::disk('local')->path($temp), 'fontdata' => $fonts,
            'margin_top' => 13, 'margin_bottom' => 17, 'margin_left' => 14, 'margin_right' => 14,
            'packTableData' => true,
        ]);

        $watermarkPath = null;
        try {
            // The logo loader already validates and bounds this PNG. Never fetch remote images.
            $logo = $document['company']['logo'] ?? null;
            if (is_string($logo) && str_starts_with($logo, 'data:image/png;base64,')) {
                $bytes = base64_decode(substr($logo, strlen('data:image/png;base64,')), true);
                $info = $bytes !== false ? @getimagesizefromstring($bytes) : false;
                if ($info && $info[2] === IMAGETYPE_PNG && $info[0] > 0 && $info[1] > 0
                    && $info[0] <= 480 && $info[1] <= 220) {
                    $watermarkPath = tempnam(Storage::disk('local')->path($temp), 'wm-');
                    if ($watermarkPath === false || file_put_contents($watermarkPath, $bytes) === false) {
                        throw new \RuntimeException('Could not prepare quotation watermark.');
                    }
                    $scale = min(110 / $info[0], 85 / $info[1]);
                    $pdf->SetWatermarkImage($watermarkPath, 0.045, [$info[0] * $scale, $info[1] * $scale], 'P');
                    $pdf->showWatermarkImage = true;
                }
            }
            $pdf->SetTitle(__('quotation_document.title').' · '.$document['number']);
            $pdf->SetAuthor($document['company']['company_name']);
            $page = __('quotation_document.page', ['page' => '{PAGENO}', 'pages' => '{nbpg}']);
            $pdf->DefHTMLFooterByName('quotationFooter', '<table style="width:100%;border-top:1px solid #cbd5e1;color:#475569">'
                .'<tr><td style="padding-top:2mm;font-size:8pt">'.e($document['company']['company_name']).' · '.e($document['number'])
                .'</td><td style="width:30%;padding-top:2mm;font-size:8pt;text-align:right">'.e($page).'</td></tr></table>');
            $pdf->WriteHTML($html);

            return $pdf->Output('', Destination::STRING_RETURN);
        } finally {
            unset($pdf);
            if (is_string($watermarkPath) && is_file($watermarkPath)) {
                unlink($watermarkPath);
            }
            gc_collect_cycles();
        }
    }

    private function companyData(Company $company, bool $logo = true): array
    {
        $settings = $company->exists ? Setting::withoutGlobalScopes()->where('company_id', $company->id)->first() : null;
        $image = $logo ? $this->logos->load($company->logo ?: $settings?->company_logo) : null;

        return QuotationPresentation::company($company, $settings) + [
            'logo' => $image['src'] ?? null, 'logo_width' => $image['width'] ?? null, 'logo_height' => $image['height'] ?? null,
        ];
    }
}
