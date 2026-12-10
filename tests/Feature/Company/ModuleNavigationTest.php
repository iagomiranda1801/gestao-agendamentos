<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Products\ProductResource;
use Filament\Facades\Filament;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModuleNavigationTest extends TestCase
{
    public function test_scheduling_only_tenant_cannot_view_stock_resource(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [CompanyModule::Scheduling->value],
        ]);
        $admin = $this->createCompanyUser($company, [], CompanyRole::CompanyAdmin);

        $this->authenticateForAppTenant($admin, $company);

        Filament::setCurrentPanel('app');

        $this->assertTrue(ClientResource::canViewAny());
        $this->assertFalse(ProductResource::canViewAny());
        $this->assertFalse(ProductResource::shouldRegisterNavigation());

        $this->withoutVite()->get(ClientResource::getUrl())
            ->assertOk()
            ->assertSeeInOrder(['data-menu-text="Início ', 'data-menu-text="Agenda ', 'data-menu-text="Clientes '], false)
            ->assertDontSee('data-menu-text="Produtos e materiais ', false);
    }

    public function test_full_modules_tenant_can_view_stock_resource(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::Stock->value,
                CompanyModule::Finance->value,
            ],
        ]);
        $admin = $this->createCompanyUser($company, [], CompanyRole::CompanyAdmin);

        $this->authenticateForAppTenant($admin, $company);

        Filament::setCurrentPanel('app');

        $this->assertTrue(ProductResource::canViewAny());
        $this->assertTrue(ProductResource::shouldRegisterNavigation());

        $this->withoutVite()->get(ClientResource::getUrl())
            ->assertOk()
            ->assertSee('data-menu-text="Produtos e materiais Estoque"', false);
    }

    public function test_menu_search_omits_pages_without_permission_even_when_the_module_is_enabled(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [CompanyModule::Scheduling->value, CompanyModule::Stock->value],
        ]);
        $user = $this->createCompanyUser($company, [], CompanyRole::Receptionist);
        $company->users()->updateExistingPivot($user, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewDashboard->value],
        ]);
        $this->authenticateForAppTenant($user, $company);

        $this->withoutVite()->get(route('filament.app.pages.dashboard', ['tenant' => $company]))
            ->assertOk()
            ->assertSee('data-menu-text="Início ', false)
            ->assertDontSee('data-menu-text="Agenda ', false)
            ->assertDontSee('data-menu-text="Clientes ', false)
            ->assertDontSee('data-menu-text="Produtos e materiais ', false);
    }

    #[DataProvider('clientTerminology')]
    public function test_menu_search_uses_the_company_client_terminology(CompanyProfile $profile, string $label): void
    {
        $company = $this->createCompany([
            'business_profile' => $profile,
            'enabled_modules' => [CompanyModule::Scheduling->value],
        ]);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        $this->withoutVite()->get(ClientResource::getUrl())
            ->assertOk()
            ->assertSee('data-menu-text="'.$label.' "', false);
    }

    public static function clientTerminology(): array
    {
        return [
            'clinic' => [CompanyProfile::DentalClinic, 'Pacientes'],
            'personal trainer' => [CompanyProfile::PersonalTrainer, 'Alunos'],
        ];
    }
}
