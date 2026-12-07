<?php

namespace App\Models;

use App\Models\Concerns\AuthorizesSaleDiscounts;
use App\Models\Concerns\HasCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable(['company_id', 'sale_id', 'product_id', 'product_unit_conversion_id', 'product_size_id', 'stock_location_id', 'selling_unit_id', 'base_unit_id', 'conversion_factor', 'conversion_factor_to_base', 'selling_unit_name_snapshot', 'selling_unit_code_snapshot', 'base_unit_name_snapshot', 'base_unit_code_snapshot', 'base_unit_cost', 'location_base_unit_cost', 'sold_from_label', 'sale_type', 'quantity', 'base_quantity', 'unit_cost', 'unit_price', 'item_discount_type', 'item_discount_value', 'discount_per_unit', 'discount_amount', 'discount_total', 'allocated_order_discount', 'gross_total', 'net_unit_price', 'net_total', 'tax_amount', 'line_total'])]
class SaleItem extends Model
{
    use AuthorizesSaleDiscounts, HasCompany, HasFactory;

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function productUnitConversion(): BelongsTo
    {
        return $this->belongsTo(ProductUnitConversion::class);
    }

    public function productSize(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class);
    }

    public function sizeLabel(): ?string
    {
        return $this->productSize?->label() ?? $this->product?->sizeLabel();
    }

    public function scopeWithHistoricalProductName(Builder $query): Builder
    {
        // Read only the product name for an already authorized sale line. The
        // recorded sale establishes the tenant even if a product changed branch
        // or a legacy product carries its company only on its branch.
        return $query->addSelect(['historical_product_name' => DB::table('products as sold_product')
            ->crossJoin('sales as recorded_sale')
            ->leftJoin('branches as product_branch', 'product_branch.id', '=', 'sold_product.branch_id')
            ->whereColumn('sold_product.id', 'sale_items.product_id')
            ->whereColumn('recorded_sale.id', 'sale_items.sale_id')
            ->where(fn ($line) => $line->whereColumn('sale_items.company_id', 'recorded_sale.company_id')->orWhereNull('sale_items.company_id'))
            ->where(fn ($product) => $product->whereColumn('sold_product.company_id', 'recorded_sale.company_id')
                ->orWhere(fn ($legacy) => $legacy->whereNull('sold_product.company_id')
                    ->whereColumn('product_branch.company_id', 'recorded_sale.company_id')))
            ->select('sold_product.name')->limit(1)]);
    }

    /** Enrich only the lines on the current report page. */
    public static function loadHistoricalProductNames(Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $names = static::query()->whereKey($items->modelKeys())->select('sale_items.id')
            ->withHistoricalProductName()->toBase()->pluck('historical_product_name', 'id');
        foreach ($items as $item) {
            $item->setAttribute('historical_product_name', $names[$item->id] ?? null);
        }
    }

    public function productDisplayNameWithSize(): string
    {
        $resolved = array_key_exists('historical_product_name', $this->attributes);
        $name = $resolved ? $this->historical_product_name : $this->product?->displayName();
        if (blank($name)) {
            return $resolved ? '—' : '';
        }

        $size = $this->sizeLabel();

        return trim($name.($size ? ' - '.$size : ''));
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function sellingUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'selling_unit_id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'base_quantity' => 'decimal:4',
            'conversion_factor' => 'decimal:4',
            'conversion_factor_to_base' => 'decimal:4',
            'unit_cost' => 'decimal:2',
            'base_unit_cost' => 'decimal:6',
            'location_base_unit_cost' => 'decimal:6',
            'unit_price' => 'decimal:2',
            'discount_per_unit' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'item_discount_value' => 'decimal:2',
            'allocated_order_discount' => 'decimal:2',
            'gross_total' => 'decimal:2',
            'net_unit_price' => 'decimal:2',
            'net_total' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }
}
