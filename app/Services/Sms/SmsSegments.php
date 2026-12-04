<?php

namespace App\Services\Sms;

final class SmsSegments
{
    private const BASIC = '@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà'."\n\r";

    private const EXTENDED = "^{}\\[~]|€\f";

    public static function count(string $message): array
    {
        $characters = mb_str_split($message);
        $units = [];
        $alphabet = 'GSM-7';
        foreach ($characters as $character) {
            if (str_contains(self::BASIC, $character)) {
                $units[] = 1;
            } elseif (str_contains(self::EXTENDED, $character)) {
                $units[] = 2;
            } else {
                $alphabet = 'Unicode';
                $units = array_map(fn ($value) => strlen(mb_convert_encoding($value, 'UTF-16BE', 'UTF-8')) / 2, $characters);
                break;
            }
        }

        [$single, $multipart] = $alphabet === 'GSM-7' ? [160, 153] : [70, 67];
        $segments = 0;
        if ($units !== []) {
            $segments = 1;
            if (array_sum($units) > $single) {
                $used = 0;
                foreach ($units as $width) {
                    if ($used + $width > $multipart) {
                        $segments++;
                        $used = 0;
                    }
                    $used += $width;
                }
            }
        }

        return ['characters' => count($characters), 'segments' => $segments, 'alphabet' => $alphabet];
    }
}
