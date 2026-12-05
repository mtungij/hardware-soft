<?php

namespace App\Http\Controllers;

use App\Models\CustomerPayment;
use App\Models\Sale;
use App\Support\AuthorizationScope;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerPaymentReceiptController extends Controller
{
    public function __invoke(Request $request, int $payment): View
    {
        $user = $request->user();
        $canViewAccount = $user->canAny(['receive customer payments', 'view customer statements', 'approve customer receipts']);
        abort_unless($canViewAccount || $user->canAny(['receive sale payments', 'sales.edit']), 403);
        $payment = BranchAccess::scopeAccessibleToUser(CustomerPayment::withoutGlobalScopes(), $user)
            ->with(['company', 'branch', 'customer', 'receivedBy'])->findOrFail($payment);
        $sales = $payment->allocations()->where('company_id', $user->company_id)->select('sale_id');
        $references = AuthorizationScope::sales(Sale::withoutGlobalScopes()->whereIn('id', $sales), $user)
            ->orderBy('id')->limit(20)->pluck('sale_number');
        abort_unless($canViewAccount || ($user->can('sales.view') && $references->isNotEmpty()), 403);

        return view('sales-orders.payment-receipt', compact('payment', 'references'));
    }
}
