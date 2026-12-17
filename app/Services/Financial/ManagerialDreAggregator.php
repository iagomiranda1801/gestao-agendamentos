<?php

namespace App\Services\Financial;

use App\DataTransferObjects\Financial\ManagerialDreSummary;
use App\Enums\ExpenseCategoryType;
use App\Enums\PayableOrigin;
use App\Enums\PayableStatus;
use App\Enums\PaymentStatus;
use App\Models\Attendance;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\Payable;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\CompanyDateTime;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ManagerialDreAggregator
{
    public function aggregate(
        Company $company,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
    ): ManagerialDreSummary {
        $startUtc = CompanyDateTime::localToUtc($company, $startLocal);
        $endUtc = CompanyDateTime::localToUtc($company, $endLocal);
        $startDate = $startLocal->toDateString();
        $endDate = $endLocal->toDateString();

        $attendanceStats = Attendance::query()
            ->where('company_id', $company->getKey())
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$startUtc, $endUtc])
            ->select([
                DB::raw('COALESCE(SUM(gross_amount), 0) as gross_revenue'),
                DB::raw('COALESCE(SUM(discount_amount), 0) as discounts'),
                DB::raw('COALESCE(SUM(final_amount), 0) as net_revenue'),
                DB::raw('COALESCE(SUM(actual_material_cost), 0) as material_cost'),
                DB::raw('COALESCE(SUM(commission_amount), 0) as commissions'),
                DB::raw('COALESCE(SUM(payment_fee_amount), 0) as payment_fees'),
                DB::raw('COALESCE(SUM(materials_reserve_amount), 0) as material_reserve'),
                DB::raw('COALESCE(SUM(business_reserve_amount), 0) as business_reserve'),
                DB::raw('COALESCE(SUM(owner_allocation_amount), 0) as owner_allocation'),
            ])
            ->first();

        // Agregações separadas evitam multiplicar a receita por itens ou pagamentos.
        $sales = Sale::query()->directSalesBetween($company, $startUtc, $endUtc);
        $saleIds = (clone $sales)->select('id');
        $salesStats = $sales->toBase()->selectRaw('SUM(gross_amount) AS gross, SUM(discount_amount) AS discounts, SUM(final_amount) AS net')->first();
        $items = SaleItem::query()->where('company_id', $company->id)->whereIn('sale_id', $saleIds)
            ->toBase()->selectRaw('SUM(quantity * unit_cost_snapshot) AS cost')
            ->selectRaw('SUM(CASE WHEN COALESCE(unit_cost_snapshot, 0) = 0 AND name_snapshot != ? THEN 1 ELSE 0 END) AS missing', ['Taxa de entrega'])
            ->first();
        $fees = Payment::query()->where('company_id', $company->id)->whereIn('sale_id', $saleIds)
            ->where('status', PaymentStatus::Confirmed)->sum('fee_amount');
        $salesRevenue = $this->formatAmount($salesStats->net);
        $salesCost = DecimalMoney::round($this->formatCost($items->cost));

        $operationalExpenses = Payable::query()
            ->where('company_id', $company->getKey())
            ->where('origin', '!=', PayableOrigin::StockPurchase)
            ->whereNull('stock_document_id')
            ->whereIn('status', [
                PayableStatus::Open->value,
                PayableStatus::Partial->value,
                PayableStatus::Paid->value,
            ])
            ->whereDate('competence_date', '>=', $startDate)
            ->whereDate('competence_date', '<=', $endDate)
            ->whereIn('expense_category_id', ExpenseCategory::query()
                ->select('id')
                ->where('company_id', $company->getKey())
                ->where('affects_managerial_result', true)
                ->where('type', '!=', ExpenseCategoryType::StockPurchase->value))
            ->sum('total_amount');

        $netRevenue = bcadd($this->formatAmount($attendanceStats?->net_revenue), $salesRevenue, 2);
        $materialCost = bcadd($this->formatAmount($attendanceStats?->material_cost), $salesCost, 2);
        $commissions = $this->formatAmount($attendanceStats?->commissions);
        $paymentFees = bcadd($this->formatAmount($attendanceStats?->payment_fees), $this->formatAmount($fees), 2);

        $contributionMargin = bcsub(
            bcsub(
                bcsub($netRevenue, $materialCost, 4),
                $commissions,
                4
            ),
            $paymentFees,
            2,
        );

        $operationalExpensesFormatted = $this->formatAmount($operationalExpenses);
        $operationalResult = bcsub($contributionMargin, $operationalExpensesFormatted, 2);

        return new ManagerialDreSummary(
            grossRevenue: bcadd($this->formatAmount($attendanceStats?->gross_revenue), $this->formatAmount($salesStats->gross), 2),
            discounts: bcadd($this->formatAmount($attendanceStats?->discounts), $this->formatAmount($salesStats->discounts), 2),
            netRevenue: $netRevenue,
            materialCost: $materialCost,
            commissions: $commissions,
            paymentFees: $paymentFees,
            contributionMargin: $this->formatAmount($contributionMargin),
            operationalExpenses: $operationalExpensesFormatted,
            operationalResult: $this->formatAmount($operationalResult),
            materialReserve: $this->formatAmount($attendanceStats?->material_reserve),
            businessReserve: $this->formatAmount($attendanceStats?->business_reserve),
            ownerAllocation: $this->formatAmount($attendanceStats?->owner_allocation),
            salesRevenue: $salesRevenue,
            salesCost: $salesCost,
            itemsWithoutCost: (int) $items->missing,
        );
    }

    private function formatCost(mixed $amount): string
    {
        return is_float($amount) ? number_format($amount, 10, '.', '') : (string) ($amount ?? 0);
    }

    protected function formatAmount(mixed $amount): string
    {
        return number_format((float) ($amount ?? 0), 2, '.', '');
    }
}
