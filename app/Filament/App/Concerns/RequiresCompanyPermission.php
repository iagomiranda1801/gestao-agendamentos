<?php

namespace App\Filament\App\Concerns;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;

trait RequiresCompanyPermission
{
    abstract protected static function requiredPermission(): CompanyPermission;

    protected static function tenantAllowsRequiredPermission(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        return $tenant instanceof Company
            && $user instanceof User
            && app(CompanyPermissionService::class)->allows($user, $tenant, static::requiredPermission());
    }

    public static function canAccess(): bool
    {
        if (is_callable([parent::class, 'canAccess']) && ! parent::canAccess()) {
            return false;
        }

        if (method_exists(static::class, 'tenantHasRequiredModule') && ! static::tenantHasRequiredModule()) {
            return false;
        }

        return static::tenantAllowsRequiredPermission();
    }

    public static function shouldRegisterNavigation(): bool
    {
        if (! parent::shouldRegisterNavigation()) {
            return false;
        }

        if (method_exists(static::class, 'tenantHasRequiredModule') && ! static::tenantHasRequiredModule()) {
            return false;
        }

        return static::tenantAllowsRequiredPermission();
    }
}
