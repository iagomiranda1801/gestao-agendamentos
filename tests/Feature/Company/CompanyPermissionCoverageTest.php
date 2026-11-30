<?php

namespace Tests\Feature\Company;

use App\Filament\App\Pages\AsaasSettingsPage;
use App\Filament\App\Pages\AssistanceConversationsPage;
use App\Filament\App\Pages\AssistanceFlowPage;
use App\Filament\App\Pages\CalendarPage;
use App\Filament\App\Pages\CarWashFlowPage;
use App\Filament\App\Pages\CashFlowPage;
use App\Filament\App\Pages\CashPage;
use App\Filament\App\Pages\CompanyProfilePage;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\DentalClinicSettingsPage;
use App\Filament\App\Pages\DeviceCompatibilityPage;
use App\Filament\App\Pages\ExpenseByCategoryReportPage;
use App\Filament\App\Pages\ExternalIntegrationsPage;
use App\Filament\App\Pages\FinancialDashboard;
use App\Filament\App\Pages\FinancialOverviewPage;
use App\Filament\App\Pages\FinancialSettingsPage;
use App\Filament\App\Pages\FloorServicePage;
use App\Filament\App\Pages\ImportNfePage;
use App\Filament\App\Pages\IncomeExpenseReportPage;
use App\Filament\App\Pages\InventoryPosition;
use App\Filament\App\Pages\KitchenDisplayPage;
use App\Filament\App\Pages\LapsedClientsPage;
use App\Filament\App\Pages\ManagerialDrePage;
use App\Filament\App\Pages\OrderSettingsPage;
use App\Filament\App\Pages\PointOfSalePage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Pages\SchedulingSettingsPage;
use App\Filament\App\Pages\SubscriptionExpiredPage;
use App\Filament\App\Pages\WhatsAppAutomationsPage;
use App\Filament\App\Resources\Anamneses\AnamnesisResource;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Attendances\AttendanceResource;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\ClinicalAlerts\ClinicalAlertResource;
use App\Filament\App\Resources\ClinicalAttachments\ClinicalAttachmentResource;
use App\Filament\App\Resources\ClinicalEntries\ClinicalEntryResource;
use App\Filament\App\Resources\DiningTables\DiningTableResource;
use App\Filament\App\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Filament\App\Resources\FinancialAccounts\FinancialAccountResource;
use App\Filament\App\Resources\FinancialTransactions\FinancialTransactionResource;
use App\Filament\App\Resources\MenuCategories\MenuCategoryResource;
use App\Filament\App\Resources\Odontograms\OdontogramResource;
use App\Filament\App\Resources\OnlineMenus\OnlineMenuResource;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Payables\PayableResource;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\App\Resources\Professionals\ProfessionalResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Resources\Receivables\ReceivableResource;
use App\Filament\App\Resources\Sales\SaleResource;
use App\Filament\App\Resources\ScheduleBlocks\ScheduleBlockResource;
use App\Filament\App\Resources\ServiceOrders\ServiceOrderResource;
use App\Filament\App\Resources\Services\ServiceResource;
use App\Filament\App\Resources\StockAdjustments\StockAdjustmentResource;
use App\Filament\App\Resources\StockMovements\StockMovementResource;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\App\Resources\TattooAiConversations\TattooAiConversationResource;
use App\Filament\App\Resources\TattooRequests\TattooRequestResource;
use App\Filament\App\Resources\TeamMembers\TeamMemberResource;
use App\Filament\App\Resources\Transfers\TransferResource;
use App\Filament\App\Resources\TreatmentPlans\TreatmentPlanResource;
use App\Filament\App\Resources\WhatsAppBotConversations\WhatsAppBotConversationResource;
use App\Filament\App\Resources\WhatsAppCampaigns\WhatsAppCampaignResource;
use App\Filament\App\Resources\WhatsAppContacts\WhatsAppContactResource;
use App\Filament\App\Resources\WhatsAppInstances\WhatsAppInstanceResource;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class CompanyPermissionCoverageTest extends TestCase
{
    /**
     * Pages that any authenticated tenant member may open without a catalog permission.
     *
     * @var list<class-string>
     */
    private const PUBLIC_ALLOWLIST = [
        SubscriptionExpiredPage::class,
    ];

    /**
     * App-panel resources and pages still waiting to be wired in later phases.
     * Shrink this list as each phase lands; it must be empty when the catalog is complete.
     *
     * @var list<class-string>
     */
    private const PENDING_COVERAGE = [
        AnamnesisResource::class,
        AppointmentResource::class,
        AttendanceResource::class,
        ClientResource::class,
        ClinicalAlertResource::class,
        ClinicalAttachmentResource::class,
        ClinicalEntryResource::class,
        DiningTableResource::class,
        ExpenseCategoryResource::class,
        FinancialAccountResource::class,
        FinancialTransactionResource::class,
        MenuCategoryResource::class,
        OdontogramResource::class,
        OnlineMenuResource::class,
        OrderResource::class,
        PayableResource::class,
        ProductResource::class,
        ProfessionalResource::class,
        PurchaseResource::class,
        ReceivableResource::class,
        SaleResource::class,
        ScheduleBlockResource::class,
        ServiceOrderResource::class,
        ServiceResource::class,
        StockAdjustmentResource::class,
        StockMovementResource::class,
        SupplierResource::class,
        TattooAiConversationResource::class,
        TattooRequestResource::class,
        TeamMemberResource::class,
        TransferResource::class,
        TreatmentPlanResource::class,
        WhatsAppBotConversationResource::class,
        WhatsAppCampaignResource::class,
        WhatsAppContactResource::class,
        WhatsAppInstanceResource::class,
        AsaasSettingsPage::class,
        AssistanceConversationsPage::class,
        AssistanceFlowPage::class,
        CalendarPage::class,
        CarWashFlowPage::class,
        CashFlowPage::class,
        CashPage::class,
        CompanyProfilePage::class,
        Dashboard::class,
        DentalClinicSettingsPage::class,
        DeviceCompatibilityPage::class,
        ExpenseByCategoryReportPage::class,
        ExternalIntegrationsPage::class,
        FinancialDashboard::class,
        FinancialOverviewPage::class,
        FinancialSettingsPage::class,
        FloorServicePage::class,
        ImportNfePage::class,
        IncomeExpenseReportPage::class,
        InventoryPosition::class,
        KitchenDisplayPage::class,
        LapsedClientsPage::class,
        ManagerialDrePage::class,
        OrderSettingsPage::class,
        PointOfSalePage::class,
        RegisterExpensePage::class,
        SchedulingSettingsPage::class,
        WhatsAppAutomationsPage::class,
    ];

    public function test_every_app_panel_resource_and_page_declares_a_permission_or_is_explicitly_listed(): void
    {
        $panel = Filament::getPanel('app');
        $discovered = [...$panel->getResources(), ...$panel->getPages()];
        sort($discovered);

        $uncovered = [];
        $pendingButCovered = [];
        $obsoletePending = [];

        foreach ($discovered as $class) {
            if ($this->isExcluded($class)) {
                $this->assertNotContains($class, self::PENDING_COVERAGE);
                $this->assertNotContains($class, self::PUBLIC_ALLOWLIST);

                continue;
            }

            $hasPermission = $this->declaresRequiredPermission($class);
            $isPublic = in_array($class, self::PUBLIC_ALLOWLIST, true);
            $isPending = in_array($class, self::PENDING_COVERAGE, true);

            if ($hasPermission && $isPending) {
                $pendingButCovered[] = $class;
            }

            if (! $hasPermission && ! $isPublic && ! $isPending) {
                $uncovered[] = $class;
            }

            if ($hasPermission && $isPublic) {
                $uncovered[] = $class.' (allowlisted but already declares a permission)';
            }
        }

        foreach (self::PENDING_COVERAGE as $class) {
            if (! in_array($class, $discovered, true)) {
                $obsoletePending[] = $class;
            }
        }

        foreach (self::PUBLIC_ALLOWLIST as $class) {
            $this->assertContains($class, $discovered, $class.' is allowlisted but not registered on the app panel.');
            $this->assertFalse($this->declaresRequiredPermission($class), $class.' is allowlisted and must not declare requiredPermission().');
        }

        $this->assertSame([], $uncovered, 'App-panel class missing a company permission, public allowlist entry, or pending-coverage entry.');
        $this->assertSame([], $pendingButCovered, 'Remove from PENDING_COVERAGE; these classes already declare requiredPermission().');
        $this->assertSame([], $obsoletePending, 'Remove from PENDING_COVERAGE; these classes are not registered on the app panel.');
    }

    private function isExcluded(string $class): bool
    {
        return str_contains($class, '\\Auth\\')
            || str_contains($class, '\\Concerns\\')
            || ! (is_subclass_of($class, Resource::class) || is_subclass_of($class, Page::class));
    }

    private function declaresRequiredPermission(string $class): bool
    {
        if (! method_exists($class, 'requiredPermission')) {
            return false;
        }

        $method = new ReflectionMethod($class, 'requiredPermission');

        return $method->getDeclaringClass()->getName() === $class
            || (new ReflectionClass($class))->hasMethod('requiredPermission');
    }
}
