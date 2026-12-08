<?php

namespace Tests\Feature\Stock;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\App\Resources\Purchases\Pages\EditPurchase;
use App\Filament\App\Resources\StockAdjustments\Pages\CreateStockAdjustment;
use App\Filament\App\Resources\StockAdjustments\Pages\EditStockAdjustment;
use App\Models\InventoryBalance;
use App\Models\MeasurementUnit;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StockDocumentFormsTest extends TestCase
{
    public function test_purchase_totals_update_and_the_draft_can_be_edited_without_changing_stock(): void
    {
        $company = $this->createCompany();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        [$first, $second] = Product::factory()->forCompany($company)->count(2)->create()->all();

        Livewire::test(CreatePurchase::class)
            ->assertSee('Salvar rascunho')
            ->assertSee('Detalhes opcionais')
            ->fillForm([
                'document_number' => 'NF-125',
                'items' => [
                    ['product_id' => $first->id, 'quantity' => '2', 'unit_cost' => '1.234567'],
                    ['product_id' => $second->id, 'quantity' => '3', 'unit_cost' => '0.002'],
                ],
            ])
            ->assertSee('Subtotal · R$ 2,47')
            ->assertSee('Total estimado · R$ 2,48')
            ->call('create')
            ->assertHasNoFormErrors();

        $document = StockDocument::query()->sole();
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame('NF-125', $document->document_number);

        $edit = Livewire::test(EditPurchase::class, ['record' => $document->id])
            ->assertSee('Total estimado · R$ 2,48');
        $firstItem = array_key_first($edit->get('data.items'));
        $edit->set("data.items.{$firstItem}.quantity", '3')
            ->assertSee('Total estimado · R$ 3,71')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseCount(StockMovement::class, 0);
        $this->assertDatabaseCount(InventoryBalance::class, 0);
        $this->assertSame('3.0000', $document->items()->where('product_id', $first->id)->sole()->quantity);

        $edit->callAction('post')
            ->assertSee('Total da compra · R$ 3,71')
            ->assertDontSee('Total estimado')
            ->assertDontSee('Adicionar produto');
    }

    public function test_product_search_matches_name_and_codes_and_disables_products_already_added(): void
    {
        $company = $this->createCompany();
        $product = Product::factory()->forCompany($company)->create([
            'name' => 'Conector industrial', 'sku' => 'EST-200', 'barcode' => '7893245000012',
        ]);
        $other = Product::factory()->forCompany($company)->create(['name' => 'Conector industrial reforçado']);
        Product::factory()->forCompany($company)->inactive()->create(['name' => 'Conector inativo']);
        Product::factory()->forCompany($company)->create(['name' => 'Conector sem estoque', 'tracks_stock' => false]);
        Product::factory()->create(['name' => 'Conector de outra empresa']);
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);

        $test = Livewire::test(CreatePurchase::class)->fillForm(['items' => [
            ['product_id' => (string) $product->id, 'quantity' => 1, 'unit_cost' => 2],
            ['product_id' => null, 'quantity' => 1, 'unit_cost' => 2],
        ]]);
        $repeater = $test->instance()->form->getFlatFields()['items'];
        $select = array_values($repeater->getChildSchemas())[1]->getFlatFields()['product_id'];

        $options = collect($select->getSearchResultsForJs('Conector'))->keyBy('value');
        $this->assertEqualsCanonicalizing([$product->id, $other->id], $options->keys()->all(), $options->toJson());
        $this->assertTrue($options[$product->id]['isDisabled']);
        $this->assertFalse($options[$other->id]['isDisabled']);
        foreach (['EST-200', '7893245000012'] as $code) {
            $result = $select->getSearchResultsForJs($code);
            $this->assertSame([(string) $product->id], array_column($result, 'value'));
            $this->assertStringContainsString($code, $result[0]['label']);
        }

        $secondItem = array_key_last($test->get('data.items'));
        $test->set("data.items.{$secondItem}.product_id", (string) $product->id)
            ->call('create')
            ->assertHasFormErrors();
        $this->assertDatabaseCount(StockDocument::class, 0);
    }

    public static function adjustmentTypes(): iterable
    {
        yield 'opening balance' => [StockDocumentType::OpeningBalance, '0', '2', '2', null];
        yield 'manual entry' => [StockDocumentType::ManualEntry, '3.5', '2', '5,5', null];
        yield 'manual exit' => [StockDocumentType::ManualExit, '3.5', '2', '1,5', null];
        yield 'loss above stock' => [StockDocumentType::Loss, '3.5', '4', null, 'Saldo insuficiente para lançar'];
        yield 'inventory count of zero' => [StockDocumentType::InventoryCount, '3.5', '0', '0', 'Diferença -3,5 un'];
    }

    #[DataProvider('adjustmentTypes')]
    public function test_adjustments_preview_each_type_and_keep_the_balance_until_posted(
        StockDocumentType $type,
        string $balance,
        string $quantity,
        ?string $predicted,
        ?string $message,
    ): void {
        $company = $this->createCompany();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $product = Product::factory()->forCompany($company)->create([
            'measurement_unit_id' => MeasurementUnit::factory()->create(['symbol' => 'un'])->id,
        ]);
        $stock = InventoryBalance::factory()->forProduct($product)->create(['quantity_on_hand' => $balance]);
        $item = ['product_id' => $product->id];
        $item[$type === StockDocumentType::InventoryCount ? 'counted_quantity' : 'quantity'] = $quantity;
        if (in_array($type, [StockDocumentType::OpeningBalance, StockDocumentType::ManualEntry], true)) {
            $item['unit_cost'] = '2.50';
        }

        $form = Livewire::test(CreateStockAdjustment::class)
            ->assertDontSee('Adicionar produto')
            ->set('data.type', $type->value)
            ->fillForm(['notes' => 'Conferência do estoque', 'items' => [$item]])
            ->assertSee('Saldo atual '.str_replace('.', ',', $balance).' un');

        if ($predicted === null) {
            $form->assertDontSee('Saldo previsto após lançamento');
        } else {
            $form->assertSee('Saldo previsto após lançamento '.$predicted.' un');
        }
        if ($message !== null) {
            $form->assertSee($message);
        }

        $form->call('create')->assertHasNoFormErrors();
        $document = StockDocument::query()->sole();
        $this->assertSame($type, $document->type);
        $this->assertSame(StockDocumentStatus::Draft, $document->status);
        $this->assertSame(number_format((float) $balance, 4, '.', ''), $stock->refresh()->quantity_on_hand);
        $this->assertDatabaseCount(StockMovement::class, 0);

        $edit = Livewire::test(EditStockAdjustment::class, ['record' => $document->id])
            ->assertSee('Dados do ajuste')
            ->assertSee('Saldo atual '.str_replace('.', ',', $balance).' un')
            ->call('save')
            ->assertHasNoFormErrors();

        if ($type === StockDocumentType::OpeningBalance) {
            $edit->callAction('post')
                ->assertSee('Subtotal · R$ 5,00')
                ->assertDontSee('Saldo previsto após lançamento')
                ->assertDontSee('Adicionar produto');
        }
    }

    public function test_changing_adjustment_type_keeps_the_product_and_discards_hidden_values(): void
    {
        $company = $this->createCompany();
        $this->authenticateForAppTenant($this->createCompanyUser($company), $company);
        $product = Product::factory()->forCompany($company)->create();

        $form = Livewire::test(CreateStockAdjustment::class)
            ->set('data.type', StockDocumentType::ManualEntry->value)
            ->fillForm(['items' => [['product_id' => $product->id, 'quantity' => '4']]])
            ->call('create')
            ->assertHasFormErrors(['notes' => 'required']);

        $item = array_key_first($form->get('data.items'));
        $form->assertHasErrors(["data.items.{$item}.unit_cost" => 'required'])
            ->set("data.items.{$item}.unit_cost", '2')
            ->set('data.type', StockDocumentType::InventoryCount->value)
            ->assertSee('Quantidade contada')
            ->assertDontSee('Custo unitário');

        $state = $form->get('data.items')[$item];
        $this->assertEquals($product->id, $state['product_id']);
        $this->assertNull($state['quantity'] ?? null);
        $this->assertNull($state['unit_cost'] ?? null);

        $form->set("data.items.{$item}.counted_quantity", '0')
            ->set('data.type', StockDocumentType::ManualExit->value);
        $this->assertNull($form->get('data.items')[$item]['counted_quantity'] ?? null);
    }
}
