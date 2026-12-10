<?php

namespace App\Services;

use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\UiText;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CashbookTransactions
{
    public function query(User $actor, ?int $branch, ?string $from, ?string $to, string $method = ''): Builder
    {
        $branch = BranchAccess::resolve($actor, $branch);
        $company = (int) $actor->company_id;
        $end = $to ? Carbon::parse($to)->addDay()->toDateString() : null;

        $payments = fn (string $table, string $date, string $branchColumn = 'p.branch_id') => DB::table("$table as p")
            ->where('p.company_id', $company)
            ->when($branch, fn ($query) => $query->where($branchColumn, $branch))
            ->when($from, fn ($query) => $query->where("p.$date", '>=', $from))
            ->when($end, fn ($query) => $query->where("p.$date", '<', $end))
            ->where('p.amount', '>', 0)
            ->where(fn ($query) => $query->whereNull('p.payment_method')->orWhere('p.payment_method', '!=', 'credit'))
            ->when($method !== '', function (Builder $query) use ($method): void {
                if (preg_match('/^method:([1-9][0-9]*)$/D', $method, $parts)) {
                    $query->where('p.payment_method_id', $parts[1]);
                } else {
                    $query->whereRaw("COALESCE(p.payment_method_type_snapshot, NULLIF(p.payment_method, ''), 'other') = ?", [$method]);
                }
            });

        $sales = $payments('sale_payments', 'payment_date', 's.branch_id')
            ->join('sales as s', fn (JoinClause $join) => $join->on('s.id', '=', 'p.sale_id')->on('s.company_id', '=', 'p.company_id'))
            ->where('s.status', 'completed')->whereNull('p.customer_payment_id');
        $this->joinName($sales, 'customers', 's.customer_id');
        $this->columns($sales, 'payment_date', 's.branch_id', 'COALESCE(p.reference_number, s.sale_number)', 's.notes', 'n.name', "'sale'", 'p.amount', '0');

        $customer = $payments('customer_payments', 'payment_date');
        $this->joinName($customer, 'customers', 'p.customer_id');
        $this->columns($customer, 'payment_date', 'p.branch_id', 'COALESCE(p.receipt_number, p.reference_number)', 'p.notes', 'n.name', "'customer_payment'", 'p.amount', '0');

        $supplier = $payments('supplier_payments', 'payment_date');
        $this->joinName($supplier, 'suppliers', 'p.supplier_id');
        $this->columns($supplier, 'payment_date', 'p.branch_id', 'p.reference_number', 'p.notes', 'n.name', "'supplier_payment'", '0', 'p.amount');

        $expense = $payments('expenses', 'expense_date');
        $this->joinName($expense, 'expense_categories', 'p.expense_category_id');
        $this->columns($expense, 'expense_date', 'p.branch_id', 'p.reference_number', 'p.notes', 'n.name', "'expense'", '0', 'p.amount');

        $material = $payments('customer_material_cash_transactions', 'transacted_at')
            ->whereIn('p.transaction_type', ['deposit', 'refund'])
            ->join('customer_material_accounts as a', fn (JoinClause $join) => $join
                ->on('a.id', '=', 'p.customer_material_account_id')->on('a.company_id', '=', 'p.company_id')->on('a.branch_id', '=', 'p.branch_id'));
        $this->joinName($material, 'customers', 'a.customer_id');
        $this->columns($material, 'transacted_at', 'p.branch_id', 'p.reference_number', 'COALESCE(p.notes, p.reason)', 'n.name',
            "CASE WHEN p.transaction_type = 'deposit' THEN 'material_deposit' ELSE 'material_refund' END",
            "CASE WHEN p.transaction_type = 'deposit' THEN p.amount ELSE 0 END",
            "CASE WHEN p.transaction_type = 'refund' THEN p.amount ELSE 0 END");

        return DB::query()->fromSub($sales->unionAll($customer)->unionAll($supplier)->unionAll($expense)->unionAll($material), 'entries');
    }

    public function ordered(Builder $entries): Builder
    {
        return (clone $entries)->orderByDesc('transaction_date')->orderBy('source')->orderByDesc('transaction_id');
    }

    public function summary(User $actor, ?int $branch, ?string $from, string $method, Builder $entries): array
    {
        $totals = (clone $entries)->selectRaw('COALESCE(SUM(cash_in), 0) AS cash_in, COALESCE(SUM(cash_out), 0) AS cash_out')->first();
        $opening = $from ? $this->opening($actor, $branch, $from, $method) : 0.0;

        return [
            'opening' => $opening, 'cash_in' => (float) $totals->cash_in, 'cash_out' => (float) $totals->cash_out,
            'closing' => round($opening + (float) $totals->cash_in - (float) $totals->cash_out, 2),
        ];
    }

    public function paymentOptions(User $actor, ?int $branch): array
    {
        $branches = BranchAccess::branches($actor)->select('branches.id')
            ->when($branch, fn ($query) => $query->whereKey($branch));

        return PaymentMethod::withoutGlobalScopes()->where('company_id', $actor->company_id)
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhereIn('branch_id', $branches->toBase()))
            ->orderBy('display_name')->pluck('display_name', 'id')->all();
    }

    public static function paymentLabel(object $entry): string
    {
        return $entry->payment_name ?: UiText::label($entry->payment_type);
    }

    private function opening(User $actor, ?int $branch, string $from, string $method): float
    {
        $prior = $this->query($actor, $branch, null, Carbon::parse($from)->subDay()->toDateString(), $method);
        $openingCash = 0;
        if ($method === '' || $method === 'cash') {
            // The first recorded drawer opening anchors its branch from that date.
            $branches = BranchAccess::branches($actor)->select('branches.id')
                ->when($branch, fn ($query) => $query->whereKey($branch));
            $sessions = DB::table('cashbook_sessions')->where('company_id', $actor->company_id)
                ->whereIn('branch_id', $branches->toBase())->where('session_date', '<=', $from)
                ->select('branch_id', 'session_date', 'opening_cash')
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY branch_id ORDER BY session_date, id) AS sequence');
            $anchors = DB::query()->fromSub($sessions, 'ranked_sessions')->where('sequence', 1);
            $openingCash = (clone $anchors)->sum('opening_cash');
            $prior->leftJoinSub($anchors, 'anchor', 'anchor.branch_id', '=', 'entries.branch_id')
                ->where(fn ($query) => $query->where('entries.payment_type', '!=', 'cash')
                    ->orWhereNull('anchor.session_date')->orWhereColumn('transaction_date', '>=', 'anchor.session_date'));
        }

        return round($openingCash + (float) $prior->selectRaw('COALESCE(SUM(cash_in - cash_out), 0) AS net')->first()->net, 2);
    }

    private function joinName(Builder $query, string $table, string $foreignKey): void
    {
        $query->leftJoin("$table as n", fn (JoinClause $join) => $join
            ->on('n.id', '=', $foreignKey)->on('n.company_id', '=', 'p.company_id'));
    }

    private function columns(Builder $query, string $date, string $branch, string $reference, string $notes, string $party, string $source, string $in, string $out): void
    {
        $query->join('branches as b', fn (JoinClause $join) => $join->on('b.id', '=', $branch)->on('b.company_id', '=', 'p.company_id'))
            ->selectRaw("p.$date AS transaction_date, p.id AS transaction_id, $branch AS branch_id, b.name AS branch_name,
                $reference AS reference, $notes AS notes, $party AS party, $source AS source,
                p.payment_method_name_snapshot AS payment_name,
                COALESCE(p.payment_method_type_snapshot, NULLIF(p.payment_method, ''), 'other') AS payment_type,
                $in AS cash_in, $out AS cash_out");
    }
}
