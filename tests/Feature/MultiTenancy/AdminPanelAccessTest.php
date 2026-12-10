<?php

namespace Tests\Feature\MultiTenancy;

use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\CompanyRole;
use App\Enums\SubscriptionStatus;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\Admin\Resources\Companies\Pages\ListCompanies;
use App\Filament\Admin\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPanelAccessTest extends TestCase
{
    public function test_super_admin_can_access_admin_panel(): void
    {
        $this->withoutVite();
        $superAdmin = $this->createSuperAdmin();

        $this->actingAs($superAdmin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('id="app-menu-search-dialog"', false)
            ->assertSeeInOrder([
                'data-menu-text="Dashboard "',
                'data-menu-text="Empresas "',
                'data-menu-text="Usuários "',
                'data-menu-text="Faturas "',
            ], false)
            ->assertSee('data-menu-text="Preços dos módulos Produtos e preços"', false)
            ->assertSee('data-menu-text="Auditoria Operação"', false)
            ->assertSee('data-menu-text="Horizon Operação"', false)
            ->assertSee('href="/horizon" target="_blank"', false)
            ->assertDontSee('data-menu-text="Agenda ', false);
    }

    public function test_admin_login_works_on_hosts_other_than_app_url(): void
    {
        $this->withoutVite();

        $this->get('http://agendequi.solucoesdigitais.com.br/admin/login')
            ->assertOk();
    }

    public function test_regular_user_cannot_access_admin_panel(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertRedirect('/admin/login');
    }

    public function test_company_admin_can_access_app_but_not_admin_panel(): void
    {
        $company = $this->createCompany();
        $companyAdmin = $this->createCompanyUser($company, [], CompanyRole::CompanyAdmin);

        $this->actingAs($companyAdmin)
            ->get('/admin')
            ->assertRedirect('/admin/login');

        $this->assertFalse($companyAdmin->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($companyAdmin->canAccessPanel(Filament::getPanel('app')));
    }

    public function test_super_admin_with_company_membership_can_access_admin_panel(): void
    {
        $company = $this->createCompany();
        $companyUser = $this->createCompanyUser($company, [
            'is_super_admin' => true,
        ], CompanyRole::CompanyAdmin);

        $this->actingAs($companyUser)
            ->get('/admin')
            ->assertOk();

        $this->assertTrue($companyUser->canAccessPanel(Filament::getPanel('admin')));
        $this->assertTrue($companyUser->isPlatformAdmin());
    }

    public function test_inactive_user_cannot_access_admin_panel(): void
    {
        $user = User::factory()->superAdmin()->inactive()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertRedirect('/admin/login');
    }

    public function test_regular_user_cannot_access_company_resource(): void
    {
        $user = User::factory()->create();

        Filament::setCurrentPanel('admin');

        $this->actingAs($user);

        Livewire::test(ListCompanies::class)
            ->assertForbidden();
    }

    public function test_regular_user_cannot_access_user_resource(): void
    {
        $user = User::factory()->create();

        Filament::setCurrentPanel('admin');

        $this->actingAs($user);

        Livewire::test(ListUsers::class)
            ->assertForbidden();
    }

    public function test_super_admin_can_access_company_resource(): void
    {
        $superAdmin = $this->createSuperAdmin();

        Filament::setCurrentPanel('admin');

        $this->actingAs($superAdmin);

        Livewire::test(ListCompanies::class)
            ->assertSuccessful();
    }

    public function test_super_admin_can_access_company_resource_with_records(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $this->createCompany();

        Filament::setCurrentPanel('admin');

        $this->actingAs($superAdmin);

        Livewire::test(ListCompanies::class)
            ->assertSuccessful();
    }

    public function test_super_admin_can_render_company_edit_page(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Professional,
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::WhatsApp->value,
            ],
        ]);

        Filament::setCurrentPanel('admin');
        $this->actingAs($superAdmin);

        Livewire::test(EditCompany::class, ['record' => $company->getKey()])
            ->assertSuccessful();
    }

    public function test_super_admin_can_replace_an_invalid_company_timezone(): void
    {
        $company = $this->createCompany(['timezone' => 'BRASILIA']);
        $this->actingAs($this->createSuperAdmin());

        Livewire::test(EditCompany::class, ['record' => $company->getKey()])
            ->call('save')
            ->assertHasFormErrors(['timezone' => 'timezone'])
            ->fillForm(['timezone' => 'America/Manaus'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('America/Manaus', $company->refresh()->timezone);
    }

    public function test_super_admin_can_update_company_modules_from_edit_page(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Professional,
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::WhatsApp->value,
            ],
        ]);

        Filament::setCurrentPanel('admin');
        $this->actingAs($superAdmin);

        Livewire::test(EditCompany::class, ['record' => $company->getKey()])
            ->fillForm([
                'name' => $company->name,
                'business_profile' => CompanyProfile::ServicesAndProducts->value,
                'slug' => $company->slug,
                'document' => $company->document,
                'phone' => $company->phone,
                'email' => $company->email,
                'timezone' => $company->timezone,
                'is_active' => true,
                'enabled_modules' => [
                    CompanyModule::Scheduling->value,
                    CompanyModule::Sales->value,
                    CompanyModule::Stock->value,
                    CompanyModule::Finance->value,
                    CompanyModule::WhatsApp->value,
                ],
                'subscription_status' => SubscriptionStatus::Active->value,
                'trial_ends_at' => null,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([
            CompanyModule::Scheduling->value,
            CompanyModule::Sales->value,
            CompanyModule::Stock->value,
            CompanyModule::Finance->value,
            CompanyModule::WhatsApp->value,
        ], $company->refresh()->enabled_modules);
    }
}
