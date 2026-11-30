<?php

namespace App\Policies\Concerns;

use App\Enums\CompanyPermission;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\Professional;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;

trait AuthorizesSchedulingAccess
{
    protected function userCanManageScheduling(User $user, ?Company $company = null): bool
    {
        return $this->schedulingPermission($user, $company, CompanyPermission::EditAppointments);
    }

    protected function userCanManageSettings(User $user, ?Company $company = null): bool
    {
        return $this->schedulingPermission($user, $company, CompanyPermission::ManageSchedulingSettings);
    }

    protected function schedulingPermission(User $user, ?Company $company, CompanyPermission $permission): bool
    {
        $company ??= Filament::getTenant();

        return $company instanceof Company
            && app(CompanyPermissionService::class)->allows($user, $company, $permission);
    }

    protected function linkedProfessional(User $user, Company $company): ?Professional
    {
        return Professional::query()
            ->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())
            ->where('is_active', true)
            ->first();
    }

    protected function employeeCanAccessOwnAppointment(User $user, Appointment $appointment): bool
    {
        $professional = $this->linkedProfessional($user, $appointment->company);

        return app(CompanyPermissionService::class)->canAccessProfessional($user, $appointment->company, (int) $appointment->professional_id)
            && $professional !== null
            && (int) $professional->getKey() === (int) $appointment->professional_id;
    }

    protected function employeeCanAccessCalendar(User $user, Company $company): bool
    {
        return $this->schedulingPermission($user, $company, CompanyPermission::ViewAppointments)
            && (app(CompanyPermissionService::class)->agendaScope($user, $company) === 'all' || $this->linkedProfessional($user, $company) !== null);
    }
}
