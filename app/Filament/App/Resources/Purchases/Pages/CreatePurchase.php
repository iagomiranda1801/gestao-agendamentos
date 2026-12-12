<?php

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Enums\StockDocumentType;
use App\Filament\App\Concerns\FillsFromOperationsAssistant;
use App\Filament\App\Concerns\HasFormGuide;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Services\Stock\StockDocumentService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class CreatePurchase extends CreateRecord
{
    use FillsFromOperationsAssistant;
    use HasFormGuide;

    protected static string $resource = PurchaseResource::class;

    public const GUIDE = UsageGuide::Purchase;

    protected string $view = 'filament.app.pages.guided-form';

    public const GUIDE_STEP_COUNT = 8;

    protected function guideSteps(): array
    {
        return [
            ['purchase-supplier', 'Escolha o fornecedor', 'Pesquise quem vendeu os produtos para a loja. Se o fornecedor ainda não estiver cadastrado, você pode continuar sem selecioná-lo.'],
            ['purchase-date', 'Confira a data da compra', 'Informe quando a compra ocorreu. Se necessário, ajuste a data e o horário.', ['data.occurred_at' => 'required']],
            ['purchase-items', 'Adicione os produtos', 'Busque pelo nome, SKU ou código de barras. Use Adicionar produto para incluir outros itens com controle de estoque.', [
                'data.items' => 'required|array|min:1',
                'data.items.*.product_id' => 'required',
            ]],
            ['purchase-items', 'Informe quantidade e custo unitário', 'Se comprou 10 camisetas por R$ 200, informe 10 na quantidade e R$ 20 no custo de cada unidade.', [
                'data.items.*.quantity' => 'required|numeric|gt:0',
                'data.items.*.unit_cost' => 'required|numeric|min:0',
            ]],
            ['purchase-total', 'Confira o total estimado', 'Compare a soma dos subtotais com o documento do fornecedor. Em Detalhes opcionais você pode informar o número da nota.'],
            ['guide-submit', 'Salve o rascunho', 'Clique em Salvar rascunho. O estoque só será atualizado depois que você confirmar o lançamento na próxima tela.'],
        ];
    }

    public function canCreateAnother(): bool
    {
        return $this->guideStep === null && parent::canCreateAnother();
    }

    protected function getRedirectUrl(): string
    {
        return $this->guideStep !== null
            ? $this->getResourceUrl('edit', ['guia' => self::GUIDE->value])
            : parent::getRedirectUrl();
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Salvar rascunho')->extraAttributes(['id' => 'guide-submit']);
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        $items = $data['items'] ?? [];
        unset($data['items']);

        return app(StockDocumentService::class)->createDraft(
            $company,
            StockDocumentType::Purchase,
            $data,
            $items,
            auth()->user(),
        );
    }
}
