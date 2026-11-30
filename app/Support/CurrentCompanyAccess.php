<?php

namespace App\Support;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;

final class CurrentCompanyAccess
{
    public static function allows(CompanyPermission $permission): bool
    {
        $company = Filament::getTenant();
        $user = auth()->user();

        return $company instanceof Company
            && $user instanceof User
            && app(CompanyPermissionService::class)->allows($user, $company, $permission);
    }
}
