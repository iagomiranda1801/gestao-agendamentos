<?php

namespace App\Policies\Concerns;

use App\Enums\CompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;

trait AuthorizesOrdersAccess
{
    protected function allowsOrderPermission(User $user, CompanyPermission $permission, ?Company $company = null): bool
    {
        $company ??= Filament::getTenant();

        return $company instanceof Company
            && app(CompanyPermissionService::class)->allows($user, $company, $permission);
    }

    protected function userCanManageOrders(User $user, ?Company $company = null): bool
    {
        return $this->allowsOrderPermission($user, CompanyPermission::ManageOrders, $company);
    }

    protected function userCanViewOrders(User $user, ?Company $company = null): bool
    {
        return $this->userCanManageOrders($user, $company)
            || $this->allowsOrderPermission($user, CompanyPermission::ViewOrders, $company);
    }

    protected function userCanAccessKitchen(User $user, ?Company $company = null): bool
    {
        return $this->allowsOrderPermission($user, CompanyPermission::KitchenOrders, $company)
            || $this->allowsOrderPermission($user, CompanyPermission::OperateFloor, $company);
    }

    protected function userCanManageOrderSettings(User $user, ?Company $company = null): bool
    {
        return $this->allowsOrderPermission($user, CompanyPermission::ManageOrderSettings, $company);
    }
}
