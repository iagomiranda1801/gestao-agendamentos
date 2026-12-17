<?php

namespace Tests\Feature\Stock;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\ExpenseCategoryType;
use App\Enums\PayableStatus;
use App\Enums\StockDocumentStatus;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\App\Resources\Purchases\Pages\EditPurchase;
use App\Filament\App\Resources\Purchases\Pages\ListPurchases;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction;
use App\Models\Payable;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Services\Stock\PurchaseService;
use App\Support\CompanyDateTime;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseCheckoutTest extends TestCase
{
    private Company $company;

    private array $items;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany(['enabled_modules' => [CompanyModule::Stock->value, CompanyModule::Finance->value]]);
        $this->authenticateForAppTenant($this->createCompanyUser($this->company), $this->company);
        $product = Product::factory()->forCompany($this->company)->create();
        $this->items = [['product_id' => $product->id, 'quantity' => '3', 'unit_cost' => '3.333333']];
    }

    public function test_paid_purchase_posts_stock_and_pays_the_same_expense_once(): void
    {
        $account = FinancialAccount::factory()->forCompany($this->company)->allowNegativeBalance()->create();
        $date = CompanyDateTime::nowLocal($this->company)->subDay()->toDateString();
        $payment = ['mode' => 'paid', 'account_id' => $account->id, 'method' => 'pix', 'paid_at' => $date];
        $page = Livewire::test(CreatePurchase::class)->assertSee('Salvar e lançar compra')
            ->fillForm(['items' => $this->items, 'payment' => $payment]);
        $key = $page->get('purchaseKey');
        $page->call('saveAndPost')->assertHasNoFormErrors()->assertRedirect();

        $purchase = StockDocument::sole();
        $this->assertSame(StockDocumentStatus::Posted, $purchase->status);
        $this->assertSame(PayableStatus::Paid, $purchase->payable->status);
        $this->assertSame('10.00', $purchase->payable->total_amount);
        $this->assertSame(ExpenseCategoryType::StockPurchase, $purchase->payable->expenseCategory->type);
        $this->assertSame('-10.00', $account->refresh()->getCurrentBalance());
        $this->assertSame($date, CompanyDateTime::utcToLocal($this->company, FinancialTransaction::sole()->occurred_at)->toDateString());
        app(PurchaseService::class)->createAndPost($this->company, auth()->user(), ['occurred_at' => now()], $this->items, $payment, $key);
        $this->assertDatabaseCount(StockMovement::class, 1);
        $this->assertDatabaseCount(Payable::class, 1);
        $this->assertDatabaseCount(FinancialTransaction::class, 1);
    }

    public function test_split_purchase_only_schedules_payments_and_distributes_cents(): void
    {
        Livewire::test(CreatePurchase::class)->fillForm([
            'items' => $this->items,
            'payment' => ['mode' => 'installments', 'count' => 3, 'interval' => 15, 'due_date' => '2027-01-01'],
        ])->call('saveAndPost')->assertHasNoFormErrors()->assertRedirect();
        $payable = Payable::sole();
        $this->assertSame(PayableStatus::Open, $payable->status);
        $this->assertSame(['3.33', '3.33', '3.34'], $payable->installments->pluck('original_amount')->all());
        $this->assertSame('2027-01-31', $payable->installments->last()->due_date->toDateString());
        $this->assertDatabaseCount(FinancialTransaction::class, 0);
    }

    public function test_deferred_purchase_records_one_unpaid_expense(): void
    {
        Livewire::test(CreatePurchase::class)->fillForm([
            'items' => $this->items,
            'payment' => ['mode' => 'deferred', 'due_date' => '2027-02-10'],
        ])->call('saveAndPost')->assertHasNoFormErrors();
        $this->assertSame('2027-02-10', Payable::sole()->installments->sole()->due_date->toDateString());
        $this->assertDatabaseCount(FinancialTransaction::class, 0);
        Livewire::test(ListPurchases::class)->assertSee('Em aberto');
        Livewire::test(EditPurchase::class, ['record' => StockDocument::sole()->id])
            ->assertActionHidden('generatePayable')
            ->callAction('reverse', data: ['reversal_reason' => 'Devolução'])
            ->assertHasNoActionErrors();
        $this->assertSame(PayableStatus::Cancelled, Payable::sole()->status);
    }

    public function test_draft_does_not_require_or_register_payment(): void
    {
        Livewire::test(CreatePurchase::class)
            ->assertSeeHtml('wire:submit="saveAndPost"')
            ->assertSeeHtml('wire:click="create"')
            ->fillForm(['items' => $this->items])
            ->call('create')->assertHasNoFormErrors();
        $this->assertTrue(StockDocument::sole()->isDraft());
        $this->assertDatabaseCount(StockMovement::class, 0);
        $this->assertDatabaseCount(Payable::class, 0);
    }

    public function test_explicit_choice_is_required_and_stock_only_access_cannot_post_a_bill(): void
    {
        Livewire::test(CreatePurchase::class)->fillForm(['items' => $this->items])
            ->call('saveAndPost')->assertHasErrors(['data.payment.mode']);
        $this->company->users()->updateExistingPivot(auth()->id(), [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::CreatePurchases->value],
        ]);
        Livewire::test(CreatePurchase::class)->assertSee('Salvar rascunho')->assertDontSee('Salvar e lançar compra')
            ->call('saveAndPost')->assertForbidden();
        $this->assertDatabaseCount(StockDocument::class, 0);
    }

    public function test_cross_company_payment_is_rejected_before_stock_is_committed(): void
    {
        $other = $this->createCompany();
        $account = FinancialAccount::factory()->forCompany($other)->allowNegativeBalance()->createQuietly();
        Livewire::test(CreatePurchase::class)->fillForm([
            'items' => $this->items,
            'payment' => ['mode' => 'paid', 'account_id' => $account->id, 'method' => 'pix', 'paid_at' => '2026-01-01'],
        ])->call('saveAndPost')->assertHasErrors(['data.payment.account_id']);
        $this->assertDatabaseCount(StockDocument::class, 0);
        $this->assertDatabaseCount(Payable::class, 0);
    }

    public function test_payment_failure_rolls_back_stock_and_payable(): void
    {
        $account = FinancialAccount::factory()->forCompany($this->company)->create();
        Livewire::test(CreatePurchase::class)->fillForm([
            'items' => $this->items,
            'payment' => ['mode' => 'paid', 'account_id' => $account->id, 'method' => 'pix', 'paid_at' => '2026-01-01'],
        ])->call('saveAndPost')->assertNotified('Não foi possível salvar');
        $this->assertDatabaseCount(StockDocument::class, 0);
        $this->assertDatabaseCount(StockMovement::class, 0);
        $this->assertDatabaseCount(Payable::class, 0);
    }
}
