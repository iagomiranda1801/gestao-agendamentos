<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\AssistanceConversationsPage;
use App\Filament\App\Pages\AssistanceFlowPage;
use App\Filament\App\Pages\CalendarPage;
use App\Filament\App\Pages\CarWashFlowPage;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\DeviceCompatibilityPage;
use App\Filament\App\Pages\SchedulingSettingsPage;
use App\Filament\App\Resources\Anamneses\Pages\ListAnamneses;
use App\Filament\App\Resources\Appointments\Pages\ListAppointments;
use App\Filament\App\Resources\Attendances\Pages\ListAttendances;
use App\Filament\App\Resources\ClinicalAlerts\Pages\ListClinicalAlerts;
use App\Filament\App\Resources\ClinicalAttachments\Pages\ListClinicalAttachments;
use App\Filament\App\Resources\ClinicalEntries\Pages\ListClinicalEntries;
use App\Filament\App\Resources\Odontograms\Pages\ListOdontograms;
use App\Filament\App\Resources\ScheduleBlocks\Pages\ListScheduleBlocks;
use App\Filament\App\Resources\ServiceOrders\Pages\ListServiceOrders;
use App\Filament\App\Resources\TreatmentPlans\Pages\ListTreatmentPlans;
use App\Models\Company;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyAgendaAssistanceAccessTest extends TestCase
{
    public function test_legacy_roles_keep_agenda_dashboard_and_clinical_access(): void
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::DentalClinic,
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::ClinicalRecords->value,
            ],
        ]);
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(Dashboard::class)->assertSuccessful();
        Livewire::test(ListAppointments::class)->assertSuccessful();
        Livewire::test(ListAttendances::class)->assertSuccessful();
        Livewire::test(ListScheduleBlocks::class)->assertSuccessful();
        Livewire::test(CalendarPage::class)->assertSuccessful();
        Livewire::test(SchedulingSettingsPage::class)->assertSuccessful();
        Livewire::test(ListAnamneses::class)->assertSuccessful();
        Livewire::test(ListClinicalAlerts::class)->assertSuccessful();
        Livewire::test(ListClinicalAttachments::class)->assertSuccessful();
        Livewire::test(ListClinicalEntries::class)->assertSuccessful();
        Livewire::test(ListOdontograms::class)->assertSuccessful();
        Livewire::test(ListTreatmentPlans::class)->assertSuccessful();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(Dashboard::class)->assertSuccessful();
        Livewire::test(ListAppointments::class)->assertForbidden();
        Livewire::test(CalendarPage::class)->assertForbidden();
        Livewire::test(SchedulingSettingsPage::class)->assertForbidden();
        Livewire::test(ListAnamneses::class)->assertForbidden();
        Livewire::test(ListTreatmentPlans::class)->assertForbidden();
    }

    public function test_legacy_technician_keeps_orders_and_employee_can_view_but_not_edit_flow(): void
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::TechnicalAssistance,
            'enabled_modules' => array_map(fn ($module) => $module->value, CompanyProfile::TechnicalAssistance->defaultModules()),
        ]);
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListServiceOrders::class)->assertSuccessful();
        Livewire::test(DeviceCompatibilityPage::class)->assertSuccessful();
        Livewire::test(AssistanceConversationsPage::class)->assertSuccessful();
        Livewire::test(AssistanceFlowPage::class)->assertSuccessful();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(ListServiceOrders::class)->assertSuccessful();
        Livewire::test(DeviceCompatibilityPage::class)->assertSuccessful();
        Livewire::test(AssistanceConversationsPage::class)->assertSuccessful();
        Livewire::test(AssistanceFlowPage::class)->assertForbidden();
        $this->assertFalse(AssistanceFlowPage::canAccess());
    }

    public function test_v3_snapshots_separate_view_manage_and_settings(): void
    {
        $dental = $this->createCompany([
            'business_profile' => CompanyProfile::DentalClinic,
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::ClinicalRecords->value,
            ],
        ]);
        $viewer = $this->v3User($dental, CompanyRole::Receptionist, [
            CompanyPermission::ViewAppointments->value,
            CompanyPermission::ViewDashboard->value,
        ]);
        $this->authenticateForAppTenant($viewer, $dental);
        Livewire::test(Dashboard::class)->assertSuccessful();
        Livewire::test(ListAppointments::class)->assertSuccessful();
        Livewire::test(CalendarPage::class)->assertSuccessful();
        Livewire::test(ListScheduleBlocks::class)->assertForbidden();
        Livewire::test(SchedulingSettingsPage::class)->assertForbidden();
        Livewire::test(ListTreatmentPlans::class)->assertForbidden();

        $settings = $this->v3User($dental, CompanyRole::CompanyAdmin, [
            CompanyPermission::ViewAppointments->value,
            CompanyPermission::ManageSchedulingSettings->value,
            CompanyPermission::ViewDashboard->value,
        ]);
        $this->authenticateForAppTenant($settings, $dental);
        Livewire::test(SchedulingSettingsPage::class)->assertSuccessful();
        Livewire::test(ListScheduleBlocks::class)->assertForbidden();

        $clinic = $this->v3User($dental, CompanyRole::Dentist, [
            CompanyPermission::ViewAppointments->value,
            CompanyPermission::ViewClinicalRecords->value,
            CompanyPermission::ViewClinicalAlerts->value,
            CompanyPermission::ViewDashboard->value,
        ]);
        $this->authenticateForAppTenant($clinic, $dental);
        Livewire::test(ListAnamneses::class)->assertSuccessful();
        Livewire::test(ListClinicalAlerts::class)->assertSuccessful();
        Livewire::test(ListClinicalEntries::class)->assertSuccessful();
        Livewire::test(ListOdontograms::class)->assertSuccessful();
        Livewire::test(ListTreatmentPlans::class)->assertForbidden();

        $shop = $this->createCompany([
            'business_profile' => CompanyProfile::TechnicalAssistance,
            'enabled_modules' => array_map(fn ($module) => $module->value, CompanyProfile::TechnicalAssistance->defaultModules()),
        ]);
        $orderViewer = $this->v3User($shop, CompanyRole::Employee, [
            CompanyPermission::ViewServiceOrders->value,
            CompanyPermission::ViewDashboard->value,
        ]);
        $this->authenticateForAppTenant($orderViewer, $shop);
        Livewire::test(ListServiceOrders::class)->assertSuccessful();
        Livewire::test(AssistanceConversationsPage::class)->assertSuccessful();
        Livewire::test(DeviceCompatibilityPage::class)->assertForbidden();
        Livewire::test(AssistanceFlowPage::class)->assertForbidden();

        $compat = $this->v3User($shop, CompanyRole::Manager, [
            CompanyPermission::ManageDeviceCompatibility->value,
            CompanyPermission::ViewDashboard->value,
        ]);
        $this->authenticateForAppTenant($compat, $shop);
        Livewire::test(DeviceCompatibilityPage::class)->assertSuccessful();
        Livewire::test(ListServiceOrders::class)->assertForbidden();
        Livewire::test(AssistanceFlowPage::class)->assertForbidden();
    }

    public function test_car_wash_flow_stays_limited_to_editors_with_whatsapp_flow_permission(): void
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::CarWash,
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::WhatsApp->value],
        ]);
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(CarWashFlowPage::class)->assertSuccessful();
        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(CarWashFlowPage::class)->assertForbidden();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function v3User(Company $company, CompanyRole $role, array $permissions): User
    {
        $user = $this->createCompanyUser($company, role: $role);
        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => $permissions,
            'agenda_scope' => 'all',
        ]);

        return $user->fresh();
    }
}
