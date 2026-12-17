<?php

namespace Tests\Feature\Finance;

use App\DataTransferObjects\Financial\PaymentData;
use App\Enums\CompanyModule;
use App\Enums\CompanyRole;
use App\Enums\FinancialDashboardPeriod;
use App\Enums\OrderFulfillment;
use App\Enums\PaymentMethod;
use App\Enums\SaleOrigin;
use App\Enums\SaleStatus;
use App\Filament\App\Pages\BusinessResultPage;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Financial\BusinessResultAggregator;
use App\Services\Financial\FinancialDashboardAggregator;
use App\Services\Financial\ReceivableService;
use App\Services\Orders\OrderService;
use App\Services\Stock\PurchaseService;
use App\Services\Stock\StockDocumentService;
use App\Support\CompanyDateTime;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesOrderFixtures;
use Tests\TestCase;

class BusinessResultTest extends TestCase
{
    use CreatesOrderFixtures;

    private Company $company;

    private User $user;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(15, 0));
        $setup = $this->createRestaurantSetup(['enabled_modules' => [
            CompanyModule::Finance->value, CompanyModule::Stock->value, CompanyModule::Sales->value, CompanyModule::Orders->value,
        ]]);
        $this->company = $setup['company'];
        $this->user = $this->createCompanyUser($this->company);
        $this->authenticateForAppTenant($this->user, $this->company);
        $this->product = $setup['burger'];
        $this->product->update(['tracks_stock' => true, 'sale_price' => '10.00']);
    }

    private function todayResult(): array
    {
        $today = CompanyDateTime::nowLocal($this->company);

        return app(BusinessResultAggregator::class)->aggregate($this->company, $today->startOfDay(), $today->endOfDay(), true);
    }

    public function test_paid_purchase_and_partially_collected_order_use_different_cash_and_profit_dates(): void
    {
        $account = FinancialAccount::factory()->forCompany($this->company)->allowNegativeBalance()->create();
        app(PurchaseService::class)->createAndPost($this->company, $this->user, ['occurred_at' => now()],
            [['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 5]],
            ['mode' => 'paid', 'method' => 'pix', 'account_id' => $account->id, 'paid_at' => '2026-12-17'], Str::uuid());
        $orders = app(OrderService::class);
        $order = $orders->createPublic($this->company, [
            'items' => [['product_id' => $this->product->id, 'quantity' => 6]],
            'fulfillment' => OrderFulfillment::Pickup,
            'customer_name' => 'Cliente teste',
            'customer_phone' => '34988887777',
        ]);
        while ($order->canAdvance()) {
            $order = $orders->advance($this->company, $order, $this->user);
        }
        $receivable = $order->sale->receivable;
        $receivable->update(['due_date' => '2026-12-18']);
        app(ReceivableService::class)->registerPayment($this->company, $receivable,
            new PaymentData('40.00', '1.00', PaymentMethod::Pix, now(), $account->id), $this->user);
        $this->product->update(['reference_unit_cost' => 99]);

        $result = $this->todayResult();
        $dre = $result['overview']->dre;
        $this->assertSame('60.00', $dre->salesRevenue);
        $this->assertSame('30.00', $dre->salesCost);
        $this->assertSame('0.00', $dre->operationalExpenses);
        $this->assertSame('29.00', $dre->operationalResult);
        $this->assertSame('48.3', $result['margin']);
        $this->assertSame('20.00', $result['inventory']);
        $this->assertSame('50.00', $result['purchases']);
        $this->assertSame('50.00', $result['purchasesPaid']);
        $this->assertSame('40.00', $result['received']);
        $this->assertSame('1.00', $result['otherPayments']);
        $this->assertSame('-11.00', $result['cashSurplus']);
        // A baixa manual usa o valor líquido. O caixa registra recebimento e taxa separados.
        $this->assertSame('21.00', $result['expected']);
        $this->assertSame('10.00', $result['projected']);

        $dashboard = app(FinancialDashboardAggregator::class);
        $stats = $dashboard->aggregate($this->company, ...$dashboard->resolvePeriodBounds($this->company, FinancialDashboardPeriod::Today));
        $this->assertSame('29.00', $stats->operationalResult);
        $this->assertSame('39.00', $stats->received);
        $this->assertSame('21.00', $stats->outstanding);
        Livewire::test(BusinessResultPage::class)->assertSuccessful()
            ->assertSee('R$ -11,00')->assertSee('48,3%')->assertSee('R$ 29,00')->assertSee('Valor em estoque')
            ->set('filters.period', 'custom')->set('filters.startDate', '2026-12-16')->set('filters.endDate', '2026-12-16')
            ->assertSee('Sem receita no período')->assertDontSee('R$ 29,00');
    }

    public function test_unpaid_purchase_only_affects_upcoming_bills_and_reversing_removes_the_commitment(): void
    {
        $purchase = app(PurchaseService::class)->createAndPost($this->company, $this->user, ['occurred_at' => now()],
            [['product_id' => $this->product->id, 'quantity' => 10, 'unit_cost' => 5]],
            ['mode' => 'installments', 'count' => 2, 'interval' => 30, 'due_date' => '2026-12-19'], Str::uuid());
        $result = $this->todayResult();
        $this->assertSame('0.00', $result['cashSurplus']);
        $this->assertSame('-25.00', $result['afterBills']);
        $this->assertSame('50.00', $result['overview']->payablesOutstanding);
        app(StockDocumentService::class)->deletePurchase($this->company, $purchase, $this->user, 'Devolução');
        $result = $this->todayResult();
        $this->assertSame('0.00', $result['purchases']);
        $this->assertSame('0.00', $result['overview']->payablesOutstanding);
        $this->assertSame('0.00', $result['projected']);
    }

    public function test_excludes_cancelled_sales_attendance_checkouts_other_tenants_and_other_dates(): void
    {
        Sale::factory()->forCompany($this->company)->create(['status' => SaleStatus::Cancelled]);
        Sale::factory()->forCompany($this->company)->create(['origin' => SaleOrigin::AttendanceCheckout]);
        Sale::factory()->forCompany($this->company)->create(['sold_at' => now()->subDay()]);
        $other = $this->createCompany();
        $foreignSale = Sale::factory()->forCompany($other)->createQuietly();
        $this->assertSame($other->id, $foreignSale->company_id);
        $this->assertSame('0.00', $this->todayResult()['overview']->dre->netRevenue);
        $this->authenticateForAppTenant($this->createCompanyUser($this->company, role: CompanyRole::Employee), $this->company);
        Livewire::test(BusinessResultPage::class)->assertForbidden();
    }
}
