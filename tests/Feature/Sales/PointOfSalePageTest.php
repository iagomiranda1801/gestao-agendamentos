<?php

namespace Tests\Feature\Sales;

use App\Enums\CompanyModule;
use App\Enums\PaymentMethod;
use App\Enums\SaleItemType;
use App\Filament\App\Pages\AsaasSettingsPage;
use App\Filament\App\Pages\PointOfSalePage;
use App\Filament\App\Resources\Sales\Pages\ListSales;
use App\Filament\App\Support\QuickCreateFields;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Livewire\Livewire;
use Tests\Support\CreatesFinanceFixtures;
use Tests\TestCase;

class PointOfSalePageTest extends TestCase
{
    use CreatesFinanceFixtures;

    public function test_sale_guide_advances_through_the_real_sale_and_finishes_after_a_successful_save(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['sales', 'finance', 'ai_assistant']]);
        $account = $this->createFinancialAccount($company);
        $product = Product::factory()->forCompany($company)->sellable()->create([
            'sale_price' => '39.90',
            'tracks_stock' => false,
        ]);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        $page = Livewire::withQueryParams(['guia' => 'venda-pdv'])
            ->test(PointOfSalePage::class)
            ->assertSee('Passo 1 de 4')
            ->assertSee('Adicione um item')
            ->call('addProduct', $product->id)
            ->assertSee('Passo 2 de 4')
            ->call('openPayment')
            ->assertSee('Passo 3 de 4')
            ->call('returnToCatalog')
            ->assertSee('Passo 2 de 4')
            ->call('openPayment');

        $payment = array_key_first($page->get('data.payments'));
        $page->set("data.payments.{$payment}.amount", '50.00')
            ->assertSee('Passo 3 de 4')
            ->set("data.payments.{$payment}.financial_account_id", $account->id)
            ->assertSee('Passo 4 de 4')
            ->call('save')
            ->assertHasErrors('payments')
            ->assertSet('guidedSaleId', null);
        $this->assertDatabaseEmpty('sales');

        $page->set("data.payments.{$payment}.amount", '39.90')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Guia concluído')
            ->assertSet('data.items', []);

        $sale = Sale::query()->sole();
        $page->assertSet('guidedSaleId', $sale->id)
            ->call('closeSaleGuide')
            ->assertDontSee('Guia concluído');
        $this->assertSame('39.90', $sale->paid_amount);
    }

    public function test_starting_or_closing_the_guide_preserves_an_existing_cart_and_requires_the_module(): void
    {
        $company = $this->createCompany(['enabled_modules' => ['sales', 'ai_assistant']]);
        $product = Product::factory()->forCompany($company)->sellable()->create(['tracks_stock' => false]);
        $user = $this->createCompanyUser($company);
        $this->authenticateForAppTenant($user, $company);

        $page = Livewire::test(PointOfSalePage::class)
            ->assertDontSee('Passo 1 de 4')
            ->call('addProduct', $product->id);
        $items = $page->get('data.items');
        $page->call('startSaleGuide')
            ->assertSee('Passo 2 de 4')
            ->call('closeSaleGuide')
            ->assertSet('data.items', $items)
            ->assertDontSee('Passo 2 de 4');

        $company->update(['enabled_modules' => ['sales']]);
        $this->authenticateForAppTenant($user, $company->fresh());
        Livewire::withQueryParams(['guia' => 'venda-pdv'])
            ->test(PointOfSalePage::class)
            ->assertSet('saleGuideActive', false)
            ->assertDontSee('Me guie na tela')
            ->call('startSaleGuide')
            ->assertForbidden();
    }

    public function test_admin_can_access_point_of_sale_page_when_sales_module_is_enabled(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::Stock->value,
                CompanyModule::Finance->value,
                CompanyModule::Sales->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);

        $this->authenticateForAppTenant($user, $company);

        Livewire::test(PointOfSalePage::class)
            ->assertSuccessful();
    }

    public function test_point_of_sale_page_is_forbidden_without_sales_module(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Scheduling->value,
                CompanyModule::Stock->value,
                CompanyModule::Finance->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);

        $this->authenticateForAppTenant($user, $company);

        Livewire::test(PointOfSalePage::class)
            ->assertForbidden();
    }

    public function test_admin_can_list_sales_when_sales_module_is_enabled(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Stock->value,
                CompanyModule::Finance->value,
                CompanyModule::Sales->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);
        $sale = Sale::factory()->forCompany($company)->create();

        $this->authenticateForAppTenant($user, $company);

        Livewire::test(ListSales::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$sale])
            ->assertActionVisible('fiscalSettings')
            ->assertSeeHtml(AsaasSettingsPage::fiscalSettingsUrl());

        $this->get(AsaasSettingsPage::getUrl())->assertOk()->assertSeeHtml('id="notas-fiscais"');
    }

    public function test_admin_can_complete_a_custom_sale_without_a_client_from_the_point_of_sale(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Finance->value,
                CompanyModule::Sales->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);
        $account = $this->createFinancialAccount($company);

        $this->authenticateForAppTenant($user, $company);

        Livewire::test(PointOfSalePage::class)
            ->set('data.items', [[
                'item_type' => SaleItemType::Custom->value,
                'name' => 'Honorário avulso',
                'quantity' => '1',
                'unit_price' => '150.00',
                'discount_amount' => '0.00',
            ]])
            ->set('data.payments', [[
                'amount' => '150.00',
                'fee_amount' => '0.00',
                'method' => PaymentMethod::Pix->value,
                'financial_account_id' => $account->getKey(),
                'paid_at' => now()->toDateTimeString(),
            ]])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sales', [
            'company_id' => $company->getKey(),
            'client_id' => null,
            'final_amount' => '150.00',
        ]);
    }

    public function test_admin_can_complete_a_sale_with_a_quickly_created_product(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Finance->value,
                CompanyModule::Sales->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);
        $account = $this->createFinancialAccount($company);

        $this->authenticateForAppTenant($user, $company);

        $productId = QuickCreateFields::createProduct([
            'name' => 'Cera rápida',
            'sale_price' => '45.00',
        ]);

        Livewire::test(PointOfSalePage::class)
            ->set('data.items', [[
                'item_type' => SaleItemType::Product->value,
                'product_id' => $productId,
                'quantity' => '1',
                'unit_price' => '45.00',
                'discount_amount' => '0.00',
            ]])
            ->set('data.payments', [[
                'amount' => '45.00',
                'fee_amount' => '0.00',
                'method' => PaymentMethod::Pix->value,
                'financial_account_id' => $account->getKey(),
                'paid_at' => now()->toDateTimeString(),
            ]])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sale_items', [
            'product_id' => $productId,
            'name_snapshot' => 'Cera rápida',
        ]);
    }

    public function test_point_of_sale_notifies_portuguese_validation_when_required_fields_are_missing(): void
    {
        $company = $this->createCompany([
            'enabled_modules' => [
                CompanyModule::Finance->value,
                CompanyModule::Sales->value,
            ],
        ]);
        $user = $this->createCompanyUser($company);

        $this->authenticateForAppTenant($user, $company);

        Livewire::test(PointOfSalePage::class)
            ->call('save')
            ->assertHasErrors()
            ->assertNotified('Não foi possível salvar');
    }

    public function test_catalog_searches_and_scans_only_sellable_products_from_the_active_company(): void
    {
        $company = $this->createCompany();
        $product = Product::factory()->forCompany($company)->sellable()->create([
            'name' => 'Shampoo de lavanda', 'sku' => 'LV-300', 'barcode' => '789001', 'sale_price' => '39.90',
            'tracks_stock' => false, 'image_path' => "products/{$company->id}/shampoo.webp",
        ]);
        Product::factory()->forCompany($this->createCompany())->sellable()
            ->create(['name' => 'Shampoo da outra empresa', 'barcode' => '789001']);
        Product::factory()->forCompany($company)->consumable()->create(['name' => 'Shampoo de uso interno']);
        Product::factory()->forCompany($company)->sellable()->inactive()->create(['name' => 'Shampoo inativo']);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        $page = Livewire::test(PointOfSalePage::class)
            ->set('search', 'shampoo')
            ->assertSee('Shampoo de lavanda')
            ->assertSeeHtml('src="'.$product->imageUrl().'"')
            ->assertDontSee('Shampoo da outra empresa')
            ->assertDontSee('Shampoo de uso interno')
            ->assertDontSee('Shampoo inativo')
            ->call('scanProduct', 'LV')
            ->assertSet('search', 'LV')
            ->assertSet('data.items', [])
            ->call('scanProduct', 'LV-300')
            ->assertSet('search', '')
            ->assertDispatched('pos-focus-search')
            ->call('scanProduct', '789001')
            ->assertSet('search', '')
            ->assertSee('R$ 79,80');
        $items = $page->get('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('2', array_values($items)[0]['quantity']);
        $this->assertSame($product->id, array_values($items)[0]['product_id']);

        $collision = Product::factory()->forCompany($company)->sellable()->create(['sku' => '789001']);
        $page->call('scanProduct', '789001')
            ->assertSet('search', '789001')
            ->assertSet('data.items', $items)
            ->assertSee($collision->name);

        $key = array_key_first($items);
        $page->set("data.items.{$key}.discount_amount", '5.00')
            ->call('addProduct', $product->id)
            ->assertSet("data.items.{$key}.quantity", '2');
        $this->assertCount(2, $page->get('data.items'));
    }

    public function test_catalog_is_paginated_and_resets_to_the_first_page_when_searching(): void
    {
        $company = $this->createCompany();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        Product::factory()->forCompany($company)->sellable()->count(24)
            ->sequence(fn (Sequence $sequence): array => ['name' => 'Acessório '.($sequence->index + 1), 'sku' => null])
            ->create();
        Product::factory()->forCompany($company)->sellable()->create(['name' => 'Z Shampoo']);

        Livewire::test(PointOfSalePage::class)
            ->assertSee('Acessório')
            ->assertDontSee('Z Shampoo')
            ->assertSee('Página 1')
            ->assertSeeHtml('aria-label="Página anterior"')
            ->assertSeeHtml('aria-label="Próxima página"')
            ->assertDontSee('pagination.previous')
            ->assertDontSee('pagination.next')
            ->call('nextPage', 'catalogPage')
            ->assertSee('Z Shampoo')
            ->assertDontSee('Acessório')
            ->assertSee('Página 2')
            ->call('previousPage', 'catalogPage')
            ->assertSee('Página 1')
            ->call('nextPage', 'catalogPage')
            ->set('search', 'Acessório')
            ->assertSee('Acessório')
            ->assertDontSee('Z Shampoo')
            ->assertDontSeeHtml('aria-label="Paginação do catálogo"');
    }

    public function test_cart_totals_match_checkout_with_fractional_quantities_services_and_custom_items(): void
    {
        $company = $this->createCompany();
        $account = $this->createFinancialAccount($company);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $product = Product::factory()->forCompany($company)->sellable()->create([
            'name' => 'Óleo para cabelo', 'sale_price' => '10.01', 'tracks_stock' => false,
        ]);
        $service = Service::factory()->forCompany($company)->sellable()->create(['name' => 'Escova', 'price' => '35']);

        $page = Livewire::test(PointOfSalePage::class)->call('addProduct', $product->id);
        $key = array_key_first($page->get('data.items'));
        $page->call('changeQuantity', $key, 1)
            ->assertSet("data.items.{$key}.quantity", '2')
            ->set("data.items.{$key}.quantity", '1,25')
            ->assertSee('R$ 12,51')
            ->call('selectCatalog', 'services')
            ->assertSee('Escova')
            ->call('addService', $service->id)
            ->callAction('addCustomItem', data: ['name' => 'Acessório avulso', 'quantity' => '1', 'unit_price' => '5'])
            ->assertHasNoActionErrors()
            ->assertSee('R$ 52,51')
            ->call('openPayment')
            ->assertSet('paymentOpen', true)
            ->assertSee('Finalizar venda')
            ->set('data.payments', [[
                'amount' => '52.51',
                'method' => PaymentMethod::Pix->value,
                'financial_account_id' => $account->id,
                'paid_at' => now()->toDateTimeString(),
            ]])
            ->call('returnToCatalog')
            ->assertSet('paymentOpen', false)
            ->assertSet('data.payments.0.amount', '52.51')
            ->call('openPayment')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('data.items', [])
            ->assertSet('paymentOpen', false)
            ->assertDispatched('pos-focus-search');

        $sale = Sale::query()->sole();
        $this->assertSame('52.51', $sale->final_amount);
        $this->assertCount(3, $sale->items);
        $this->assertSame('1.2500', (string) $sale->items->firstWhere('product_id', $product->id)->quantity);
    }

    public function test_out_of_stock_items_and_cross_company_actions_are_rejected_and_failed_checkout_keeps_the_cart(): void
    {
        $company = $this->createCompany();
        $account = $this->createFinancialAccount($company);
        $empty = Product::factory()->forCompany($company)->sellable()->create(['name' => 'Condicionador esgotado']);
        $product = Product::factory()->forCompany($company)->sellable()->create(['name' => 'Máscara', 'sale_price' => '10']);
        InventoryBalance::factory()->forProduct($product)->create(['quantity_on_hand' => '2']);
        $otherCompany = $this->createCompany();
        $otherProduct = Product::factory()->forCompany($otherCompany)->sellable()->create();
        $otherService = Service::factory()->forCompany($otherCompany)->sellable()->create();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        $page = Livewire::test(PointOfSalePage::class)
            ->assertSee('Sem estoque')
            ->call('addProduct', $empty->id)
            ->assertSee('Este produto está sem estoque.')
            ->call('addProduct', $otherProduct->id)
            ->assertSee('Este produto não está disponível para venda.')
            ->call('addService', $otherService->id)
            ->assertSee('Este serviço não está disponível para venda.')
            ->assertSet('data.items', [])
            ->call('addProduct', $product->id);
        $key = array_key_first($page->get('data.items'));

        $page->set("data.items.{$key}.quantity", '3')
            ->assertSee('Saldo insuficiente.')
            ->call('openPayment')
            ->set('data.payments', [[
                'amount' => '30',
                'method' => PaymentMethod::Pix->value,
                'financial_account_id' => $account->id,
                'paid_at' => now()->toDateTimeString(),
            ]])
            ->call('save')
            ->assertHasErrors('items')
            ->assertSet("data.items.{$key}.quantity", '3')
            ->assertSet('data.payments.0.amount', '30')
            ->assertSet('paymentOpen', true);
        $this->assertDatabaseEmpty('sales');

        $page->call('removeItem', $key)->assertSet('data.items', []);
    }
}
