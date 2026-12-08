<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\AdminRolePermissions;
use App\Support\ManufacturingRoleAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class CompanyRoleService
{
    public const STANDARD_ROLES = ['Super Admin', 'Admin', 'Manager', 'Cashier', 'Store Keeper', 'Accountant', 'Quality Manager', 'Quality Inspector', 'Production Manager', 'Production Operator'];

    /** Initialize only new company roles. An existing empty role may be an intentional revocation. */
    public function provision(Company $company): Collection
    {
        $roles = DB::transaction(function () use ($company) {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $templates = Role::query()->whereNull('company_id')->where('guard_name', 'web')
                ->whereIn('name', self::STANDARD_ROLES)->with('permissions')->get();

            $roles = $templates->map(function (Role $template) use ($company) {
                $role = Role::query()->where('company_id', $company->id)->where('guard_name', 'web')
                    ->where('source_role_id', $template->id)->first() ?? Role::query()->firstOrCreate([
                        'company_id' => $company->id, 'name' => $template->name, 'guard_name' => 'web',
                    ], $template->only(['sales_scope', 'stock_scope', 'report_scope', 'legacy_sales_view_disabled'])
                        + ['source_role_id' => $template->id]);
                if ($role->wasRecentlyCreated) {
                    $role->syncPermissions($template->permissions->where('guard_name', $template->guard_name)->pluck('name')
                        ->push('create expenses')->unique()->all());
                }

                return $role;
            });

            AdminRolePermissions::synchronize($company->id);

            return $roles;
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $roles->each->unsetRelation('permissions');
    }

    public function save(User $actor, ?int $roleId, array $attributes, array $permissions, bool $manageSalesView = false): Role
    {
        abort_unless($actor->company_id && $actor->can('roles.manage'), 403);
        $role = DB::transaction(function () use ($actor, $roleId, $attributes, $permissions, $manageSalesView) {
            Company::query()->whereKey($actor->company_id)->lockForUpdate()->firstOrFail();
            $source = $roleId ? Role::query()->forCompany($actor->company_id)->where('guard_name', 'web')->findOrFail($roleId) : null;
            abort_if(($source?->name === 'Super Admin' || $attributes['name'] === 'Super Admin') && ! $actor->hasRole('Super Admin', 'web'), 403);
            if ($source && in_array($source->name, ['Super Admin', 'Admin'], true) && $attributes['name'] !== $source->name) {
                throw ValidationException::withMessages(['name' => __('roles.protected_name')]);
            }
            $role = $source;
            if ($source && $source->company_id === null) {
                $role = Role::query()->where('company_id', $actor->company_id)->where('source_role_id', $source->id)->first();
            }
            if (! ManufacturingRoleAccess::enabled((int) $actor->company_id)) {
                $effective = $role ?? $source;
                abort_if(($effective && ManufacturingRoleAccess::role($effective)) || ManufacturingRoleAccess::name($attributes['name']), 403);
                $existing = $effective?->permissions->pluck('name')->all() ?? [];
                $newManufacturing = array_filter(array_diff($permissions, $existing), ManufacturingRoleAccess::permission(...));
                if ($newManufacturing) {
                    throw ValidationException::withMessages(['permissions' => __('roles.manufacturing_disabled')]);
                }
                $permissions = array_values(array_unique(array_merge($permissions, array_filter($existing, ManufacturingRoleAccess::permission(...)))));
            }
            $ignoredIds = array_filter([$role?->id, $source?->company_id === null ? $source?->id : $source?->source_role_id]);
            if ($source?->company_id !== null && $source) {
                $templateId = Role::query()->whereNull('company_id')->where('guard_name', 'web')->where('name', $source->name)->value('id');
                if ($templateId) {
                    $ignoredIds[] = $templateId;
                }
            }
            if (Role::query()->forCompany($actor->company_id)->where('guard_name', 'web')
                ->where('name', $attributes['name'])->whereNotIn('id', $ignoredIds)->exists()) {
                throw ValidationException::withMessages(['name' => 'This company already has a role with that name.']);
            }
            $original = $role ?? $source;
            $role ??= new Role(array_merge($source?->only(['sales_scope', 'stock_scope', 'report_scope', 'legacy_sales_view_disabled']) ?? [], [
                'company_id' => $actor->company_id, 'source_role_id' => $source?->id, 'guard_name' => 'web',
            ]));
            if ($manageSalesView) {
                $permissions = array_values(array_diff($permissions, ['view sales']));
                if ($original?->permissions->contains('name', 'view sales')) {
                    $role->legacy_sales_view_disabled = ! in_array('sales.view', $permissions, true);
                    $permissions[] = 'view sales';
                    if (! $original->permissions->contains('name', 'sales.view')) {
                        $permissions = array_values(array_diff($permissions, ['sales.view']));
                    }
                }
            }
            $role->fill(Arr::only($attributes, ['name', 'sales_scope', 'stock_scope', 'report_scope']))->save();
            $role->syncPermissions($permissions);
            if ($source && $source->company_id === null) {
                // Preserve every other role and direct permission; move only this company's assignments.
                $userIds = User::withoutGlobalScopes()->where('company_id', $actor->company_id)->pluck('id');
                $pivot = DB::table('model_has_roles')->where('role_id', $source->id)
                    ->where('model_type', (new User)->getMorphClass())->whereIn('model_id', $userIds);
                foreach ((clone $pivot)->get() as $assignment) {
                    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $role->id, 'model_type' => $assignment->model_type, 'model_id' => $assignment->model_id]);
                }
                $pivot->delete();
            }
            // Do not allow the last active administrator to accidentally remove
            // all web-based role recovery access. Never silently regrant it.
            $canRecover = User::withoutGlobalScopes()->where('company_id', $actor->company_id)->where('status', 'active')
                ->get()->contains(fn (User $user) => $user->can('roles.manage'));
            if (! $canRecover) {
                throw ValidationException::withMessages(['permissions' => __('roles.last_administrator')]);
            }

            return $role;
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        return $role;
    }
}
