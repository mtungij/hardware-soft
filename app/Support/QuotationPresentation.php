<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Quotation;
use App\Models\Setting;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

final class QuotationPresentation
{
    private const UNITS = [
        'box' => ['box', 'boxes', 'bx', 'boksi'],
        'piece' => ['piece', 'pieces', 'pc', 'pcs'],
        'metre' => ['metre', 'metres', 'meter', 'meters', 'm', 'mita'],
        'centimetre' => ['centimetre', 'centimetres', 'centimeter', 'centimeters', 'cm'],
        'kilogram' => ['kilogram', 'kilograms', 'kg', 'kgs', 'kilo'],
        'gram' => ['gram', 'grams', 'g'],
        'litre' => ['litre', 'litres', 'liter', 'liters', 'l', 'ltr', 'lita'],
        'millilitre' => ['millilitre', 'millilitres', 'milliliter', 'milliliters', 'ml'],
        'bag' => ['bag', 'bags', 'mfuko'],
        'carton' => ['carton', 'cartons', 'ctn', 'katoni'],
        'bundle' => ['bundle', 'bundles', 'fungu'],
        'roll' => ['roll', 'rolls', 'roli'],
        'sheet' => ['sheet', 'sheets', 'shiti'],
        'pair' => ['pair', 'pairs', 'jozi'],
        'dozen' => ['dozen', 'dozens', 'dz', 'dazeni'],
        'tonne' => ['tonne', 'tonnes', 'tani'],
    ];

    public static function unit(string $stored, string|float|int $quantity): string
    {
        $alias = mb_strtolower(rtrim(trim($stored), '.'));
        foreach (self::UNITS as $key => $aliases) {
            if (in_array($alias, $aliases, true)) {
                return trans_choice('quotation_document.units.'.$key, (float) $quantity === 1.0 ? 1 : 2);
            }
        }

        return $stored;
    }

    public static function quantityWithUnit(string $quantity, string $unit): string
    {
        return app()->isLocale('sw') ? trim("$unit $quantity") : trim("$quantity $unit");
    }

    public static function currency(?string $code): string
    {
        $code = trim((string) $code) ?: 'TZS';

        return app()->isLocale('sw') && strtoupper($code) === 'TZS' ? 'TSh' : $code;
    }

    public static function phone(?string $value): ?string
    {
        $value = trim((string) $value);
        $digits = preg_replace('/[^0-9]/', '', $value);

        return match (true) {
            $value === '' => null,
            (bool) preg_match('/^255[67][0-9]{8}$/D', $digits) => '0'.substr($digits, 3),
            (bool) preg_match('/^0[67][0-9]{8}$/D', $digits) => $digits,
            default => $value,
        };
    }

    public static function customerName(Quotation $quotation): ?string
    {
        $name = trim((string) ($quotation->isPos() ? $quotation->customer_name_snapshot : $quotation->customer?->name));
        if ($quotation->isPos() && ! $quotation->customer_id) {
            foreach (['en', 'sw'] as $locale) {
                if (strcasecmp($name, Lang::get('application.walk_in_customer_90cd7712', [], $locale)) === 0) {
                    return null;
                }
            }
        }

        return $name !== '' ? $name : null;
    }

    public static function company(Company $company, ?Setting $settings): array
    {
        $fallback = fn ($field) => trim((string) $company->{$field}) ?: trim((string) ($settings?->{$field} ?? ''));
        $parts = preg_split('/[,\r\n]+/u', $fallback('address'), flags: PREG_SPLIT_NO_EMPTY);
        $parts = array_map(static function ($part) {
            $part = trim(preg_replace('/\s+/u', ' ', trim($part)));

            return preg_replace('/^(.+?)\s+\1$/iu', '$1', $part);
        }, $parts ?: []);
        if (array_filter($parts) === []) {
            $parts = [$fallback('district'), $fallback('region')];
        }
        $address = collect($parts)->filter()->unique(fn ($part) => mb_strtolower($part))->implode(', ');
        $phones = collect([$fallback('phone'), $fallback('alternate_phone')])->map(self::phone(...))->filter()
            ->unique(fn ($phone) => preg_replace('/[^0-9]/', '', $phone))->values()->all();
        $email = $fallback('email');
        $accent = $settings?->theme_color;
        // Keep light brand colors usable as foreground text and on white paper.
        if (is_string($accent) && preg_match('/^#([0-9a-f]{6})$/i', $accent)) {
            [$red, $green, $blue] = array_map(fn ($value) => hexdec($value) / 255, str_split(substr($accent, 1), 2));
            $linear = fn ($channel) => $channel <= .04045 ? $channel / 12.92 : (($channel + .055) / 1.055) ** 2.4;
            $contrast = 1.05 / (.05 + .2126 * $linear($red) + .7152 * $linear($green) + .0722 * $linear($blue));
            $accent = $contrast >= 4.5 ? $accent : null;
        } else {
            $accent = null;
        }

        return $company->only(['company_name', 'tin_number', 'vrn_number']) + [
            'address' => $address, 'phones' => $phones, 'email' => $email, 'accent' => $accent,
        ];
    }

    public static function filename(Quotation $quotation): string
    {
        $company = strtoupper(Str::limit(Str::slug($quotation->company->company_name), 65, ''));
        $number = strtoupper(Str::limit(Str::slug($quotation->quotation_number), 40, ''));

        return trim($company.'-'.$number, '-').'.pdf';
    }
}
