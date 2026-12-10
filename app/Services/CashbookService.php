<?php

namespace App\Services;

use App\Models\CashbookSession;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashbookService
{
    public function __construct(private CashbookTransactions $transactions) {}

    public function totals(int $branchId, string $date): array
    {
        $actor = BranchAccess::staff();
        abort_unless($actor?->company_id, 403);

        return $this->drawerTotals($actor, $branchId, $date);
    }

    private function drawerTotals(User $actor, int $branchId, string $date): array
    {
        $sources = $this->transactions->query($actor, $branchId, $date, $date, 'cash')
            ->select('source')->selectRaw('SUM(cash_in - cash_out) AS net')->groupBy('source')->pluck('net', 'source');
        $cashSales = (float) $sources->get('sale', 0);
        $customerPayments = (float) $sources->get('customer_payment', 0);
        $supplierPayments = -(float) $sources->get('supplier_payment', 0);
        $expenses = -(float) $sources->get('expense', 0);

        return [
            'cash_sales' => $cashSales,
            'customer_payments' => $customerPayments,
            'supplier_payments' => $supplierPayments,
            'expenses' => $expenses,
            'cash_in' => $cashSales + $customerPayments + (float) $sources->get('material_deposit', 0),
            'cash_out' => $supplierPayments + $expenses - (float) $sources->get('material_refund', 0),
        ];
    }

    public function openSession(int $branchId, string $date, float $openingCash, int $openedBy, ?string $notes = null): CashbookSession
    {
        $actor = BranchAccess::staff() ?? User::findOrFail($openedBy);
        abort_unless($actor && (int) $actor->id === $openedBy && $actor->can('manage cashbook') && $actor->canAccessBranch($branchId), 403);

        return DB::transaction(function () use ($actor, $branchId, $date, $openingCash, $openedBy, $notes) {
            BranchAccess::branches($actor)->whereKey($branchId)->lockForUpdate()->firstOrFail();
            if (CashbookSession::query()->where('company_id', $actor->company_id)->where('branch_id', $branchId)->whereDate('session_date', $date)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['session_date' => __('application.this_branch_already_has_an_open_cashbook_session_for_the_selected_date_23f02238')]);
            }

            $totals = $this->drawerTotals($actor, $branchId, $date);
            $expected = $openingCash + $totals['cash_in'] - $totals['cash_out'];

            return CashbookSession::create([
                'company_id' => $actor->company_id,
                'branch_id' => $branchId,
                'session_date' => $date,
                'opening_cash' => $openingCash,
                ...$totals,
                'expected_cash' => $expected,
                'status' => 'open',
                'opened_by' => $openedBy,
                'notes' => $notes,
            ]);
        });
    }

    public function refreshSession(CashbookSession $session): CashbookSession
    {
        $actor = BranchAccess::staff() ?? User::findOrFail($session->opened_by);
        abort_unless($actor && (int) $actor->company_id === (int) $session->company_id && $actor->canAccessBranch((int) $session->branch_id), 403);
        if ($session->status === 'closed') {
            return $session;
        }

        $totals = $this->drawerTotals($actor, $session->branch_id, $session->session_date->toDateString());
        $expected = (float) $session->opening_cash + $totals['cash_in'] - $totals['cash_out'];
        CashbookSession::query()->whereKey($session->id)->where('status', 'open')
            ->update([...$totals, 'expected_cash' => $expected]);

        return $session->refresh();
    }

    public function closeSession(CashbookSession $session, float $actualCash, int $closedBy, ?string $notes = null): CashbookSession
    {
        $actor = BranchAccess::staff() ?? User::findOrFail($closedBy);
        abort_unless($actor && (int) $actor->id === $closedBy && $actor->can('manage cashbook')
            && (int) $actor->company_id === (int) $session->company_id && $actor->canAccessBranch((int) $session->branch_id), 403);

        return DB::transaction(function () use ($session, $actualCash, $closedBy, $notes) {
            $session = CashbookSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status === 'closed') {
                throw ValidationException::withMessages(['cashbook' => __('application.closed_cashbook_sessions_cannot_be_edited_12f70eeb')]);
            }

            $session = $this->refreshSession($session);
            $session->update([
                'actual_cash' => $actualCash,
                'difference' => $actualCash - (float) $session->expected_cash,
                'status' => 'closed',
                'closed_by' => $closedBy,
                'closed_at' => now(),
                'notes' => $notes ?? $session->notes,
            ]);

            return $session->refresh();
        });
    }
}
