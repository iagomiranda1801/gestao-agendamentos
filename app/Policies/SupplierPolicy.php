<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Supplier;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class SupplierPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageSuppliers);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $supplier->company)
            && $this->allowsPermission($user, CompanyPermission::ManageSuppliers, $supplier->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageSuppliers);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->view($user, $supplier);
    }

    public function delete(User $user, Supplier $supplier): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
