<?php

namespace Tests\Feature\Company;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyProfile;
use App\Filament\Admin\Resources\Companies\Pages\EditCompany;
use App\Filament\App\Pages\OperationsAssistantPage;
use App\Filament\App\Pages\PointOfSalePage;
use App\Filament\App\Pages\WhatsAppAutomationsPage;
use App\Filament\App\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Filament\App\Resources\Products\Pages\CreateProduct;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\App\Resources\WhatsAppCampaigns\Pages\CreateWhatsAppCampaign;
use App\Livewire\Signup\CompanySignupWizard;
use App\Models\Client;
use App\Models\Company;
use App\Models\MeasurementUnit;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Support\Segment;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OperationsAssistantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function test_cashier_can_open_the_sale_guide_from_the_assistant_without_ai_credentials(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['sales', 'ai_assistant', 'usage_guides']]);
        $cashier = $this->createCompanyUser($company);
        $company->users()->updateExistingPivot($cashier->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::SellAtPos->value],
        ]);
        $this->authenticateForAppTenant($cashier, $company);

        Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Me guie na tela')
            ->assertSee('Aprender a vender no PDV')
            ->assertSeeHtml('href="'.PointOfSalePage::saleGuideUrl().'"')
            ->assertDontSee('Cadastrar cliente');
    }

    public function test_free_text_opens_the_sale_guide_only_when_the_user_can_sell_at_pos(): void
    {
        $company = $this->companyWithAssistant(['scheduling', 'sales', 'usage_guides']);
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        Http::fake();

        Livewire::test(OperationsAssistantPage::class)
            ->set('requestText', 'Me ensina a fazer uma venda no PDV')
            ->call('prepare')
            ->assertRedirect(PointOfSalePage::saleGuideUrl());

        $company->update(['enabled_modules' => ['scheduling', 'ai_assistant', 'usage_guides']]);
        $this->authenticateForAppTenant($user, $company->fresh());
        Livewire::test(OperationsAssistantPage::class)
            ->assertDontSee('Aprender a vender no PDV')
            ->set('requestText', 'Como faço uma venda no ponto de venda?')
            ->call('prepare')
            ->assertSee('O guia de venda está disponível para usuários com acesso ao PDV.');
        Http::assertNothingSent();
    }

    public function test_platform_admin_can_release_the_module_for_a_single_company(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling']]);
        $other = $this->createCompany(['enabled_modules' => ['scheduling']]);
        $operator = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($operator, $company);
        Livewire::test(OperationsAssistantPage::class)->assertForbidden();

        $this->actingAs($this->createSuperAdmin());
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel('admin');
        Livewire::test(EditCompany::class, ['record' => $company->getKey()])
            ->fillForm(['enabled_modules' => ['scheduling', 'ai_assistant']])
            ->call('save')
            ->assertHasNoErrors();

        $this->authenticateForAppTenant($operator, $company->refresh());
        Livewire::test(OperationsAssistantPage::class)->assertSee('Configure o provedor');
        $this->assertSame(['scheduling'], $other->refresh()->enabled_modules);
        $this->assertNotContains(CompanyModule::AiAssistant, CompanyModule::billingPreset('complete'));
    }

    public function test_appointment_guide_opens_without_an_ai_key_and_respects_create_permissions(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling', 'ai_assistant', 'usage_guides']]);
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);
        Http::fake();

        Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Aprender a agendar')
            ->assertSeeHtml('href="'.CreateAppointment::appointmentGuideUrl().'"')
            ->set('requestText', 'Me ensina a fazer um agendamento.')
            ->call('prepare')
            ->assertRedirect(CreateAppointment::appointmentGuideUrl());

        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ViewAppointments->value, CompanyPermission::CreateClients->value],
        ]);
        $this->authenticateForAppTenant($user, $company);

        Livewire::test(OperationsAssistantPage::class)
            ->assertDontSee('Aprender a agendar')
            ->set('requestText', 'Como agendar um horário?')
            ->call('prepare')
            ->assertHasErrors('requestText');
        Livewire::withQueryParams(['guia' => 'novo-agendamento'])->test(CreateAppointment::class)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_campaign_guide_opens_without_ai_credentials_and_requires_campaign_creation_permission(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['marketing', 'ai_assistant', 'usage_guides']]);
        $user = $this->createCompanyUser($company);
        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ManageCampaigns->value],
        ]);
        $this->authenticateForAppTenant($user, $company);
        Http::fake();

        Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Aprender a criar campanha')
            ->assertSeeHtml('href="'.CreateWhatsAppCampaign::campaignGuideUrl().'"')
            ->set('requestText', 'Como agendar uma campanha de WhatsApp?')
            ->call('prepare')
            ->assertRedirect(CreateWhatsAppCampaign::campaignGuideUrl());

        $company->users()->updateExistingPivot($user->id, [
            'permissions' => [CompanyPermission::SendCampaigns->value, CompanyPermission::CreateClients->value],
        ]);
        $this->authenticateForAppTenant($user, $company);

        Livewire::test(OperationsAssistantPage::class)
            ->assertDontSee('Aprender a criar campanha')
            ->set('requestText', 'Me ensina a criar uma campanha de marketing.')
            ->call('prepare')
            ->assertHasErrors('requestText');
        Livewire::withQueryParams(['guia' => 'campanha-whatsapp'])->test(CreateWhatsAppCampaign::class)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_automation_guide_opens_without_ai_credentials_and_requires_the_permission_to_edit(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['marketing', 'ai_assistant', 'usage_guides']]);
        $user = $this->createCompanyUser($company);
        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::ManageAutomations->value, CompanyPermission::ManageCampaigns->value],
        ]);
        $this->authenticateForAppTenant($user, $company);
        Http::fake();

        Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Aprender a configurar automações')
            ->assertSeeHtml('href="'.WhatsAppAutomationsPage::automationGuideUrl().'"')
            ->set('requestText', 'Como configurar uma automação de marketing no WhatsApp?')
            ->call('prepare')
            ->assertRedirect(WhatsAppAutomationsPage::automationGuideUrl());

        Livewire::test(OperationsAssistantPage::class)
            ->set('requestText', 'Como criar uma campanha de aniversário?')
            ->call('prepare')
            ->assertRedirect(CreateWhatsAppCampaign::campaignGuideUrl());

        $company->users()->updateExistingPivot($user->id, [
            'permissions' => [CompanyPermission::ManageCampaigns->value],
        ]);
        $this->authenticateForAppTenant($user, $company);

        Livewire::test(OperationsAssistantPage::class)
            ->assertDontSee('Aprender a configurar automações')
            ->set('requestText', 'Como configurar a mensagem de aniversário?')
            ->call('prepare')
            ->assertHasErrors('requestText');
        Livewire::withQueryParams(['guia' => 'automacoes-whatsapp'])
            ->test(WhatsAppAutomationsPage::class)
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_client_guide_opens_without_ai_credentials_and_requires_the_permission_to_create(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['scheduling', 'ai_assistant', 'usage_guides']]);
        $user = $this->createCompanyUser($company);
        $company->users()->updateExistingPivot($user->id, [
            'access_version' => CompanyPermission::ACCESS_VERSION,
            'permissions' => [CompanyPermission::CreateClients->value],
        ]);
        $this->authenticateForAppTenant($user, $company);
        Http::fake();

        Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Aprender a cadastrar cliente')
            ->assertSeeHtml('href="'.CreateClient::clientGuideUrl().'"')
            ->set('requestText', 'Como cadastrar um cliente para receber mensagens de aniversário?')
            ->call('prepare')
            ->assertRedirect(CreateClient::clientGuideUrl());

        $company->users()->updateExistingPivot($user->id, ['permissions' => [CompanyPermission::ViewClients->value]]);
        $this->authenticateForAppTenant($user, $company);
        Livewire::test(OperationsAssistantPage::class)->assertForbidden();
        Livewire::withQueryParams(['guia' => 'novo-cliente'])->test(CreateClient::class)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_public_signup_cannot_request_the_pilot_module(): void
    {
        Livewire::test(CompanySignupWizard::class)
            ->set('companyName', 'Empresa Piloto')
            ->set('companySlug', 'empresa-piloto')
            ->call('goToModulesStep')
            ->assertDontSee('Assistente IA')
            ->assertDontSee('Guias de Uso')
            ->assertDontSee('Transcrição de Áudio')
            ->set('selectedModules', ['scheduling', 'ai_assistant', 'usage_guides', 'audio_transcription'])
            ->call('goToAdminStep')
            ->assertHasErrors(['selectedModules.1', 'selectedModules.2', 'selectedModules.3']);
    }

    public function test_salon_uses_its_configured_key_and_reviews_the_client_form_before_saving(): void
    {
        $company = $this->companyWithAssistant(['scheduling'], CompanyProfile::Salon);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        Filament::setCurrentPanel(Segment::panelId('salon'));
        $this->fakeAssistant(null, ['name' => 'Ana Ribeiro', 'phone' => '11910002000', 'email' => 'ana@example.test', 'company_id' => 1000]);

        $page = Livewire::test(OperationsAssistantPage::class)
            ->assertSee('Cadastrar cliente')
            ->assertDontSee('Cadastrar produto')
            ->assertDontSee('Lançar compra')
            ->assertDontSee('test-operations-key')
            ->call('chooseAction', 'client')
            ->set('requestText', 'Cadastra Ana Ribeiro, WhatsApp 11910002000, e-mail ana@example.test')
            ->call('prepare')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('clients', ['name' => 'Ana Ribeiro']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-operations-key')
            && $request['model'] === 'test-model'
            && str_contains($request['messages'][0]['content'], 'A ação client já foi selecionada'));
        $token = $this->draftToken();
        $page->assertRedirect(CreateClient::getUrl(['assistant' => $token]));

        Livewire::withQueryParams(['assistant' => $token])
            ->test(CreateClient::class)
            ->assertFormSet(['name' => 'Ana Ribeiro', 'phone' => '11910002000', 'email' => 'ana@example.test'])
            ->fillForm(['name' => 'Ana Ribeiro da Silva'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('clients', ['company_id' => $company->getKey(), 'name' => 'Ana Ribeiro da Silva']);
        $this->assertNull(session()->get("assistant_drafts.{$token}"));
    }

    public function test_client_shortcut_opens_review_for_an_uppercase_name_and_whatsapp_request(): void
    {
        $company = $this->companyWithAssistant(['scheduling', 'stock'], CompanyProfile::Salon);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        Filament::setCurrentPanel(Segment::panelId('salon'));
        Http::fake();

        $page = Livewire::test(OperationsAssistantPage::class)
            ->call('chooseAction', 'client')
            ->set('requestText', 'CRIA O CLIENTE ANA DE TESTE, COM WHATSAPP 0090000-0000')
            ->call('prepare')
            ->assertHasNoErrors();

        Http::assertNothingSent();
        $this->assertDatabaseMissing('clients', ['name' => 'ANA DE TESTE']);
        $token = $this->draftToken();
        $page->assertRedirect(CreateClient::getUrl(['assistant' => $token]));

        Livewire::withQueryParams(['assistant' => $token])
            ->test(CreateClient::class)
            ->assertFormSet(['name' => 'ANA DE TESTE', 'phone' => '00900000000']);
    }

    public function test_product_and_purchase_use_the_regular_stock_forms(): void
    {
        $company = $this->companyWithAssistant(['stock']);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $unit = MeasurementUnit::factory()->create(['name' => 'Unidade', 'symbol' => 'un']);
        $supplier = Supplier::factory()->forCompany($company)->active()->create(['name' => 'Bela Distribuidora']);
        $this->fakeAssistant('product', ['name' => 'Shampoo 300 ml', 'type' => 'sale', 'unit' => 'un', 'sale_price' => '39.90']);

        Livewire::test(OperationsAssistantPage::class)
            ->call('chooseAction', 'product')
            ->set('requestText', 'Cadastrar shampoo de 300 ml para venda a 39,90 por unidade')
            ->call('prepare')
            ->assertHasNoErrors();

        Livewire::withQueryParams(['assistant' => $this->draftToken()])
            ->test(CreateProduct::class)
            ->assertFormSet(['name' => 'Shampoo 300 ml', 'measurement_unit_id' => $unit->getKey()])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('name', 'Shampoo 300 ml')->sole();
        $this->fakeAssistant('purchase', [
            'supplier' => 'Bela Distribuidora',
            'items' => [['product' => 'Shampoo 300 ml', 'unit' => 'un', 'quantity' => '12', 'unit_cost' => '18']],
        ]);

        Livewire::test(OperationsAssistantPage::class)
            ->call('chooseAction', 'purchase')
            ->set('requestText', 'Lançar compra de 12 shampoos da Bela Distribuidora, 18 reais a unidade')
            ->call('prepare')
            ->assertHasNoErrors();

        $this->assertDatabaseEmpty('stock_documents');
        Livewire::withQueryParams(['assistant' => $this->draftToken()])
            ->test(CreatePurchase::class)
            ->assertFormSet(fn (array $state): array => [
                'supplier_id' => $supplier->getKey(),
                'items' => array_combine(array_keys($state['items']), [[
                    'product_id' => $product->getKey(), 'quantity' => '12', 'unit_cost' => '18',
                ]]),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $purchase = StockDocument::query()->sole();
        $this->assertTrue($purchase->isDraft());
        $this->assertSame($company->getKey(), $purchase->company_id);
        $this->assertDatabaseEmpty('stock_movements');
    }

    public function test_action_without_stock_and_prefill_for_another_company_are_rejected(): void
    {
        $company = $this->companyWithAssistant(['scheduling']);
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);

        Livewire::test(OperationsAssistantPage::class)->call('chooseAction', 'purchase')->assertForbidden();
        Http::assertNothingSent();

        $this->fakeAssistant('purchase', ['items' => [['product' => 'Item de outra empresa']]]);
        Livewire::test(OperationsAssistantPage::class)
            ->set('requestText', 'Lançar compra')
            ->call('prepare')
            ->assertHasErrors('requestText');
        $this->assertSame([], session()->get('assistant_drafts', []));

        $this->fakeAssistant('client', ['name' => 'Pessoa de outra empresa']);
        Livewire::test(OperationsAssistantPage::class)
            ->set('requestText', 'Cadastrar Pessoa de outra empresa')
            ->call('prepare')
            ->assertHasNoErrors();

        $other = $this->companyWithAssistant(['scheduling']);
        $other->users()->attach($user, ['role' => 'company_admin', 'is_active' => true]);
        Filament::setTenant($other, isQuiet: true);
        Livewire::withQueryParams(['assistant' => $this->draftToken()])
            ->test(CreateClient::class)
            ->assertFormSet(['name' => null]);
        $this->assertSame(0, Client::query()->count());
    }

    private function companyWithAssistant(array $modules, CompanyProfile $profile = CompanyProfile::Custom): Company
    {
        $company = $this->createCompany([
            'business_profile' => $profile,
            'enabled_modules' => [...$modules, 'ai_assistant'],
        ]);
        $company->schedulingSetting()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'test-model',
            'ai_api_key' => 'test-operations-key',
        ]);

        return $company;
    }

    private function fakeAssistant(?string $action, array $data): void
    {
        $response = $action === null ? ['data' => $data] : ['action' => $action, 'data' => $data];

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode($response)]]],
        ])]);
    }

    private function draftToken(): string
    {
        return array_key_last(session()->get('assistant_drafts', []));
    }
}
