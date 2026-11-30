<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Services\Company\CompanyModuleService;
use App\Services\Company\CompanyPermissionService;
use Tests\TestCase;

class CompanyPermissionCatalogTest extends TestCase
{
    public function test_catalog_is_version_3_and_new_keys_are_grouped_by_active_modules(): void
    {
        $this->assertSame(3, CompanyPermission::ACCESS_VERSION);
        $this->assertSame(3, CompanyPermission::ViewClients->catalogVersion());
        $this->assertSame(3, CompanyPermission::ViewProducts->catalogVersion());
        $this->assertSame(3, CompanyPermission::SellAtPos->catalogVersion());
        $this->assertSame(3, CompanyPermission::OperateFloor->catalogVersion());
        $this->assertSame(3, CompanyPermission::ViewReceivables->catalogVersion());
        $this->assertSame(3, CompanyPermission::ViewWhatsAppConversations->catalogVersion());
        $this->assertSame(3, CompanyPermission::ViewLapsedClients->catalogVersion());
        $this->assertSame(3, CompanyPermission::ViewServiceOrders->catalogVersion());
        $this->assertSame(3, CompanyPermission::ManageClinicalSettings->catalogVersion());
        $this->assertSame(3, CompanyPermission::ManageCompanyProfile->catalogVersion());
        $this->assertSame(1, CompanyPermission::ViewAppointments->catalogVersion());
        $this->assertSame(1, CompanyPermission::ManagePatients->catalogVersion());
        $this->assertSame(CompanyModule::Stock, CompanyPermission::ViewProducts->module());
        $this->assertSame(CompanyModule::Sales, CompanyPermission::SellAtPos->module());
        $this->assertSame(CompanyModule::Orders, CompanyPermission::OperateFloor->module());
        $this->assertSame(CompanyModule::WhatsApp, CompanyPermission::ViewTattooAiConversations->module());
        $this->assertSame(CompanyModule::Marketing, CompanyPermission::ViewLapsedClients->module());
        $this->assertNull(CompanyPermission::ViewClients->module());
        $this->assertNull(CompanyPermission::ManagePermissions->module());

        $company = $this->createCompany();
        app(CompanyModuleService::class)->syncModules($company, [
            CompanyModule::Scheduling,
            CompanyModule::Stock,
            CompanyModule::Finance,
        ]);
        $company->refresh();

        $options = CompanyPermission::availableOptions($company);
        $this->assertArrayHasKey(CompanyPermission::ViewProducts->value, $options);
        $this->assertArrayHasKey(CompanyPermission::ViewReceivables->value, $options);
        $this->assertArrayNotHasKey(CompanyPermission::SellAtPos->value, $options);
        $this->assertArrayNotHasKey(CompanyPermission::OperateFloor->value, $options);
        $this->assertArrayNotHasKey(CompanyPermission::ManageCampaigns->value, $options);
        $this->assertArrayHasKey(CompanyPermission::ViewClients->value, $options);

        $groupKeys = array_column(CompanyPermission::groupedAvailableOptions($company), 'key');
        $this->assertContains('clients', $groupKeys);
        $this->assertContains('stock', $groupKeys);
        $this->assertContains('finance', $groupKeys);
        $this->assertContains('settings', $groupKeys);
        $this->assertNotContains('sales', $groupKeys);
        $this->assertNotContains('orders', $groupKeys);
        $this->assertNotContains('marketing', $groupKeys);
    }

    public function test_role_defaults_match_the_v3_profiles(): void
    {
        $admin = $this->values(CompanyPermission::defaultsForRole(CompanyRole::CompanyAdmin));
        $manager = $this->values(CompanyPermission::defaultsForRole(CompanyRole::Manager));
        $receptionist = $this->values(CompanyPermission::defaultsForRole(CompanyRole::Receptionist));
        $dentist = $this->values(CompanyPermission::defaultsForRole(CompanyRole::Dentist));
        $employee = $this->values(CompanyPermission::defaultsForRole(CompanyRole::Employee));
        $accountant = $this->values(CompanyPermission::defaultsForRole(CompanyRole::Accountant));

        $this->assertContains(CompanyPermission::ManagePermissions->value, $admin);
        $this->assertContains(CompanyPermission::ManageSubscription->value, $admin);
        $this->assertContains(CompanyPermission::ManageIntegrations->value, $admin);
        $this->assertContains(CompanyPermission::ManageClinicalSettings->value, $admin);
        $this->assertContains(CompanyPermission::ManageSchedulingSettings->value, $admin);
        $this->assertContains(CompanyPermission::ViewClients->value, $admin);
        $this->assertContains(CompanyPermission::ViewDashboard->value, $admin);

        $this->assertNotContains(CompanyPermission::ManagePermissions->value, $manager);
        $this->assertNotContains(CompanyPermission::ManageSubscription->value, $manager);
        $this->assertNotContains(CompanyPermission::ManageIntegrations->value, $manager);
        $this->assertNotContains(CompanyPermission::ManageClinicalSettings->value, $manager);
        $this->assertNotContains(CompanyPermission::ManageSchedulingSettings->value, $manager);
        $this->assertNotContains(CompanyPermission::ManageFinancialSettings->value, $manager);
        $this->assertContains(CompanyPermission::ManageCompanyProfile->value, $manager);
        $this->assertContains(CompanyPermission::ViewDashboard->value, $manager);
        $this->assertContains(CompanyPermission::ViewClients->value, $manager);
        $this->assertContains(CompanyPermission::ManageProducts->value, $manager);

        $this->assertContains(CompanyPermission::ViewClients->value, $receptionist);
        $this->assertContains(CompanyPermission::CreateClients->value, $receptionist);
        $this->assertNotContains(CompanyPermission::DeactivateClients->value, $receptionist);
        $this->assertContains(CompanyPermission::ViewServices->value, $receptionist);
        $this->assertNotContains(CompanyPermission::ManageServices->value, $receptionist);
        $this->assertContains(CompanyPermission::SellAtPos->value, $receptionist);
        $this->assertContains(CompanyPermission::OperateFloor->value, $receptionist);
        $this->assertContains(CompanyPermission::ViewLapsedClients->value, $receptionist);
        $this->assertNotContains(CompanyPermission::ManagePermissions->value, $receptionist);

        $this->assertContains(CompanyPermission::ViewClients->value, $dentist);
        $this->assertContains(CompanyPermission::EditClients->value, $dentist);
        $this->assertContains(CompanyPermission::ViewClientContacts->value, $dentist);
        $this->assertNotContains(CompanyPermission::CreateClients->value, $dentist);
        $this->assertContains(CompanyPermission::ViewDashboard->value, $dentist);

        $this->assertContains(CompanyPermission::OperateFloor->value, $employee);
        $this->assertContains(CompanyPermission::ViewServiceOrders->value, $employee);
        $this->assertContains(CompanyPermission::ViewDashboard->value, $employee);
        $this->assertContains(CompanyPermission::ViewAppointments->value, $employee);
        $this->assertNotContains(CompanyPermission::ViewClients->value, $employee);
        $this->assertNotContains(CompanyPermission::ManagePermissions->value, $employee);

        $this->assertContains(CompanyPermission::ViewReceivables->value, $accountant);
        $this->assertContains(CompanyPermission::ViewDre->value, $accountant);
        $this->assertContains(CompanyPermission::ViewCashFlow->value, $accountant);
        $this->assertContains(CompanyPermission::ViewProducts->value, $accountant);
        $this->assertContains(CompanyPermission::ViewInventory->value, $accountant);
        $this->assertContains(CompanyPermission::ViewStockMovements->value, $accountant);
        $this->assertNotContains(CompanyPermission::ManageReceivables->value, $accountant);
        $this->assertNotContains(CompanyPermission::ManagePermissions->value, $accountant);
    }

    public function test_legacy_memberships_keep_implicit_access_and_v3_snapshots_honor_explicit_grants(): void
    {
        $company = $this->createCompany();
        $access = app(CompanyPermissionService::class);

        $legacyAdmin = $this->createCompanyUser($company);
        $this->assertSame(1, (int) $company->users()->whereKey($legacyAdmin->id)->first()->pivot->access_version);
        $this->assertTrue($access->allows($legacyAdmin, $company, CompanyPermission::ViewClients));
        $this->assertTrue($access->allows($legacyAdmin, $company, CompanyPermission::ViewProducts));
        $this->assertTrue($access->allows($legacyAdmin, $company, CompanyPermission::ManagePermissions));
        $this->assertTrue($access->allows($legacyAdmin, $company, CompanyPermission::ViewDashboard));

        $legacyEmployee = $this->createCompanyUser($company, role: CompanyRole::Employee);
        // Orders is off in the default factory, so OperateFloor is denied by module gating.
        $this->assertFalse($access->allows($legacyEmployee, $company, CompanyPermission::OperateFloor));
        $this->assertTrue($access->allows($legacyEmployee, $company, CompanyPermission::ViewDashboard));
        $this->assertFalse($access->allows($legacyEmployee, $company, CompanyPermission::ViewClients));
        $this->assertFalse($access->allows($legacyEmployee, $company, CompanyPermission::ManagePermissions));

        $v2Manager = $this->createCompanyUser($company, role: CompanyRole::Manager);
        $company->users()->updateExistingPivot($v2Manager->id, [
            'access_version' => 2,
            'permissions' => [CompanyPermission::ViewFinancial->value, CompanyPermission::ManagePatients->value],
            'agenda_scope' => 'all',
        ]);
        $v2Manager->refresh();
        $this->assertTrue($access->allows($v2Manager, $company, CompanyPermission::ViewClients));
        $this->assertTrue($access->allows($v2Manager, $company, CompanyPermission::ViewProducts));
        $this->assertFalse($access->allows($v2Manager, $company, CompanyPermission::ManagePermissions));

        $v3Custom = $this->createCompanyUser($company, role: CompanyRole::Manager);
        $company->users()->updateExistingPivot($v3Custom->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewAppointments->value],
            'agenda_scope' => 'all',
        ]);
        $v3Custom->refresh();
        $this->assertTrue($access->allows($v3Custom, $company, CompanyPermission::ViewAppointments));
        $this->assertFalse($access->allows($v3Custom, $company, CompanyPermission::ViewClients));
        $this->assertFalse($access->allows($v3Custom, $company, CompanyPermission::ViewProducts));

        $forged = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $company->users()->updateExistingPivot($forged->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ManagePermissions->value, CompanyPermission::ViewAppointments->value],
        ]);
        $this->assertFalse($access->allows($forged->fresh(), $company, CompanyPermission::ManagePermissions));
    }

    public function test_backfill_command_defaults_to_dry_run(): void
    {
        $company = $this->createCompany();
        $user = $this->createCompanyUser($company, role: CompanyRole::Manager);

        $this->artisan('access:backfill')
            ->expectsOutputToContain(sprintf('company=%d user=%d role=', $company->id, $user->id))
            ->expectsOutputToContain('Simula')
            ->assertSuccessful();

        $this->assertSame(1, (int) $company->users()->whereKey($user->id)->first()->pivot->access_version);
    }

    /**
     * @param  list<CompanyPermission>  $permissions
     * @return list<string>
     */
    private function values(array $permissions): array
    {
        return array_map(fn (CompanyPermission $permission): string => $permission->value, $permissions);
    }
}
