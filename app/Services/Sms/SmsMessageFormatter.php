<?php

namespace App\Services\Sms;

use App\Models\Company;
use App\Models\CompanySmsSetting;
use App\Models\Quotation;
use App\Support\NumberFormatter;
use App\Support\QuotationPresentation;

final class SmsMessageFormatter
{
    public function saved(Quotation $quote, CompanySmsSetting $setting, string $mode, ?string $reference = null): array
    {
        $quote->loadMissing(['company', 'items', 'additionalCharges']);
        abort_unless((int) $quote->company_id === (int) $setting->company_id && $quote->company, 404);

        return $this->quotation($quote->company, $setting, $reference ?? $quote->quotation_number, $quote->currency_snapshot, [
            'items' => $quote->items->sortBy('id')->map->getAttributes()->values()->all(),
            'charges' => $quote->additionalCharges->map(fn ($charge) => ['name' => $charge->charge_name_snapshot, 'amount' => $charge->amount])->all(),
            'additional_charge_amount' => $quote->additional_charge_amount,
            'discount_amount' => $quote->discount_amount,
            'tax_amount' => $quote->tax_amount,
            'total_amount' => $quote->total_amount,
        ], $mode);
    }

    public function quotation(Company $company, CompanySmsSetting $setting, string $reference, ?string $currency, array $snapshot, string $mode): array
    {
        $previous = app()->getLocale();
        app()->setLocale($setting->default_language);
        try {
            $currency = QuotationPresentation::currency($currency ?: $company->currency);
            $total = $currency.' '.NumberFormatter::moneyCompact($snapshot['total_amount']);
            $reference = $reference ?: __('sms.pending_reference');
            $lines = [self::singleLine($company->company_name), '', __('sms.quote_title'), __('sms.reference', ['reference' => $reference])];
            if ($mode === 'summary') {
                $lines[] = __('sms.item_count', ['count' => count($snapshot['items'])]);
            } else {
                foreach (array_values($snapshot['items']) as $index => $item) {
                    $quantity = $item['transaction_quantity'];
                    $unit = QuotationPresentation::unit($item['transaction_unit_name_snapshot'] ?? '', $quantity);
                    if (app()->isLocale('sw') && (float) $quantity !== 1.0 && in_array(mb_strtolower($unit), ['mfuko', 'mifuko'], true)) {
                        $unit = __('sms.bags');
                    }
                    $price = NumberFormatter::moneyCompact($item['unit_price']);
                    $gross = round((float) $quantity * (float) $item['unit_price'], 2);
                    $lines[] = '';
                    $lines[] = ($index + 1).'. '.self::singleLine($item['product_name_snapshot']);
                    $lines[] = trim(NumberFormatter::quantity($quantity).' '.self::singleLine($unit)).' x '.$price.' = '.NumberFormatter::moneyCompact($gross);
                    $discount = (float) $item['discount_amount'];
                    $vat = (float) $item['tax_amount'];
                    $adjustment = round((float) $item['line_total'] - ($gross - $discount + $vat), 2);
                    $modifiers = $this->moneyLines(['discount' => $discount, 'vat' => $vat, 'adjustment' => $adjustment]);
                    if ($modifiers !== []) {
                        $lines[] = implode(' | ', $modifiers).' | '.__('sms.line_total').' '.NumberFormatter::moneyCompact($item['line_total']);
                    }
                }
            }

            $lines[] = '';
            array_push($lines, ...$this->moneyLines(['discount' => $snapshot['discount_amount'], 'vat' => $snapshot['tax_amount']], $currency.' '));
            $chargeTotal = 0.0;
            foreach ($snapshot['charges'] ?? [] as $charge) {
                if ((float) $charge['amount'] !== 0.0) {
                    $chargeTotal += (float) $charge['amount'];
                    $lines[] = self::singleLine($charge['name']).' '.$currency.' '.NumberFormatter::moneyCompact($charge['amount']);
                }
            }
            if (isset($snapshot['additional_charge_amount'])) {
                array_push($lines, ...$this->moneyLines(['other_charges' => round((float) $snapshot['additional_charge_amount'] - $chargeTotal, 2)], $currency.' '));
            }
            $lines[] = __('sms.total').' '.$total;
            array_push($lines, '', __('sms.receipt_notice'), __('sms.thanks'));
            if (filled($setting->message_signature)) {
                $lines[] = self::singleLine($setting->message_signature);
            }

            $message = implode("\n", $lines);

            return ['message' => $message, 'total' => $total] + SmsSegments::count($message);
        } finally {
            app()->setLocale($previous);
        }
    }

    public function test(Company $company, string $language): string
    {
        return __('sms.test_default', ['company' => $company->company_name], $language);
    }

    private function moneyLines(array $values, string $prefix = ''): array
    {
        $lines = [];
        foreach ($values as $key => $value) {
            if ((float) $value !== 0.0) {
                $lines[] = __('sms.'.$key).' '.$prefix.NumberFormatter::moneyCompact($value);
            }
        }

        return $lines;
    }

    private static function singleLine(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }
}
