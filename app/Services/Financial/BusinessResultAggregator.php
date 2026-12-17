<?php

namespace App\Services\Financial;

use App\Enums\FinancialTransactionType;
use App\Enums\PayableOrigin;
use App\Enums\PayablePaymentStatus;
use App\Enums\ReceivableStatus;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\Company;
use App\Models\FinancialTransaction;
use App\Models\InventoryBalance;
use App\Models\PayablePayment;
use App\Models\Receivable;
use App\Models\StockDocument;
use App\Support\CompanyDateTime;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BusinessResultAggregator
{
    public function __construct(private FinancialOverviewAggregator $overview) {}

    public function aggregate(Company $company, CarbonImmutable $start, CarbonImmutable $end, bool $showInventory): array
    {
        $summary = $this->overview->aggregate($company, $start, $end);
        $dre = $summary->dre;
        $bounds = [$start->utc(), $end->utc()];
        $today = CompanyDateTime::nowLocal($company);
        $horizon = $today->addDays(7);

        // Saldo inicial, transferências, aportes e sangrias não são resultado da operação.
        $movements = FinancialTransaction::query()->where('company_id', $company->id)
            ->whereNull('reversed_at')->whereBetween('occurred_at', $bounds)
            ->whereIn('type', [
                FinancialTransactionType::CustomerPayment, FinancialTransactionType::ExpensePayment,
                FinancialTransactionType::PaymentFee, FinancialTransactionType::FinancialCharge,
            ])->groupBy('type')->toBase()->pluck(DB::raw('SUM(amount) AS total'), 'type');
        $received = $this->money($movements->get(FinancialTransactionType::CustomerPayment->value));
        $paid = $this->money($movements->except(FinancialTransactionType::CustomerPayment->value)->sum());

        $purchaseTotal = StockDocument::query()->where('company_id', $company->id)
            ->where('type', StockDocumentType::Purchase)->where('status', StockDocumentStatus::Posted)
            ->whereBetween('occurred_at', $bounds)->sum(DB::raw('ROUND(total_amount, 2)'));
        $purchasesPaid = PayablePayment::query()->where('company_id', $company->id)
            ->where('status', PayablePaymentStatus::Confirmed)->whereBetween('paid_at', $bounds)
            ->whereHas('payable', fn ($query) => $query->where('company_id', $company->id)
                ->where('origin', PayableOrigin::StockPurchase))
            ->sum('cash_outflow_amount');
        $inventory = $showInventory ? InventoryBalance::query()->where('company_id', $company->id)
            ->sum(DB::raw('quantity_on_hand * average_unit_cost')) : null;

        $expected = Receivable::query()->where('company_id', $company->id)
            ->whereIn('status', [ReceivableStatus::Open, ReceivableStatus::Partial])
            ->whereBetween('due_date', [$today->toDateString(), $horizon->toDateString()])
            ->sum('outstanding_amount');
        $committed = bcadd($summary->payablesOverdue, $summary->upcomingPayables, 2);
        $afterBills = bcsub($summary->totalBalance, $committed, 2);

        return [
            'overview' => $summary,
            'received' => $received,
            'purchases' => $this->money($purchaseTotal),
            'purchasesPaid' => $this->money($purchasesPaid),
            'otherPayments' => bcsub($paid, $this->money($purchasesPaid), 2),
            'cashSurplus' => bcsub($received, $paid, 2),
            'margin' => bccomp($dre->netRevenue, '0', 2) > 0
                ? DecimalMoney::round(bcdiv(bcmul($dre->operationalResult, '100', 2), $dre->netRevenue, 6), 1) : null,
            'inventory' => $inventory === null ? null : $this->money($inventory),
            'horizon' => $horizon,
            'afterBills' => $afterBills,
            'expected' => $this->money($expected),
            'projected' => bcadd($afterBills, $this->money($expected), 2),
        ];
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
