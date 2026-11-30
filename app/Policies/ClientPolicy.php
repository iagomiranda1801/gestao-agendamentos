<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;

class ClientPolicy
{
    use AuthorizesCompanyRecords;

    public function viewAny(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewClients);
    }

    public function view(User $user, Client $client): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $client->company)
            && $this->allowsPermission($user, CompanyPermission::ViewClients, $client->company);
    }

    public function create(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::CreateClients);
    }

    public function update(User $user, Client $client): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $client->company)
            && $this->allowsPermission($user, CompanyPermission::EditClients, $client->company);
    }

    public function deactivate(User $user, Client $client): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $client->company)
            && $this->allowsPermission($user, CompanyPermission::DeactivateClients, $client->company);
    }

    public function export(User $user): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ExportClients);
    }

    public function viewContacts(User $user, ?Company $company = null): bool
    {
        return $this->allowsPermission($user, CompanyPermission::ViewClientContacts, $company);
    }

    public function delete(User $user, Client $client): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, Client $client): bool
    {
        return false;
    }

    public function forceDelete(User $user, Client $client): bool
    {
        return false;
    }
}
