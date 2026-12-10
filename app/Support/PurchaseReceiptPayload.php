<?php

namespace App\Support;

final class PurchaseReceiptPayload
{
    public static function fingerprint(array $lines, string $date, ?string $notes, array $header, string $status, bool $systemGeneratedGrn): string
    {
        $defaultLocation = self::identifier($header['default_stock_location_id'] ?? null);
        $receiptLines = [];
        foreach ($lines as $itemId => $raw) {
            $line = is_array($raw) ? $raw : ['quantity' => $raw];
            $quantity = self::number($line['quantity'] ?? 0);
            if ($quantity === null || $quantity === 0.0) {
                continue;
            }

            $receiptLines[$itemId] = [
                'quantity' => $quantity,
                'location' => self::identifier($line['stock_location_id'] ?? null) ?? $defaultLocation,
                'batch_number' => self::text($line['batch_number'] ?? null, trimWhitespace: true),
                'expiry_date' => self::text($line['expiry_date'] ?? null),
                'notes' => self::text($line['notes'] ?? null),
                'markup' => self::number($line['markup_percentage'] ?? null),
            ];
        }
        ksort($receiptLines);

        $costs = [];
        $rawCosts = $header['additional_costs'] ?? [];
        foreach (is_array($rawCosts) ? $rawCosts : [$rawCosts] as $cost) {
            if (! is_array($cost)) {
                $costs[] = $cost;

                continue;
            }
            if (collect($cost)->every(fn ($value) => blank($value))) {
                continue;
            }
            $costs[] = [
                'type' => self::identifier($cost['type_id'] ?? null),
                'amount' => self::number($cost['amount'] ?? null),
                'payee' => self::text($cost['payee'] ?? null, trimWhitespace: true),
                'payment_method' => self::text($cost['payment_method'] ?? null, trimWhitespace: true),
                'payment_reference' => self::text($cost['payment_reference'] ?? null, trimWhitespace: true),
                'notes' => self::text($cost['notes'] ?? null, trimWhitespace: true),
            ];
        }
        // Charge rows are a multiset. Reordering them does not change the receipt.
        usort($costs, fn ($left, $right) => strcmp(json_encode($left, JSON_THROW_ON_ERROR), json_encode($right, JSON_THROW_ON_ERROR)));

        // Keep this format stable for committed submissions. An implicit receiving
        // location stays implicit so a later settings change cannot break a retry.
        return hash('sha256', json_encode([
            'version' => 1,
            'status' => $status,
            'received_date' => $date,
            'notes' => self::text($notes),
            'default_location' => $defaultLocation,
            'delivery_note' => self::text($header['supplier_delivery_note_number'] ?? null),
            'invoice' => self::text($header['supplier_invoice_number'] ?? null),
            'system_generated_grn' => $systemGeneratedGrn,
            'manual_grn' => $systemGeneratedGrn ? null : self::text($header['grn_number'] ?? null, trimWhitespace: true),
            'lines' => $receiptLines,
            'additional_costs' => $costs,
        ], JSON_THROW_ON_ERROR));
    }

    private static function number(mixed $value): mixed
    {
        if (is_numeric($value) && is_finite((float) $value)) {
            return (float) $value;
        }

        return self::text($value);
    }

    private static function identifier(mixed $value): mixed
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return ltrim((string) $value, '0') ?: '0';
        }

        return $value;
    }

    private static function text(mixed $value, bool $trimWhitespace = false): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = $trimWhitespace ? trim($value) : $value;

        return $value === '' ? null : $value;
    }
}
