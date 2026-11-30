<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\CompanyWhatsAppInstance;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class CompanyWhatsAppInstancePolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageWhatsAppInstances);
    }

    public function view(User $user, CompanyWhatsAppInstance $instance): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $instance->company)
            && $this->allowsPermission($user, CompanyPermission::ManageWhatsAppInstances, $instance->company);
    }

    public function update(User $user, CompanyWhatsAppInstance $instance): bool
    {
        return $this->view($user, $instance);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageWhatsAppInstances);
    }

    public function delete(User $user, CompanyWhatsAppInstance $instance): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
