<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Product;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class ProductPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewProducts);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $product->company)
            && $this->allowsPermission($user, CompanyPermission::ViewProducts, $product->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageProducts);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $product->company)
            && $this->allowsPermission($user, CompanyPermission::ManageProducts, $product->company);
    }

    public function viewCosts(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewProductCosts);
    }

    public function delete(User $user, Product $product): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
