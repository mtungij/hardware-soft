<?php

namespace App\Support;

use InvalidArgumentException;

final class WhatsAppPhone
{
    public static function normalize(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: '';

        if (str_starts_with($digits, '0')) {
            $digits = '255'.substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '255'.$digits;
        }

        if (! preg_match('/^255[67]\d{8}$/', $digits)) {
            throw new InvalidArgumentException(__('application.enter_a_valid_tanzania_mobile_number_e27a3051'));
        }

        return $digits;
    }

    public static function normalizeInternational(?string $phone): string
    {
        if (! preg_match('/^\+?[0-9 ()-]+$/D', trim((string) $phone))) {
            throw new InvalidArgumentException(__('pos_quotations.invalid_phone'));
        }

        $digits = preg_replace('/[^0-9]/', '', $phone);
        if (! str_starts_with(trim($phone), '+') && preg_match('/^0[67][0-9]{8}$/D', $digits)) {
            return self::normalize($digits);
        }

        if (! preg_match('/^[1-9][0-9]{7,14}$/D', $digits)
            || (str_starts_with($digits, '255') && ! preg_match('/^255[67][0-9]{8}$/D', $digits))) {
            throw new InvalidArgumentException(__('pos_quotations.invalid_phone'));
        }

        return $digits;
    }
}
