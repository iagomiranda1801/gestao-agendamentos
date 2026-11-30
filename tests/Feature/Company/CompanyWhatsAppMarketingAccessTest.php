<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\LapsedClientsPage;
use App\Filament\App\Pages\WhatsAppAutomationsPage;
use App\Filament\App\Resources\TattooAiConversations\Pages\ListTattooAiConversations;
use App\Filament\App\Resources\TattooRequests\Pages\ListTattooRequests;
use App\Filament\App\Resources\WhatsAppBotConversations\Pages\ListWhatsAppBotConversations;
use App\Filament\App\Resources\WhatsAppCampaigns\Pages\ListWhatsAppCampaigns;
use App\Filament\App\Resources\WhatsAppContacts\Pages\ListWhatsAppContacts;
use App\Filament\App\Resources\WhatsAppInstances\Pages\ListWhatsAppInstances;
use App\Models\Company;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyWhatsAppMarketingAccessTest extends TestCase
{
    public function test_legacy_roles_keep_whatsapp_marketing_and_lapsed_clients_access(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListWhatsAppInstances::class)->assertSuccessful();
        Livewire::test(ListWhatsAppBotConversations::class)->assertSuccessful();
        Livewire::test(ListWhatsAppCampaigns::class)->assertSuccessful();
        Livewire::test(ListWhatsAppContacts::class)->assertSuccessful();
        Livewire::test(WhatsAppAutomationsPage::class)->assertSuccessful();
        Livewire::test(LapsedClientsPage::class)->assertSuccessful();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(ListWhatsAppBotConversations::class)->assertSuccessful();
        Livewire::test(ListWhatsAppInstances::class)->assertForbidden();
        Livewire::test(ListWhatsAppCampaigns::class)->assertForbidden();
        Livewire::test(WhatsAppAutomationsPage::class)->assertForbidden();
        Livewire::test(LapsedClientsPage::class)->assertForbidden();
    }

    public function test_v3_snapshots_and_tattoo_studio_permissions_are_enforced(): void
    {
        $company = $this->createCompany();
        $viewer = $this->v3User($company, CompanyRole::Receptionist, [
            CompanyPermission::ViewWhatsAppConversations->value,
            CompanyPermission::ViewLapsedClients->value,
        ]);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListWhatsAppBotConversations::class)->assertSuccessful();
        Livewire::test(LapsedClientsPage::class)->assertSuccessful();
        Livewire::test(ListWhatsAppInstances::class)->assertForbidden();
        Livewire::test(ListWhatsAppCampaigns::class)->assertForbidden();
        Livewire::test(WhatsAppAutomationsPage::class)->assertForbidden();

        $studio = $this->createCompany(['business_profile' => CompanyProfile::TattooStudio]);
        $admin = $this->createCompanyUser($studio);
        $blocked = $this->v3User($studio, CompanyRole::Employee, [
            CompanyPermission::ViewAppointments->value,
        ]);
        $this->authenticateForAppTenant($admin, $studio);
        Livewire::test(ListTattooRequests::class)->assertSuccessful();
        Livewire::test(ListTattooAiConversations::class)->assertSuccessful();
        $this->authenticateForAppTenant($blocked, $studio);
        Livewire::test(ListTattooRequests::class)->assertForbidden();
        Livewire::test(ListTattooAiConversations::class)->assertForbidden();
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
