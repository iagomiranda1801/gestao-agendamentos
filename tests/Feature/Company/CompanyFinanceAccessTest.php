<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Pages\CashFlowPage;
use App\Filament\App\Pages\CashPage;
use App\Filament\App\Pages\ExpenseByCategoryReportPage;
use App\Filament\App\Pages\FinancialDashboard;
use App\Filament\App\Pages\FinancialOverviewPage;
use App\Filament\App\Pages\FinancialSettingsPage;
use App\Filament\App\Pages\IncomeExpenseReportPage;
use App\Filament\App\Pages\ManagerialDrePage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Resources\ExpenseCategories\Pages\ListExpenseCategories;
use App\Filament\App\Resources\FinancialAccounts\Pages\CreateFinancialAccount;
use App\Filament\App\Resources\FinancialAccounts\Pages\ListFinancialAccounts;
use App\Filament\App\Resources\FinancialTransactions\Pages\ListFinancialTransactions;
use App\Filament\App\Resources\Payables\Pages\ListPayables;
use App\Filament\App\Resources\Receivables\Pages\ListReceivables;
use App\Filament\App\Resources\Transfers\Pages\ListTransfers;
use App\Models\Company;
use App\Models\User;
use App\Policies\FinancialAccountPolicy;
use Livewire\Livewire;
use Tests\TestCase;

class CompanyFinanceAccessTest extends TestCase
{
    public function test_legacy_roles_keep_finance_access(): void
    {
        $company = $this->createCompany();
        $admin = $this->createCompanyUser($company);
        $accountant = $this->createCompanyUser($company, role: CompanyRole::Accountant);
        $employee = $this->createCompanyUser($company, role: CompanyRole::Employee);

        $this->authenticateForAppTenant($admin, $company);
        Livewire::test(ListPayables::class)->assertSuccessful();
        Livewire::test(ListReceivables::class)->assertSuccessful();
        Livewire::test(ListExpenseCategories::class)->assertSuccessful();
        Livewire::test(ListFinancialAccounts::class)->assertSuccessful();
        Livewire::test(ListFinancialTransactions::class)->assertSuccessful();
        Livewire::test(ListTransfers::class)->assertSuccessful();
        Livewire::test(FinancialDashboard::class)->assertSuccessful();
        Livewire::test(CashPage::class)->assertSuccessful();
        Livewire::test(CashFlowPage::class)->assertSuccessful();
        Livewire::test(ManagerialDrePage::class)->assertSuccessful();
        Livewire::test(IncomeExpenseReportPage::class)->assertSuccessful();
        Livewire::test(ExpenseByCategoryReportPage::class)->assertSuccessful();
        Livewire::test(FinancialOverviewPage::class)->assertSuccessful();
        Livewire::test(FinancialSettingsPage::class)->assertSuccessful();
        Livewire::test(RegisterExpensePage::class)->assertSuccessful();
        Livewire::test(CreateFinancialAccount::class)->assertSuccessful();

        $this->authenticateForAppTenant($accountant, $company);
        Livewire::test(ListPayables::class)->assertSuccessful();
        Livewire::test(ListReceivables::class)->assertSuccessful();
        Livewire::test(CashFlowPage::class)->assertSuccessful();
        Livewire::test(ManagerialDrePage::class)->assertSuccessful();
        Livewire::test(IncomeExpenseReportPage::class)->assertSuccessful();
        Livewire::test(RegisterExpensePage::class)->assertForbidden();
        Livewire::test(CreateFinancialAccount::class)->assertForbidden();
        $this->assertFalse((new FinancialAccountPolicy)->create($accountant));

        $this->authenticateForAppTenant($employee, $company);
        Livewire::test(ListPayables::class)->assertForbidden();
        Livewire::test(FinancialDashboard::class)->assertForbidden();
        Livewire::test(RegisterExpensePage::class)->assertForbidden();
        Livewire::test(CashPage::class)->assertForbidden();
    }

    public function test_v3_snapshots_separate_receivables_cash_flow_and_account_management(): void
    {
        $company = $this->createCompany();
        $viewer = $this->v3User($company, CompanyRole::Accountant, [
            CompanyPermission::ViewReceivables->value,
            CompanyPermission::ViewDre->value,
            CompanyPermission::ViewCashFlow->value,
        ]);
        $this->authenticateForAppTenant($viewer, $company);
        Livewire::test(ListReceivables::class)->assertSuccessful();
        Livewire::test(ManagerialDrePage::class)->assertSuccessful();
        Livewire::test(CashFlowPage::class)->assertSuccessful();
        Livewire::test(ListPayables::class)->assertForbidden();
        Livewire::test(RegisterExpensePage::class)->assertForbidden();
        Livewire::test(CreateFinancialAccount::class)->assertForbidden();
        Livewire::test(IncomeExpenseReportPage::class)->assertForbidden();

        $adminLite = $this->v3User($company, CompanyRole::CompanyAdmin, [
            CompanyPermission::ViewFinancial->value,
            CompanyPermission::ManageFinancialAccounts->value,
            CompanyPermission::ManageTransfers->value,
        ]);
        $this->authenticateForAppTenant($adminLite, $company);
        Livewire::test(ListFinancialAccounts::class)->assertSuccessful();
        Livewire::test(CreateFinancialAccount::class)->assertSuccessful();
        Livewire::test(ListTransfers::class)->assertSuccessful();
        Livewire::test(RegisterExpensePage::class)->assertForbidden();
        $this->assertTrue((new FinancialAccountPolicy)->create($adminLite));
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
