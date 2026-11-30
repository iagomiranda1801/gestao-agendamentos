<?php

namespace App\Policies;

use App\Enums\CompanyPermission;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesSchedulingAccess;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

class AppointmentPolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesSchedulingAccess;

    public function viewAny(User $user): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company
            && $this->employeeCanAccessCalendar($user, $company);
    }

    public function view(User $user, Appointment $appointment): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $appointment->company)
            && app(CompanyPermissionService::class)->canAccessProfessional($user, $appointment->company, (int) $appointment->professional_id);
    }

    public function create(User $user): bool
    {
        return $this->schedulingPermission($user, null, CompanyPermission::CreateAppointments)
            && $this->viewAny($user);
    }

    public function update(User $user, Appointment $appointment): bool
    {
        return $this->view($user, $appointment)
            && $this->schedulingPermission($user, $appointment->company, CompanyPermission::EditAppointments);
    }

    public function delete(User $user, Appointment $appointment): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function confirm(User $user, Appointment $appointment): bool
    {
        return $this->update($user, $appointment);
    }

    public function start(User $user, Appointment $appointment): bool
    {
        return $this->view($user, $appointment)
            && $this->schedulingPermission($user, $appointment->company, CompanyPermission::StartAppointments);
    }

    public function reschedule(User $user, Appointment $appointment): bool
    {
        return $this->update($user, $appointment);
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $this->view($user, $appointment)
            && $this->schedulingPermission($user, $appointment->company, CompanyPermission::CancelAppointments);
    }

    public function markNoShow(User $user, Appointment $appointment): bool
    {
        return $this->cancel($user, $appointment);
    }

    public function complete(User $user, Appointment $appointment): bool
    {
        return app(AttendancePolicy::class)->complete($user, $appointment);
    }

    public function scopeAccessibleToUser(Builder $query, User $user, Company $company): Builder
    {
        return app(CompanyPermissionService::class)->scopeAgenda($query, $user, $company);
    }
}
