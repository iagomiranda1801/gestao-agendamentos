<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesFinancialAccess;

class FinancialReportPolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesFinancialAccess;

    public function viewAny(User $user): bool
    {
        return $this->financialPermission($user, null, CompanyPermission::ViewFinancialReports);
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user)
            && $this->financialPermission($user, null, CompanyPermission::ExportFinancialReports);
    }
}
