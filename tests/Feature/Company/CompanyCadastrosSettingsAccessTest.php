<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\AsaasSettingsPage;
use App\Filament\App\Pages\CompanyProfilePage;
use App\Filament\App\Pages\ExternalIntegrationsPage;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Filament\App\Resources\Clients\Pages\ListClients;
use App\Filament\App\Resources\Professionals\Pages\CreateProfessional;
use App\Filament\App\Resources\Professionals\Pages\ListProfessionals;
use App\Filament\App\Resources\Services\Pages\CreateService;
use App\Filament\App\Resources\Services\Pages\ListServices;
use App\Filament\App\Resources\TeamMembers\Pages\ListTeamMembers;
use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use App\Policies\ClientPolicy;
use App\Policies\ProfessionalPolicy;
use App\Policies\ServicePolicy;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyCadastrosSettingsAccessTest extends TestCase
{
    public function test_legacy_roles_keep_cadastros_and_settings_access(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $manager = $this->createCompanyUser($company, role: CompanyRole::Manager);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListClients::class)->assertSuccessful();
        Livewire::test(ListServices::class)->assertSuccessful();
        Livewire::test(ListProfessionals::class)->assertSuccessful();
        Livewire::test(ListTeamMembers::class)->assertSuccessful();
        Livewire::test(CompanyProfilePage::class)->assertSuccessful();
        Livewire::test(AsaasSettingsPage::class)->assertSuccessful();
        Livewire::test(ExternalIntegrationsPage::class)->assertSuccessful();

        $this->authenticateForAppTenant($manager, $company);
        Livewire::test(ListClients::class)->assertSuccessful();
        Livewire::test(ListServices::class)->assertSuccessful();
        Livewire::test(CompanyProfilePage::class)->assertSuccessful();
        Livewire::test(AsaasSettingsPage::class)->assertForbidden();
        Livewire::test(ExternalIntegrationsPage::class)->assertForbidden();
        Livewire::test(ListTeamMembers::class)->assertForbidden();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(ListClients::class)->assertForbidden();
        Livewire::test(ListServices::class)->assertForbidden();
        Livewire::test(ListProfessionals::class)->assertForbidden();
        Livewire::test(CompanyProfilePage::class)->assertForbidden();
    }

    public function test_v3_snapshots_enforce_granular_cadastros_permissions(): void
    {
        $company = $this->createCompany();
        $viewer = $this->v3User($company, CompanyRole::Receptionist, [
            CompanyPermission::ViewClients->value,
            CompanyPermission::ViewServices->value,
            CompanyPermission::ViewProfessionals->value,
        ]);
        $client = Client::factory()->forCompany($company)->create();

        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListClients::class)->assertSuccessful();
        Livewire::test(CreateClient::class)->assertForbidden();
        Livewire::test(ListServices::class)->assertSuccessful();
        Livewire::test(CreateService::class)->assertForbidden();
        Livewire::test(ListProfessionals::class)->assertSuccessful();
        Livewire::test(CreateProfessional::class)->assertForbidden();

        $policy = new ClientPolicy;
        $this->assertTrue($policy->viewAny($viewer));
        $this->assertTrue($policy->view($viewer, $client));
        $this->assertFalse($policy->create($viewer));
        $this->assertFalse($policy->update($viewer, $client));
        $this->assertFalse($policy->deactivate($viewer, $client));
        $this->assertFalse($policy->export($viewer));
        $this->assertFalse($policy->viewContacts($viewer, $company));
        $this->assertFalse((new ServicePolicy)->create($viewer));
        $this->assertFalse((new ProfessionalPolicy)->create($viewer));

        $editor = $this->v3User($company, CompanyRole::Receptionist, [
            CompanyPermission::ViewClients->value,
            CompanyPermission::CreateClients->value,
            CompanyPermission::EditClients->value,
            CompanyPermission::DeactivateClients->value,
            CompanyPermission::ViewClientContacts->value,
        ]);
        $this->authenticateForAppTenant($editor, $company);
        $this->assertTrue($policy->create($editor));
        $this->assertTrue($policy->update($editor, $client));
        $this->assertTrue($policy->deactivate($editor, $client));
        $this->assertTrue($policy->viewContacts($editor, $company));
        Livewire::test(CreateClient::class)->assertSuccessful();
        Livewire::test(ListServices::class)->assertForbidden();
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
