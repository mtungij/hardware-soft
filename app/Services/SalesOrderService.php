<?php

namespace App\Services;

use App\Models\DocumentSequence;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\InventorySettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesOrderService
{
    public function __construct(private PosQuotationService $pricing, private DocumentNumberService $numbers) {}

    public function visible(User $user): Builder
    {
        $locations = $this->pricing->permittedLocations($user)->select('stock_locations.id');

        return BranchAccess::scopeAccessibleToUser(SalesOrder::withoutGlobalScopes([CompanyScope::class, BranchScope::class]), $user)
            ->whereIn('stock_location_id', clone $locations)
            ->whereDoesntHave('items', fn ($items) => $items->whereNotIn('stock_location_id', $locations));
    }

    public function find(User $user, int $id, string $permission, bool $lock = false): SalesOrder
    {
        abort_unless($user->can($permission) && ($permission !== 'sales_orders.convert' || $user->can('sales.create')), 403);

        return $this->visible($user)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    public function create(User $user, int $branch, ?int $customerId, array $cart, string $saleType, array $discount, string $key, ?int $fallback, array $details = [], ?string $previewToken = null): SalesOrder
    {
        abort_unless($user->can('sales_orders.create') && $user->can('sales_orders.print')
            && $user->canAccessBranch($branch) && Str::isUuid($key), 403);
        $prior = fn (bool $lock = false) => $this->visible($user)->withTrashed()->where('created_by', $user->id)
            ->where('submission_key', $key)->when($lock, fn ($rows) => $rows->lockForUpdate())->first();
        if ($existing = $prior()) {
            $this->ensurePrintableSubmission($existing);

            return $existing;
        }

        $customer = $this->pricing->customer($user, $branch, $customerId);
        $details += ['order_name' => $customer?->name, 'order_phone' => $customer?->phone, 'order_notes' => null, 'order_paper' => null];
        $details = validator(array_map(fn ($value) => is_string($value) ? Str::trim($value) : $value, $details), [
            'order_name' => 'required|string|max:255',
            'order_phone' => 'nullable|string|max:30',
            'order_notes' => 'nullable|string|max:2000',
            'order_paper' => 'nullable|in:'.implode(',', InventorySettings::RECEIPT_PAPER_SIZES),
        ], attributes: [
            'order_name' => __('sales_orders.customer_name'), 'order_phone' => __('sales_orders.customer_phone'),
            'order_notes' => __('sales_orders.notes'), 'order_paper' => __('sales_orders.paper_size'),
        ])->validate();
        $snapshot = $this->pricing->prepare($user, $branch, $cart, $saleType, $discount, $fallback, requireSelectedLocation: true);
        if ($previewToken !== null && $previewToken !== self::snapshotToken($snapshot)) {
            throw ValidationException::withMessages(['order_preview' => __('sales_orders.preview_changed')]);
        }

        return DB::transaction(function () use ($user, $branch, $customer, $snapshot, $key, $prior, $details) {
            $reference = $this->numbers->next($user->company_id, DocumentSequence::SALES_ORDER, 'ORD');
            if ($existing = $prior(true)) {
                $this->ensurePrintableSubmission($existing);

                return $existing;
            }

            $order = SalesOrder::create([
                'company_id' => $user->company_id, 'branch_id' => $branch,
                'stock_location_id' => $snapshot['items'][0]['stock_location_id'],
                'customer_id' => $customer?->id, 'created_by' => $user->id,
                'customer_name' => $details['order_name'], 'customer_phone' => filled($details['order_phone']) ? $details['order_phone'] : null,
                'notes' => filled($details['order_notes']) ? $details['order_notes'] : null,
                'paper_size' => $details['order_paper'], 'salesperson' => $user->name,
                'currency' => $user->company->currency ?: 'TZS', 'reference' => $reference,
                'submission_key' => $key, 'pricing' => $snapshot['pos_pricing'], 'status' => 'awaiting_payment',
            ] + array_intersect_key($snapshot, array_flip(['subtotal', 'discount_amount', 'tax_amount', 'total_amount'])));
            $order->items()->createMany(array_map(fn ($row) => ['snapshot' => $row, 'stock_location_id' => $row['stock_location_id']], $snapshot['items']));

            return $order;
        }, attempts: 3);
    }

    private function ensurePrintableSubmission(SalesOrder $order): void
    {
        if ($order->trashed()) {
            throw ValidationException::withMessages(['order_preview' => __('sales_orders.deleted_submission')]);
        }
    }

    public function lines(SalesOrder $order): array
    {
        return $order->items()->with(['stockLocation' => fn ($query) => $query->withoutGlobalScopes()
            ->where('company_id', $order->company_id)->where('branch_id', $order->branch_id)->select('id', 'name', 'type')])
            ->orderBy('id')->limit(PosQuotationService::MAX_LINES)->get()->map(function (SalesOrderItem $item): array {
                $line = $item->snapshot;
                $line['stock_location_id'] = $item->stock_location_id;
                $line['stock_location_name_snapshot'] ??= $item->stockLocation
                    ? InventorySettings::stockLocationLabel($item->stockLocation)
                    : __('sales_orders.location_unavailable');

                return $line;
            })->all();
    }

    public function restore(User $user, SalesOrder $order): array
    {
        $this->ensureOpen($order);
        $saved = $this->lines($order);
        $cart = array_map(fn ($line) => [
            'product_id' => $line['product_id'], 'stock_location_id' => $line['stock_location_id'],
            'unit_selection' => $line['pos_pricing']['selection'], 'quantity' => $line['transaction_quantity'],
            'discount_type' => $line['pos_pricing']['discount_type'], 'discount_value' => $line['pos_pricing']['discount_value'],
        ], $saved);
        $discount = $order->pricing;
        $warnings = [];
        if ($discount['mode'] !== 'none' && ! $user->can('sales.discount')) {
            $discount['mode'] = 'none';
            $warnings[] = __('pos_quotations.discount_removed');
        }

        return $this->pricing->prepare($user, $order->branch_id, $cart, $discount['sale_type'], $discount, requireSelectedLocation: true)
            + ['saved' => $saved, 'warnings' => $warnings];
    }

    public function ensureOriginalLocations(array $saved, array $cart): void
    {
        $sources = fn (array $lines) => collect($lines)->mapToGroups(fn (array $line) => [
            (int) ($line['product_id'] ?? 0) => (int) ($line['stock_location_id'] ?? 0),
        ])->map(fn ($locations) => $locations->unique()->sort()->values()->all());
        $current = $sources($cart);
        foreach ($sources($saved) as $product => $locations) {
            if ($current->get($product) !== $locations) {
                throw ValidationException::withMessages(['order' => __('sales_orders.original_locations')]);
            }
        }
    }

    public function ensureOpen(SalesOrder $order): void
    {
        if ($order->status !== 'awaiting_payment') {
            throw ValidationException::withMessages(['order' => __('sales_orders.closed')]);
        }
    }

    public function cancel(User $user, int $id, string $reason): void
    {
        $data = validator(['reason' => trim($reason)], ['reason' => 'required|string|min:3|max:500'])->validate();
        DB::transaction(function () use ($user, $id, $data) {
            $order = $this->find($user, $id, 'sales_orders.cancel', lock: true);
            $this->ensureOpen($order);
            $order->update([
                'status' => 'cancelled', 'cancelled_by' => $user->id,
                'cancelled_at' => now(), 'cancellation_reason' => $data['reason'],
            ]);
        });
    }

    public function delete(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            // Conversion acquires the same order lock before posting a sale.
            $order = $this->find($user, $id, 'sales_orders.delete', lock: true);
            abort_unless($user->canAccessBranch($order->branch_id), 403);

            if ($order->status !== 'cancelled' || $order->sale()->withoutGlobalScopes()->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['order' => __('sales_orders.delete_ineligible')]);
            }

            $order->update(['deleted_by' => $user->id]);
            $order->delete();
        }, attempts: 3);
    }

    public static function reviewToken(array $lines, array $discounts, array $taxes, float $subtotal, float $discount, float $vat, bool $vatEnabled): string
    {
        $money = fn ($value) => round((float) $value, 2);

        return hash('sha256', json_encode([
            PosQuotationService::reviewToken($lines, $subtotal, $discount, $vat, $vatEnabled),
            array_map($money, $discounts), array_map($money, $taxes),
        ], JSON_THROW_ON_ERROR));
    }

    public static function snapshotToken(array $snapshot): string
    {
        $items = $snapshot['items'];
        $lines = array_map(fn ($line) => PosQuotationService::reviewLine(
            $line['product_id'], $line['stock_location_id'], $line['transaction_unit_id'], $line['product_unit_conversion_id'],
            $snapshot['pos_pricing']['sale_type'], $line['transaction_quantity'], $line['conversion_factor_snapshot'],
            $line['base_quantity'], $line['unit_price'],
        ), $items);

        return self::reviewToken($lines, array_column($items, 'discount_amount'), array_column($items, 'tax_amount'),
            $snapshot['subtotal'], $snapshot['discount_amount'], $snapshot['tax_amount'], $snapshot['pos_pricing']['vat']);
    }
}
