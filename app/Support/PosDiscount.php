<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class PosDiscount
{
    public static function amount(float $gross, string $type, float $value): float
    {
        return $type === 'percentage'
            ? round(round($gross * 100) * $value / 100) / 100
            : round($value, 2);
    }

    public static function allocate(float $subtotal, string $type, float $value, array $grossTotals): array
    {
        $subtotalCents = (int) round($subtotal * 100);
        $discountCents = (int) round(self::amount($subtotal, $type, $value) * 100);
        if ($discountCents > $subtotalCents) {
            throw ValidationException::withMessages(['order_discount_value' => __('application.the_order_discount_cannot_exceed_the_sale_subtotal_fecde303')]);
        }

        $remaining = $discountCents;
        $grossCents = array_map(fn ($gross) => (int) round($gross * 100), $grossTotals);
        $last = array_key_last(array_filter($grossTotals, fn ($gross) => $gross > 0));
        $allocations = [];
        foreach ($grossCents as $index => $gross) {
            $cents = match (true) {
                $gross <= 0 => 0,
                $index === $last => min($remaining, $gross),
                default => (int) floor($discountCents * $gross / max(1, $subtotalCents)),
            };
            $remaining -= $cents;
            $allocations[$index] = $cents;
        }
        // A small final line can have less value than the accumulated rounding remainder.
        foreach (array_reverse($allocations, preserve_keys: true) as $index => $cents) {
            if ($remaining === 0) {
                break;
            }
            $extra = min($remaining, $grossCents[$index] - $cents);
            $allocations[$index] += $extra;
            $remaining -= $extra;
        }

        return [$discountCents / 100, array_map(fn ($cents) => $cents / 100, $allocations)];
    }
}
