<?php

namespace App\Filament\App\Resources\ExpenseCategories\Pages;

use App\Filament\App\Concerns\HasFormGuide;
use App\Filament\App\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Services\Financial\ExpenseCategoryService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class CreateExpenseCategory extends CreateRecord
{
    use HasFormGuide;

    public const GUIDE = UsageGuide::ExpenseCategory;

    protected string $view = 'filament.app.pages.guided-form';

    protected function guideSteps(): array
    {
        return [
            ['category-name', 'Dê um nome à categoria', 'Use um nome fácil de reconhecer, como Energia elétrica. O código é opcional e deve ser único na empresa.', ['data.name' => 'required']],
            ['category-type', 'Escolha o tipo de gasto', 'Use Operacional para a rotina da loja, Administrativa para o escritório ou Marketing para divulgação. Há também tipos para pessoal, tributos, custos financeiros e compras de estoque.', ['data.type' => 'required']],
            ['category-parent', 'Organize as subcategorias', 'Para agrupar Energia elétrica em Instalações, escolha Instalações como categoria pai. Deixe em branco para criar uma categoria principal.'],
            ['category-result', 'Confira o resultado gerencial', 'Ative a opção para considerar os gastos no resultado gerencial. O sistema exclui compras de estoque desse cálculo. Mantenha a categoria ativa para usá-la em novas despesas.'],
            ['guide-submit', 'Revise e crie a categoria', 'Confira o nome, o tipo e a categoria pai. Clique em Criar para salvar. Criar a categoria não registra uma despesa.'],
        ];
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->extraAttributes(['id' => 'guide-submit']);
    }

    protected function afterCreate(): void
    {
        $this->finishGuide();
    }

    protected static string $resource = ExpenseCategoryResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return app(ExpenseCategoryService::class)->create($company, $data);
    }
}
