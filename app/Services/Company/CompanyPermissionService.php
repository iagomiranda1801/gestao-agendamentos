<?php

namespace App\Services\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Professional;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CompanyPermissionService
{
    public function allows(User $user, Company $company, CompanyPermission $permission): bool
    {
        if (! $user->is_active || ! $company->is_active || $user->is_super_admin) {
            return false;
        }

        $membership = $company->users()
            ->where('users.id', $user->getKey())
            ->wherePivot('is_active', true)
            ->first();

        if ($membership === null) {
            return false;
        }

        if ($permission->module() !== null && ! app(CompanyModuleService::class)->hasModule($company, $permission->module())) {
            return false;
        }

        $role = $membership->pivot->role;
        $role = $role instanceof CompanyRole ? $role : CompanyRole::tryFrom((string) $role);

        if ($permission === CompanyPermission::ManagePermissions) {
            return $role === CompanyRole::CompanyAdmin;
        }

        $version = (int) $membership->pivot->access_version;

        if ($permission->catalogVersion() >= 3 && $version < CompanyPermission::ACCESS_VERSION) {
            return $this->legacyAllows($user, $company, $role, $permission);
        }

        if ($version < 2 && str_contains($permission->value, '.')) {
            return $this->legacyAllows($user, $company, $role, $permission);
        }

        $explicit = $membership->pivot->permissions;

        if ($permission === CompanyPermission::ManageAppointments && $version >= 2) {
            return $this->allows($user, $company, CompanyPermission::EditAppointments);
        }

        if (is_array($explicit)) {
            return in_array($permission->value, $explicit, true);
        }

        return $role !== null
            && in_array($permission, CompanyPermission::defaultsForRole($role), true);
    }

    /** Read saved configuration even when access is disabled, so reactivation preserves it. */
    public function configuredPermissions(User $user, Company $company): array
    {
        $pivot = $company->users()->whereKey($user->getKey())->first()?->pivot;
        if ($pivot === null) {
            return [];
        }
        $role = $pivot->role;
        $saved = $pivot->permissions ?? array_map(fn (CompanyPermission $permission): string => $permission->value, CompanyPermission::defaultsForRole($role));

        return array_keys(array_filter(CompanyPermission::availableOptions($company), function (string $key) use ($user, $company, $pivot, $role, $saved): bool {
            $permission = CompanyPermission::from($key);
            if ($permission === CompanyPermission::ManagePermissions) {
                return $role === CompanyRole::CompanyAdmin;
            }
            $version = (int) $pivot->access_version;
            if ($permission->catalogVersion() >= 3 && $version < CompanyPermission::ACCESS_VERSION) {
                return $this->legacyAllows($user, $company, $role, $permission);
            }
            if ($version < 2 && str_contains($key, '.')) {
                return $this->legacyAllows($user, $company, $role, $permission);
            }

            return in_array($key, $saved, true);
        }, ARRAY_FILTER_USE_KEY));
    }

    public function agendaScope(User $user, Company $company): string
    {
        $pivot = $company->users()->whereKey($user->getKey())->first()?->pivot;

        return $pivot?->agenda_scope ?? (in_array($pivot?->role, [CompanyRole::CompanyAdmin, CompanyRole::Manager, CompanyRole::Receptionist], true) ? 'all' : 'own');
    }

    public function professionalId(User $user, Company $company): ?int
    {
        $id = Professional::query()->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())->where('is_active', true)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function canAccessProfessional(User $user, Company $company, ?int $professionalId): bool
    {
        if (! $this->allows($user, $company, CompanyPermission::ViewAppointments)) {
            return false;
        }

        return $this->agendaScope($user, $company) === 'all'
            || ($professionalId !== null && $professionalId === $this->professionalId($user, $company));
    }

    public function scopeAgenda(Builder $query, User $user, Company $company, bool $includeCompanyBlocks = false): Builder
    {
        $query->where('company_id', $company->getKey());
        if (! $this->allows($user, $company, CompanyPermission::ViewAppointments)) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->agendaScope($user, $company) === 'all') {
            return $query;
        }
        $id = $this->professionalId($user, $company);
        if ($id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $builder) use ($id, $includeCompanyBlocks): void {
            $builder->where('professional_id', $id);
            if ($includeCompanyBlocks) {
                $builder->orWhereNull('professional_id');
            }
        });
    }

    /** Permissions saved as a snapshot; later changes to a profile do not change existing users. */
    public function profilePermissions(CompanyRole $role, Company $company): array
    {
        $defaults = CompanyPermission::defaultsForRole($role);

        return array_values(array_map(fn (CompanyPermission $permission): string => $permission->value,
            array_filter($defaults, fn (CompanyPermission $permission): bool => $permission !== CompanyPermission::ManageAppointments
                && ($permission->module() === null || app(CompanyModuleService::class)->hasModule($company, $permission->module())))));
    }

    private function legacyAllows(User $user, Company $company, ?CompanyRole $role, CompanyPermission $permission): bool
    {
        if ($role === CompanyRole::Accountant) {
            return in_array($permission, [
                CompanyPermission::ViewFinancialReports,
                CompanyPermission::ExportFinancialReports,
                CompanyPermission::ViewReceivables,
                CompanyPermission::ViewDre,
                CompanyPermission::ViewCashFlow,
                CompanyPermission::ViewProducts,
                CompanyPermission::ViewInventory,
                CompanyPermission::ViewStockMovements,
                CompanyPermission::ViewDashboard,
            ], true);
        }
        $managesAgenda = in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager, CompanyRole::Receptionist], true);
        $viewsFinance = in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager], true);

        $adminOrManager = in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager], true);
        $hasPatients = $role !== null && in_array(CompanyPermission::ManagePatients, CompanyPermission::defaultsForRole($role), true);
        $kitchen = in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager, CompanyRole::Receptionist, CompanyRole::Employee], true);

        return match ($permission) {
            CompanyPermission::ViewAppointments, CompanyPermission::StartAppointments, CompanyPermission::CompleteAppointments => $managesAgenda || $this->professionalId($user, $company) !== null,
            CompanyPermission::CreateAppointments, CompanyPermission::EditAppointments, CompanyPermission::CancelAppointments, CompanyPermission::ManageScheduleBlocks => $managesAgenda,
            CompanyPermission::ManageSchedulingSettings, CompanyPermission::ManageFinancialSettings, CompanyPermission::ManageClinicalSettings => $role === CompanyRole::CompanyAdmin,
            CompanyPermission::RegisterFinancialPayments => $viewsFinance || $managesAgenda || $this->professionalId($user, $company) !== null,
            CompanyPermission::ReverseFinancialPayments, CompanyPermission::ManageCash => $viewsFinance || $managesAgenda,
            CompanyPermission::ViewClients, CompanyPermission::CreateClients, CompanyPermission::EditClients, CompanyPermission::DeactivateClients, CompanyPermission::ExportClients, CompanyPermission::ViewClientContacts, CompanyPermission::ViewLapsedClients => $hasPatients,
            CompanyPermission::ViewServices, CompanyPermission::ManageServices, CompanyPermission::ViewServicePrices, CompanyPermission::ViewProfessionals, CompanyPermission::ManageProfessionals => $adminOrManager,
            CompanyPermission::ViewTattooRequests, CompanyPermission::ViewTattooAiConversations => $role !== null,
            CompanyPermission::ManageTattooRequests, CompanyPermission::ManageTattooAiConversations => $managesAgenda || $this->professionalId($user, $company) !== null,
            CompanyPermission::ViewProducts, CompanyPermission::ManageProducts, CompanyPermission::ViewProductCosts, CompanyPermission::ManageSuppliers, CompanyPermission::CreatePurchases, CompanyPermission::CancelPurchases, CompanyPermission::ImportNfe, CompanyPermission::CreateStockAdjustments, CompanyPermission::ViewStockMovements, CompanyPermission::ViewInventory => $adminOrManager,
            CompanyPermission::ViewSales, CompanyPermission::SellAtPos, CompanyPermission::ApplySaleDiscount, CompanyPermission::CancelSales => $adminOrManager,
            CompanyPermission::CancelOrders, CompanyPermission::ManageOnlineMenu, CompanyPermission::ManageMenuCategories, CompanyPermission::ManageDiningTables, CompanyPermission::ManageOrderSettings => $adminOrManager,
            CompanyPermission::OperateFloor, CompanyPermission::CloseFloorTabs => $kitchen,
            CompanyPermission::ViewReceivables, CompanyPermission::ViewDre, CompanyPermission::ViewCashFlow => $viewsFinance || $role === CompanyRole::Accountant,
            CompanyPermission::ManageReceivables => $viewsFinance,
            CompanyPermission::ManageFinancialAccounts, CompanyPermission::ManageTransfers => $role === CompanyRole::CompanyAdmin,
            CompanyPermission::ManageWhatsAppInstances, CompanyPermission::ManageWhatsAppFlows, CompanyPermission::ManageCampaigns, CompanyPermission::SendCampaigns, CompanyPermission::ManageWhatsAppContacts, CompanyPermission::ImportWhatsAppContacts, CompanyPermission::ManageAutomations => $adminOrManager,
            CompanyPermission::ViewWhatsAppConversations, CompanyPermission::TakeOverWhatsAppConversations => $role !== null,
            CompanyPermission::ViewServiceOrders, CompanyPermission::ManageDeviceCompatibility => $role !== null && in_array(CompanyPermission::ManageServiceOrders, CompanyPermission::defaultsForRole($role), true),
            CompanyPermission::ViewDashboard => $role !== null,
            CompanyPermission::ManageCompanyProfile => $adminOrManager,
            CompanyPermission::ManageIntegrations, CompanyPermission::ManageSubscription => $role === CompanyRole::CompanyAdmin,
            default => $viewsFinance,
        };
    }
}
