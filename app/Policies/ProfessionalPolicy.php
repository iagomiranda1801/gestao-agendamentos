<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Professional;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class ProfessionalPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewProfessionals);
    }

    public function view(User $user, Professional $professional): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $professional->company)
            && $this->allowsPermission($user, CompanyPermission::ViewProfessionals, $professional->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageProfessionals);
    }

    public function update(User $user, Professional $professional): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $professional->company)
            && $this->allowsPermission($user, CompanyPermission::ManageProfessionals, $professional->company);
    }

    public function delete(User $user, Professional $professional): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Professional $professional): bool
    {
        return false;
    }

    public function forceDelete(User $user, Professional $professional): bool
    {
        return false;
    }
}
