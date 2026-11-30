<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\CashSession;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesFinancialAccess;
use App\Policies\Concerns\AuthorizesSchedulingAccess;

class CashSessionPolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesFinancialAccess;
    use AuthorizesSchedulingAccess;

    public function viewAny(User $user): bool
    {
        return $this->userCanViewFinancialRecords($user)
            || $this->financialPermission($user, null, CompanyPermission::ManageCash);
    }

    public function view(User $user, CashSession $session): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $session->company)
            && ($this->userCanViewFinancialRecords($user, $session->company)
                || $this->financialPermission($user, $session->company, CompanyPermission::ManageCash));
    }

    public function open(User $user): bool
    {
        return $this->financialPermission($user, null, CompanyPermission::ManageCash);
    }

    public function close(User $user, CashSession $session): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $session->company)
            && $this->financialPermission($user, $session->company, CompanyPermission::ManageCash);
    }

    public function adjust(User $user, CashSession $session): bool
    {
        return $this->close($user, $session);
    }
}
