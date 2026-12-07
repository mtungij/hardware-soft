<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Scopes\CompanyScope;
use App\Models\Setting;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Support\Collection;

class InventorySettings
{
    public const RECEIPT_WIDTHS = ['58', '80'];

    public const RECEIPT_PAPER_SIZES = ['58', '80', 'a4'];

    public static function current(): Setting
    {
        $user = auth()->user();

        if ($user?->company_id) {
            return Setting::query()
                ->where('company_id', $user->company_id)
                ->firstOrFail();
        }

        return Setting::query()->firstOrFail();
    }

    public static function forCompany(int $companyId): ?Setting
    {
        return Setting::withoutGlobalScope(CompanyScope::class)->where('company_id', $companyId)->first();
    }

    public static function receiptPaperSize(?Setting $settings, mixed $override = null): string
    {
        if (in_array($override, self::RECEIPT_PAPER_SIZES, true)) {
            return $override;
        }

        $width = $settings?->default_receipt_width;

        return in_array($width, self::RECEIPT_WIDTHS, true) ? $width : (new Setting)->default_receipt_width;
    }

    public static function warehouseEnabled(): bool
    {
        return (bool) self::current()->enable_warehouse;
    }

    public static function directStockInAllowed(): bool
    {
        return (bool) self::current()->allow_direct_stock_in;
    }

    public static function salesFromStoreAllowed(): bool
    {
        return self::warehouseEnabled() && (bool) self::current()->allow_sales_from_store;
    }

    public static function canChangeMode(): bool
    {
        return ! StockMovement::query()->exists();
    }

    public static function defaultLocation(int $branchId): StockLocation
    {
        $inventory = app(InventoryService::class);

        return self::warehouseEnabled()
            ? $inventory->getMainStoreLocation($branchId)
            : $inventory->getDispensingLocation($branchId);
    }

    public static function receivingLocation(int $branchId): StockLocation
    {
        return self::warehouseEnabled()
            ? app(InventoryService::class)->getMainStoreLocation($branchId)
            : app(InventoryService::class)->getDispensingLocation($branchId);
    }

    public static function saleLocations(int $branchId): array
    {
        $inventory = app(InventoryService::class);
        if (! self::warehouseEnabled()) {
            return [$inventory->getDispensingLocation($branchId)->id];
        }

        return StockLocation::query()
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->where('status', 'active')
            ->where('is_active', true)
            ->where('can_sell', true)
            ->where('is_sellable', true)
            ->where(fn ($query) => $query
                ->where('type', 'dispensing')
                ->orWhere('is_dispensing_location', true)
                ->when(self::salesFromStoreAllowed(), fn ($query) => $query->orWhere('type', 'store')))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return array<int, StockLocation>
     */
    public static function allowedSaleLocationsForUser(?User $user, int $branchId, bool $provisionDispensing = true): array
    {
        if ($user && ! $user->hasRole('Super Admin', 'web')) {
            $locations = $user->permittedStockLocations('can_sell', $branchId)
                ->filter(fn (StockLocation $location) => $location->can_sell && $location->is_sellable && $location->isActive())
                ->values();

            $hasExplicitAssignments = $user->stockLocations()
                ->where('stock_locations.company_id', $user->company_id)
                ->where('stock_locations.branch_id', $branchId)
                ->exists();

            if ($locations->isNotEmpty() || $hasExplicitAssignments) {
                return $locations->all();
            }
        }

        $warehouseEnabled = $user
            ? (bool) self::forCompany((int) $user->company_id)?->enable_warehouse
            : self::warehouseEnabled();
        if (! $warehouseEnabled) {
            $inventory = app(InventoryService::class);
            $location = $provisionDispensing
                ? $inventory->getDispensingLocation($branchId)
                : ($user ? $inventory->findDispensingLocation((int) $user->company_id, $branchId) : null);

            return $location ? [$location] : [];
        }

        $types = $user?->allowedSalesLocationTypes() ?: ['dispensing'];

        return StockLocation::query()
            ->when($user, fn ($query) => $query->where('company_id', $user->company_id))
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->where('status', 'active')
            ->where('is_active', true)
            ->where('can_sell', true)
            ->where('is_sellable', true)
            ->where(fn ($query) => $query
                ->whereIn('type', $types)
                ->when(in_array('dispensing', $types, true), fn ($query) => $query->orWhere('is_dispensing_location', true)))
            ->orderByDesc('is_default')->orderBy('name')->get()->all();
    }

    public static function posSaleLocations(User $user, int $branchId, bool $provisionDispensing = false): Collection
    {
        if (! $user->canAccessBranch($branchId)) {
            return collect();
        }

        $assignments = self::saleAssignments($user);

        return collect(self::allowedSaleLocationsForUser($user, $branchId, $provisionDispensing))
            ->filter(fn (StockLocation $location) => (int) $location->branch_id === $branchId
                && (int) $location->company_id === (int) $user->company_id
                && self::matchesSaleAccess($user, $location, $assignments))->values();
    }

    public static function posLocationError(User $user, int $branchId, int $locationId, string $product): string
    {
        $location = StockLocation::query()->where('company_id', $user->company_id)
            ->where('branch_id', $branchId)->find($locationId);
        $mayNameLocation = $location && $user->permittedStockLocations('can_view', $branchId)->contains('id', $locationId);
        if ($location?->isActive() && $location->can_sell && $location->is_sellable) {
            return $mayNameLocation
                ? __('pos_quotations.location_unauthorized', ['product' => $product, 'location' => self::stockLocationLabel($location)])
                : __('pos_quotations.unnamed_location_unauthorized', ['product' => $product]);
        }

        return $mayNameLocation
            ? __('pos_quotations.named_location_unavailable', ['product' => $product, 'location' => self::stockLocationLabel($location)])
            : __('pos_quotations.location_unavailable', ['product' => $product]);
    }

    public static function canUserSellFromLocation(?User $user, StockLocation $location): bool
    {
        if (! $location->isActive() || ! $location->can_sell || ! $location->is_sellable) {
            return false;
        }

        if ($user && ((int) $location->company_id !== (int) $user->company_id || ! $user->canAccessBranch($location->branch_id))) {
            return false;
        }

        return self::matchesSaleAccess($user, $location, self::saleAssignments($user));
    }

    public static function saleAssignments(?User $user): array
    {
        if (! $user?->company_id || $user->hasRole('Super Admin', 'web')) {
            return [];
        }

        // Older assignments lack a company on the pivot. The user relation and
        // the location's actual company still establish ownership. Conflicting
        // pivot companies count as explicit denials and cannot trigger fallback.
        return $user->stockLocations()->withoutGlobalScopes()
            ->where('stock_locations.company_id', $user->company_id)
            ->when(BranchAccess::restricted($user), fn ($query) => $query->where('stock_locations.branch_id', $user->branch_id))
            ->get(['stock_locations.id'])->mapWithKeys(fn (StockLocation $location) => [
                $location->id => ($location->pivot->company_id === null || (int) $location->pivot->company_id === (int) $user->company_id)
                    && (bool) $location->pivot->can_sell,
            ])->all();
    }

    private static function matchesSaleAccess(?User $user, StockLocation $location, array $assignments): bool
    {
        if ($assignments !== []) {
            return (bool) ($assignments[$location->id] ?? false);
        }

        return in_array($location->type, $user?->allowedSalesLocationTypes() ?: ['dispensing'], true)
            || ($location->is_dispensing_location && in_array('dispensing', $user?->allowedSalesLocationTypes() ?: ['dispensing'], true));
    }

    public static function stockLocationLabel(StockLocation $location): string
    {
        return $location->name ?: (StockLocation::TYPES[$location->type] ?? str($location->type)->headline()->toString());
    }

    public static function branchId(?User $user = null): int
    {
        $user ??= auth()->user();
        if ($user?->branch_id) {
            return (int) $user->branch_id;
        }

        if ($user?->company_id) {
            $branches = BranchAccess::branches($user);
            $default = Setting::query()->where('company_id', $user->company_id)->value('default_branch_id');

            return (int) ((clone $branches)->whereKey($default)->value('id')
                ?? (clone $branches)->where('code', 'MAIN')->value('id')
                ?? $branches->orderBy('id')->value('id'));
        }

        return (int) Branch::where('code', 'MAIN')->value('id');
    }
}
