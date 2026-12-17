<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Enums\PayableStatus;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\Admin\Resources\Companies\Pages\ListCompanies;
use App\Filament\App\Pages\OperationsAssistantPage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Pages\UsageGuidesPage;
use App\Filament\App\Resources\ExpenseCategories\Pages\CreateExpenseCategory;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\App\Resources\Purchases\Pages\EditPurchase;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Models\Payable;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\UsageGuideProgress;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\CreatesFinanceFixtures;
use Tests\TestCase;

class UsageGuidesTest extends TestCase
{
    use CreatesFinanceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function store(): Company
    {
        $company = $this->createCompany([
            'business_profile' => CompanyProfile::Store,
            'enabled_modules' => ['stock', 'finance', 'sales', 'usage_guides'],
        ]);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        return $company;
    }

    public function test_admin_releases_guides_independently_and_can_see_usage(): void
    {
        $this->assertNotContains(CompanyModule::UsageGuides, CompanyModule::billingPreset('complete'));
        $this->assertNotContains(CompanyModule::UsageGuides, CompanyProfile::Store->defaultModules());
        $company = $this->createCompany(['enabled_modules' => ['stock', 'ai_assistant']]);
        $operator = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($operator, $company);
        Livewire::test(UsageGuidesPage::class)->assertForbidden();
        Livewire::withQueryParams(['guia' => 'nova-compra'])->test(CreatePurchase::class)
            ->assertSet('guideStep', null)->assertDontSee('Me guie na tela')->call('startGuide')->assertForbidden();

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel('admin');
        Livewire::test(EditCompany::class, ['record' => $company->id])
            ->assertSee('Guias de Uso')
            ->fillForm(['enabled_modules' => ['stock', 'usage_guides']])
            ->call('save')->assertHasNoErrors();

        $this->authenticateForAppTenant($operator, $company->refresh());
        Livewire::test(OperationsAssistantPage::class)->assertForbidden();
        Livewire::test(UsageGuidesPage::class)->assertSee('Cadastrar uma compra')->assertDontSee('Registrar uma despesa');
        Livewire::test(CreatePurchase::class)->call('startGuide')->call('closeGuide')->assertSet('guideStep', null);

        $this->actingAs($admin);
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel('admin');
        Livewire::test(ListCompanies::class)->assertSee('0 / 1');
    }

    public function test_store_search_filters_guides_and_respects_permissions(): void
    {
        $company = $this->store();
        Livewire::test(UsageGuidesPage::class)
            ->assertSee('Guias concluídos · 0 de 5')->assertSee('Vender no PDV')
            ->assertSee('Cadastrar cliente')->assertSee('Criar uma categoria de despesa')
            ->assertDontSee('Criar um agendamento')->assertDontSee('campanha de WhatsApp')
            ->set('search', 'Como lançar uma despesa?')
            ->assertSee('Registrar uma despesa')->assertDontSee('Cadastrar uma compra')
            ->set('search', 'xyz')->assertSee('Nenhum guia encontrado');
        $company->users()->updateExistingPivot(auth()->id(), [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::SellAtPos->value],
        ]);
        $this->authenticateForAppTenant(auth()->user(), $company);
        Livewire::test(UsageGuidesPage::class)->assertSee('Guias concluídos · 0 de 1')->assertDontSee('Registrar uma despesa');
        Livewire::withQueryParams(['guia' => 'nova-despesa'])->test(RegisterExpensePage::class)->assertForbidden();
    }

    public function test_purchase_guide_finishes_on_direct_post_with_a_linked_bill(): void
    {
        $company = $this->store();
        $product = Product::factory()->forCompany($company)->create();
        Livewire::withQueryParams(['guia' => 'nova-compra'])->test(CreatePurchase::class)
            ->assertSee('Salvar e lançar compra')
            ->fillForm([
                'items' => [['product_id' => $product->id, 'quantity' => '10', 'unit_cost' => '20']],
                'payment' => ['mode' => 'deferred', 'due_date' => '2027-01-15'],
            ])->call('saveAndPost')->assertHasNoErrors();

        $this->assertTrue(StockDocument::sole()->isPosted());
        $this->assertSame(Payable::sole()->stock_document_id, StockDocument::sole()->id);
        $this->assertNotNull(UsageGuideProgress::sole()->completed_at);
    }

    public function test_purchase_guide_continues_after_draft_and_only_completes_on_post(): void
    {
        $company = $this->store();
        $product = Product::factory()->forCompany($company)->create();
        $page = Livewire::withQueryParams(['guia' => 'nova-compra'])->test(CreatePurchase::class)
            ->assertSee('Passo 1 de 8')->assertSeeHtml('id="purchase-supplier"')
            ->call('advanceGuide')->call('previousGuideStep')->assertSet('guideStep', 1)
            ->call('advanceGuide')->call('advanceGuide')->assertSee('Adicione os produtos')
            ->fillForm(['items' => [['product_id' => $product->id, 'quantity' => '10', 'unit_cost' => '20']]])
            ->call('advanceGuide')->call('advanceGuide')->assertSee('Confira o total estimado')
            ->call('advanceGuide')->assertSee('Passo 6 de 8');
        $this->assertDatabaseEmpty('stock_documents');
        $page->call('create')->assertHasNoErrors();
        $purchase = StockDocument::sole();
        $page->assertRedirect(PurchaseResource::getUrl('edit', ['record' => $purchase, 'guia' => 'nova-compra']));
        $this->assertTrue($purchase->isDraft());
        $this->assertNull(UsageGuideProgress::sole()->completed_at);
        $this->assertDatabaseEmpty('stock_movements');
        Livewire::withQueryParams(['guia' => 'nova-compra'])->test(EditPurchase::class, ['record' => $purchase->id])
            ->assertSee('Passo 7 de 8')->assertSeeHtml('id="purchase-post"')
            ->callAction('post')->assertHasNoActionErrors()->assertSee('Passo 8 de 8')
            ->assertSee('Evite registrar a mesma compra')->assertActionVisible('generatePayable');
        $this->assertTrue($purchase->refresh()->isPosted());
        $this->assertNotNull(UsageGuideProgress::sole()->completed_at);
        $this->assertDatabaseEmpty('payables');
    }

    public function test_assistant_opens_new_guides_locally_and_revoking_guides_keeps_forms_available(): void
    {
        $company = $this->store();
        $company->update(['enabled_modules' => [...$company->enabled_modules, 'ai_assistant']]);
        $this->authenticateForAppTenant(auth()->user(), $company->refresh());
        Http::fake();

        foreach ([UsageGuide::Purchase, UsageGuide::ExpenseCategory, UsageGuide::Expense] as $guide) {
            $this->assertTrue($guide->allowed(), $guide->value);
            Livewire::test(OperationsAssistantPage::class)->assertSuccessful()
                ->set('requestText', 'Como posso '.$guide->title().'?')
                ->call('prepare')->assertHasNoErrors()->assertRedirect($guide->url());
        }

        $page = Livewire::test(RegisterExpensePage::class)->call('startGuide')
            ->set('data.description', 'Energia')->assertSet('guideStep', 1);
        $company->update(['enabled_modules' => ['stock', 'finance', 'sales', 'ai_assistant']]);
        $page->call('$refresh')->assertSet('guideStep', null)
            ->assertSet('data.description', 'Energia')->assertDontSee('Me guie na tela');
        Livewire::test(UsageGuidesPage::class)->assertForbidden();
        Livewire::test(OperationsAssistantPage::class)->assertDontSee('Me guie na tela')
            ->set('requestText', 'Como registrar uma despesa?')->call('prepare')
            ->assertHasErrors('requestText');
        Http::assertNothingSent();
    }

    public function test_category_validation_completion_replay_and_progress_isolation(): void
    {
        $company = $this->store();
        Livewire::test(CreateExpenseCategory::class)
            ->call('startGuide')->assertSee('Passo 1 de 5')
            ->call('advanceGuide')->assertHasErrors('data.name')->assertSet('guideStep', 1)
            ->fillForm(['name' => 'Energia elétrica', 'type' => 'operational'])
            ->call('advanceGuide')->call('advanceGuide')->call('advanceGuide')->call('advanceGuide')
            ->assertSee('Passo 5 de 5')->call('create')->assertHasNoErrors();
        $this->assertDatabaseHas('expense_categories', ['company_id' => $company->id, 'name' => 'Energia elétrica']);
        $this->assertDatabaseEmpty('payables');
        Livewire::test(UsageGuidesPage::class)->assertSee('Guias concluídos · 1 de 5')->assertSee('Repetir guia');
        Livewire::test(CreateExpenseCategory::class)->call('startGuide')->call('closeGuide');
        $this->assertNotNull(UsageGuideProgress::sole()->completed_at);
        $user = auth()->user();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        Livewire::test(UsageGuidesPage::class)->assertDontSee('Repetir guia');
        $other = $this->store();
        $other->users()->attach($user, ['role' => 'company_admin', 'is_active' => true]);
        $this->authenticateForAppTenant($user, $other);
        Livewire::test(UsageGuidesPage::class)->assertDontSee('Repetir guia');
    }

    public function test_expense_guide_supports_open_and_paid_expenses(): void
    {
        $company = $this->store();
        $category = $this->createOperationalCategory($company);
        $account = $this->createFinancialAccount($company, ['allow_negative_balance' => true]);
        foreach ([false, true] as $paid) {
            $page = Livewire::withQueryParams(['guia' => 'nova-despesa'])->test(RegisterExpensePage::class)
                ->assertSee('Passo 1 de 7')
                ->fillForm(['description' => 'Energia', 'expense_category_id' => $category->id, 'total_amount' => '120.00'])
                ->call('advanceGuide')->call('advanceGuide')->call('advanceGuide')->call('advanceGuide')
                ->assertSee('A despesa já foi paga?')->set('data.paid_now', $paid)->call('advanceGuide');
            if ($paid) {
                $page->assertSee('Informe os dados do pagamento')->set('data.financial_account_id', $account->id);
            } else {
                $page->assertSee('Confira o vencimento');
            }
            $page->call('advanceGuide')->assertSee('Passo 7 de 7')
                ->call('save')->assertHasNoErrors()->assertSet('guideStep', null);
            $this->assertSame($paid ? PayableStatus::Paid : PayableStatus::Open, Payable::latest('id')->first()->status);
            $this->assertNotNull(UsageGuideProgress::sole()->completed_at);
        }

        $this->assertDatabaseCount('payables', 2);
        Http::assertNothingSent();
    }
}
