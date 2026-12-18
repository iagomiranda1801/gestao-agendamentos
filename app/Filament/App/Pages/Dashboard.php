<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\ServiceOrders\ServiceOrderResource;
use App\Filament\App\Widgets\PendingPurchasesWidget;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\CompanyPermissionService;
use App\Services\Company\CompanySubscriptionService;
use App\Services\Company\PersonalTrainerSetupService;
use App\Services\Dashboard\OperationalDashboardAggregator;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'Início';

    protected static ?string $title = 'Início';

    protected function getHeaderWidgets(): array
    {
        return [PendingPurchasesWidget::class];
    }

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewDashboard;
    }

    public static function canAccess(): bool
    {
        if (! parent::canAccess()) {
            return false;
        }

        $user = auth()->user();
        $company = Filament::getTenant();

        return $user instanceof User
            && $company instanceof Company
            && app(CompanyPermissionService::class)->allows($user, $company, CompanyPermission::ViewDashboard);
    }

    public function getTitle(): string
    {
        return Filament::getTenant()?->name ?? 'Início';
    }

    public function content(Schema $schema): Schema
    {
        /** @var Company|null $company */
        $company = Filament::getTenant();
        $canViewInvoices = SubscriptionExpiredPage::canViewInvoices();
        $subscriptions = app(CompanySubscriptionService::class);
        $invoice = $canViewInvoices ? $subscriptions->outstandingInvoice($company) : null;

        return $schema
            ->components([
                ViewComponent::make('filament.app.pages.dashboard')
                    ->viewData([
                        'dashboard' => $company
                            ? app(OperationalDashboardAggregator::class)->aggregate($company)
                            : [],
                        'userName' => auth()->user()?->name ?? 'Usuário',
                        'subscriptionUrl' => $canViewInvoices ? SubscriptionExpiredPage::getUrl(['tenant' => $company]) : null,
                        'invoice' => $invoice,
                        'invoiceAmount' => $invoice ? $subscriptions->formatReais($invoice->amount_cents) : null,
                        'serviceOrderSummary' => $company?->isTechnicalAssistance()
                            && ServiceOrderResource::canViewAny()
                                ? $company->serviceOrders()->with('client')->whereNotIn('status', ['delivered', 'returned', 'reversed'])->latest('id')->limit(5)->get()
                                : collect(),
                        'personalTrainerSetup' => $company && auth()->user()?->hasActiveRoleInCompany(
                            $company,
                            CompanyRole::CompanyAdmin,
                            CompanyRole::Manager,
                        )
                            ? app(PersonalTrainerSetupService::class)->summary($company)
                            : ['steps' => [], 'templates' => [], 'booking_url' => null],
                    ]),
            ]);
    }
}
