<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\InventorySettings;
use App\Support\NumberFormatter;
use App\Support\PosDiscount;
use App\Support\QuotationTemplateRegistry;
use App\Support\WhatsAppPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PosQuotationService
{
    public const MAX_LINES = 100;

    public function __construct(
        private InventoryService $inventory,
        private LocationPriceService $prices,
        private ProductUnitConversionService $conversions,
        private DocumentNumberService $numbers,
        private B2bAuditService $audit,
    ) {}

    public function visible(Builder $query, User $user): Builder
    {
        BranchAccess::scopeAccessibleToUser($query, $user);

        $locations = $this->permittedLocations($user);

        return $query->whereDoesntHave('items', fn ($items) => $items->withoutGlobalScopes()
            ->whereNotNull('stock_location_id')->whereNotIn('stock_location_id', $locations->select('id')));
    }

    public function permittedLocations(User $user): Builder
    {
        $locations = StockLocation::withoutGlobalScopes()->where('company_id', $user->company_id);
        $assignments = $user->stockLocations()->withoutGlobalScopes()->wherePivot('company_id', $user->company_id);
        if (! $user->hasRole('Super Admin', 'web') && (clone $assignments)->exists()) {
            return $locations->whereIn('id', $assignments->wherePivot('can_sell', true)->pluck('stock_locations.id'));
        }

        $types = $user->allowedSalesLocationTypes();

        return $locations->where(fn ($query) => $query->whereIn('type', $types)
            ->when(in_array('dispensing', $types, true), fn ($query) => $query->orWhere('is_dispensing_location', true)));
    }

    public function locations(User $user, int $branch): Collection
    {
        abort_unless($user->canAccessBranch($branch), 403);

        return InventorySettings::posSaleLocations($user, $branch)->keyBy('id');
    }

    public function settings(int $companyId): Setting
    {
        return Setting::withoutGlobalScopes()->where('company_id', $companyId)->firstOrFail();
    }

    public function find(User $user, int $id, string $permission, bool $lock = false): Quotation
    {
        abort_unless($user->can($permission), 403);

        return $this->visible(Quotation::withoutGlobalScopes(), $user)->where('source_type', 'pos')
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    public function customer(User $user, int $branch, ?int $id, bool $required = true): ?Customer
    {
        if (! $id) {
            return null;
        }

        $customers = Customer::withoutGlobalScopes()->where('company_id', $user->company_id)
            ->where('branch_id', $branch)->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('is_system_customer')->orWhere('is_system_customer', false))
            ->whereKey($id);

        return $required ? $customers->firstOrFail() : $customers->first();
    }

    public function prepare(User $user, int $branch, array $cart, string $saleType, array $discount, ?int $fallback = null, bool $requireSelectedLocation = false): array
    {
        abort_unless($user->can('sales.create') && $user->canAccessBranch($branch), 403);
        $cart = array_values($cart);
        Validator::make(compact('cart', 'saleType', 'discount'), [
            'cart' => ['required', 'array', 'max:'.self::MAX_LINES],
            'cart.*' => ['required', 'array'],
            'cart.*.product_id' => ['required', 'integer'],
            'cart.*.stock_location_id' => $requireSelectedLocation ? ['required', 'integer', 'min:1'] : ['nullable', 'integer'],
            'cart.*.unit_selection' => ['nullable', 'string', 'max:20'],
            'cart.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,4'],
            'saleType' => ['required', 'in:retail,wholesale'],
            'discount.mode' => ['required', 'in:none,item,order'],
        ])->validate();
        abort_if($discount['mode'] !== 'none' && ! $user->can('sales.discount'), 403);

        $products = BranchAccess::scopeAccessibleToUser(Product::query(), $user)
            ->with(['unit', 'sellingUnit', 'measurementType', 'size', 'unitConversions.unit'])
            ->whereIn('id', array_column($cart, 'product_id'))->get()->keyBy('id');
        $locations = $this->locations($user, $branch);
        $vat = $this->settings($user->company_id)->tax_enabled;
        $defaultLocation = $fallback ?: $locations->keys()->first();
        $locationIds = collect($cart)->map(fn ($row) => (int) (($row['stock_location_id'] ?? null) ?: $defaultLocation))->unique()->all();
        $prices = $this->prices->saleOverrides($products->keys()->all(), $locationIds, (int) $user->company_id);
        $subtotal = $tax = $lineDiscounts = 0.0;
        $lines = $rows = $grossTotals = $stockRequests = [];

        foreach ($cart as $index => $row) {
            $locationId = (int) (($row['stock_location_id'] ?? null) ?: $defaultLocation);
            $product = $products->get((int) $row['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['cart' => __('pos_quotations.product_unavailable', ['line' => $index + 1])]);
            }
            $name = $product->displayNameWithSize();
            if ($product->status !== 'active') {
                throw ValidationException::withMessages(['cart' => __('pos_quotations.product_inactive', ['product' => $name])]);
            }
            $location = $locations->get($locationId);
            if (! $location) {
                throw ValidationException::withMessages(['cart' => InventorySettings::posLocationError($user, $branch, $locationId, $name)]);
            }

            $selection = $row['unit_selection'] ?? (filled($row['product_unit_conversion_id'] ?? null) ? (string) $row['product_unit_conversion_id'] : 'default');
            $conversion = null;
            if (! in_array($selection, ['base', 'default'], true)) {
                try {
                    $conversion = $this->conversions->resolveForSale($product, ctype_digit($selection) && (int) $selection > 0 ? (int) $selection : -1, useLoaded: true);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['cart' => __('pos_quotations.invalid_unit', ['product' => $name])]);
                }
            }
            $base = $selection === 'base' || ! $conversion && (int) ($product->selling_unit_id ?: $product->unit_id) === (int) $product->unit_id;
            $unit = $conversion?->unit ?: ($base ? $product->unit : ($product->sellingUnit ?: $product->unit));
            $quantity = (float) $row['quantity'];
            $fractional = $product->allowsDecimalQuantities();
            $minimum = $fractional ? (float) ($product->minimum_sale_quantity ?: 1) : 1.0;
            $step = $fractional ? (float) ($product->quantity_step ?: 1) : 1.0;
            $steps = ($quantity - $minimum) / $step;
            $factor = $conversion ? (float) $conversion->conversion_factor : ($base ? 1.0 : $product->saleConversionFactor());
            $baseQuantity = $conversion ? $conversion->baseQuantity($quantity) : ($base ? $quantity : $product->baseQuantityForSale($quantity));
            if (! $unit || ! $product->unit || ($conversion && $unit->status !== 'active')) {
                throw ValidationException::withMessages(['cart' => __('pos_quotations.invalid_unit', ['product' => $name])]);
            }
            if ($quantity < $minimum || abs($steps - round($steps)) > 0.0001 || $baseQuantity <= 0 || $baseQuantity >= 1e11) {
                throw ValidationException::withMessages(['cart' => __('pos_quotations.invalid_quantity', ['product' => $product->displayNameWithSize()])]);
            }

            $price = $this->prices->salePrice($product, $saleType, $conversion, $prices->get($product->id.':'.$location->id.':'.($conversion?->id ?? 0)));
            if ($price === null || $price < 0 || ! $conversion && ! $base && $saleType === 'wholesale' && blank($product->wholesale_price)) {
                throw ValidationException::withMessages(['cart' => __('pos_quotations.missing_price', ['product' => $product->displayNameWithSize()])]);
            }
            $gross = round($quantity * $price, 2);
            $discountType = $discount['mode'] === 'item' ? ($row['discount_type'] ?? 'fixed') : 'fixed';
            $discountValue = $discount['mode'] === 'item' ? ($row['discount_value'] ?? 0) : 0;
            $discountAmount = $this->discountAmount($gross, $discountType, $discountValue);
            $taxPerUnit = $vat ? $this->inventory->saleTaxPerUnit($product, $price) : 0.0;
            $lineTax = $quantity * $taxPerUnit;
            $subtotal += $gross;
            $roundedLineTax = round(round($tax + $lineTax, 2) - round($tax, 2), 2);
            $locationName = InventorySettings::stockLocationLabel($location);
            $tax += $lineTax;
            $lineDiscounts += $discountAmount;
            $grossTotals[$index] = $gross;
            $stockKey = $product->id.':'.$location->id;
            $stockRequests[$stockKey] = ($stockRequests[$stockKey] ?? 0) + $baseQuantity;

            $lines[] = [
                'company_id' => $user->company_id, 'product_id' => $product->id,
                'product_name_snapshot' => $product->displayNameWithSize(), 'sku_snapshot' => $product->sku,
                'stock_location_id' => $location->id, 'stock_location_name_snapshot' => $locationName,
                'base_unit_id' => $product->unit_id, 'transaction_unit_id' => $unit->id,
                'product_unit_conversion_id' => $conversion?->id, 'base_unit_name_snapshot' => $product->unit->name,
                'transaction_unit_name_snapshot' => $unit->name, 'transaction_quantity' => $quantity,
                'conversion_factor_snapshot' => $factor, 'base_quantity' => $baseQuantity, 'unit_price' => $price,
                'discount_amount' => $discountAmount, 'discount_per_unit' => round($discountAmount / $quantity, 2),
                'tax_amount' => $roundedLineTax, 'line_total' => round($gross - $discountAmount + $roundedLineTax, 2),
                'pos_pricing' => ['selection' => $selection, 'discount_type' => $discountType, 'discount_value' => $discountValue,
                    'taxable' => (bool) $product->taxable, 'tax_per_unit' => $taxPerUnit],
            ];

            $rows[] = [
                'product_id' => $product->id, 'name' => $product->displayName(), 'size' => $product->sizeLabel(), 'sku' => $product->sku,
                'quantity' => (string) $quantity, 'sale_type' => $saleType, 'stock_location_id' => $location->id, 'stock_location_name' => $locationName,
                'unit_selection' => $selection, 'product_unit_conversion_id' => $conversion?->id, 'selling_unit_id' => $unit->id,
                'selling_unit' => $unit->short_name, 'base_unit' => $product->unit->short_name, 'conversion_factor' => (string) $factor,
                'uses_direct_conversion' => $base || $conversion !== null, 'unit_price' => (string) $price, 'tax_amount' => (string) $taxPerUnit,
                'discount_type' => $discountType, 'discount_value' => (string) $discountValue, 'discount_amount' => '0',
                'allow_fractional_sale' => $fractional, 'minimum_sale_quantity' => (string) $minimum, 'quantity_step' => (string) $step,
                'measurement_type' => $product->measurementType?->name,
            ];
        }

        $orderType = 'fixed';
        $orderValue = 0.0;
        if ($discount['mode'] === 'order') {
            $orderType = $discount['type'] ?? '';
            $orderValue = $discount['value'] ?? 0;
            $this->discountAmount($subtotal, $orderType, $orderValue);
            [$lineDiscounts, $allocations] = PosDiscount::allocate($subtotal, $orderType, (float) $orderValue, $grossTotals);
            foreach ($lines as $index => &$line) {
                $line['discount_amount'] = $allocations[$index];
                $line['discount_per_unit'] = round($allocations[$index] / $line['transaction_quantity'], 2);
                $line['line_total'] = round($line['line_total'] - $allocations[$index], 2);
            }
            unset($line);
        }

        $total = round(max(0, $subtotal - $lineDiscounts + $tax), 2);
        if (max($subtotal, $tax, $total) >= 1e13) {
            throw ValidationException::withMessages(['cart' => __('pos_quotations.amount_too_large')]);
        }

        $stock = $this->inventory->quotationStock($user->company_id, $branch, $products->keys()->all(), $locationIds);
        $shortages = [];
        foreach ($stockRequests as $key => $quantity) {
            if ($quantity > ($stock[$key] ?? 0) + 0.00001) {
                [$productId, $locationId] = explode(':', $key);
                $shortages[] = __('pos_quotations.shortage', [
                    'product' => $products->get($productId)->displayNameWithSize(),
                    'location' => $locations->get($locationId)->name,
                    'quantity' => NumberFormatter::quantity($quantity),
                    'available' => NumberFormatter::quantity($stock[$key] ?? 0),
                ]);
            }
        }

        return [
            'items' => $lines, 'cart' => $rows, 'shortages' => $shortages, 'subtotal' => $subtotal, 'discount_amount' => $lineDiscounts,
            'tax_amount' => round($tax, 2), 'total_amount' => $total,
            'pos_pricing' => ['sale_type' => $saleType, 'mode' => $discount['mode'], 'type' => $orderType, 'value' => $orderValue, 'vat' => $vat],
        ];
    }

    public function restore(User $user, int $id): array
    {
        abort_unless($user->can('sales.create'), 403);
        $quote = $this->find($user, $id, 'quotations.convert');
        $this->ensureOpen($quote);
        $locations = $this->locations($user, $quote->branch_id);
        $fallback = $locations->first()?->id;
        $warnings = [];
        $saved = $quote->items()->orderBy('id')->limit(self::MAX_LINES)->get();
        $rawCart = [];
        foreach ($saved as $item) {
            $location = $locations->has($item->stock_location_id) ? $item->stock_location_id : $fallback;
            if ($location !== $item->stock_location_id) {
                $warnings[] = __('pos_quotations.location_changed', ['product' => $item->product_name_snapshot]);
            }
            $rawCart[] = [
                'product_id' => $item->product_id, 'stock_location_id' => $location,
                'unit_selection' => $item->pos_pricing['selection'], 'quantity' => $item->transaction_quantity,
                'discount_type' => $item->pos_pricing['discount_type'], 'discount_value' => $item->pos_pricing['discount_value'],
            ];
        }

        $discount = $quote->pos_pricing;
        if ($discount['mode'] !== 'none' && ! $user->can('sales.discount')) {
            $discount['mode'] = 'none';
            $warnings[] = __('pos_quotations.discount_removed');
        }

        try {
            $result = $this->prepare($user, $quote->branch_id, $rawCart, $discount['sale_type'], $discount);
        } catch (ValidationException $exception) {
            if ($discount['mode'] === 'none') {
                throw $exception;
            }
            $discount['mode'] = 'none';
            $result = $this->prepare($user, $quote->branch_id, $rawCart, $discount['sale_type'], $discount);
            $warnings[] = __('pos_quotations.discount_removed');
        }
        if ($quote->customer_id && ! Customer::withoutGlobalScopes()->where('company_id', $user->company_id)
            ->where('branch_id', $quote->branch_id)->where('status', 'active')->whereKey($quote->customer_id)->exists()) {
            $warnings[] = __('pos_quotations.customer_unavailable');
        }

        return ['quote' => $quote, 'warnings' => $warnings, 'saved' => $saved] + $result;
    }

    public static function reviewToken(array $lines, float $subtotal, float $discount, float $tax, bool $vat): string
    {
        return hash('sha256', json_encode([$lines, round($subtotal, 2), round($discount, 2), round($tax, 2), $vat], JSON_THROW_ON_ERROR));
    }

    public static function reviewLine(int $product, int $location, int $unit, ?int $conversion, string $type, float $quantity, float $factor, float $baseQuantity, float $price): array
    {
        return [$product, $location, $unit, $conversion, $type, round($quantity, 4), round($factor, 4), round($baseQuantity, 4), round($price, 2)];
    }

    public function snapshotReviewToken(array $snapshot): string
    {
        return self::reviewToken(array_map(fn ($item) => self::reviewLine(
            $item['product_id'], $item['stock_location_id'], $item['transaction_unit_id'], $item['product_unit_conversion_id'],
            $snapshot['pos_pricing']['sale_type'], $item['transaction_quantity'], $item['conversion_factor_snapshot'], $item['base_quantity'], $item['unit_price'],
        ), $snapshot['items']), $snapshot['subtotal'], $snapshot['discount_amount'], $snapshot['tax_amount'], $snapshot['pos_pricing']['vat']);
    }

    private function discountAmount(float $gross, mixed $type, mixed $value): float
    {
        if (! in_array($type, ['fixed', 'percentage'], true) || ! is_numeric($value) || ! is_finite((float) $value)
            || $value < 0 || ($type === 'percentage' && $value > 100) || ($type === 'fixed' && $value > $gross)) {
            throw ValidationException::withMessages(['cart' => __('pos_quotations.invalid_discount')]);
        }

        return PosDiscount::amount($gross, $type, (float) $value);
    }

    public function create(User $user, int $branch, ?int $customerId, array $cart, string $saleType, array $discount, array $details, string $key, ?int $fallback = null, bool $smsRecipient = false): Quotation
    {
        abort_unless($user->can('quotations.create') && $user->canAccessBranch($branch) && Str::isUuid($key), 403);
        if ($existing = $this->existing($user, $branch, $key)) {
            return $existing;
        }

        $details = Validator::make($details, [
            'quote_name' => ['nullable', 'string', 'max:255'],
            'quote_phone' => ['required', 'string', 'max:32'],
            'quote_date' => ['required', 'date_format:Y-m-d'],
            'quote_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:quote_date', 'after_or_equal:today'],
            'quote_notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        try {
            $phone = $smsRecipient
                ? substr(\App\Services\Sms\SmsPhoneNormalizer::normalize($details['quote_phone']), 1)
                : WhatsAppPhone::normalizeInternational($details['quote_phone']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['quote_phone' => __('pos_quotations.invalid_phone')]);
        }

        $customer = $this->customer($user, $branch, $customerId);
        $snapshot = $this->prepare($user, $branch, $cart, $saleType, $discount, $fallback);

        return DB::transaction(fn () => $this->persist($user, $snapshot, [
            'branch_id' => $branch, 'customer_id' => $customer?->id, 'customer_name_snapshot' => $customer?->name ?? (trim((string) ($details['quote_name'] ?? '')) ?: null),
            'recipient_phone' => $phone, 'currency_snapshot' => $user->company?->currency ?: 'TZS',
            'quotation_date' => $details['quote_date'], 'valid_until' => $details['quote_until'] ?? null,
            'notes' => $details['quote_notes'] ?? null, 'creation_key' => $key,
        ]), attempts: 3);
    }

    public function duplicate(User $user, int $id, string $key): Quotation
    {
        abort_unless(Str::isUuid($key) && $user->can('quotations.view'), 403);

        return DB::transaction(function () use ($user, $id, $key) {
            $quote = $this->find($user, $id, 'quotations.create');
            $existing = $this->existing($user, $quote->branch_id, $key);
            if ($existing) {
                return $existing;
            }

            $header = $quote->only(['branch_id', 'customer_id', 'customer_name_snapshot', 'recipient_phone', 'currency_snapshot', 'notes', 'quotation_template_key']);
            $snapshot = $quote->only(['subtotal', 'discount_amount', 'tax_amount', 'total_amount', 'pos_pricing']);
            $snapshot['items'] = $quote->items()->orderBy('id')->limit(self::MAX_LINES)->get()->map(fn ($item) => collect($item->getFillable())
                ->reject(fn ($field) => $field === 'quotation_id')->mapWithKeys(fn ($field) => [$field => $item->{$field}])->all())->all();

            return $this->persist($user, $snapshot, $header + [
                'creation_key' => $key, 'quotation_date' => today(), 'valid_until' => null,
            ]);
        }, attempts: 3);
    }

    private function existing(User $user, int $branch, string $key, bool $lock = false): ?Quotation
    {
        $quote = Quotation::withoutGlobalScopes()->where('company_id', $user->company_id)->where('creation_key', $key)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $quote) {
            return null;
        }

        abort_unless($quote->isPos() && (int) $quote->branch_id === $branch && (int) $quote->created_by === (int) $user->id, 403);

        return $this->find($user, $quote->id, 'quotations.create', lock: $lock);
    }

    private function persist(User $user, array $snapshot, array $header): Quotation
    {
        $number = $this->numbers->next((int) $user->company_id, DocumentSequence::QUOTATION, 'QT');
        if ($existing = $this->existing($user, $header['branch_id'], $header['creation_key'], lock: true)) {
            return $existing;
        }

        $quote = Quotation::create($header + array_intersect_key($snapshot, array_flip(['subtotal', 'discount_amount', 'tax_amount', 'total_amount', 'pos_pricing'])) + [
            'company_id' => $user->company_id, 'created_by' => $user->id, 'quotation_number' => $number, 'source_type' => 'pos',
            'document_type' => 'quotation', 'status' => 'draft', 'quotation_template_key' => QuotationTemplateRegistry::forNew((int) $user->company_id, null),
        ]);
        $quote->items()->createMany($snapshot['items']);
        $this->audit->record($quote, 'quotation', 'created_from_pos', $user);

        return $quote;
    }

    public function cancel(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $quote = $this->find($user, $id, 'quotations.cancel', lock: true);
            $this->ensureOpen($quote);
            if (in_array($quote->whatsappStatus(), ['pending', 'sending'], true)) {
                throw ValidationException::withMessages(['quotation' => __('pos_quotations.delivery_in_progress')]);
            }
            $quote->update(['status' => 'cancelled']);
            $this->audit->record($quote, 'quotation', 'cancelled', $user);
        });
    }

    public function ensureOpen(Quotation $quote): void
    {
        if (! in_array($quote->effectiveStatus(), ['draft', 'sent', 'accepted'], true) || $quote->converted_sale_id) {
            throw ValidationException::withMessages(['quotation' => __('pos_quotations.closed')]);
        }
    }
}
