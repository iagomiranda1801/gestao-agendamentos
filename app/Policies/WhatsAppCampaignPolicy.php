<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class WhatsAppCampaignPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageCampaigns)
            || $this->allowsPermission($user, CompanyPermission::SendCampaigns);
    }

    public function view(User $user, WhatsAppCampaign $campaign): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $campaign->company)
            && ($this->allowsPermission($user, CompanyPermission::ManageCampaigns, $campaign->company)
                || $this->allowsPermission($user, CompanyPermission::SendCampaigns, $campaign->company));
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ManageCampaigns);
    }

    public function update(User $user, WhatsAppCampaign $campaign): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $campaign->company)
            && $this->allowsPermission($user, CompanyPermission::ManageCampaigns, $campaign->company);
    }

    public function send(User $user, WhatsAppCampaign $campaign): bool
    {
        return $this->view($user, $campaign)
            && ($this->allowsPermission($user, CompanyPermission::SendCampaigns, $campaign->company)
                || $this->allowsPermission($user, CompanyPermission::ManageCampaigns, $campaign->company));
    }

    public function delete(User $user, WhatsAppCampaign $campaign): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
