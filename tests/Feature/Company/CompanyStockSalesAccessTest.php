<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\ImportNfePage;
use App\Filament\App\Pages\InventoryPosition;
use App\Filament\App\Pages\PointOfSalePage;
use App\Filament\App\Resources\Products\Pages\CreateProduct;
use App\Filament\App\Resources\Products\Pages\ListProducts;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\App\Resources\Purchases\Pages\ListPurchases;
use App\Filament\App\Resources\Sales\Pages\ListSales;
use App\Filament\App\Resources\StockAdjustments\Pages\CreateStockAdjustment;
use App\Filament\App\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\App\Resources\Suppliers\Pages\ListSuppliers;
use App\Models\Company;
use App\Models\User;
use App\Policies\ProductPolicy;
use App\Policies\SalePolicy;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyStockSalesAccessTest extends TestCase
{
    public function test_legacy_admin_keeps_stock_and_sales_access_and_employees_stay_blocked(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListProducts::class)->assertSuccessful();
        Livewire::test(ListSuppliers::class)->assertSuccessful();
        Livewire::test(ListPurchases::class)->assertSuccessful();
        Livewire::test(ListStockMovements::class)->assertSuccessful();
        Livewire::test(ListSales::class)->assertSuccessful();
        Livewire::test(InventoryPosition::class)->assertSuccessful();
        Livewire::test(ImportNfePage::class)->assertSuccessful();
        Livewire::test(PointOfSalePage::class)->assertSuccessful();

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(ListProducts::class)->assertForbidden();
        Livewire::test(ListSales::class)->assertForbidden();
        Livewire::test(PointOfSalePage::class)->assertForbidden();
        Livewire::test(ImportNfePage::class)->assertForbidden();
        Livewire::test(InventoryPosition::class)->assertForbidden();
    }

    public function test_v3_snapshots_separate_view_manage_pos_and_nfe_permissions(): void
    {
        $company = $this->createCompany();
        $viewer = $this->v3User($company, CompanyRole::Employee, [
            CompanyPermission::ViewProducts->value,
            CompanyPermission::ViewSales->value,
            CompanyPermission::ViewInventory->value,
            CompanyPermission::ViewStockMovements->value,
        ]);

        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListProducts::class)->assertSuccessful();
        Livewire::test(CreateProduct::class)->assertForbidden();
        Livewire::test(ListSales::class)->assertSuccessful();
        Livewire::test(ListStockMovements::class)->assertSuccessful();
        Livewire::test(InventoryPosition::class)->assertSuccessful();
        Livewire::test(PointOfSalePage::class)->assertForbidden();
        Livewire::test(ImportNfePage::class)->assertForbidden();
        Livewire::test(CreatePurchase::class)->assertForbidden();
        Livewire::test(CreateStockAdjustment::class)->assertForbidden();
        $this->assertFalse((new ProductPolicy)->create($viewer));
        $this->assertFalse((new SalePolicy)->create($viewer));

        $cashier = $this->v3User($company, CompanyRole::Receptionist, [
            CompanyPermission::ViewSales->value,
            CompanyPermission::SellAtPos->value,
        ]);
        $this->authenticateForAppTenant($cashier, $company);
        Livewire::test(PointOfSalePage::class)->assertSuccessful();
        Livewire::test(ListSales::class)->assertSuccessful();
        Livewire::test(ImportNfePage::class)->assertForbidden();
        Livewire::test(ListProducts::class)->assertForbidden();
        $this->assertFalse((new SalePolicy)->applyDiscount($cashier));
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
