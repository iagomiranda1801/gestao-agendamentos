<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\FloorServicePage;
use App\Filament\App\Pages\KitchenDisplayPage;
use App\Filament\App\Pages\OrderSettingsPage;
use App\Filament\App\Resources\DiningTables\Pages\ListDiningTables;
use App\Filament\App\Resources\MenuCategories\Pages\ListMenuCategories;
use App\Filament\App\Resources\OnlineMenus\Pages\ListOnlineMenuItems;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Models\Company;
use App\Models\User;
use App\Policies\OrderPolicy;
use App\Services\Company\CompanyModuleService;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyOrdersAccessTest extends TestCase
{
    public function test_legacy_roles_keep_orders_access_when_the_module_is_on(): void
    {
        $company = $this->ordersCompany();
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);
        $accountant = $this->createCompanyUser($company, role: CompanyRole::Accountant);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListOrders::class)->assertSuccessful();
        Livewire::test(ListDiningTables::class)->assertSuccessful();
        Livewire::test(ListMenuCategories::class)->assertSuccessful();
        Livewire::test(ListOnlineMenuItems::class)->assertSuccessful();
        Livewire::test(FloorServicePage::class)->assertSuccessful();
        Livewire::test(KitchenDisplayPage::class)->assertSuccessful();
        Livewire::test(OrderSettingsPage::class)->assertSuccessful();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(FloorServicePage::class)->assertSuccessful();
        Livewire::test(KitchenDisplayPage::class)->assertSuccessful();
        Livewire::test(ListOrders::class)->assertForbidden();
        Livewire::test(OrderSettingsPage::class)->assertForbidden();
        Livewire::test(ListDiningTables::class)->assertForbidden();

        $this->authenticateForAppTenant($accountant, $company);
        Livewire::test(ListOrders::class)->assertForbidden();
        Livewire::test(FloorServicePage::class)->assertForbidden();
        Livewire::test(KitchenDisplayPage::class)->assertForbidden();
    }

    public function test_v3_snapshots_separate_floor_kitchen_and_management_permissions(): void
    {
        $company = $this->ordersCompany();
        $floor = $this->v3User($company, CompanyRole::Employee, [
            CompanyPermission::OperateFloor->value,
            CompanyPermission::CloseFloorTabs->value,
        ]);
        $this->authenticateForAppTenant($floor, $company);
        Livewire::test(FloorServicePage::class)->assertSuccessful();
        Livewire::test(KitchenDisplayPage::class)->assertSuccessful();
        Livewire::test(ListOrders::class)->assertForbidden();
        Livewire::test(OrderSettingsPage::class)->assertForbidden();
        $this->assertTrue((new OrderPolicy)->operateFloor($floor));

        $viewer = $this->v3User($company, CompanyRole::Receptionist, [
            CompanyPermission::ViewOrders->value,
        ]);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListOrders::class)->assertSuccessful();
        Livewire::test(FloorServicePage::class)->assertForbidden();
        Livewire::test(OrderSettingsPage::class)->assertForbidden();
        Livewire::test(ListDiningTables::class)->assertForbidden();
    }

    private function ordersCompany(): Company
    {
        $company = $this->createCompany();
        app(CompanyModuleService::class)->syncModules($company, [
            CompanyModule::Scheduling,
            CompanyModule::Orders,
            CompanyModule::WhatsApp,
        ]);

        return $company->refresh();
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
