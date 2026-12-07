<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

final class AdminRolePermissions
{
    public static function pairs(): Builder
    {
        return DB::table('roles as admin')
            ->join('roles as super_admin', function (JoinClause $join) {
                $join->on('super_admin.guard_name', '=', 'admin.guard_name')
                    ->where(fn (JoinClause $scope) => $scope
                        ->on('super_admin.company_id', '=', 'admin.company_id')
                        ->orWhere(fn (JoinClause $global) => $global->whereNull('super_admin.company_id')->whereNull('admin.company_id')));
            })
            ->where('admin.name', 'Admin')->where('super_admin.name', 'Super Admin');
    }

    public static function synchronize(?int $companyId, string $guard = 'web'): void
    {
        self::addMissing(self::pairs()->where('admin.company_id', $companyId)->where('admin.guard_name', $guard));
    }

    /** Run after a deployment migration that inserts administrator grants directly into the pivot. */
    public static function repairAll(): void
    {
        self::addMissing(self::pairs());
    }

    private static function addMissing(Builder $pairs): void
    {
        $grants = $pairs
            ->join('role_has_permissions as grants', 'grants.role_id', '=', 'admin.id')
            ->join('permissions', 'permissions.id', '=', 'grants.permission_id')
            ->whereColumn('permissions.guard_name', 'admin.guard_name')
            ->whereNotExists(fn (Builder $existing) => $existing->selectRaw('1')
                ->from('role_has_permissions as existing')
                ->whereColumn('existing.role_id', 'super_admin.id')
                ->whereColumn('existing.permission_id', 'grants.permission_id'))
            ->select('super_admin.id', 'grants.permission_id');

        DB::table('role_has_permissions')->insertOrIgnoreUsing(['role_id', 'permission_id'], $grants);
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($registrar->forgetCachedPermissions(...));
        }
    }
}
