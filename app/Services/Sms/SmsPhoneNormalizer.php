<?php

namespace App\Services\Sms;

use Illuminate\Validation\ValidationException;

final class SmsPhoneNormalizer
{
    public static function normalize(string $value): string
    {
        $phone = preg_replace('/[\x20\t().-]+/', '', trim($value));
        if (preg_match('/^0[67][0-9]{8}$/D', $phone)) {
            return '+255'.substr($phone, 1);
        }
        if (preg_match('/^255[267][0-9]{8}$/D', $phone)) {
            return '+'.$phone;
        }
        if (preg_match('/^\+[1-9][0-9]{6,14}$/D', $phone)
            && (! str_starts_with($phone, '+255') || preg_match('/^\+255[267][0-9]{8}$/D', $phone))) {
            return $phone;
        }

        throw ValidationException::withMessages(['sms_phone' => __('sms.invalid_phone')]);
    }
}
