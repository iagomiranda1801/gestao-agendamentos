<?php

namespace App\Services\Financial;

use App\DataTransferObjects\Financial\FinancialDashboardSummary;
use App\Enums\FinancialDashboardPeriod;
use App\Enums\ReceivableStatus;
use App\Models\Company;
use App\Models\Receivable;
use App\Support\CompanyDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class FinancialDashboardAggregator
{
    public function __construct(private ManagerialDreAggregator $dre) {}

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function resolvePeriodBounds(
        Company $company,
        FinancialDashboardPeriod $period,
        ?string $startDate = null,
        ?string $endDate = null,
    ): array {
        $timezone = CompanyDateTime::timezone($company);
        $now = CompanyDateTime::nowLocal($company);

        return match ($period) {
            FinancialDashboardPeriod::Today => [
                $now->startOfDay(),
                $now->endOfDay(),
            ],
            FinancialDashboardPeriod::Week => [
                $now->startOfWeek(),
                $now->endOfWeek(),
            ],
            FinancialDashboardPeriod::Month => [
                $now->startOfMonth(),
                $now->endOfMonth(),
            ],
            FinancialDashboardPeriod::Custom => [
                CarbonImmutable::parse((string) $startDate, $timezone)->startOfDay(),
                CarbonImmutable::parse((string) $endDate, $timezone)->endOfDay(),
            ],
        };
    }

    public function aggregate(
        Company $company,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
    ): FinancialDashboardSummary {
        $startUtc = CompanyDateTime::localToUtc($company, $startLocal);
        $endUtc = CompanyDateTime::localToUtc($company, $endLocal);

        $result = $this->dre->aggregate($company, $startLocal, $endLocal);
        $receivableStats = Receivable::query()
            ->where('company_id', $company->getKey())
            ->where('status', '!=', ReceivableStatus::Cancelled)
            ->where(fn ($query) => $query
                ->whereHas('attendance', fn ($attendance) => $attendance
                    ->where('company_id', $company->id)->whereBetween('completed_at', [$startUtc, $endUtc]))
                ->orWhereHas('sale', fn ($sales) => $sales->directSalesBetween($company, $startUtc, $endUtc)))
            ->select([
                DB::raw('COALESCE(SUM(paid_amount), 0) as received'),
                DB::raw('COALESCE(SUM(outstanding_amount), 0) as outstanding'),
            ])->first();

        return new FinancialDashboardSummary(
            completedRevenue: $result->netRevenue,
            received: $this->formatAmount($receivableStats?->received),
            outstanding: $this->formatAmount($receivableStats?->outstanding),
            materialCost: $result->materialCost,
            commissions: $result->commissions,
            materialReserve: $result->materialReserve,
            businessReserve: $result->businessReserve,
            ownerAllocation: $result->ownerAllocation,
            paymentFees: $result->paymentFees,
            operationalResult: $result->operationalResult,
        );
    }

    protected function formatAmount(mixed $amount): string
    {
        return number_format((float) ($amount ?? 0), 2, '.', '');
    }
}
