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

        return static::tenantAllowsRequiredPermission();
    }
}
