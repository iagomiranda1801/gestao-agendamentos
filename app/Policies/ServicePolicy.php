<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Service;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class ServicePolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewServices);
    }

    public function view(User $user, Service $service): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $service->company)
            && $this->allowsPermission($user, CompanyPermission::ViewServices, $service->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageServices);
    }

    public function update(User $user, Service $service): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $service->company)
            && $this->allowsPermission($user, CompanyPermission::ManageServices, $service->company);
    }

    public function viewPrices(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewServicePrices);
    }

    public function delete(User $user, Service $service): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
