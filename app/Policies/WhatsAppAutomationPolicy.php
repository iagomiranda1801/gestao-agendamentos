<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\User;
use App\Models\WhatsAppAutomation;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class WhatsAppAutomationPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageAutomations);
    }

    public function view(User $user, WhatsAppAutomation $automation): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $automation->company)
            && $this->allowsPermission($user, CompanyPermission::ManageAutomations, $automation->company);
    }

    public function update(User $user, WhatsAppAutomation $automation): bool
    {
        return $this->view($user, $automation);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageAutomations);
    }

    public function delete(User $user, WhatsAppAutomation $automation): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
