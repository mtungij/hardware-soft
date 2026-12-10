<?php

namespace App\Http\Controllers;

use App\Models\CustomerMaterialAccount;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerMaterialStatementController
{
    public function __invoke(Request $request, CustomerMaterialAccount $customerMaterialAccount): StreamedResponse
    {
        $actor = $request->user();
        $account = $customerMaterialAccount;
        abort_unless($actor?->company_id && (int) $actor->company_id === (int) $account->company_id
            && $actor->canAccessBranch((int) $account->branch_id), 403);

        $account->load('customer');
        $transactions = $account->transactions()->where('company_id', $account->company_id)
            ->where('branch_id', $account->branch_id);
        $lastId = $transactions->max('id');

        return response()->stream(function () use ($account, $transactions, $lastId): void {
            echo view('customer-material-accounts.statement-print-header', compact('account'))->render();

            $running = 0.0;
            $last = null;
            do {
                $rows = (clone $transactions)->with(['actor', 'branch'])->withStatementNotes()
                    ->where('id', '<=', $lastId ?? 0)
                    ->when($last, fn ($query) => $query->where(fn ($cursor) => $cursor
                        ->where('transacted_at', '>', $last->transacted_at)
                        ->orWhere(fn ($next) => $next->where('transacted_at', $last->transacted_at)->where('id', '>', $last->id))))
                    ->orderBy('transacted_at')->orderBy('id')->limit(100)->get();
                foreach ($rows as $row) {
                    $running = round($running + (float) $row->credit_amount - (float) $row->debit_amount, 2);
                    $row->running_balance = $running;
                }
                echo view('customer-material-accounts.statement-print-rows', compact('rows'))->render();
                $last = $rows->last();
            } while ($rows->count() === 100);

            echo '</tbody></table></body></html>';
        }, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
