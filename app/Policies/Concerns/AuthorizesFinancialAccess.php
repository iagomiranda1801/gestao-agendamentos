<?php

namespace App\Policies\Concerns;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;

trait AuthorizesFinancialAccess
{
    protected function userCanViewFinancialRecords(User $user, ?Company $company = null): bool
    {
        return $this->financialPermission($user, $company, CompanyPermission::ViewFinancial);
    }

    protected function userCanManageFinancialSettings(User $user, ?Company $company = null): bool
    {
        return $this->financialPermission($user, $company, CompanyPermission::ManageFinancialSettings);
    }

    protected function financialPermission(User $user, ?Company $company, CompanyPermission $permission): bool
    {
        $company ??= Filament::getTenant();

        return $company instanceof Company
            && app(CompanyPermissionService::class)->allows($user, $company, $permission);
    }
}
