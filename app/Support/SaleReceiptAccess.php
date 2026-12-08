<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

final class SaleReceiptAccess
{
    private const CHECKOUT_SESSION_KEY = 'pos.checkout_receipt';

    public static function rememberCheckout(User $user, Sale $sale): bool
    {
        $expires = $sale->created_at?->copy()->addMinutes(10)->timestamp;
        if ($expires === null || $expires <= now()->timestamp) {
            return false;
        }

        session()->put(self::CHECKOUT_SESSION_KEY, [
            'sale' => (int) $sale->id,
            'user' => (int) $user->id,
            'expires' => $expires,
        ]);

        return true;
    }

    public static function authorize(?Authenticatable $user, Sale $sale, bool $checkout = false): void
    {
        abort_unless($user instanceof User, 403);

        if (! $checkout) {
            AuthorizationScope::authorizeSale($user, $sale);
            abort_unless($user->can('print receipt'), 403);

            return;
        }

        $grant = session()->get(self::CHECKOUT_SESSION_KEY, []);
        abort_unless($user->can('sales.create')
            && ($grant['sale'] ?? null) === (int) $sale->id
            && ($grant['user'] ?? null) === (int) $user->id
            && ($grant['expires'] ?? 0) > now()->timestamp
            && $sale->status === 'completed'
            && (int) $sale->created_by === (int) $user->id
            && AuthorizationScope::canAccessSale($user, $sale), 403);
    }

    public static function forgetCheckout(): void
    {
        session()->forget(self::CHECKOUT_SESSION_KEY);
    }
}
