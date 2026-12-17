<?php

namespace Tests\Feature\Stock;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\ExpenseCategoryType;
use App\Enums\PayableOrigin;
use App\Enums\PayableStatus;
use App\Enums\StockDocumentType;
use App\Filament\App\Pages\BusinessResultPage;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\FinancialOverviewPage;
use App\Filament\App\Resources\Purchases\Pages\ListPurchases;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Widgets\PendingPurchasesWidget;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Models\Payable;
use App\Models\PayablePayment;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\Financial\BusinessResultAggregator;
use App\Services\Financial\PayableService;
use App\Services\Stock\PurchaseService;
use App\Services\Stock\StockDocumentPostingService;
use App\Services\Stock\StockDocumentService;
use App\Support\CompanyDateTime;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseRegularizationTest extends TestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(15, 0));
        $this->company = $this->createCompany(['enabled_modules' => [CompanyModule::Stock->value, CompanyModule::Finance->value]]);
        $this->authenticateForAppTenant($this->createCompanyUser($this->company), $this->company);
    }

    private function purchase(): StockDocument
    {
        $product = Product::factory()->forCompany($this->company)->create();
        $draft = app(StockDocumentService::class)->createDraft($this->company, StockDocumentType::Purchase, [
            'occurred_at' => CompanyDateTime::parseLocal($this->company, '2026-11-26', '22:30')->utc(),
        ], [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => '3.333333']], auth()->user());

        return app(StockDocumentPostingService::class)->post($this->company, $draft, auth()->user());
    }

    public function test_warning_and_shortcut_include_only_the_company_pending_purchases_across_periods(): void
    {
        $factory = StockDocument::factory()->forCompany($this->company);
        $pending = collect(['83.88', '225.00', '195.90', '115.00', '120.00', '80.00'])
            ->map(fn ($amount) => $factory->posted()->create(['total_amount' => $amount, 'occurred_at' => now()->subMonth()]));
        $reversed = $factory->reversed()->create(['total_amount' => 5]);
        $draft = $factory->draft()->create(['total_amount' => 30]);
        $free = $factory->posted()->create(['total_amount' => '0.004']);
        $linked = $factory->posted()->create(['total_amount' => 20]);
        Payable::factory()->forCompany($this->company)->open()->create(['stock_document_id' => $linked->id]);
        StockDocument::factory()->forCompany($this->createCompany())->posted()->createQuietly(['total_amount' => 99]);

        $params = ['filters' => ['withoutPayable' => ['isActive' => 1]]];
        foreach ([Dashboard::class, BusinessResultPage::class, FinancialOverviewPage::class] as $page) {
            Livewire::test($page)->assertSee('6 compras sem vínculo financeiro')->assertSee('R$ 819,78')
                ->assertSee('Regularizar compras')->assertSee(PurchaseResource::getUrl('index', $params));
        }

        Livewire::withQueryParams($params)->test(ListPurchases::class)
            ->assertCanSeeTableRecords($pending)->assertCountTableRecords(6)
            ->assertCanNotSeeTableRecords([$reversed, $draft, $free, $linked]);
    }

    public function test_paid_uses_original_local_date_and_cannot_be_submitted_twice(): void
    {
        $purchase = $this->purchase();
        $account = FinancialAccount::factory()->forCompany($this->company)->allowNegativeBalance()->create();
        $data = ['mode' => 'paid', 'method' => 'pix', 'account_id' => $account->id];
        Livewire::test(ListPurchases::class)->assertTableActionVisible('regularizeFinance', $purchase)
            ->callTableAction('regularizeFinance', $purchase, $data)
            ->assertNotified('Financeiro da compra regularizado');

        $bill = $purchase->refresh()->payable;
        $this->assertSame(PayableStatus::Paid, $bill->status);
        $this->assertSame('2026-11-26', $bill->competence_date->toDateString());
        $this->assertSame('2026-11-26', CompanyDateTime::utcToLocal($this->company, FinancialTransaction::sole()->occurred_at)->toDateString());
        $this->assertSame('-10.00', $account->refresh()->getCurrentBalance());
        $this->assertFalse(PendingPurchasesWidget::canView());
        Livewire::test(ListPurchases::class)->assertTableActionHidden('regularizeFinance', $purchase);

        try {
            app(PurchaseService::class)->regularize($this->company, $purchase, auth()->user(), $data + ['paid_at' => '2026-11-26']);
            $this->fail('A compra já estava regularizada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('purchase', $exception->errors());
        }
        $this->assertDatabaseCount(StockMovement::class, 1);
        $this->assertDatabaseCount(Payable::class, 1);
        $this->assertDatabaseCount(FinancialTransaction::class, 1);
    }

    public function test_deferred_and_split_only_schedule_bills(): void
    {
        $single = $this->purchase();
        $split = $this->purchase();
        Livewire::test(ListPurchases::class)
            ->callTableAction('regularizeFinance', $single, ['mode' => 'deferred', 'due_date' => '2027-01-05'])
            ->assertNotified('Financeiro da compra regularizado')
            ->callTableAction('regularizeFinance', $split, ['mode' => 'installments', 'count' => 3, 'interval' => 15, 'due_date' => '2027-01-01'])
            ->assertNotified('Financeiro da compra regularizado');
        $this->assertSame('2027-01-05', $single->refresh()->payable->installments->sole()->due_date->toDateString());
        $installments = $split->refresh()->payable->installments;
        $this->assertSame(['3.33', '3.33', '3.34'], $installments->pluck('original_amount')->all());
        $this->assertSame('2027-01-31', $installments->last()->due_date->toDateString());
        $this->assertDatabaseCount(StockMovement::class, 2);
        $this->assertDatabaseCount(FinancialTransaction::class, 0);
    }

    public function test_linking_manual_expense_preserves_payment_and_reclassifies_the_outflow(): void
    {
        $purchase = $this->purchase();
        $account = FinancialAccount::factory()->forCompany($this->company)->allowNegativeBalance()->create();
        $category = ExpenseCategory::factory()->forCompany($this->company)->create();
        $bill = app(PayableService::class)->createQuickExpense($this->company, $category, [
            'description' => 'Ingredientes', 'total_amount' => '10.00', 'paid_now' => true,
        ], auth()->user(), account: $account);
        $payment = PayablePayment::sole();
        $transaction = FinancialTransaction::sole();
        Livewire::test(ListPurchases::class)
            ->callTableAction('regularizeFinance', $purchase, ['mode' => 'link', 'payable_id' => $bill->id])
            ->assertNotified('Financeiro da compra regularizado');
        $this->assertTrue($purchase->refresh()->payable->is($bill));
        $this->assertSame(PayableOrigin::StockPurchase, $bill->refresh()->origin);
        $this->assertSame(ExpenseCategoryType::StockPurchase, $bill->expenseCategory->type);
        $this->assertSame(PayableStatus::Paid, $bill->status);
        $this->assertTrue(PayablePayment::sole()->is($payment));
        $this->assertTrue(FinancialTransaction::sole()->is($transaction));
        $this->assertDatabaseCount(StockMovement::class, 1);
        $this->assertDatabaseCount(Payable::class, 1);
        $today = CompanyDateTime::nowLocal($this->company);
        $result = app(BusinessResultAggregator::class)->aggregate($this->company, $today->startOfDay(), $today->endOfDay(), true);
        $this->assertSame('10.00', $result['purchasesPaid']);
        $this->assertSame('0.00', $result['otherPayments']);
        $this->assertSame('-10.00', $result['cashSurplus']);
        $this->assertSame('0.00', $result['overview']->dre->operationalExpenses);
    }

    public function test_invalid_links_are_rejected_even_when_the_id_is_submitted_directly(): void
    {
        $factory = StockDocument::factory()->forCompany($this->company)->posted();
        $purchase = $factory->create([
            'total_amount' => '10.00',
            'supplier_id' => Supplier::factory()->forCompany($this->company),
        ]);
        $bills = Payable::factory()->forCompany($this->company)->open()->state(['total_amount' => '10.00']);
        $invalid = [
            $bills->create(['total_amount' => '10.01']),
            $bills->cancelled()->create(),
            $bills->create(['status' => PayableStatus::Draft]),
            $bills->create(['origin' => PayableOrigin::Recurring]),
            $bills->create(['stock_document_id' => $factory->create()->id]),
            $bills->create(['supplier_id' => Supplier::factory()->forCompany($this->company)]),
            $bills->forCompany($this->createCompany())->createQuietly(),
        ];

        foreach ($invalid as $bill) {
            try {
                app(PurchaseService::class)->regularize($this->company, $purchase, auth()->user(), [
                    'mode' => 'link', 'payable_id' => $bill->id,
                ]);
                $this->fail('Uma despesa incompatível foi aceita.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('payable_id', $exception->errors());
            }
        }
        $this->assertNull($purchase->refresh()->payable);
    }

    public function test_reversal_while_the_form_is_open_prevents_regularization(): void
    {
        $purchase = $this->purchase();
        $stale = clone $purchase;
        app(StockDocumentService::class)->deletePurchase($this->company, $purchase, auth()->user(), 'Teste de estorno');

        Livewire::test(ListPurchases::class)->assertTableActionHidden('regularizeFinance', $purchase->refresh());
        $this->assertFalse(PendingPurchasesWidget::canView());
        try {
            app(PurchaseService::class)->regularize($this->company, $stale, auth()->user(), [
                'mode' => 'deferred', 'due_date' => '2026-12-26',
            ]);
            $this->fail('Uma compra estornada foi regularizada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('purchase', $exception->errors());
        }
        $this->assertDatabaseCount(Payable::class, 0);
    }

    public function test_failed_payment_keeps_the_original_stock_and_pending_purchase(): void
    {
        $purchase = $this->purchase();
        $account = FinancialAccount::factory()->forCompany($this->company)->create();
        Livewire::test(ListPurchases::class)->callTableAction('regularizeFinance', $purchase, [
            'mode' => 'paid', 'method' => 'pix', 'account_id' => $account->id, 'paid_at' => '2026-11-26',
        ])->assertActionHalted()->assertNotified('Saldo insuficiente na conta financeira.');
        $this->assertTrue($purchase->refresh()->isPosted());
        $this->assertTrue(PendingPurchasesWidget::canView());
        $this->assertDatabaseCount(StockMovement::class, 1);
        $this->assertDatabaseCount(Payable::class, 0);
        $this->assertDatabaseCount(FinancialTransaction::class, 0);
    }

    public function test_stock_only_user_cannot_regularize_and_creating_bills_does_not_grant_payment_or_link_permissions(): void
    {
        $purchase = $this->purchase();
        $this->company->users()->updateExistingPivot(auth()->id(), [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::CreatePurchases->value],
        ]);
        Livewire::test(ListPurchases::class)->assertTableActionHidden('regularizeFinance', $purchase);
        $this->assertFalse(PendingPurchasesWidget::canView());

        $this->company->users()->updateExistingPivot(auth()->id(), [
            'permissions' => [CompanyPermission::CreatePurchases->value, CompanyPermission::CreatePayables->value],
        ]);
        Livewire::test(ListPurchases::class)->assertTableActionVisible('regularizeFinance', $purchase)
            ->mountTableAction('regularizeFinance', $purchase)
            ->assertFormFieldExists('mode', fn ($field) => array_keys($field->getOptions()) === ['deferred', 'installments'])
            ->assertFormFieldDoesNotExist('payable_id');
        foreach (['paid', 'link'] as $mode) {
            try {
                app(PurchaseService::class)->regularize($this->company, $purchase, auth()->user(), ['mode' => $mode]);
                $this->fail('Ação permitida sem autorização.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount(Payable::class, 0);
    }
}
