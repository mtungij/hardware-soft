<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Support\SaleReceiptAccess;
use Illuminate\Http\RedirectResponse;

class CompletePosReceiptController extends Controller
{
    public function __invoke(Sale $sale): RedirectResponse
    {
        $checkout = request()->routeIs('sales.receipt.checkout.complete');
        SaleReceiptAccess::authorize(request()->user(), $sale, $checkout);
        if ($checkout) {
            SaleReceiptAccess::forgetCheckout();
        }

        session()->flash(
            'success',
            "Mauzo yamekamilika kwa mafanikio. Risiti {$sale->sale_number} imehifadhiwa."
        );

        return new RedirectResponse(request()->user()->can('sales.create')
            ? route('pos.index')
            : route('sales.show', $sale));
    }
}
