<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\FinancialDashboardPeriod;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Widgets\PendingPurchasesWidget;
use App\Services\Financial\BusinessResultAggregator;
use App\Services\Financial\FinancialDashboardAggregator;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Validator;
use UnitEnum;

class BusinessResultPage extends Page
{
    use HasFiltersForm;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'resultado-do-negocio';

    protected static ?string $title = 'Resultado do negócio';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected string $view = 'filament.app.pages.business-result-page';

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Finance;
    }

    protected function getHeaderWidgets(): array
    {
        return [PendingPurchasesWidget::class];
    }

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewFinancialReports;
    }

    public function filtersForm(Schema $schema): Schema
    {
        $custom = fn (Get $get): bool => $get('period') === FinancialDashboardPeriod::Custom->value;

        return $schema->columns(2)->components([
            ToggleButtons::make('period')->label('Período')->hiddenLabel()->inline()->live()->columnSpanFull()
                ->options(FinancialDashboardPeriod::options())->default(FinancialDashboardPeriod::Month->value),
            DatePicker::make('startDate')->label('Data inicial')->visible($custom)->live(),
            DatePicker::make('endDate')->label('Data final')->visible($custom)->live(),
        ]);
    }

    public function getResultProperty(): ?array
    {
        abort_unless(static::canAccess(), 403);
        $company = Filament::getTenant();
        $period = FinancialDashboardPeriod::tryFrom((string) ($this->filters['period'] ?? '')) ?? FinancialDashboardPeriod::Month;
        if ($period === FinancialDashboardPeriod::Custom && Validator::make($this->filters, [
            'startDate' => 'required|date_format:Y-m-d',
            'endDate' => 'required|date_format:Y-m-d|after_or_equal:startDate',
        ])->fails()) {
            return null;
        }

        [$start, $end] = app(FinancialDashboardAggregator::class)->resolvePeriodBounds(
            $company, $period, $this->filters['startDate'] ?? null, $this->filters['endDate'] ?? null,
        );
        $showInventory = CurrentCompanyAccess::allows(CompanyPermission::ViewInventory)
            && CurrentCompanyAccess::allows(CompanyPermission::ViewProductCosts);

        return [
            'period' => $start->format('d/m/Y').' a '.$end->format('d/m/Y'),
            ...app(BusinessResultAggregator::class)->aggregate($company, $start, $end, $showInventory),
        ];
    }
}
