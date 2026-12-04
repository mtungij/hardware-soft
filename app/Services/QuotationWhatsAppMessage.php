<?php

namespace App\Services;

use App\Models\Quotation;
use App\Support\QuotationPresentation;
use App\Support\UiText;

final class QuotationWhatsAppMessage
{
    public function __construct(private QuotationDocumentService $documents) {}

    public function text(Quotation $quotation, string $locale): string
    {
        return UiText::withLocale($locale, function () use ($quotation): string {
            $data = $this->documents->buildDocumentData($quotation, forMessage: true);
            $company = $data['company'];
            $name = $data['customer']['name'];
            $lines = [
                $this->bold($company['company_name']), '', $this->bold(mb_strtoupper(__('quotation_document.title'))), '',
                __('quotation_document.message_reference').': '.$data['number'],
                __('quotation_document.date').': '.$data['date'],
            ];
            if ($data['valid_until']) {
                $lines[] = __('quotation_document.valid_until').': '.$data['valid_until'];
            }
            $lines[] = '';
            $lines[] = $name ? __('quotation_document.greeting', ['name' => $name]) : __('quotation_document.greeting_guest');

            foreach ($data['items'] as $index => $item) {
                $lines[] = '';
                $lines[] = $this->bold(($index + 1).'. '.$item['product']);
                $lines[] = QuotationPresentation::quantityWithUnit($item['quantity'], $item['unit']).' × '.$item['price'].' = '.$item['gross'];
                $hasAdjustment = false;
                foreach (['discount', 'vat', 'adjustment'] as $key) {
                    if ($item[$key] !== null) {
                        $lines[] = __('quotation_document.'.$key).': '.$item[$key];
                        $hasAdjustment = true;
                    }
                }
                if ($hasAdjustment) {
                    $lines[] = __('quotation_document.line_total').': '.$item['total'];
                }
            }

            $lines[] = '';
            foreach ([...$data['totals'], ...$data['charges']] as $row) {
                $lines[] = $row['label'].': '.$row['value'];
                if (! empty($row['description'])) {
                    $lines[] = $row['description'];
                }
            }
            $lines[] = '━━━━━━━━━━━━━━';
            $lines[] = $this->bold(__('quotation_document.total').': '.$data['grand_total']);
            $lines[] = '━━━━━━━━━━━━━━';
            $lines[] = '';
            foreach (['notes', 'terms'] as $field) {
                if (filled($data[$field])) {
                    $lines[] = __('quotation_document.'.$field).': '.$data[$field];
                }
            }
            $lines[] = __('quotation_document.notice');
            $lines[] = __('quotation_document.availability');
            $lines[] = '';
            $lines[] = __('quotation_document.thanks');

            $phone = $company['phones'][0] ?? null;
            if ($company['address'] || $phone) {
                $lines[] = '';
                $lines[] = $this->bold(__('quotation_document.contact'));
                if ($company['address']) {
                    $lines[] = __('quotation_document.location').': '.$company['address'];
                }
                if ($phone) {
                    $lines[] = __('quotation_document.phone').': '.$phone;
                }
            } elseif ($company['email']) {
                $lines[] = __('quotation_document.email').': '.$company['email'];
            }

            return implode("\n", $lines);
        });
    }

    public function caption(Quotation $quotation, string $locale): string
    {
        return UiText::withLocale($locale, fn () => $this->bold($quotation->company->company_name)."\n"
            .__('quotation_document.message_reference').': '.$quotation->quotation_number."\n\n".__('quotation_document.caption'));
    }

    private function bold(string $text): string
    {
        return '*'.str_replace(['*', "\r", "\n"], ['', ' ', ' '], $text).'*';
    }
}
