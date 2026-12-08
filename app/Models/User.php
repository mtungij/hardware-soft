<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\HasCompany;
use App\Notifications\HardexResetPassword;
use App\Support\BranchAccess;
use App\Support\ManufacturingRoleAccess;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Traits\HasRoles;
use Throwable;

#[Fillable(['company_id', 'branch_id', 'name', 'email', 'phone', 'profile_photo', 'status', 'sales_location_access', 'is_system_owner', 'password', 'last_login_at', 'email_verified_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasCompany, HasFactory, HasRoles, Notifiable {
        getPermissionsViaRoles as private getAssignedRolePermissions;
        hasPermissionViaRole as private hasAssignedRolePermission;
    }

    protected function hasPermissionViaRole(Permission $permission): bool
    {
        if ($this->hasAssignedRolePermission($permission)) {
            return true;
        }

        $admin = $this->correspondingAdminRole($permission->guard_name);

        return $admin && $permission->roles->contains(fn (Role $role) => (int) $role->id === (int) $admin->id);
    }

    public function getPermissionsViaRoles(): Collection
    {
        $assigned = $this->getAssignedRolePermissions();
        $guard = $this->getDefaultGuardName();
        $admin = $this->correspondingAdminRole($guard);

        return $admin ? $assigned->merge($admin->permissions->where('guard_name', $guard))->unique('id')->sort()->values() : $assigned;
    }

    public function hasLegacySalesView(): bool
    {
        if (! $this->checkPermissionTo('view sales', 'web')) {
            return false;
        }

        if ($this->getDirectPermissions()->contains(fn (Permission $permission) => $permission->name === 'view sales' && $permission->guard_name === 'web')) {
            return true;
        }

        $roles = $this->roles->where('guard_name', 'web')
            ->filter(fn (Role $role) => $role->company_id === null || (int) $role->company_id === (int) $this->company_id);
        if ($admin = $this->correspondingAdminRole('web')) {
            $roles = $roles->merge([$admin]);
        }

        return $roles->loadMissing('permissions')->contains(fn (Role $role) => ! $role->legacy_sales_view_disabled && $role->checkPermissionTo('view sales', 'web'));
    }

    private function correspondingAdminRole(string $guard): ?Role
    {
        if (! $this->company_id || ! $this->hasRole('Super Admin', $guard)
            || ! $this->roles->contains(fn (Role $role) => $role->name === 'Super Admin'
                && $role->guard_name === $guard
                && ($role->company_id === null || (int) $role->company_id === (int) $this->company_id))) {
            return null;
        }

        // A legacy shared assignment stays shared. Resolve the Admin role inside
        // this user's company without writing that company's grants to the template.
        $companyId = (int) $this->company_id;

        return once(fn () => Role::namedForCompany('Admin', $companyId, $guard));
    }

    protected function getStoredRole($role): \Spatie\Permission\Contracts\Role
    {
        $role = \Illuminate\Support\enum_value($role);
        if (is_string($role) && ! is_numeric($role)) {
            $resolved = Role::namedForCompany($role, (int) $this->company_id, $this->getDefaultGuardName());
        } else {
            $resolved = $role instanceof \Spatie\Permission\Contracts\Role
                ? $role : Role::query()->where('guard_name', $this->getDefaultGuardName())->find($role);
            if ($resolved && $resolved->company_id === null) {
                $resolved = Role::namedForCompany($resolved->name, (int) $this->company_id, $this->getDefaultGuardName());
            }
        }
        if (! $resolved || ($resolved->company_id !== null && (int) $resolved->company_id !== (int) $this->company_id)) {
            throw ValidationException::withMessages(['role' => 'Select a role belonging to this company.']);
        }
        $actor = auth('web')->user();
        if ($resolved->name === 'Super Admin' && $actor && ! $actor->hasRole('Super Admin', 'web')) {
            throw ValidationException::withMessages(['role' => __('roles.super_admin_protected')]);
        }

        if (! ManufacturingRoleAccess::enabled((int) $this->company_id)
            && ManufacturingRoleAccess::role($resolved)
            && (! $this->exists || ! $this->roles()->where('roles.id', $resolved->id)->exists())) {
            throw ValidationException::withMessages(['role' => __('roles.manufacturing_disabled')]);
        }

        return $resolved;
    }

    public function sendPasswordResetNotification($token): void
    {
        $locale = app()->getLocale();

        try {
            $locale = UserPreference::query()
                ->where('guard', 'web')
                ->where('user_id', $this->getKey())
                ->where('key', 'locale')
                ->value('value') ?: $locale;
        } catch (Throwable) {
            // Fall back to the current authentication UI locale.
        }

        $locale = in_array($locale, ['en', 'sw'], true) ? $locale : config('app.fallback_locale', 'en');
        $this->notify((new HardexResetPassword((string) $token, $locale))->locale($locale));
    }

    public function accessibleBranchIds(): array
    {
        return BranchAccess::branches($this)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function canAccessBranch(?int $branchId): bool
    {
        return BranchAccess::canAccessBranch($this, $branchId);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function stockLocations(): BelongsToMany
    {
        return $this->belongsToMany(StockLocation::class, 'user_stock_locations')
            ->withPivot(['company_id', 'branch_id', 'can_view', 'can_sell', 'can_transfer', 'can_receive', 'can_adjust', 'is_default', 'assigned_by'])
            ->withTimestamps();
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function canAccessPos(): bool
    {
        return $this->can('sales.create');
    }

    /**
     * @return array<int, string>
     */
    public function allowedSalesLocationTypes(): array
    {
        return match ($this->sales_location_access ?: 'dispensing') {
            'store' => ['store'],
            'both' => ['store', 'dispensing'],
            default => ['dispensing'],
        };
    }

    public function permittedStockLocations(string $ability = 'can_view', ?int $branchId = null): Collection
    {
        if ($this->hasRole('Super Admin', 'web')) {
            if ($branchId !== null && ! $this->canAccessBranch($branchId)) {
                return collect();
            }
            $flag = ['can_sell' => 'can_sell', 'can_receive' => 'can_receive_stock', 'can_transfer' => 'can_transfer'][$ability] ?? null;

            return StockLocation::query()->where('company_id', $this->company_id)
                ->where('status', 'active')->where('is_active', true)
                ->when($flag, fn ($q) => $q->where($flag, true))
                ->when($branchId !== null, fn ($q) => $q->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id')))
                ->orderByDesc('is_default')->orderBy('name')->get();
        }

        if (BranchAccess::restricted($this)) {
            if ($branchId !== null && ! $this->canAccessBranch($branchId)) {
                return collect();
            }
            $branchId = (int) $this->branch_id;
        }
        $hasExplicitAssignments = $this->stockLocations()
            ->where('stock_locations.company_id', $this->company_id)
            ->when(BranchAccess::restricted($this), fn ($query) => $query->where('stock_locations.branch_id', $this->branch_id))
            ->when($branchId, fn ($query) => $query->where(fn ($locations) => $locations
                ->where('stock_locations.branch_id', $branchId)
                ->orWhereNull('stock_locations.branch_id')))
            ->exists();

        $locations = $this->stockLocations()
            ->where('stock_locations.company_id', $this->company_id)
            ->when(BranchAccess::restricted($this), fn ($query) => $query->where('stock_locations.branch_id', $this->branch_id))
            ->wherePivot($ability, true)
            ->where('stock_locations.is_active', true)
            ->where('stock_locations.status', 'active')
            ->when($branchId, fn ($query) => $query->where(fn ($locations) => $locations
                ->where('stock_locations.branch_id', $branchId)
                ->orWhereNull('stock_locations.branch_id')))
            ->orderByDesc('user_stock_locations.is_default')
            ->orderBy('stock_locations.name')
            ->get();

        if ($locations->isNotEmpty()) {
            return $locations;
        }

        // Temporary legacy fallback: only used until every existing user has user_stock_locations rows.
        if ($hasExplicitAssignments) {
            return collect();
        }

        if (! $branchId) {
            $branchId = (int) $this->branch_id;
        }

        if (! $branchId) {
            return collect();
        }

        return StockLocation::query()
            ->where('company_id', $this->company_id)
            ->when(BranchAccess::restricted($this), fn ($query) => $query->where('branch_id', $this->branch_id))
            ->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->whereIn('type', $this->allowedSalesLocationTypes())
            ->where('status', 'active')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_system_owner' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
