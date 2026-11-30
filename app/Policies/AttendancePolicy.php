<?php

namespace App\Policies;

use App\Enums\AppointmentStatus;
use App\Enums\CompanyPermission;
use App\Models\Appointment;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyRecords;
use App\Policies\Concerns\AuthorizesFinancialAccess;
use App\Policies\Concerns\AuthorizesSchedulingAccess;
use App\Services\Company\CompanyPermissionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

class AttendancePolicy
{
    use AuthorizesCompanyRecords;
    use AuthorizesFinancialAccess;
    use AuthorizesSchedulingAccess;

    public function viewAny(User $user): bool
    {
        return (new AppointmentPolicy)->viewAny($user);
    }

    public function view(User $user, Attendance $attendance): bool
    {
        return $this->recordBelongsToAccessibleTenant($user, $attendance->company)
            && app(CompanyPermissionService::class)->canAccessProfessional($user, $attendance->company, (int) $attendance->professional_id);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Attendance $attendance): bool
    {
        return false;
    }

    public function delete(User $user, Attendance $attendance): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function viewFinancialDistribution(User $user, ?Attendance $attendance = null): bool
    {
        $company = $attendance?->company ?? Filament::getTenant();

        return $company instanceof Company
            && $this->userCanViewFinancialRecords($user, $company);
    }

    public function registerPayment(User $user, Attendance $attendance): bool
    {
        if (! $this->financialPermission($user, $attendance->company, CompanyPermission::RegisterFinancialPayments)) {
            return false;
        }

        if (! $this->view($user, $attendance)) {
            return false;
        }

        $attendance->loadMissing('receivable');

        if ($attendance->receivable === null) {
            return false;
        }

        if ($attendance->receivable->isSettled() || $attendance->receivable->isCancelled()) {
            return false;
        }

        return true;
    }

    public function complete(User $user, Appointment $appointment): bool
    {
        if (! $this->schedulingPermission($user, $appointment->company, CompanyPermission::CompleteAppointments)
            || ! app(CompanyPermissionService::class)->canAccessProfessional($user, $appointment->company, (int) $appointment->professional_id)) {
            return false;
        }

        if (! $this->recordBelongsToAccessibleTenant($user, $appointment->company)) {
            return false;
        }

        if ($appointment->attendance()->exists()) {
            return false;
        }

        if (! in_array($appointment->status, [
            AppointmentStatus::Confirmed,
            AppointmentStatus::InProgress,
        ], true)) {
            return false;
        }

        return true;
    }

    public function scopeAccessibleToUser(Builder $query, User $user, Company $company): Builder
    {
        return app(CompanyPermissionService::class)->scopeAgenda($query, $user, $company);
    }

    protected function employeeCanAccessOwnAttendance(User $user, Attendance $attendance): bool
    {
        $professional = $this->linkedProfessional($user, $attendance->company);

        return $professional !== null
            && (int) $professional->getKey() === (int) $attendance->professional_id;
    }
}
