<?php

namespace App\Filament\App\Concerns;

trait RequiresCompanyPermissionResource
{
    use RequiresCompanyPermission;

    public static function canViewAny(): bool
    {
        if (! parent::canViewAny()) {
            return false;
        }

        if (method_exists(static::class, 'tenantHasRequiredModule') && ! static::tenantHasRequiredModule()) {
            return false;
        }

        return static::tenantAllowsRequiredPermission();
    }
}
