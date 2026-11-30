<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Sale;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class SalePolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewSales);
    }

    public function view(User $user, Sale $sale): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $sale->company)
            && $this->allowsPermission($user, CompanyPermission::ViewSales, $sale->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::SellAtPos);
    }

    public function cancel(User $user, Sale $sale): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $sale->company)
            && $this->allowsPermission($user, CompanyPermission::CancelSales, $sale->company);
    }

    public function applyDiscount(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ApplySaleDiscount);
    }

    public function update(User $user, Sale $sale): bool
    {
        return $this->create($user) && $this->view($user, $sale);
    }

    public function delete(User $user, Sale $sale): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
