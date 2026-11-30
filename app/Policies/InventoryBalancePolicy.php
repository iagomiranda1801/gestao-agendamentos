<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\InventoryBalance;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class InventoryBalancePolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewInventory);
    }

    public function view(User $user, InventoryBalance $balance): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $balance->company)
            && $this->allowsPermission($user, CompanyPermission::ViewInventory, $balance->company);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InventoryBalance $balance): bool
    {
        return false;
    }

    public function delete(User $user, InventoryBalance $balance): bool
    {
        return false;
    }
}
