<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\GoodsReceivingNote;
use App\Models\GoodsReceivingNoteItem;
use App\Models\Product;
use App\Models\ProductUnitConversion;
use App\Models\Purchase;
use App\Models\PurchaseCostType;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\Scopes\CompanyScope;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Support\AuthorizationScope;
use App\Support\InventorySettings;
use App\Support\NumberFormatter;
use App\Support\PosCatalog;
use App\Support\PosDiscount;
use App\Support\PosSaleDate;
use App\Support\PurchaseReceiptPayload;
use App\Support\UiText;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class InventoryService
{
    public function saleTaxPerUnit(Product $product, float $unitPrice): float
    {
        return $product->taxable ? round($unitPrice * 0.18, 2) : 0.0;
    }

    public function getMainStoreLocation(int $branchId, ?int $locationId = null): StockLocation
    {
        return $this->resolveLocation($branchId, true, $locationId);
    }

    public function getDispensingLocation(int $branchId, ?int $locationId = null): StockLocation
    {
        return $this->resolveLocation($branchId, false, $locationId);
    }

    public function findDispensingLocation(int $companyId, int $branchId): ?StockLocation
    {
        $locations = StockLocation::query()->where('company_id', $companyId)->where('branch_id', $branchId);

        return $this->preferredInventoryLocation($this->dispensingSaleLocations($locations), $companyId);
    }

    private function dispensingSaleLocations(Builder $locations): Builder
    {
        return $locations->where('status', 'active')->where('is_active', true)->where('can_receive_stock', true)
            ->where(fn ($query) => $query->where('type', 'dispensing')->orWhere('is_dispensing_location', true))
            ->sellable();
    }

    private function preferredInventoryLocation(Builder $valid, int $companyId): ?StockLocation
    {
        $locationId = Setting::query()->where('company_id', $companyId)->value('default_stock_location_id');

        return ($locationId ? (clone $valid)->find($locationId) : null)
            ?? $valid->orderByDesc('is_default')->orderBy('id')->first();
    }

    private function resolveLocation(int $branchId, bool $warehouse, ?int $locationId): StockLocation
    {
        return DB::transaction(function () use ($branchId, $warehouse, $locationId) {
            // Serialize default creation against other settings saves for this branch.
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();
            $locations = StockLocation::query()->where('company_id', $branch->company_id)->where('branch_id', $branchId);
            $valid = $warehouse
                ? (clone $locations)->warehouseReceiving()
                : $this->dispensingSaleLocations(clone $locations);

            if ($locationId !== null) {
                return $this->selectInventoryLocation($branchId, $warehouse, $locationId);
            }

            if ($location = $this->preferredInventoryLocation($valid, (int) $branch->company_id)) {
                return $location;
            }

            $code = $warehouse ? 'MAIN-STORE' : 'DISPENSING';
            // Deleted and inactive rows still occupy the database unique key.
            if ((clone $locations)->withTrashed()->where('code', $code)->exists()) {
                throw ValidationException::withMessages([
                    'default_stock_location_id' => "The {$code} code is already in use by an unavailable or incompatible location. Create or select an active ".($warehouse ? 'warehouse/store' : 'dispensing location').' that can receive stock in this branch. Existing locations have not been changed.',
                ]);
            }

            // Match the actual unique key; type is a creation attribute, never a lookup key.
            $location = StockLocation::query()->firstOrCreate(
                ['branch_id' => $branchId, 'code' => $code],
                [
                    'company_id' => $branch->company_id,
                    'type' => $warehouse ? 'store' : 'dispensing',
                    'name' => $warehouse ? 'Main Store' : 'Dispensing Area',
                    'status' => 'active', 'is_active' => true,
                    'is_default' => $warehouse,
                    'is_dispensing_location' => ! $warehouse,
                    'can_receive_stock' => true, 'can_issue_stock' => true,
                    'can_sell' => true, 'is_sellable' => true,
                    'can_transfer' => $warehouse, 'can_transfer_to_dispensing' => $warehouse,
                ],
            );

            // Also validate the winner if another writer inserted the code concurrently.
            return $this->selectInventoryLocation($branchId, $warehouse, (int) $location->id);
        });
    }

    public function selectInventoryLocation(int $branchId, bool $warehouse, int $locationId): StockLocation
    {
        $branch = Branch::query()->findOrFail($branchId);
        $location = StockLocation::query()->where('company_id', $branch->company_id)
            ->where('branch_id', $branchId)->when($warehouse, fn ($query) => $query->warehouseReceiving())->find($locationId);
        $compatible = $location && ($warehouse || ($location->isActive() && $location->can_receive_stock
            && ($location->type === 'dispensing' || $location->is_dispensing_location) && $location->can_sell && $location->is_sellable));
        if (! $compatible) {
            throw ValidationException::withMessages(['default_stock_location_id' => 'Select an active, compatible receiving location in this company and branch.']);
        }

        return $location;
    }

    /** Active dispensing-classified locations in a branch, including selling counters. */
    public function getDispensingLocations(int $branchId): EloquentCollection
    {
        return StockLocation::query()
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->where('status', 'active')
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('type', 'dispensing')->orWhere('is_dispensing_location', true))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    public function getProductStock(int $productId, int $stockLocationId, ?int $branchId, ?int $companyId = null): float
    {
        return $this->getProductStocks([$productId], $stockLocationId, $branchId, $companyId)[$productId] ?? 0;
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, float>
     */
    public function getProductStocks(array $productIds, int $stockLocationId, ?int $branchId, ?int $companyId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        return StockMovement::query()
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->whereIn('product_id', $productIds)
            ->where('stock_location_id', $stockLocationId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->select('product_id')
            ->selectSignedQuantity()
            ->groupBy('product_id')
            ->pluck('signed_quantity', 'product_id')
            ->map(fn ($quantity) => (float) $quantity)
            ->all();
    }

    public function quotationStock(int $companyId, int $branchId, array $productIds, array $locationIds): array
    {
        return StockMovement::query()->where('company_id', $companyId)->where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)->whereIn('stock_location_id', $locationIds)
            ->select('product_id', 'stock_location_id')->selectSignedQuantity()->groupBy('product_id', 'stock_location_id')
            ->toBase()->get()->mapWithKeys(fn ($row) => [$row->product_id.':'.$row->stock_location_id => (float) $row->signed_quantity])->all();
    }

    public function getProductTotalStock(int $productId, int $branchId): float
    {
        return (float) StockMovement::query()
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->selectSignedQuantity()
            ->toBase()->first()->signed_quantity;
    }

    public function getStoreStock(int $productId, int $branchId): float
    {
        $location = $this->getMainStoreLocation($branchId);

        return $this->getProductStock($productId, $location->id, $branchId);
    }

    public function getDispensingStock(int $productId, int $branchId): float
    {
        if (! InventorySettings::warehouseEnabled()) {
            $location = $this->getDispensingLocation($branchId);

            return $this->getProductStock($productId, $location->id, $branchId);
        }

        return $this->getDispensingLocations($branchId)
            ->sum(fn (StockLocation $location) => $this->getProductStock($productId, $location->id, $branchId));
    }

    public function getAverageCost(int $productId, int $stockLocationId, ?int $branchId = null, ?int $companyId = null): float
    {
        if ($companyId === null && $branchId === null) {
            $companyId = StockLocation::query()->whereKey($stockLocationId)->value('company_id');
        }

        $incoming = StockMovement::query()
            ->where('product_id', $productId)
            ->where('stock_location_id', $stockLocationId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
            ->whereIn('movement_type', StockMovement::POSITIVE_TYPES)
            ->whereNotNull('unit_cost')
            ->selectRaw('SUM(quantity) AS incoming_quantity, SUM(quantity * unit_cost) AS incoming_value')
            ->toBase()->first();

        $quantity = (float) $incoming->incoming_quantity;

        if ($quantity <= 0) {
            return 0;
        }

        return round((float) $incoming->incoming_value / $quantity, 6);
    }

    public function getLocationAcquisitionCost(int $productId, int $stockLocationId, ?int $branchId = null): float
    {
        $location = StockLocation::query()->findOrFail($stockLocationId);

        $incoming = StockMovement::query()
            ->where('company_id', $location->company_id)
            ->where('product_id', $productId)
            ->where('stock_location_id', $stockLocationId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereIn('movement_type', StockMovement::POSITIVE_TYPES)
            ->selectRaw('SUM(quantity) AS incoming_quantity')
            ->selectRaw('SUM(quantity * COALESCE(location_acquisition_unit_cost, unit_cost, 0)) AS incoming_value')
            ->toBase()
            ->first();

        $quantity = (float) ($incoming->incoming_quantity ?? 0);

        if ($quantity <= 0) {
            return 0;
        }

        return round((float) ($incoming->incoming_value ?? 0) / $quantity, 6);
    }

    public function generatePurchaseReference(): string
    {
        $prefix = 'PO-'.now()->format('Ymd').'-';
        $lastNumber = 0;

        // References are globally unique, even when purchases are hidden by access scopes.
        // Read the reference itself: creation dates and row counts can diverge after imports or deletions.
        foreach (Purchase::withoutGlobalScopes()->where('reference_number', 'like', $prefix.'%')->pluck('reference_number') as $reference) {
            $suffix = substr($reference, strlen($prefix));

            if (ctype_digit($suffix)) {
                $lastNumber = max($lastNumber, (int) $suffix);
            }
        }

        return $prefix.str_pad((string) ($lastNumber + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Return a non-reserved preview. The number is allocated atomically at save time.
     */
    public function generateGrnNumber(int $companyId, ?int $year = null): string
    {
        $year ??= (int) now()->format('Y');
        $lastNumber = (int) (DocumentSequence::query()
            ->where('company_id', $companyId)
            ->where('document_type', DocumentSequence::GOODS_RECEIPT)
            ->where('year', $year)
            ->value('last_number') ?? 0);

        do {
            $lastNumber++;
            $grnNumber = $this->formatGrnNumber($year, $lastNumber);
        } while ($this->grnExists($companyId, $grnNumber));

        return $grnNumber;
    }

    public function generateTransferNumber(): string
    {
        return 'TRF-'.now()->format('Ymd').'-'.str_pad((string) (StockTransfer::whereDate('created_at', today())->count() + 1), 4, '0', STR_PAD_LEFT);
    }

    private function generateSaleNumber(int $companyId): string
    {
        // Serialize company sequences across branches and use a current read after waiting for the lock.
        Company::withoutGlobalScopes()->whereKey($companyId)->lockForUpdate()->firstOrFail();
        $prefix = 'SALE-'.now()->format('Ymd').'-';
        $last = Sale::withoutGlobalScopes()->where('company_id', $companyId)->where('sale_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(sale_number) DESC')->orderByDesc('sale_number')->lockForUpdate()->value('sale_number');
        $number = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    public function directStockIn(array $data, int $createdBy): StockMovement
    {
        $data['stock_in_lines'] ??= [[
            'product_unit_conversion_id' => $data['product_unit_conversion_id'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'buying_price' => $data['cost_price'] ?? null,
            'selling_price' => $data['selling_price'] ?? null,
        ]];

        return $this->directStockInBatch($data, $createdBy)->firstOrFail();
    }

    /**
     * @return EloquentCollection<int, StockMovement>
     */
    public function directStockInBatch(array $data, int $createdBy, bool $warehouseDestination = false): EloquentCollection
    {
        return DB::transaction(function () use ($data, $createdBy, $warehouseDestination) {
            $product = Product::query()->with(['unit.measurementType'])->whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            $location = StockLocation::query()->whereKey($data['stock_location_id'])->lockForUpdate()->firstOrFail();
            $companyId = (int) $product->company_id;
            $branchId = (int) $data['branch_id'];
            if ($warehouseDestination) {
                $this->selectInventoryLocation($branchId, true, $location->id);
            }
            if ((int) $location->company_id !== $companyId
                || ($location->branch_id !== null && (int) $location->branch_id !== $branchId)
                || ! Branch::query()->where('company_id', $companyId)->whereKey($branchId)->exists()) {
                throw ValidationException::withMessages(['stock_location_id' => __('application.the_record_must_belong_to_an_accessible_company_branch_6204bf3a')]);
            }
            if ($product->branch_id !== null && (int) $product->branch_id !== $branchId) {
                throw ValidationException::withMessages(['product_id' => __('application.the_selected_record_is_outside_your_accessible_company_branch_7d6f167c')]);
            }

            $idempotencyKey = filled($data['idempotency_key'] ?? null) ? (string) $data['idempotency_key'] : null;

            if ($idempotencyKey) {
                $existing = StockMovement::withoutGlobalScope(CompanyScope::class)
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if ($existing->movement_type !== 'direct_stock_in'
                        || (int) $existing->branch_id !== $branchId
                        || (int) $existing->product_id !== (int) $product->id
                        || (int) $existing->stock_location_id !== (int) $location->id) {
                        throw ValidationException::withMessages(['idempotency_key' => __('application.this_submission_key_has_already_been_used_for_another_stock_entry_ba5f7906')]);
                    }

                    return filled($existing->posting_reference)
                        ? StockMovement::withoutGlobalScope(CompanyScope::class)
                            ->where('company_id', $companyId)
                            ->where('movement_type', 'direct_stock_in')
                            ->where('posting_reference', $existing->posting_reference)
                            ->orderBy('id')
                            ->get()
                        : new EloquentCollection([$existing]);
                }
            }

            if ($location->status !== 'active') {
                throw ValidationException::withMessages(['stock_location_id' => __('application.stock_location_must_be_active_e702f4f5')]);
            }

            $lines = $data['stock_in_lines'] ?? [];

            if (! is_array($lines) || $lines === []) {
                throw ValidationException::withMessages(['stock_in_lines' => __('application.add_at_least_one_stock_quantity_row_f5b9665d')]);
            }

            foreach ($lines as $index => $line) {
                if (! is_array($line)) {
                    throw ValidationException::withMessages(["stock_in_lines.{$index}" => __('application.the_stock_quantity_row_is_invalid_c460dccf')]);
                }
            }

            $lines = array_values(array_filter(
                $lines,
                fn (array $line): bool => filled($line['quantity'] ?? null),
            ));

            if ($lines === []) {
                throw ValidationException::withMessages(['stock_in_lines' => __('application.enter_a_quantity_greater_than_zero_for_at_least_one_stock_unit_f58c536b')]);
            }

            $prepared = [];
            $usedUnits = [];

            foreach (array_values($lines) as $index => $line) {
                $rawConversionId = $line['product_unit_conversion_id'] ?? null;

                if ($index > 0 && ! filled($rawConversionId)) {
                    throw ValidationException::withMessages(["stock_in_lines.{$index}.product_unit_conversion_id" => __('application.select_a_configured_purchase_unit_for_this_row_369be7e4')]);
                }

                if (filled($rawConversionId) && filter_var($rawConversionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    throw ValidationException::withMessages(["stock_in_lines.{$index}.product_unit_conversion_id" => __('application.select_a_valid_stock_in_unit_29792ecd')]);
                }

                $unitKey = filled($rawConversionId) ? 'conversion:'.(int) $rawConversionId : 'base';

                if (isset($usedUnits[$unitKey])) {
                    throw ValidationException::withMessages(["stock_in_lines.{$index}.product_unit_conversion_id" => __('application.each_stock_in_unit_may_only_be_added_once_743482a8')]);
                }

                $usedUnits[$unitKey] = true;

                try {
                    $normalized = app(ProductUnitConversionService::class)->normalizePurchase(
                        $product,
                        filled($rawConversionId) ? (int) $rawConversionId : null,
                        $line['quantity'] ?? null,
                        $line['buying_price'] ?? null,
                        true,
                    );
                } catch (ValidationException $exception) {
                    $messages = [];

                    foreach ($exception->errors() as $field => $fieldMessages) {
                        $target = in_array($field, ['quantity', 'cost_price'], true)
                            ? ($field === 'cost_price' ? 'buying_price' : $field)
                            : 'product_unit_conversion_id';
                        $messages["stock_in_lines.{$index}.{$target}"] = $fieldMessages;
                    }

                    throw ValidationException::withMessages($messages);
                }

                /** @var ProductUnitConversion|null $conversion */
                $conversion = $normalized['conversion'];
                $transactionUnitPrice = null;
                $baseUnitPrice = (float) $product->selling_price;

                if (array_key_exists('selling_price', $line) && filled($line['selling_price'])) {
                    if (! is_numeric($line['selling_price']) || (float) $line['selling_price'] < 0) {
                        throw ValidationException::withMessages(["stock_in_lines.{$index}.selling_price" => __('application.selling_price_must_be_zero_or_greater_bc804f08')]);
                    }

                    $transactionUnitPrice = (float) $line['selling_price'];

                    if ($conversion && ! $conversion->can_sell) {
                        throw ValidationException::withMessages(["stock_in_lines.{$index}.selling_price" => __('application.the_selected_unit_is_not_enabled_for_selling_09776e53')]);
                    }

                    $baseUnitPrice = $conversion
                        ? round($transactionUnitPrice / $normalized['conversion_factor'], 4)
                        : $transactionUnitPrice;
                } elseif ($conversion?->can_sell && $conversion->retail_price !== null) {
                    $transactionUnitPrice = (float) $conversion->retail_price;
                    $baseUnitPrice = round($transactionUnitPrice / $normalized['conversion_factor'], 4);
                } elseif (! $conversion) {
                    $transactionUnitPrice = (float) $product->selling_price;
                }

                $prepared[] = [
                    'normalized' => $normalized,
                    'conversion' => $conversion,
                    'transaction_unit' => $conversion?->unit ?: $product->unit,
                    'transaction_unit_price' => $transactionUnitPrice,
                    'base_unit_price' => $baseUnitPrice,
                ];
            }

            foreach ($prepared as $row) {
                /** @var ProductUnitConversion|null $conversion */
                $conversion = $row['conversion'];

                if ($row['transaction_unit_price'] === null) {
                    continue;
                }

                if ($conversion) {
                    $conversion->update(['retail_price' => $row['transaction_unit_price']]);
                } else {
                    $product->update(['selling_price' => $row['transaction_unit_price']]);
                }
            }

            $reference = 'DSI-'.now()->format('Ymd').'-'.strtoupper(str_replace('-', '', $idempotencyKey ?: (string) Str::uuid()));
            $movements = new EloquentCollection;

            foreach ($prepared as $index => $row) {
                $normalized = $row['normalized'];
                /** @var ProductUnitConversion|null $conversion */
                $conversion = $row['conversion'];
                $transactionUnit = $row['transaction_unit'];

                $movements->push(StockMovement::create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'product_id' => $product->id,
                    'product_unit_conversion_id' => $conversion?->id,
                    'transaction_unit_id' => $transactionUnit?->id,
                    'transaction_unit_name_snapshot' => $transactionUnit?->name,
                    'transaction_unit_code_snapshot' => $transactionUnit?->short_name,
                    'stock_location_id' => $location->id,
                    'movement_type' => 'direct_stock_in',
                    'quantity' => $normalized['base_quantity'],
                    'quantity_in' => $normalized['base_quantity'],
                    'quantity_out' => 0,
                    'transaction_quantity' => $normalized['transaction_quantity'],
                    'conversion_factor_snapshot' => $normalized['conversion_factor'],
                    'unit_cost' => $normalized['base_unit_cost'],
                    'transaction_unit_cost' => $normalized['transaction_unit_cost'],
                    'unit_price' => $row['base_unit_price'],
                    'transaction_unit_price' => $row['transaction_unit_price'],
                    'reference_type' => null,
                    'reference_id' => null,
                    'posting_reference' => $reference,
                    'idempotency_key' => $index === 0 ? $idempotencyKey : null,
                    'notes' => trim(($data['reason'] ?? 'Direct Stock In').(filled($data['notes'] ?? null) ? ' - '.$data['notes'] : '')),
                    'created_by' => $createdBy,
                    'movement_date' => $data['movement_date'] ?? now()->toDateString(),
                ]));
            }

            return $movements;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $cart
     * @param  array<int, array<string, mixed>>  $payments
     */
    public function completeSale(array $cart, array $payments, ?int $customerId, int $stockLocationId, int $branchId, int $createdBy, ?string $notes = null, bool $overrideCreditLimit = false, array $creditDetails = [], ?string $idempotencyKey = null, bool $useApprovedSnapshotPrices = false, array $additionalCharges = [], array $discountDetails = [], array $dateDetails = [], ?int $sourceQuotationId = null, ?string $quotationReview = null, ?int $sourceOrderId = null, ?string $orderReview = null, bool $posCheckout = false): Sale
    {
        return DB::transaction(function () use ($cart, $payments, $customerId, $stockLocationId, $branchId, $createdBy, $notes, $creditDetails, $idempotencyKey, $useApprovedSnapshotPrices, $additionalCharges, $discountDetails, $dateDetails, $sourceQuotationId, $quotationReview, $sourceOrderId, $orderReview, $posCheckout) {
            if ($cart === []) {
                throw ValidationException::withMessages(['cart' => __('application.cart_is_required_126fe8e3')]);
            }

            $cashier = User::withoutGlobalScope(CompanyScope::class)->findOrFail($createdBy);
            $companyId = (int) $cashier->company_id;
            abort_unless($companyId && $cashier->can('sales.create') && $cashier->canAccessBranch($branchId), 403);

            $quotation = null;
            $vatEnabled = true;
            if ($sourceQuotationId !== null) {
                abort_if($useApprovedSnapshotPrices, 403);
                $posQuotes = app(PosQuotationService::class);
                $quotation = $posQuotes->find($cashier, $sourceQuotationId, 'quotations.convert', lock: true);
                abort_unless((int) $quotation->branch_id === $branchId, 403);
                $posQuotes->ensureOpen($quotation);
                $posQuotes->customer($cashier, $branchId, $customerId);
                $vatEnabled = (bool) $posQuotes->settings($cashier->company_id)->tax_enabled;
            }

            $order = null;
            if ($sourceOrderId !== null) {
                abort_if($sourceQuotationId !== null || $useApprovedSnapshotPrices, 403);
                $orders = app(SalesOrderService::class);
                $order = $orders->find($cashier, $sourceOrderId, 'sales_orders.convert', lock: true);
                abort_unless((int) $order->branch_id === $branchId, 403);
                if ($order->status === 'completed' && filled($idempotencyKey)) {
                    $prior = $order->sale()->where('idempotency_key', $idempotencyKey)->where('created_by', $createdBy)->first();
                    if ($prior) {
                        return $prior;
                    }
                }
                $orders->ensureOpen($order);
                $orders->ensureOriginalLocations($orders->lines($order), $cart);
            }

            $preferredLocation = StockLocation::query()->where('company_id', $companyId)
                ->whereKey($stockLocationId)->lockForUpdate()->firstOrFail();
            abort_if(($quotation && (int) $quotation->company_id !== $companyId) || ($order && (int) $order->company_id !== $companyId), 403);
            $companySettings = Setting::withoutGlobalScopes()->where('company_id', $companyId)->first();
            if ($posCheckout || $order) {
                $vatEnabled = (bool) $companySettings?->tax_enabled;
            }

            $discountMode = $discountDetails === [] ? 'legacy' : (string) ($discountDetails['mode'] ?? 'none');
            if (! in_array($discountMode, ['legacy', 'none', 'item', 'order'], true)) {
                throw ValidationException::withMessages(['discount_mode' => __('application.the_selected_discount_mode_is_invalid_f5a9fc18')]);
            }
            $requestsDiscount = in_array($discountMode, ['item', 'order'], true)
                || collect($cart)->contains(fn ($row) => (float) ($row['discount_per_unit'] ?? 0) > 0
                    || (float) ($row['discount_amount'] ?? 0) > 0 || (float) ($row['discount_value'] ?? 0) > 0);
            if ($requestsDiscount && ! $cashier->can('sales.discount')) {
                throw ValidationException::withMessages(['discount_mode' => __('application.you_are_not_authorized_to_apply_discounts_ba8e3486')]);
            }
            $orderDiscountType = $discountMode === 'order' ? (string) ($discountDetails['type'] ?? '') : null;
            $orderDiscountRawValue = $discountDetails['value'] ?? null;
            $orderDiscountValue = $discountMode === 'order' && is_numeric($orderDiscountRawValue) ? (float) $orderDiscountRawValue : null;
            if ($discountMode === 'order' && ! in_array($orderDiscountType, ['fixed', 'percentage'], true)) {
                throw ValidationException::withMessages(['order_discount_type' => __('application.the_selected_order_discount_type_is_invalid_5ba5feb8')]);
            }
            if ($discountMode === 'order' && ($orderDiscountValue === null || $orderDiscountValue < 0 || ($orderDiscountType === 'percentage' && $orderDiscountValue > 100))) {
                throw ValidationException::withMessages(['order_discount_value' => __('application.the_order_discount_must_be_non_negative_and_percentages_cannot_exceed_100_f6f205c0')]);
            }

            if (filled($idempotencyKey)) {
                $existingSale = Sale::withoutGlobalScope(CompanyScope::class)
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $idempotencyKey)->where('branch_id', $branchId)->where('created_by', $createdBy)
                    ->lockForUpdate()->first();

                if ($existingSale) {
                    abort_unless($sourceQuotationId === ($existingSale->source_quotation_id === null ? null : (int) $existingSale->source_quotation_id), 409);

                    abort_unless($sourceOrderId === ($existingSale->source_order_id === null ? null : (int) $existingSale->source_order_id), 409);

                    return $existingSale;
                }
            }

            $saleDate = app(PosSaleDate::class)->validate($cashier, $branchId, $dateDetails['sale_date'] ?? null, ($dateDetails['backdate_confirmed'] ?? false) === true);
            $recordingDate = app(PosSaleDate::class)->today($companyId);

            if (! $preferredLocation->isActive()) {
                throw ValidationException::withMessages(['stock_source' => __('application.cannot_sell_from_an_inactive_stock_location_564802bb')]);
            }

            if (! $preferredLocation->can_sell || ! $preferredLocation->is_sellable) {
                throw ValidationException::withMessages(['stock_source' => __('application.selected_stock_location_is_not_allowed_for_sales_7c4785d0')]);
            }

            if ((int) $preferredLocation->branch_id !== $branchId) {
                throw ValidationException::withMessages(['stock_source' => __('application.selected_stock_location_does_not_belong_to_this_branch_ad715e0f')]);
            }

            $locationIds = collect($cart)
                ->map(fn (array $row): int => (int) ($row['stock_location_id'] ?? $preferredLocation->id))
                ->push($preferredLocation->id)
                ->unique()->sort()->values();
            $locations = StockLocation::query()->where('company_id', $companyId)
                ->whereIn('id', $locationIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($locations->count() !== $locationIds->count()) {
                throw ValidationException::withMessages(['cart' => __('application.a_selected_selling_location_is_outside_the_current_company_b273d6cf')]);
            }

            foreach ($payments as $payment) {
                $amount = is_array($payment) ? ($payment['amount'] ?? null) : null;
                if (! is_numeric($amount) || ! is_finite((float) $amount)) {
                    throw ValidationException::withMessages(['payments' => __('payments.positive_amount')]);
                }
            }
            $payments = validator(['payments' => $payments], [
                'payments' => ['present', 'array', 'max:25'],
                'payments.*.payment_method' => ['required', 'string', 'max:100'],
                'payments.*.amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
                'payments.*.reference_number' => ['nullable', 'string', 'max:255'],
            ])->validate()['payments'];
            $containsCredit = collect($payments)->contains(fn ($payment) => $payment['payment_method'] === 'credit');
            if ($containsCredit && ! $cashier->can('create credit sales')) {
                throw ValidationException::withMessages(['payments' => __('sales_orders.credit_forbidden')]);
            }
            $requireRegisteredCredit = $posCheckout || $order;
            $customer = $customerId
                ? Customer::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'active')
                    ->where(fn ($query) => $query->where('branch_id', $branchId)->when(! $requireRegisteredCredit, fn ($legacy) => $legacy->orWhereNull('branch_id')))
                    ->whereKey($customerId)->lockForUpdate()->first()
                : null;
            if ($customerId && ! $customer) {
                throw ValidationException::withMessages(['customer_id' => __('sales_orders.customer_required')]);
            }

            $creditCustomerUnassigned = false;

            if ($containsCredit && ! $customerId && ! $requireRegisteredCredit) {
                abort_unless($cashier->can('create unassigned credit sales'), 403);
                if (! (bool) ($companySettings?->allow_credit_sale_without_customer ?? true)) {
                    throw ValidationException::withMessages(['customer_id' => UiText::translate('Select a customer or create a customer before completing this credit sale.')]);
                }

                $customerId = app(UnassignedCreditCustomerService::class)->forLocation($preferredLocation)->id;
                $creditCustomerUnassigned = true;
            }

            $subtotal = 0;
            $discount = 0;
            $tax = 0;
            $preparedItems = [];
            $requestedByLocation = [];

            $products = ($posCheckout || $quotation || $order)
                ? PosCatalog::products($cashier, withConversions: false)
                : Product::query()->where('company_id', $companyId)->with(['category', 'measurementType', 'size', 'unit', 'sellingUnit']);

            foreach ($cart as $index => $row) {
                $locationId = (int) ($row['stock_location_id'] ?? $preferredLocation->id);
                /** @var StockLocation|null $location */
                $location = $locations->get($locationId);
                if (! $location || ! $location->isActive() || ! $location->can_sell || ! $location->is_sellable
                    || (int) $location->branch_id !== $branchId) {
                    throw ValidationException::withMessages(["cart.{$index}.stock_location_id" => __('application.select_an_active_sell_enabled_location_for_this_line_33a6a76d')]);
                }
                if (array_key_exists('stock_location_id', $row) && ! InventorySettings::canUserSellFromLocation($cashier, $location)) {
                    throw ValidationException::withMessages(["cart.{$index}.stock_location_id" => __('application.you_are_not_authorised_to_sell_from_this_location_255677d6')]);
                }
                $product = (clone $products)->whereKey($row['product_id'] ?? null)
                    ->lockForUpdate()
                    ->first();

                if (! $product) {
                    throw ValidationException::withMessages(['cart' => __('pos_quotations.product_unavailable', ['line' => $index + 1])]);
                }
                if ($product->status !== 'active') {
                    throw ValidationException::withMessages(['cart' => __('pos_quotations.product_inactive', ['product' => $product->displayNameWithSize()])]);
                }

                $quantity = (float) ($row['quantity'] ?? 0);
                $saleType = ($row['sale_type'] ?? 'retail') === 'wholesale' ? 'wholesale' : 'retail';
                $selectedConversion = app(ProductUnitConversionService::class)->resolveForSale(
                    $product,
                    filled($row['product_unit_conversion_id'] ?? null) ? (int) $row['product_unit_conversion_id'] : null,
                );
                $explicitBaseUnit = array_key_exists('selling_unit_id', $row)
                    && (int) $row['selling_unit_id'] === (int) $product->unit_id;
                $unitPrice = app(LocationPriceService::class)->priceFor($product, $location, $saleType, $selectedConversion);

                if ($unitPrice === null && ! $useApprovedSnapshotPrices) {
                    throw ValidationException::withMessages([
                        "cart.{$index}.unit_price" => ucfirst($saleType).' price is not set for '.$location->name.'. Configure it in Location Pricing before completing the sale.',
                    ]);
                }

                if ($useApprovedSnapshotPrices) {
                    if (! is_numeric($row['approved_unit_price'] ?? null) || (float) $row['approved_unit_price'] < 0) {
                        throw ValidationException::withMessages(["cart.{$index}.approved_unit_price" => __('application.the_approved_quotation_price_is_invalid_46529096')]);
                    }
                    $unitPrice = (float) $row['approved_unit_price'];
                }
                $discountPerUnit = (float) ($row['discount_per_unit'] ?? $row['discount_amount'] ?? 0);
                $itemDiscountType = null;
                $itemDiscountValue = null;
                if ($discountMode === 'none' || $discountMode === 'order') {
                    $discountPerUnit = 0;
                } elseif ($discountMode === 'item') {
                    $itemDiscountType = (string) ($row['discount_type'] ?? '');
                    $itemDiscountRawValue = $row['discount_value'] ?? null;
                    $itemDiscountValue = is_numeric($itemDiscountRawValue) ? (float) $itemDiscountRawValue : null;
                    if (! in_array($itemDiscountType, ['fixed', 'percentage'], true)) {
                        throw ValidationException::withMessages(["cart.{$index}.discount_type" => __('application.the_selected_item_discount_type_is_invalid_e7ef8335')]);
                    }
                    if ($itemDiscountValue === null || $itemDiscountValue < 0 || ($itemDiscountType === 'percentage' && $itemDiscountValue > 100)) {
                        throw ValidationException::withMessages(["cart.{$index}.discount_value" => __('application.the_item_discount_must_be_non_negative_and_percentages_cannot_exceed_100_d4c23879')]);
                    }
                }
                $taxPerUnit = ($discountMode === 'legacy' || $useApprovedSnapshotPrices)
                    ? (float) ($row['tax_amount'] ?? 0)
                    : ($vatEnabled ? $this->saleTaxPerUnit($product, $unitPrice) : 0.0);
                if ($taxPerUnit < 0) {
                    throw ValidationException::withMessages(["cart.{$index}.tax_amount" => __('application.tax_per_unit_cannot_be_negative_6eda27da')]);
                }
                $allowsDecimalQuantity = $product->allowsDecimalQuantities();
                $conversionFactor = $selectedConversion
                    ? (float) $selectedConversion->conversion_factor
                    : ($explicitBaseUnit ? 1.0 : $product->saleConversionFactor());
                $baseQuantity = $selectedConversion
                    ? $selectedConversion->baseQuantity($quantity)
                    : ($explicitBaseUnit ? round($quantity, 4) : $product->baseQuantityForSale($quantity));
                if ($useApprovedSnapshotPrices) {
                    if (! is_numeric($row['approved_conversion_factor'] ?? null) || (float) $row['approved_conversion_factor'] <= 0
                        || ! is_numeric($row['approved_base_quantity'] ?? null) || (float) $row['approved_base_quantity'] <= 0) {
                        throw ValidationException::withMessages(["cart.{$index}.approved_base_quantity" => __('application.the_approved_quotation_quantity_snapshot_is_invalid_41fceb9c')]);
                    }
                    $conversionFactor = (float) $row['approved_conversion_factor'];
                    $baseQuantity = (float) $row['approved_base_quantity'];
                }
                $minimumSaleQuantity = $allowsDecimalQuantity ? (float) ($product->minimum_sale_quantity ?: 1) : 1.0;
                $quantityStep = $allowsDecimalQuantity ? (float) ($product->quantity_step ?: 1) : 1.0;

                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['cart' => __('application.quantity_must_be_greater_than_zero_a53d797f')]);
                }

                if (! $allowsDecimalQuantity && ! $product->quantityIsWhole($quantity)) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' must be sold in whole quantities.']);
                }

                if ($quantity < $minimumSaleQuantity) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' minimum sale quantity is '.$minimumSaleQuantity.'.']);
                }

                if ($quantityStep > 0) {
                    $steps = ($quantity - $minimumSaleQuantity) / $quantityStep;

                    if (abs($steps - round($steps)) > 0.0001) {
                        throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' quantity must follow the configured step of '.$quantityStep.'.']);
                    }
                }

                if ($baseQuantity <= 0) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' converted base quantity must be greater than zero.']);
                }

                if ($unitPrice === null) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' does not have a '.$saleType.' price for the selected unit.']);
                }

                if (! $selectedConversion && ! $explicitBaseUnit && $saleType === 'wholesale' && blank($product->wholesale_price)) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' does not have a wholesale price.']);
                }

                $baseUnitCost = (float) $product->buying_price;
                $sellingUnitCost = $selectedConversion || $explicitBaseUnit
                    ? $baseUnitCost * $conversionFactor
                    : $baseUnitCost / $conversionFactor;

                if (! $useApprovedSnapshotPrices && $unitPrice < $sellingUnitCost) {
                    throw ValidationException::withMessages(['cart' => $product->displayNameWithSize().' price cannot be below buying price.']);
                }

                if ($discountMode === 'legacy' && $discountPerUnit < 0) {
                    throw ValidationException::withMessages(['cart' => __('application.discount_per_unit_cannot_be_negative_1a5cb89e')]);
                }

                if ($discountMode === 'legacy' && $discountPerUnit >= $unitPrice && $unitPrice > 0) {
                    throw ValidationException::withMessages(['cart' => UiText::translate('The discount per unit must be less than the unit price.')]);
                }

                $gross = round($quantity * $unitPrice, 2);
                $itemDiscount = $discountMode === 'item'
                    ? PosDiscount::amount($gross, $itemDiscountType, $itemDiscountValue)
                    : $quantity * $discountPerUnit;
                if ($itemDiscount > $gross) {
                    throw ValidationException::withMessages(["cart.{$index}.discount_value" => __('application.the_item_discount_cannot_exceed_the_line_subtotal_2c71d1c5')]);
                }
                if ($discountMode === 'item') {
                    $discountPerUnit = $quantity > 0 ? round($itemDiscount / $quantity, 2) : 0;
                }
                $itemTax = $quantity * $taxPerUnit;
                if ($posCheckout || $order) {
                    $rawLineTax = $itemTax;
                    $itemTax = round(round($tax + $rawLineTax, 2) - round($tax, 2), 2);
                }
                $netTotal = $gross - $itemDiscount;
                $netUnitPrice = $quantity > 0 ? round($netTotal / $quantity, 2) : 0;

                $available = (float) StockMovement::query()->where('company_id', $companyId)->where('branch_id', $branchId)
                    ->where('product_id', $product->id)->where('stock_location_id', $location->id)
                    ->selectSignedQuantity()->lockForUpdate()->toBase()->first()->signed_quantity;
                $stockKey = $product->id.':'.$location->id;
                $requestedByLocation[$stockKey] = ($requestedByLocation[$stockKey] ?? 0) + $baseQuantity;

                if ($requestedByLocation[$stockKey] > $available) {
                    throw ValidationException::withMessages(["cart.{$index}.quantity" => __('pos_quotations.insufficient_stock', [
                        'product' => $product->displayNameWithSize(), 'location' => InventorySettings::stockLocationLabel($location),
                    ])]);
                }

                $lineTotal = $netTotal + $itemTax;
                $baseUnitCost = $this->getAverageCost($product->id, $location->id, $branchId, $companyId);
                $subtotal += $gross;
                $discount += $itemDiscount;
                $tax += $rawLineTax ?? $itemTax;

                $preparedItems[] = [
                    'product' => $product,
                    'location' => $location,
                    'sale_type' => $saleType,
                    'quantity' => $quantity,
                    'base_quantity' => $baseQuantity,
                    'product_unit_conversion_id' => $selectedConversion?->id,
                    'selling_unit_id' => $selectedConversion?->unit_id ?: ($explicitBaseUnit ? $product->unit_id : ($product->selling_unit_id ?: $product->unit_id)),
                    'base_unit_id' => $product->unit_id,
                    'conversion_factor' => $conversionFactor,
                    'conversion_factor_to_base' => $selectedConversion || $explicitBaseUnit ? $conversionFactor : null,
                    'selling_unit_name_snapshot' => $selectedConversion?->unit?->name ?: ($explicitBaseUnit ? $product->unit?->name : $product->sellingUnit?->name),
                    'selling_unit_code_snapshot' => $selectedConversion?->unit?->short_name ?: ($explicitBaseUnit ? $product->unit?->short_name : $product->sellingUnit?->short_name),
                    'base_unit_name_snapshot' => $product->unit?->name,
                    'base_unit_code_snapshot' => $product->unit?->short_name,
                    'unit_price' => $unitPrice,
                    'item_discount_type' => $itemDiscountType,
                    'item_discount_value' => $itemDiscountValue,
                    'discount_per_unit' => $discountPerUnit,
                    'discount_amount' => $itemDiscount,
                    'discount_total' => $itemDiscount,
                    'allocated_order_discount' => 0,
                    'gross_total' => $gross,
                    'net_unit_price' => $netUnitPrice,
                    'net_total' => $netTotal,
                    'tax_amount' => $itemTax,
                    'line_total' => $lineTotal,
                    'unit_cost' => $selectedConversion || $explicitBaseUnit
                        ? $baseUnitCost * $conversionFactor
                        : $baseUnitCost / $conversionFactor,
                    'base_unit_cost' => $baseUnitCost,
                    'location_base_unit_cost' => $this->getLocationAcquisitionCost($product->id, $location->id, $branchId),
                ];
            }

            if ($discountMode === 'order') {
                [$discount, $allocations] = PosDiscount::allocate($subtotal, $orderDiscountType, $orderDiscountValue, array_column($preparedItems, 'gross_total'));
                foreach ($preparedItems as $index => &$preparedItem) {
                    $allocation = $allocations[$index];
                    $preparedItem['allocated_order_discount'] = $allocation;
                    $preparedItem['discount_amount'] = $allocation;
                    $preparedItem['discount_total'] = $allocation;
                    $preparedItem['discount_per_unit'] = $preparedItem['quantity'] > 0 ? round($allocation / $preparedItem['quantity'], 2) : 0;
                    $preparedItem['net_total'] = $preparedItem['gross_total'] - $allocation;
                    $preparedItem['net_unit_price'] = $preparedItem['quantity'] > 0 ? round($preparedItem['net_total'] / $preparedItem['quantity'], 2) : 0;
                    $preparedItem['line_total'] = $preparedItem['net_total'] + $preparedItem['tax_amount'];
                }
                unset($preparedItem);
            }

            if ($quotation || $order) {
                $lines = array_map(fn ($item) => PosQuotationService::reviewLine(
                    $item['product']->id, $item['location']->id, $item['selling_unit_id'], $item['product_unit_conversion_id'],
                    $item['sale_type'], $item['quantity'], $item['conversion_factor'], $item['base_quantity'], $item['unit_price'],
                ), array_values($preparedItems));
                $current = PosQuotationService::reviewToken($lines, $subtotal, $discount, $tax, $vatEnabled);
                if ($quotation && ! hash_equals($current, $quotationReview ?? '')) {
                    throw ValidationException::withMessages(['quotation' => __('pos_quotations.review_required')]);
                }
                if ($order && ! hash_equals(SalesOrderService::reviewToken(
                    $lines, array_column($preparedItems, 'discount_amount'), array_column($preparedItems, 'tax_amount'),
                    $subtotal, $discount, $tax, $vatEnabled,
                ), $orderReview ?? '')) {
                    throw ValidationException::withMessages(['order' => __('sales_orders.review_required')]);
                }
            }

            $preparedCharges = collect($additionalCharges)->values()->map(function (array $charge, int $index) use ($companyId): array {
                $name = trim((string) ($charge['charge_name_snapshot'] ?? ''));
                $amount = (float) ($charge['amount'] ?? 0);
                if ($name === '' || $amount <= 0) {
                    throw ValidationException::withMessages(["additional_charges.{$index}" => __('application.each_additional_charge_requires_a_name_and_positive_amount_f50bef1b')]);
                }

                return [
                    'company_id' => $companyId,
                    'quotation_additional_charge_id' => $charge['quotation_additional_charge_id'] ?? null,
                    'additional_charge_type_id' => $charge['additional_charge_type_id'] ?? null,
                    'charge_name_snapshot' => $name,
                    'description_snapshot' => filled($charge['description_snapshot'] ?? null) ? trim((string) $charge['description_snapshot']) : null,
                    'amount' => $amount,
                    'sort_order' => (int) ($charge['sort_order'] ?? $index),
                ];
            });
            $additionalChargeTotal = (float) $preparedCharges->sum('amount');
            $cents = static fn ($amount): int => (int) round((float) $amount * 100);
            $totalCents = $cents(max(0, $subtotal - $discount + $tax + $additionalChargeTotal));
            $paidCents = collect($payments)->reject(fn ($payment) => $payment['payment_method'] === 'credit')
                ->sum(fn ($payment) => $cents($payment['amount']));
            $total = $totalCents / 100;
            $paid = $paidCents / 100;
            $balance = max(0, $totalCents - $paidCents) / 100;
            $explicitCredit = collect($payments)->where('payment_method', 'credit')->sum(fn ($payment) => $cents($payment['amount']));
            if (! $posCheckout && ! $order && $explicitCredit > 0 && $explicitCredit !== $totalCents - $paidCents) {
                throw ValidationException::withMessages(['payments' => __('sales_orders.legacy_credit_mismatch')]);
            }

            if ($balance > 0 && ! $containsCredit) {
                throw ValidationException::withMessages(['payments' => __('sales_orders.insufficient_payment')]);
            }
            if ($balance > 0 && $requireRegisteredCredit && (! $customer || $customer->is_system_customer)) {
                throw ValidationException::withMessages(['customer_id' => __('sales_orders.customer_required')]);
            }
            if ($balance > 0 && $requireRegisteredCredit && $customer && (float) $customer->credit_limit > 0
                && ($companySettings?->credit_limit_enforcement ?? 'block') === 'block') {
                $exposure = (float) $customer->opening_balance + (float) Sale::withoutGlobalScopes()
                    ->where('company_id', $companyId)->where('customer_id', $customer->id)
                    ->where('status', 'completed')->where('balance_amount', '>', 0)->lockForUpdate()->sum('balance_amount');
                if ($cents($exposure) + $cents($balance) > $cents($customer->credit_limit)) {
                    throw ValidationException::withMessages(['customer_id' => __('application.customer_credit_limit_exceeded_41f3ba0a')]);
                }
            }

            // Only cash tender may generate change. Electronic payments
            // must not exceed the amount due.
            $nonCashPaid = 0;
            $cashPaid = 0;

            foreach ($payments as $payment) {
                if (($payment['payment_method'] ?? null) === 'credit') {
                    continue;
                }

                $amount = $cents($payment['amount']);
                $method = PaymentMethodService::resolve(
                    $payment['payment_method'],
                    $companyId,
                    $branchId
                );

                if ($method->type === 'cash') {
                    $cashPaid += $amount;
                } else {
                    $nonCashPaid += $amount;
                }
            }

            if ($nonCashPaid > $totalCents) {
                throw ValidationException::withMessages([
                    'payments' => __('payments.noncash_overpayment'),
                ]);
            }

            $changeCents = max(0, $paidCents - $totalCents);
            $change = $changeCents / 100;

            if ($changeCents > $cashPaid) {
                throw ValidationException::withMessages([
                    'payments' => __('payments.cash_change_only'),
                ]);
            }

            $paymentStatus = $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
            $saleType = collect($preparedItems)->contains(fn (array $item) => $item['sale_type'] === 'wholesale') ? 'wholesale' : 'retail';

            $sale = Sale::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stock_location_id' => $preferredLocation->id,
                'customer_id' => $customerId,
                'credit_customer_unassigned' => $creditCustomerUnassigned,
                'credit_assignment_status' => $creditCustomerUnassigned ? 'unassigned' : 'assigned',
                'temporary_customer_name' => $creditCustomerUnassigned ? ($creditDetails['temporary_customer_name'] ?? null) : null,
                'temporary_customer_phone' => $creditCustomerUnassigned ? ($creditDetails['temporary_customer_phone'] ?? null) : null,
                'project_name' => $creditCustomerUnassigned ? ($creditDetails['project_name'] ?? null) : null,
                'vehicle_number' => $creditCustomerUnassigned ? ($creditDetails['vehicle_number'] ?? null) : null,
                'expected_payment_date' => $balance > 0 ? validator($creditDetails, [
                    'expected_payment_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$saleDate],
                ])->validate()['expected_payment_date'] ?? null : null,
                'credit_notes' => $creditCustomerUnassigned ? ($creditDetails['credit_notes'] ?? null) : null,
                'sale_number' => $this->generateSaleNumber($companyId),
                'idempotency_key' => $idempotencyKey,
                'source_quotation_id' => $sourceQuotationId,
                'source_order_id' => $sourceOrderId,
                'sale_date' => $saleDate,
                'sale_type' => $saleType,
                'discount_mode' => $discountMode === 'legacy' ? null : $discountMode,
                'order_discount_type' => $orderDiscountType,
                'order_discount_value' => $orderDiscountValue,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tax_amount' => $tax,
                'additional_charge_amount' => $additionalChargeTotal,
                'total_amount' => $total,
                'paid_amount' => min($paid, $total),
                'balance_amount' => $balance,
                'change_amount' => $change,
                'payment_status' => $paymentStatus,
                'status' => 'completed',
                'notes' => $notes,
                'created_by' => $createdBy,
                'sold_by' => $createdBy,
            ]);

            foreach ($preparedCharges as $charge) {
                $sale->additionalCharges()->create($charge);
            }

            foreach ($preparedItems as $item) {
                /** @var StockLocation $location */
                $location = $item['location'];
                $saleItem = $sale->items()->create([
                    'product_id' => $item['product']->id,
                    'product_unit_conversion_id' => $item['product_unit_conversion_id'],
                    'product_size_id' => $item['product']->product_size_id,
                    'stock_location_id' => $location->id,
                    'sold_from_label' => InventorySettings::stockLocationLabel($location),
                    'sale_type' => $item['sale_type'],
                    'quantity' => $item['quantity'],
                    'base_quantity' => $item['base_quantity'],
                    'selling_unit_id' => $item['selling_unit_id'],
                    'base_unit_id' => $item['base_unit_id'],
                    'conversion_factor' => $item['conversion_factor'],
                    'conversion_factor_to_base' => $item['conversion_factor_to_base'],
                    'selling_unit_name_snapshot' => $item['selling_unit_name_snapshot'],
                    'selling_unit_code_snapshot' => $item['selling_unit_code_snapshot'],
                    'base_unit_name_snapshot' => $item['base_unit_name_snapshot'],
                    'base_unit_code_snapshot' => $item['base_unit_code_snapshot'],
                    'base_unit_cost' => $item['base_unit_cost'],
                    'location_base_unit_cost' => $item['location_base_unit_cost'],
                    'unit_cost' => $item['unit_cost'],
                    'unit_price' => $item['unit_price'],
                    'item_discount_type' => $item['item_discount_type'],
                    'item_discount_value' => $item['item_discount_value'],
                    'discount_per_unit' => $item['discount_per_unit'],
                    'discount_amount' => $item['discount_amount'],
                    'discount_total' => $item['discount_total'],
                    'allocated_order_discount' => $item['allocated_order_discount'],
                    'gross_total' => $item['gross_total'],
                    'net_unit_price' => $item['net_unit_price'],
                    'net_total' => $item['net_total'],
                    'tax_amount' => $item['tax_amount'],
                    'line_total' => $item['line_total'],
                ]);

                StockMovement::create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'product_id' => $item['product']->id,
                    'stock_location_id' => $location->id,
                    'movement_type' => 'sale_out',
                    'quantity' => $item['base_quantity'],
                    'quantity_in' => 0,
                    'quantity_out' => $item['base_quantity'],
                    'unit_cost' => $item['base_unit_cost'],
                    'location_acquisition_unit_cost' => $item['location_base_unit_cost'],
                    'unit_price' => $item['unit_price'],
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'notes' => __('feedback.sale_item', ['number' => $sale->sale_number, 'item' => $saleItem->id]),
                    'created_by' => $createdBy,
                    'movement_date' => $recordingDate,
                ]);
            }

            // Allocate returned change against cash payments only.
            // Store net received amounts so reconciliation remains accurate.
            $remainingChange = $change;

            foreach ($payments as $payment) {
                $method = $payment['payment_method'] ?? null;
                $amount = (float) ($payment['amount'] ?? 0);

                if ($method === 'credit' || ! $method || $amount <= 0) {
                    continue;
                }

                $resolvedMethod = PaymentMethodService::resolve(
                    $method,
                    $companyId,
                    $branchId
                );

                if ($resolvedMethod->type === 'cash' && $remainingChange > 0) {
                    $deduction = min($amount, $remainingChange);
                    $amount = round($amount - $deduction, 2);
                    $remainingChange = round($remainingChange - $deduction, 2);
                }

                if ($amount <= 0) {
                    continue;
                }

                $sale->payments()->create([
                    'payment_method' => $method,
                    'amount' => $amount,
                    'reference_number' => $payment['reference_number'] ?? null,
                    'received_by' => $createdBy,
                    'payment_date' => $recordingDate,
                ]);
            }

            if ($containsCredit && $customerId && $balance > 0) {
                Customer::whereKey($customerId)->increment('balance_amount', $balance);
            }

            if ($quotation) {
                $quotation->update(['status' => 'converted', 'converted_sale_id' => $sale->id]);
                app(B2bAuditService::class)->record($quotation, 'quotation', 'converted_in_pos', $cashier, metadata: ['sale_id' => $sale->id]);
            }

            if ($order) {
                $order->update(['status' => 'completed']);
            }

            return $sale->refresh();
        }, attempts: 3);
    }

    public function cancelSale(int $saleId, int $cancelledBy): Sale
    {
        return DB::transaction(function () use ($saleId, $cancelledBy) {
            $staff = auth('web')->user();
            abort_if($staff && (int) $staff->id !== $cancelledBy, 403);
            $actor = User::query()->findOrFail($cancelledBy);
            abort_unless($actor->can('sales.cancel'), 403);
            $sale = Sale::query()->with(['items'])->whereKey($saleId)->lockForUpdate()->firstOrFail();
            AuthorizationScope::authorizeSale($actor, $sale);

            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages(['sale' => __('application.only_completed_sales_can_be_cancelled_e7810744')]);
            }

            foreach ($sale->items as $item) {
                $returnQuantity = (float) ($item->base_quantity ?: $item->quantity);

                StockMovement::create([
                    'branch_id' => $sale->branch_id,
                    'product_id' => $item->product_id,
                    'stock_location_id' => $item->stock_location_id,
                    'movement_type' => 'return_in',
                    'quantity' => $returnQuantity,
                    'quantity_in' => $returnQuantity,
                    'quantity_out' => 0,
                    'unit_cost' => $item->conversion_factor_to_base !== null
                        ? (float) $item->unit_cost / max(0.0001, (float) $item->conversion_factor_to_base)
                        : (float) $item->unit_cost * (float) ($item->conversion_factor ?: 1),
                    'location_acquisition_unit_cost' => $item->location_base_unit_cost ?? $item->base_unit_cost,
                    'unit_price' => $item->unit_price,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'notes' => __('feedback.cancelled_sale', ['number' => $sale->sale_number]),
                    'created_by' => $cancelledBy,
                    'movement_date' => now()->toDateString(),
                ]);
            }

            if ($sale->customer_id && (float) $sale->balance_amount > 0) {
                Customer::whereKey($sale->customer_id)->decrement('balance_amount', (float) $sale->balance_amount);
            }

            $sale->update([
                'status' => 'cancelled',
                'cancelled_by' => $cancelledBy,
                'cancelled_at' => now(),
            ]);

            return $sale->refresh();
        });
    }

    public function canUserReceiveIntoLocation(?User $user, StockLocation $location): bool
    {
        if (! $location->isActive() || ! $location->can_receive_stock) {
            return false;
        }

        if (! $user || (int) $user->company_id !== (int) $location->company_id || ! $user->canAccessBranch($location->branch_id)) {
            return false;
        }
        if (! InventorySettings::warehouseEnabled()) {
            $direct = $this->getDispensingLocation((int) $location->branch_id);
            if ((int) $direct->id !== (int) $location->id) {
                return false;
            }
        }

        $hasPivotAccess = $user->stockLocations()
            ->where('stock_locations.id', $location->id)
            ->wherePivot('can_receive', true)
            ->exists();

        if ($hasPivotAccess) {
            return true;
        }

        return $user->hasAnyRole(['Super Admin', 'Admin', 'Manager', 'Store Keeper']);
    }

    public function canUserReceivePurchase(?User $user, Purchase $purchase): bool
    {
        return $user && $user->isActive()
            && (int) $user->company_id === (int) $purchase->company_id
            && $user->canAccessBranch($purchase->branch_id)
            && $user->hasAnyRole(['Super Admin', 'Admin', 'Manager', 'Store Keeper']);
    }

    public function purchaseReceivingLocations(User $user, Purchase $purchase): Collection
    {
        $eligible = fn (StockLocation $location) => (int) $location->company_id === (int) $purchase->company_id
            && (int) $location->branch_id === (int) $purchase->branch_id
            && $location->isActive() && $location->can_receive_stock
            && ($location->pivot?->company_id === null || (int) $location->pivot->company_id === (int) $purchase->company_id);

        if (! $this->canUserReceivePurchase($user, $purchase)) {
            return collect();
        }

        $locations = $user->permittedStockLocations('can_receive', $purchase->branch_id)->filter($eligible)->values();
        if ($locations->isEmpty() && ! $user->stockLocations()->exists()) {
            $locations = StockLocation::query()
                ->where('company_id', $purchase->company_id)
                ->where('branch_id', $purchase->branch_id)
                ->where('status', 'active')->where('is_active', true)->where('can_receive_stock', true)
                ->orderByDesc('is_default')->orderBy('name')->get();
        }

        if (! InventorySettings::warehouseEnabled()) {
            $counter = $this->getDispensingLocation($purchase->branch_id);
            $locations = $locations->where('id', $counter->id)->values();
        }

        return $locations;
    }

    public function findPurchaseReceiptSubmission(Purchase $purchase, string $submissionId, User $user, bool $lock = false): ?GoodsReceivingNote
    {
        if (! Str::isUuid($submissionId)) {
            throw ValidationException::withMessages(['receipt' => __('purchases.invalid_receipt_submission')]);
        }
        if (! $this->canUserReceivePurchase($user, $purchase)) {
            throw ValidationException::withMessages(['receipt' => __('purchases.receipt_access_denied')]);
        }

        $receipt = $purchase->goodsReceivingNotes()
            ->where('company_id', $purchase->company_id)
            ->where('branch_id', $purchase->branch_id)
            ->where('submission_id', strtolower($submissionId))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        if ($receipt && (int) $receipt->received_by !== (int) $user->id) {
            throw ValidationException::withMessages(['receipt' => __('purchases.invalid_receipt_submission')]);
        }

        return $receipt;
    }

    /**
     * @param  array<int, mixed>  $receivedLines
     * @param  array<string, mixed>  $header
     */
    public function receivePurchase(Purchase $purchase, array $receivedLines, string $receivedDate, int $receivedBy, ?string $notes = null, array $header = [], ?string $submissionId = null, ?Closure $validateNewReceipt = null): GoodsReceivingNote
    {
        $user = auth()->user();
        if (! $user instanceof User || (int) $user->id !== $receivedBy || ! $this->canUserReceivePurchase($user, $purchase)) {
            throw ValidationException::withMessages(['receipt' => __('purchases.receipt_access_denied')]);
        }

        $submissionId = strtolower($submissionId ?? (string) Str::uuid());
        $receiptStatus = $header['status'] ?? 'posted';
        if (! in_array($receiptStatus, ['draft', 'posted'], true)) {
            throw ValidationException::withMessages(['receipt' => __('purchases.invalid_receipt_submission')]);
        }
        $systemGeneratedGrn = (bool) ($header['grn_is_system_generated'] ?? blank($header['grn_number'] ?? null));
        $payloadHash = PurchaseReceiptPayload::fingerprint($receivedLines, $receivedDate, $notes, $header, $receiptStatus, $systemGeneratedGrn);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($purchase, $receivedLines, $receivedDate, $receivedBy, $notes, $header, $systemGeneratedGrn, $submissionId, $receiptStatus, $user, $payloadHash, $validateNewReceipt) {
                    $purchase = Purchase::query()
                        ->where('company_id', $user->company_id)
                        ->whereKey($purchase->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($existing = $this->findPurchaseReceiptSubmission($purchase, $submissionId, $user, lock: true)) {
                        if ($existing->submission_payload_hash === null) {
                            throw ValidationException::withMessages(['receipt' => __('purchases.receipt_replay_unverifiable')]);
                        }
                        if (! hash_equals($existing->submission_payload_hash, $payloadHash)) {
                            throw ValidationException::withMessages(['receipt' => __('purchases.receipt_payload_conflict')]);
                        }

                        return $existing;
                    }

                    if ($purchase->status === 'cancelled') {
                        throw ValidationException::withMessages(['purchase' => __('application.cancelled_purchases_cannot_be_received_1ae8cbcb')]);
                    }
                    if ($purchase->status === 'received') {
                        throw ValidationException::withMessages(['receipt' => __('application.receipt_quantity_exceeds_the_remaining_purchase_quantity_2e2ddef7')]);
                    }

                    $validateNewReceipt?->__invoke();

                    $items = PurchaseItem::query()
                        ->with(['product.purchaseUnit.measurementType', 'product.unit.measurementType', 'product.measurementType', 'purchaseUnit.measurementType', 'stockUnit'])
                        ->where('company_id', $purchase->company_id)
                        ->where('purchase_id', $purchase->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $defaultLocationId = isset($header['default_stock_location_id']) ? (int) $header['default_stock_location_id'] : null;
                    $fallbackLocationId = null;
                    $locationIds = [];
                    foreach ($items as $item) {
                        $input = $receivedLines[$item->id] ?? null;
                        $line = is_array($input) ? $input : ['quantity' => $input];
                        if ((float) ($line['quantity'] ?? 0) > 0) {
                            $locationIds[$item->id] = (int) ($line['stock_location_id'] ?? $defaultLocationId
                                ?? ($fallbackLocationId ??= InventorySettings::receivingLocation($purchase->branch_id)->id));
                        }
                    }
                    $locations = $this->lockPurchaseReceivingLocations($purchase, $user, [...$locationIds, $defaultLocationId]);
                    if ($defaultLocationId !== null && ! $locations->has($defaultLocationId)) {
                        throw ValidationException::withMessages(['default_stock_location_id' => __('application.you_are_not_allowed_to_receive_stock_into_this_location_f891f063')]);
                    }

                    $receivable = [];

                    foreach ($items as $item) {
                        $rawLine = $receivedLines[$item->id] ?? null;
                        $line = is_array($rawLine) ? $rawLine : ['quantity' => $rawLine];
                        $quantity = (float) ($line['quantity'] ?? 0);

                        if ($quantity <= 0) {
                            continue;
                        }

                        $product = $item->product;
                        if (! $product || (int) $product->company_id !== (int) $purchase->company_id) {
                            throw ValidationException::withMessages([
                                "lines.{$item->id}.quantity" => __('purchases.invalid_receipt_item'),
                            ]);
                        }

                        if (! $item->acceptsPurchaseQuantity($quantity)) {
                            throw ValidationException::withMessages([
                                "lines.{$item->id}.quantity" => $item->product->displayNameWithSize().' must use a whole purchase-unit quantity.',
                            ]);
                        }

                        $batchNumber = filled($line['batch_number'] ?? null)
                            ? trim((string) $line['batch_number'])
                            : null;
                        $expiryDate = filled($line['expiry_date'] ?? null)
                            ? (string) $line['expiry_date']
                            : null;

                        $traceabilityValidator = Validator::make(
                            ['batch_number' => $batchNumber, 'expiry_date' => $expiryDate],
                            [
                                'batch_number' => $product->tracks_batch
                                    ? ['required', 'string', 'max:255']
                                    : ['nullable'],
                                'expiry_date' => $product->tracks_expiry
                                    ? ['required', 'date', 'after_or_equal:'.$receivedDate]
                                    : ['nullable'],
                            ],
                            [
                                'batch_number.required' => $product->displayNameWithSize().' requires a Batch Number.',
                                'expiry_date.required' => $product->displayNameWithSize().' requires an Expiry Date.',
                                'expiry_date.after_or_equal' => $product->displayNameWithSize().' Expiry Date cannot be earlier than the receiving date.',
                            ],
                        );

                        if ($traceabilityValidator->fails()) {
                            $messages = [];

                            foreach ($traceabilityValidator->errors()->messages() as $field => $fieldMessages) {
                                $messages["lines.{$item->id}.{$field}"] = $fieldMessages;
                            }

                            throw ValidationException::withMessages($messages);
                        }

                        $batchNumber = ($product->tracks_batch || $product->tracks_expiry) ? $batchNumber : null;
                        $expiryDate = $product->tracks_expiry ? $expiryDate : null;

                        $previouslyReceived = (float) $item->received_quantity;
                        $remaining = $item->remainingQuantity();

                        if ($quantity > $remaining) {
                            throw ValidationException::withMessages([
                                "lines.{$item->id}.quantity" => __('application.receiving_quantity_cannot_exceed_remaining_quantity_19368991'),
                            ]);
                        }

                        $location = $locations->get($locationIds[$item->id]);
                        if (! $location) {
                            throw ValidationException::withMessages(["lines.{$item->id}.stock_location_id" => __('application.you_are_not_allowed_to_receive_stock_into_this_location_f891f063')]);
                        }

                        $unitCost = (float) $item->cost_price;

                        $receivable[] = [
                            'item' => $item,
                            'quantity' => $quantity,
                            'previously_received' => $previouslyReceived,
                            'remaining' => $remaining,
                            'location' => $location,
                            'unit_cost' => $unitCost,
                            'batch_number' => $batchNumber,
                            'expiry_date' => $expiryDate,
                            'notes' => $line['notes'] ?? null,
                        ];
                    }

                    if ($receivable === []) {
                        throw ValidationException::withMessages(['lines' => __('application.enter_at_least_one_quantity_to_receive_c00542ed')]);
                    }

                    // Allocate receipt-specific charges in cents so every cent is assigned once.
                    $rawCosts = $header['additional_costs'] ?? [];
                    if (! is_array($rawCosts)) {
                        throw ValidationException::withMessages(['additional_costs' => __('application.additional_costs_must_be_a_list_c282211b')]);
                    }
                    app(PurchaseCostBreakdownService::class)->ensureDefaultTypes((int) $purchase->company_id);
                    $types = PurchaseCostType::query()
                        ->where('company_id', $purchase->company_id)->where('is_active', true)->get()->keyBy('id');
                    $costRows = [];
                    $additionalCents = 0;
                    foreach ($rawCosts as $index => $raw) {
                        if (! is_array($raw)) {
                            throw ValidationException::withMessages(["additional_costs.{$index}" => __('application.invalid_cost_row_57c54652')]);
                        }
                        if (collect($raw)->every(fn ($value) => blank($value))) {
                            continue;
                        }
                        $type = $types->get((int) ($raw['type_id'] ?? 0));
                        if (! $type || $type->name === 'Product Cost') {
                            throw ValidationException::withMessages(["additional_costs.{$index}.type_id" => __('application.select_an_active_additional_cost_type_3a629dac')]);
                        }
                        $amount = trim((string) ($raw['amount'] ?? ''));
                        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount) || (float) $amount <= 0) {
                            throw ValidationException::withMessages(["additional_costs.{$index}.amount" => __('application.enter_a_positive_amount_with_at_most_two_decimal_places_309b73fa')]);
                        }
                        foreach (['payee' => 255, 'payment_method' => 100, 'payment_reference' => 255, 'notes' => 1000] as $field => $limit) {
                            if (mb_strlen((string) ($raw[$field] ?? '')) > $limit) {
                                throw ValidationException::withMessages(["additional_costs.{$index}.{$field}" => __('application.value_is_too_long_f9846854')]);
                            }
                        }
                        $cents = (int) round((float) $amount * 100);
                        $additionalCents += $cents;
                        $costRows[] = [
                            'type' => $type, 'amount' => $cents / 100,
                            'payee' => trim((string) ($raw['payee'] ?? '')) ?: null,
                            'payment_method' => trim((string) ($raw['payment_method'] ?? '')) ?: null,
                            'payment_reference' => trim((string) ($raw['payment_reference'] ?? '')) ?: null,
                            'notes' => trim((string) ($raw['notes'] ?? '')) ?: null,
                        ];
                    }
                    foreach ($receivable as $line) {
                        $itemId = $line['item']->id;
                        Validator::make(is_array($receivedLines[$itemId] ?? null) ? $receivedLines[$itemId] : [], [
                            'markup_percentage' => ['nullable', 'numeric', 'min:0', 'max:10000', 'decimal:0,2'],
                        ])->validate();
                    }
                    $costing = app(GoodsReceiptCostingService::class)->calculate(
                        $items, collect($receivable)->mapWithKeys(fn ($line) => [
                            $line['item']->id => array_merge(is_array($receivedLines[$line['item']->id] ?? null) ? $receivedLines[$line['item']->id] : [], ['quantity' => $line['quantity']]),
                        ])->all(), $additionalCents,
                    );
                    $goodsCents = (int) round($costing['cost'] * 100);
                    foreach ($receivable as &$line) {
                        $line = array_merge($line, $costing['rows'][$line['item']->id]);
                    }
                    unset($line);

                    $defaultLocationId ??= $receivable[0]['location']->id;
                    $companyId = (int) $purchase->company_id;
                    $grnNumber = $systemGeneratedGrn
                        ? $this->nextGrnNumber($companyId)
                        : trim((string) $header['grn_number']);

                    if (! $systemGeneratedGrn && $this->grnExists($companyId, $grnNumber)) {
                        throw ValidationException::withMessages([
                            'grn_number' => __('application.this_goods_receipt_number_is_already_used_please_use_another_number_b1e7a9e3'),
                        ]);
                    }

                    $grn = GoodsReceivingNote::create([
                        'company_id' => $companyId,
                        'branch_id' => $purchase->branch_id,
                        'purchase_id' => $purchase->id,
                        'submission_id' => $submissionId,
                        'submission_payload_hash' => $payloadHash,
                        'grn_number' => $grnNumber,
                        'stock_location_id' => $defaultLocationId,
                        'default_stock_location_id' => $defaultLocationId,
                        'received_date' => $receivedDate,
                        'supplier_delivery_note_number' => $header['supplier_delivery_note_number'] ?? null,
                        'supplier_invoice_number' => $header['supplier_invoice_number'] ?? null,
                        'status' => $receiptStatus,
                        'received_by' => $receivedBy,
                        'posted_by' => $receiptStatus === 'posted' ? $receivedBy : null,
                        'posted_at' => $receiptStatus === 'posted' ? now() : null,
                        'notes' => $notes,
                        'goods_value' => $goodsCents / 100,
                        'additional_cost_total' => $additionalCents / 100,
                        'landed_total' => ($goodsCents + $additionalCents) / 100,
                    ]);

                    foreach ($costRows as $row) {
                        $grn->additionalCosts()->create([
                            'company_id' => $companyId,
                            'purchase_cost_type_id' => $row['type']->id,
                            'cost_type_name_snapshot' => $row['type']->name,
                            'amount' => $row['amount'],
                            'payee' => $row['payee'],
                            'payment_method' => $row['payment_method'],
                            'payment_reference' => $row['payment_reference'],
                            'notes' => $row['notes'],
                        ]);
                    }

                    foreach ($receivable as $line) {
                        /** @var PurchaseItem $item */
                        $item = $line['item'];
                        /** @var StockLocation $location */
                        $location = $line['location'];
                        $quantity = (float) $line['quantity'];
                        $unitCost = (float) $line['unit_cost'];
                        $stockQuantity = $item->stockQuantity($quantity);
                        $landedCents = $line['goods_cents'] + $line['allocated_cents'];
                        $landedTotal = $landedCents / 100;
                        $stockUnitCost = round($landedTotal / $stockQuantity, 6);

                        $grnItem = $grn->items()->create([
                            'branch_id' => $purchase->branch_id,
                            'purchase_item_id' => $item->id,
                            'product_id' => $item->product_id,
                            'purchase_unit_id' => $item->purchase_unit_id ?: $item->product?->purchase_unit_id ?: $item->product?->unit_id,
                            'stock_unit_id' => $item->stock_unit_id ?: $item->product?->unit_id,
                            'purchase_unit_name_snapshot' => $item->purchase_unit_name_snapshot ?: $item->purchaseUnit?->name,
                            'purchase_unit_code_snapshot' => $item->purchase_unit_code_snapshot ?: $item->purchaseUnit?->short_name,
                            'stock_unit_name_snapshot' => $item->stock_unit_name_snapshot ?: $item->stockUnit?->name,
                            'stock_unit_code_snapshot' => $item->stock_unit_code_snapshot ?: $item->stockUnit?->short_name,
                            'conversion_factor_snapshot' => $item->purchaseFactor(),
                            'stock_location_id' => $location->id,
                            'ordered_quantity' => $item->ordered_quantity,
                            'previously_received_quantity' => $line['previously_received'],
                            'received_quantity' => $quantity,
                            'stock_quantity' => $stockQuantity,
                            'cost_price' => $unitCost,
                            'unit_cost' => $unitCost,
                            'total_cost' => $line['goods_cents'] / 100,
                            'supplier_line_cost' => $line['goods_cents'] / 100,
                            'allocated_additional_cost' => $line['allocated_cents'] / 100,
                            'landed_line_cost' => $landedTotal,
                            'landed_unit_cost' => round($landedTotal / $quantity, 4),
                            'landed_base_unit_cost' => $stockUnitCost,
                            'markup_percentage' => $line['markup_percentage'],
                            'suggested_selling_price' => $line['suggested_selling_price'],
                            'suggested_selling_unit_code_snapshot' => $line['markup_percentage'] === null ? null : ($item->product?->sellingUnit?->short_name ?: $item->product?->unit?->short_name),
                            'suggested_selling_conversion_factor' => $line['markup_percentage'] === null ? null : $item->product?->saleConversionFactor(),
                            'batch_number' => $line['batch_number'],
                            'expiry_date' => $line['expiry_date'],
                            'notes' => $line['notes'],
                        ]);

                        if ($grn->status === 'posted') {
                            $this->postPurchaseReceiptLine($purchase, $grn, $item, $grnItem, $receivedBy);
                        }
                    }

                    if ($grn->status === 'posted') {
                        $purchase->updateFromPostedReceipt($grn);
                    } elseif ($purchase->status === 'draft') {
                        $purchase->update(['status' => 'ordered']);
                    }

                    return $grn->refresh();
                }, 3);
            } catch (QueryException $exception) {
                if (! $this->isGrnUniqueViolation($exception)) {
                    throw $exception;
                }

                if ($systemGeneratedGrn && $attempt < 3) {
                    continue;
                }

                throw ValidationException::withMessages([
                    'grn_number' => __('application.this_goods_receipt_number_is_already_used_please_use_another_number_b1e7a9e3'),
                ]);
            }
        }

        throw ValidationException::withMessages([
            'grn_number' => __('application.could_not_generate_a_goods_receipt_number_please_try_again_363dc700'),
        ]);
    }

    public function postGoodsReceipt(GoodsReceivingNote $receipt, int $postedBy): GoodsReceivingNote
    {
        $user = auth()->user();
        if (! $user instanceof User || (int) $user->id !== $postedBy) {
            throw ValidationException::withMessages(['receipt' => __('purchases.receipt_access_denied')]);
        }

        return DB::transaction(function () use ($receipt, $postedBy, $user) {
            $purchase = Purchase::query()->where('company_id', $user->company_id)
                ->lockForUpdate()->findOrFail($receipt->purchase_id);
            if (! $this->canUserReceivePurchase($user, $purchase)) {
                throw ValidationException::withMessages(['receipt' => __('purchases.receipt_access_denied')]);
            }

            $receipt = $purchase->goodsReceivingNotes()->where('company_id', $purchase->company_id)
                ->where('branch_id', $purchase->branch_id)->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== 'draft') {
                throw ValidationException::withMessages(['receipt' => __('application.only_draft_receipts_can_be_posted_7d38ff24')]);
            }
            if ($purchase->status === 'cancelled') {
                throw ValidationException::withMessages(['receipt' => __('application.cancelled_purchases_cannot_be_received_1ae8cbcb')]);
            }

            $lines = $receipt->items()->where('company_id', $purchase->company_id)
                ->where('branch_id', $purchase->branch_id)->orderBy('id')->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['receipt' => __('application.enter_at_least_one_quantity_to_receive_c00542ed')]);
            }

            $items = $purchase->items()->where('company_id', $purchase->company_id)
                ->with('product')->whereKey($lines->pluck('purchase_item_id')->all())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $locations = $this->lockPurchaseReceivingLocations($purchase, $user, $lines->pluck('stock_location_id')->all());

            foreach ($lines as $line) {
                $item = $items->get($line->purchase_item_id);
                if (! $item || (int) $item->product_id !== (int) $line->product_id
                    || (int) $item->product?->company_id !== (int) $purchase->company_id) {
                    throw ValidationException::withMessages(['receipt' => __('purchases.invalid_receipt_item')]);
                }
                if ($purchase->status === 'received' || (float) $line->received_quantity > $item->remainingQuantity()) {
                    throw ValidationException::withMessages(['receipt' => __('application.receipt_quantity_exceeds_the_remaining_purchase_quantity_2e2ddef7')]);
                }
                if (! $locations->has($line->stock_location_id)) {
                    throw ValidationException::withMessages(['receipt' => __('application.you_are_not_allowed_to_receive_stock_into_this_location_f891f063')]);
                }

                $this->postPurchaseReceiptLine($purchase, $receipt, $item, $line, $postedBy);
            }

            if (! $receipt->update(['status' => 'posted', 'posted_by' => $postedBy, 'posted_at' => now()])) {
                throw new LogicException('Could not mark the goods receipt as posted.');
            }
            $purchase->updateFromPostedReceipt($receipt);

            return $receipt->refresh();
        }, 3);
    }

    private function lockPurchaseReceivingLocations(Purchase $purchase, User $user, array $locationIds): EloquentCollection
    {
        $permittedIds = $this->purchaseReceivingLocations($user, $purchase)->pluck('id')->all();
        $targetIds = array_values(array_intersect($locationIds, $permittedIds));

        return StockLocation::query()->where('company_id', $purchase->company_id)
            ->where('branch_id', $purchase->branch_id)
            ->where('status', 'active')->where('is_active', true)->where('can_receive_stock', true)
            ->whereKey($targetIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function postPurchaseReceiptLine(Purchase $purchase, GoodsReceivingNote $receipt, PurchaseItem $item, GoodsReceivingNoteItem $line, int $postedBy): void
    {
        $quantity = (float) $line->received_quantity;
        $stockQuantity = (float) $line->stock_quantity;
        if ($quantity <= 0 || $stockQuantity <= 0) {
            throw ValidationException::withMessages(['receipt' => __('application.enter_at_least_one_quantity_to_receive_c00542ed')]);
        }

        $movement = StockMovement::create([
            'company_id' => $purchase->company_id,
            'branch_id' => $purchase->branch_id,
            'product_id' => $line->product_id,
            'stock_location_id' => $line->stock_location_id,
            'movement_type' => 'purchase_receipt',
            'quantity' => $stockQuantity,
            'quantity_in' => $stockQuantity,
            'quantity_out' => 0,
            'unit_cost' => $line->landed_base_unit_cost
                ?? round((float) $line->cost_price / max(0.0001, (float) $line->conversion_factor_snapshot), 6),
            'unit_price' => $item->selling_price,
            'reference_type' => GoodsReceivingNote::class,
            'reference_id' => $receipt->id,
            'notes' => __('feedback.purchase_item', ['number' => $purchase->reference_number, 'item' => $line->id]),
            'created_by' => $postedBy,
            'movement_date' => $receipt->received_date,
        ]);

        if (! $movement->exists || ! $item->increment('received_quantity', $quantity)
            || ! $item->increment('base_received_quantity', $stockQuantity)) {
            throw new LogicException('Could not post the goods receipt line.');
        }
    }

    private function nextGrnNumber(int $companyId, ?int $year = null): string
    {
        $year ??= (int) now()->format('Y');

        DB::table('document_sequences')->insertOrIgnore([
            'company_id' => $companyId,
            'document_type' => DocumentSequence::GOODS_RECEIPT,
            'year' => $year,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = DocumentSequence::query()
            ->where('company_id', $companyId)
            ->where('document_type', DocumentSequence::GOODS_RECEIPT)
            ->where('year', $year)
            ->lockForUpdate()
            ->firstOrFail();

        do {
            $sequence->last_number++;
            $grnNumber = $this->formatGrnNumber($year, $sequence->last_number);
        } while ($this->grnExists($companyId, $grnNumber));

        $sequence->save();

        return $grnNumber;
    }

    private function formatGrnNumber(int $year, int $number): string
    {
        return 'GRN-'.$year.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    private function grnExists(int $companyId, string $grnNumber): bool
    {
        return GoodsReceivingNote::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->where('grn_number', $grnNumber)
            ->exists();
    }

    private function isGrnUniqueViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());
        $isUniqueViolation = in_array((string) $exception->getCode(), ['23000', '23505'], true)
            || str_contains($message, 'unique constraint');

        return $isUniqueViolation
            && (str_contains($message, 'goods_receiving_notes_company_grn_unique')
                || str_contains($message, 'goods_receiving_notes.grn_number')
                || str_contains($message, 'grn_number'));
    }

    public function approveAdjustment(StockAdjustment $adjustment, int $approvedBy): StockAdjustment|StockMovement
    {
        return DB::transaction(function () use ($adjustment, $approvedBy) {
            $adjustment = StockAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if (! in_array($adjustment->status, ['pending', 'pending_approval'], true)) {
                throw ValidationException::withMessages(['adjustment' => __('application.only_pending_adjustments_can_be_approved_7354a664')]);
            }

            if ($adjustment->lines()->exists()) {
                $adjustment->update([
                    'status' => 'approved',
                    'approved_by' => $approvedBy,
                    'approved_at' => now(),
                ]);

                return $this->postStockAdjustment($adjustment, $approvedBy);
            }

            if (in_array($adjustment->adjustment_type, StockMovement::NEGATIVE_TYPES, true)) {
                $available = $this->getProductStock($adjustment->product_id, $adjustment->stock_location_id, $adjustment->branch_id);

                if ((float) $adjustment->quantity > $available) {
                    throw ValidationException::withMessages(['quantity' => __('application.adjustment_would_create_negative_stock_493a5778')]);
                }
            }

            $movement = StockMovement::create([
                'branch_id' => $adjustment->branch_id,
                'product_id' => $adjustment->product_id,
                'stock_location_id' => $adjustment->stock_location_id,
                'movement_type' => $adjustment->adjustment_type,
                'quantity' => $adjustment->quantity,
                'quantity_in' => in_array($adjustment->adjustment_type, StockMovement::POSITIVE_TYPES, true) ? $adjustment->quantity : 0,
                'quantity_out' => in_array($adjustment->adjustment_type, StockMovement::NEGATIVE_TYPES, true) ? $adjustment->quantity : 0,
                'reference_type' => StockAdjustment::class,
                'reference_id' => $adjustment->id,
                'notes' => $adjustment->reason,
                'created_by' => $approvedBy,
                'movement_date' => now()->toDateString(),
            ]);

            $adjustment->update([
                'status' => 'approved',
                'approved_by' => $approvedBy,
                'approved_at' => now(),
            ]);

            return $movement;
        });
    }

    public function canUserAdjustLocation(?User $user, StockLocation $location): bool
    {
        if (! $user || ! $location->isActive()) {
            return false;
        }

        if ($user->can('view all stock locations') || $user->hasAnyRole(['Super Admin', 'Admin', 'Manager'])) {
            return true;
        }

        return $user->stockLocations()
            ->where('stock_locations.id', $location->id)
            ->wherePivot('can_adjust', true)
            ->exists();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createStockAdjustment(array $header, array $lines, int $createdBy): StockAdjustment
    {
        return DB::transaction(function () use ($header, $lines, $createdBy) {
            $location = StockLocation::query()->whereKey($header['stock_location_id'])->lockForUpdate()->firstOrFail();

            if (! $this->canUserAdjustLocation(auth()->user(), $location)) {
                throw ValidationException::withMessages(['stock_location_id' => __('application.you_are_not_allowed_to_adjust_stock_in_this_location_a6216643')]);
            }

            $prepared = [];
            $seenProducts = [];

            foreach ($lines as $line) {
                $productId = (int) ($line['product_id'] ?? 0);
                if (! $productId) {
                    continue;
                }

                if (in_array($productId, $seenProducts, true)) {
                    throw ValidationException::withMessages(['lines' => __('application.duplicate_product_lines_are_not_allowed_a5d32b98')]);
                }

                $seenProducts[] = $productId;
                $product = Product::query()->whereKey($productId)->firstOrFail();

                if ((int) $product->company_id !== (int) $location->company_id) {
                    throw ValidationException::withMessages(['lines' => $product->displayNameWithSize().' does not belong to this company.']);
                }

                $systemQuantity = $this->getProductStock($product->id, $location->id, (int) $header['branch_id']);
                $physicalQuantity = (float) ($line['physical_quantity'] ?? 0);

                if ($physicalQuantity < 0) {
                    throw ValidationException::withMessages(['lines' => __('application.physical_quantity_cannot_be_negative_1b90cfb8')]);
                }

                $difference = round($physicalQuantity - $systemQuantity, 2);
                $adjustmentType = $difference > 0 ? 'adjustment_in' : ($difference < 0 ? 'adjustment_out' : null);
                $reason = trim((string) ($line['reason'] ?? ''));
                $notes = trim((string) ($line['notes'] ?? ''));

                if ($reason === '') {
                    throw ValidationException::withMessages(['lines' => __('application.reason_is_required_for_every_adjustment_line_69bcb3bc')]);
                }

                if (strtolower($reason) === 'other' && $notes === '') {
                    throw ValidationException::withMessages(['lines' => __('application.written_explanation_is_required_when_reason_is_other_fdf25a12')]);
                }

                $prepared[] = compact('product', 'systemQuantity', 'physicalQuantity', 'difference', 'adjustmentType', 'reason', 'notes');
            }

            if (collect($prepared)->every(fn (array $line) => (float) $line['difference'] === 0.0)) {
                throw ValidationException::withMessages(['lines' => __('application.at_least_one_line_must_have_a_non_zero_difference_cb83c06b')]);
            }

            $firstMovementLine = collect($prepared)->first(fn (array $line) => (float) $line['difference'] !== 0.0);
            $approvalRequired = (bool) (InventorySettings::current()->stock_adjustment_approval_required ?? true);

            $adjustment = StockAdjustment::create([
                'company_id' => $location->company_id,
                'branch_id' => (int) $header['branch_id'],
                'stock_location_id' => $location->id,
                'product_id' => $firstMovementLine['product']->id,
                'reference_number' => $header['reference_number'],
                'adjustment_date' => $header['adjustment_date'],
                'adjustment_type' => $firstMovementLine['adjustmentType'],
                'quantity' => abs((float) $firstMovementLine['difference']),
                'reason' => $firstMovementLine['reason'],
                'notes' => $header['notes'] ?? null,
                'status' => $approvalRequired ? 'pending_approval' : 'pending',
                'requested_by' => $createdBy,
            ]);

            foreach ($prepared as $line) {
                $adjustment->lines()->create([
                    'product_id' => $line['product']->id,
                    'system_quantity' => $line['systemQuantity'],
                    'physical_quantity' => $line['physicalQuantity'],
                    'difference_quantity' => $line['difference'],
                    'adjustment_type' => $line['adjustmentType'],
                    'reason' => $line['reason'],
                    'notes' => $line['notes'] ?: null,
                ]);
            }

            if (! $approvalRequired) {
                $this->postStockAdjustment($adjustment, $createdBy);
            }

            return $adjustment->refresh();
        });
    }

    public function postStockAdjustment(StockAdjustment $adjustment, int $postedBy): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $postedBy) {
            $adjustment = StockAdjustment::query()->with(['lines.product'])->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if (in_array($adjustment->status, ['posted', 'cancelled', 'rejected'], true)) {
                throw ValidationException::withMessages(['adjustment' => __('application.posted_cancelled_or_rejected_adjustments_cannot_be_posted_again_f5634237')]);
            }

            $lines = $adjustment->lines;
            if ($lines->isEmpty()) {
                $lines = collect([(object) [
                    'product_id' => $adjustment->product_id,
                    'difference_quantity' => in_array($adjustment->adjustment_type, StockMovement::NEGATIVE_TYPES, true) ? -1 * (float) $adjustment->quantity : (float) $adjustment->quantity,
                    'adjustment_type' => $adjustment->adjustment_type,
                    'reason' => $adjustment->reason,
                    'notes' => $adjustment->notes,
                ]]);
            }

            foreach ($lines as $line) {
                $difference = (float) $line->difference_quantity;
                if ($difference === 0.0) {
                    continue;
                }

                $type = $difference > 0 ? 'adjustment_in' : 'adjustment_out';
                $quantity = abs($difference);

                StockMovement::create([
                    'company_id' => $adjustment->company_id,
                    'branch_id' => $adjustment->branch_id,
                    'product_id' => $line->product_id,
                    'stock_location_id' => $adjustment->stock_location_id,
                    'movement_type' => $type,
                    'quantity' => $quantity,
                    'quantity_in' => $difference > 0 ? $quantity : 0,
                    'quantity_out' => $difference < 0 ? $quantity : 0,
                    'reference_type' => StockAdjustment::class,
                    'reference_id' => $adjustment->id,
                    'notes' => trim($line->reason.($line->notes ? ' - '.$line->notes : '')),
                    'created_by' => $postedBy,
                    'movement_date' => $adjustment->adjustment_date ?: now()->toDateString(),
                ]);
            }

            $adjustment->update([
                'status' => 'posted',
                'approved_by' => $adjustment->approved_by ?: $postedBy,
                'approved_at' => $adjustment->approved_at ?: now(),
                'posted_by' => $postedBy,
                'posted_at' => now(),
            ]);

            return $adjustment->refresh();
        });
    }

    public function cancelStockTransfer(int $stockTransferId, int $cancelledBy, string $reason): StockTransfer
    {
        // Never accept a caller-supplied identity as authorization.
        $user = auth()->user();
        abort_unless($user instanceof User && (int) $user->id === $cancelledBy, 403);

        return DB::transaction(function () use ($stockTransferId, $user, $reason) {
            $transfer = StockTransfer::query()->where('company_id', $user->company_id)
                ->whereKey($stockTransferId)->lockForUpdate()->firstOrFail();
            abort_unless($transfer->canCancel($user), 403);
            app(StockTransferNoteService::class)->authorize($transfer, $user);

            if ($transfer->status !== 'completed' || $transfer->cancelled_at !== null) {
                throw ValidationException::withMessages(['transfer' => __('terminology.only_completed_uncancelled_transfers_can_be_cancelled_c69f57de')]);
            }
            $reason = trim($reason);
            Validator::make(['cancellation_reason' => $reason], [
                'cancellation_reason' => ['required', 'string', 'max:2000'],
            ])->validate();

            // Locations serialize against completion and sales; products and ledger
            // rows also protect inventory writers using those existing conventions.
            $locations = StockLocation::query()->where('company_id', $transfer->company_id)
                ->whereIn('id', [$transfer->from_location_id, $transfer->to_location_id])
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($locations->count() === 2, 404);
            $items = StockTransferItem::withoutGlobalScope(CompanyScope::class)
                ->where('stock_transfer_id', $transfer->id)->orderBy('id')->lockForUpdate()->get();
            abort_if($items->contains(fn ($item) => (int) $item->company_id !== (int) $transfer->company_id), 404);
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['transfer' => __('application.transfer_has_no_items_to_reverse_b153ef83')]);
            }
            $products = Product::withoutGlobalScopes()->where('company_id', $transfer->company_id)
                ->whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($products->count() === $items->pluck('product_id')->unique()->count(), 404);
            $ledger = StockMovement::query()->where('company_id', $transfer->company_id)
                ->where('branch_id', $transfer->branch_id)
                ->whereIn('stock_location_id', $locations->pluck('id'))
                ->whereIn('product_id', $products->keys())->orderBy('id')->lockForUpdate()->get();
            $originals = $ledger->where('reference_type', StockTransfer::class)->where('reference_id', $transfer->id);
            if ($originals->contains(fn ($row) => in_array($row->movement_type, ['transfer_cancel_in', 'transfer_cancel_out'], true))) {
                throw ValidationException::withMessages(['transfer' => __('application.transfer_reversal_has_already_been_posted_4b4482e6')]);
            }

            // Aggregate duplicate product lines before checking available stock.
            foreach ($items->groupBy('product_id') as $productId => $lines) {
                // Use the locked current-read ledger, avoiding a stale MySQL
                // repeatable-read snapshot after waiting for another writer.
                $available = $ledger->where('product_id', $productId)
                    ->where('stock_location_id', $transfer->to_location_id)
                    ->sum(fn (StockMovement $movement) => $movement->signedQuantity());
                $required = round((float) $lines->sum('quantity'), 4);
                if ($required <= 0 || $lines->contains(fn ($item) => (float) $item->quantity <= 0)) {
                    throw ValidationException::withMessages(['transfer' => __('application.transfer_quantities_must_be_positive_22431281')]);
                }
                if ($required > round($available, 4)) {
                    throw ValidationException::withMessages(['transfer' => __('feedback.insufficient_destination', [
                        'product' => $products[$productId]->displayNameWithSize(),
                        'available' => NumberFormatter::quantity($available),
                        'required' => NumberFormatter::quantity($required),
                    ])]);
                }
            }

            $used = [];
            foreach ($items as $item) {
                foreach ([['transfer_in', 'transfer_cancel_out', $transfer->to_location_id], ['transfer_out', 'transfer_cancel_in', $transfer->from_location_id]] as [$originalType, $type, $locationId]) {
                    // Older posted transfers have no item link. Match each original
                    // exactly once by product, location and base quantity.
                    $original = $originals->first(fn ($row) => ! isset($used[$row->id])
                        && $row->movement_type === $originalType
                        && (int) $row->product_id === (int) $item->product_id
                        && (int) $row->stock_location_id === (int) $locationId
                        && ($row->stock_transfer_item_id === null || (int) $row->stock_transfer_item_id === (int) $item->id)
                        && $row->quantity === $item->quantity);
                    if (! $original) {
                        throw ValidationException::withMessages(['transfer' => __('application.original_transfer_movements_could_not_be_matched_review_the_transfer_audit__4fc310d5')]);
                    }
                    $used[$original->id] = true;
                    StockMovement::create([
                        'company_id' => $transfer->company_id,
                        'branch_id' => $transfer->branch_id,
                        'product_id' => $item->product_id,
                        'stock_location_id' => $locationId,
                        'source_location_id' => $transfer->to_location_id,
                        'destination_location_id' => $transfer->from_location_id,
                        'movement_type' => $type,
                        'quantity' => $item->quantity,
                        'quantity_in' => $type === 'transfer_cancel_in' ? $item->quantity : 0,
                        'quantity_out' => $type === 'transfer_cancel_out' ? $item->quantity : 0,
                        'unit_cost' => $original->unit_cost,
                        'location_acquisition_unit_cost' => $original->location_acquisition_unit_cost,
                        'reference_type' => StockTransfer::class,
                        'reference_id' => $transfer->id,
                        'stock_transfer_id' => $transfer->id,
                        'stock_transfer_item_id' => $item->id,
                        'original_movement_id' => $original->id,
                        'notes' => $reason,
                        'created_by' => $user->id,
                        'movement_date' => today(),
                    ]);
                }
            }
            if (count($used) !== $originals->count()) {
                throw ValidationException::withMessages(['transfer' => __('application.original_transfer_movements_are_inconsistent_review_the_transfer_audit_hist_3ab9cf54')]);
            }
            $transfer->update([
                'status' => 'cancelled', 'cancelled_at' => now(),
                'cancelled_by' => $user->id, 'cancellation_reason' => $reason,
            ]);

            return $transfer->refresh();
        }, 3);
    }

    public function completeStockTransfer(int $stockTransferId, int $completedBy): StockTransfer
    {
        return DB::transaction(function () use ($stockTransferId, $completedBy) {
            $transfer = StockTransfer::query()
                ->with(['items.product'])
                ->whereKey($stockTransferId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($transfer->status, ['completed', 'received'], true)) {
                throw ValidationException::withMessages(['transfer' => __('application.transfer_has_already_been_completed_c7d6593f')]);
            }

            if ($transfer->status === 'cancelled') {
                throw ValidationException::withMessages(['transfer' => __('application.cancelled_transfers_cannot_be_completed_df9e07af')]);
            }

            if ($transfer->from_location_id === $transfer->to_location_id) {
                throw ValidationException::withMessages(['to_location_id' => __('application.from_and_to_locations_must_be_different_e97965f6')]);
            }

            $fromLocation = StockLocation::query()->whereKey($transfer->from_location_id)->lockForUpdate()->firstOrFail();
            $toLocation = StockLocation::query()->whereKey($transfer->to_location_id)->lockForUpdate()->firstOrFail();

            if (! $fromLocation->isActive() || ! $toLocation->isActive()) {
                throw ValidationException::withMessages(['location' => __('application.transfers_require_active_stock_locations_4480387f')]);
            }

            if (! $fromLocation->can_transfer || ! $fromLocation->can_issue_stock) {
                throw ValidationException::withMessages(['from_location_id' => __('application.source_location_is_not_allowed_to_issue_transfers_abbc5397')]);
            }

            if (! $toLocation->can_receive_stock) {
                throw ValidationException::withMessages(['to_location_id' => __('application.destination_location_is_not_allowed_to_receive_stock_7912fd1f')]);
            }

            $user = User::query()->find($completedBy);
            if (! $user || ! AuthorizationScope::stockLocationsForBranch($user, 'can_transfer', (int) $transfer->branch_id)->contains('id', $fromLocation->id)) {
                throw ValidationException::withMessages(['from_location_id' => __('application.you_are_not_allowed_to_transfer_stock_from_this_location_4def0176')]);
            }
            if (! AuthorizationScope::stockLocationsForBranch($user, 'can_receive', (int) $transfer->branch_id)->contains('id', $toLocation->id)) {
                throw ValidationException::withMessages(['to_location_id' => __('application.you_are_not_allowed_to_receive_stock_into_this_destination_8ce911f1')]);
            }

            if (($toLocation->is_dispensing_location || $toLocation->type === 'dispensing') && ! $fromLocation->can_transfer_to_dispensing) {
                throw ValidationException::withMessages(['from_location_id' => __('application.source_location_is_not_allowed_to_transfer_to_dispensing_f6bc28b5')]);
            }

            $alreadyPosted = StockMovement::query()
                ->where('reference_type', StockTransfer::class)
                ->where('reference_id', $transfer->id)
                ->exists();

            if ($alreadyPosted) {
                throw ValidationException::withMessages(['transfer' => __('application.transfer_movements_have_already_been_posted_149b03db')]);
            }

            $items = StockTransferItem::query()
                ->with('product')
                ->where('stock_transfer_id', $transfer->id)
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => __('application.transfer_requires_at_least_one_item_dd32e95e')]);
            }

            $sourceCosts = [];

            foreach ($items as $item) {
                if ($item->product?->status !== 'active') {
                    throw ValidationException::withMessages(['product' => __('application.inactive_products_cannot_be_transferred_7f6e46db')]);
                }

                $available = $this->getProductStock($item->product_id, $fromLocation->id, $transfer->branch_id);

                if ((float) $item->quantity > $available) {
                    throw ValidationException::withMessages([
                        'quantity' => $item->product?->displayNameWithSize().' transfer quantity exceeds available stock.',
                    ]);
                }

                if (! isset($sourceCosts[$item->product_id])) {
                    // Transfer quantities are base-stock quantities. Snapshot their canonical
                    // source cost before posting either side, independently for each product.
                    $unitCost = $this->getAverageCost($item->product_id, $fromLocation->id, $transfer->branch_id);
                    $hasCostHistory = $unitCost > 0 || StockMovement::query()
                        ->where('product_id', $item->product_id)
                        ->where('stock_location_id', $fromLocation->id)
                        ->when($transfer->branch_id !== null, fn ($query) => $query->where('branch_id', $transfer->branch_id))
                        ->whereIn('movement_type', StockMovement::POSITIVE_TYPES)
                        ->whereNotNull('unit_cost')
                        ->sum('quantity') > 0;

                    if (! $hasCostHistory || ! is_finite($unitCost) || $unitCost < 0) {
                        throw ValidationException::withMessages([
                            'items' => $item->product->displayNameWithSize().' source stock cost could not be resolved. Review the source cost history before completing this transfer.',
                        ]);
                    }

                    $sourceCosts[$item->product_id] = $unitCost;
                }
            }

            foreach ($items as $item) {
                StockMovement::create([
                    'branch_id' => $transfer->branch_id,
                    'product_id' => $item->product_id,
                    'stock_location_id' => $fromLocation->id,
                    'source_location_id' => $fromLocation->id,
                    'destination_location_id' => $toLocation->id,
                    'movement_type' => 'transfer_out',
                    'unit_cost' => $sourceCosts[$item->product_id],
                    'quantity' => $item->quantity,
                    'quantity_in' => 0,
                    'quantity_out' => $item->quantity,
                    'reference_type' => StockTransfer::class,
                    'reference_id' => $transfer->id,
                    'stock_transfer_id' => $transfer->id,
                    'stock_transfer_item_id' => $item->id,
                    'notes' => __('feedback.outgoing_transfer', ['number' => $transfer->transfer_number]),
                    'created_by' => $completedBy,
                    'movement_date' => $transfer->transfer_date,
                ]);

                StockMovement::create([
                    'branch_id' => $transfer->branch_id,
                    'product_id' => $item->product_id,
                    'stock_location_id' => $toLocation->id,
                    'source_location_id' => $fromLocation->id,
                    'destination_location_id' => $toLocation->id,
                    'movement_type' => 'transfer_in',
                    'unit_cost' => $sourceCosts[$item->product_id],
                    'quantity' => $item->quantity,
                    'quantity_in' => $item->quantity,
                    'quantity_out' => 0,
                    'reference_type' => StockTransfer::class,
                    'reference_id' => $transfer->id,
                    'stock_transfer_id' => $transfer->id,
                    'stock_transfer_item_id' => $item->id,
                    'notes' => __('feedback.incoming_transfer', ['number' => $transfer->transfer_number]),
                    'created_by' => $completedBy,
                    'movement_date' => $transfer->transfer_date,
                ]);
            }

            $transfer->update([
                'status' => 'completed',
                'completed_by' => $completedBy,
                'completed_at' => now(),
            ]);

            return $transfer->refresh();
        });
    }
}
