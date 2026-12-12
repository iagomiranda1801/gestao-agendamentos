<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\PaymentMethod;
use App\Filament\App\Concerns\FillsFromOperationsAssistant;
use App\Filament\App\Concerns\HasFormGuide;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\Supplier;
use App\Services\Financial\PayableService;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class RegisterExpensePage extends Page
{
    use FillsFromOperationsAssistant;
    use HasFormGuide;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    public const GUIDE = UsageGuide::Expense;

    protected string $view = 'filament.app.pages.guided-form';

    protected function guideSteps(): array
    {
        $paid = (bool) ($this->data['paid_now'] ?? false);
        $canPay = CurrentCompanyAccess::allows(CompanyPermission::RegisterFinancialPayments);

        return [
            ['expense-description', 'Descreva a despesa', 'Use uma descrição que identifique o gasto, como Energia elétrica de novembro.', ['data.description' => 'required']],
            ['expense-category', 'Escolha a categoria', 'Selecione uma categoria ativa. Se precisar criar uma, procure o guia Criar uma categoria de despesa antes de registrar o gasto.', ['data.expense_category_id' => 'required']],
            ['expense-supplier', 'Identifique o fornecedor', 'Escolha quem prestou o serviço ou forneceu o produto. Esse campo é opcional.'],
            ['expense-amount', 'Confira o valor e as datas', 'Informe o valor original. Competência indica a qual período o gasto pertence, emissão é a data do documento e vencimento é o prazo para pagar.', [
                'data.total_amount' => 'required|numeric|min:0.01',
                'data.competence_date' => 'required',
                'data.issue_date' => 'required',
                'data.due_date' => 'required',
            ]],
            ['expense-paid', 'A despesa já foi paga?', $canPay
                ? 'Ative Despesa paga agora se o dinheiro já saiu. Para deixar a conta em aberto, mantenha a opção desligada.'
                : 'Seu acesso permite registrar uma conta em aberto. O pagamento deve ser registrado por alguém com permissão para pagar.'],
            $paid && $canPay
                ? ['expense-payment', 'Informe os dados do pagamento', 'Escolha a conta de saída e a forma de pagamento. Confira juros, multa, tarifa e desconto, se houver.', [
                    'data.financial_account_id' => 'required',
                    'data.method' => 'required',
                ]]
                : ['expense-due', 'Confira o vencimento', 'A conta ficará em aberto até que o pagamento seja registrado. Confira a data de vencimento.'],
            ['guide-submit', 'Revise antes de registrar', $paid && $canPay
                ? 'Confira conta e valores. Ao clicar em Registrar despesa, o sistema registrará também o pagamento e atualizará o saldo.'
                : 'Confira categoria, valor e vencimento. Clique em Registrar despesa para criar uma conta a pagar em aberto.'],
        ];
    }

    protected static ?string $slug = 'registrar-despesa';

    protected static ?string $navigationLabel = 'Registrar despesa';

    protected static ?string $title = 'Registrar despesa';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    protected static ?int $navigationSort = 23;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::CreatePayables;
    }

    public static function canAccess(): bool
    {
        if (! static::tenantHasRequiredModule()) {
            return false;
        }

        return CurrentCompanyAccess::allows(CompanyPermission::CreatePayables);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill([
            'paid_now' => false,
            'issue_date' => now()->toDateString(),
            'competence_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'method' => PaymentMethod::Pix->value,
            'interest_amount' => '0.00',
            'penalty_amount' => '0.00',
            'fee_amount' => '0.00',
            'discount_amount' => '0.00',
        ]);
        $this->afterFill();
    }

    public function save(): void
    {
        /** @var Company $company */
        $company = Filament::getTenant();
        $data = $this->form->getState();
        $paidNow = (bool) ($data['paid_now'] ?? false);
        abort_if($paidNow && ! CurrentCompanyAccess::allows(CompanyPermission::RegisterFinancialPayments), 403);

        $category = ExpenseCategory::query()
            ->where('company_id', $company->getKey())
            ->findOrFail($data['expense_category_id']);

        $supplier = filled($data['supplier_id'] ?? null)
            ? Supplier::query()->where('company_id', $company->getKey())->find($data['supplier_id'])
            : null;

        $account = filled($data['financial_account_id'] ?? null)
            ? FinancialAccount::query()->where('company_id', $company->getKey())->find($data['financial_account_id'])
            : null;

        app(PayableService::class)->createQuickExpense(
            $company,
            $category,
            [
                'description' => $data['description'],
                'total_amount' => $data['total_amount'],
                'issue_date' => $data['issue_date'],
                'competence_date' => $data['competence_date'],
                'due_date' => $data['due_date'],
                'paid_now' => $paidNow,
                'method' => $paidNow ? PaymentMethod::from($data['method']) : null,
                'interest_amount' => $data['interest_amount'] ?? '0.00',
                'penalty_amount' => $data['penalty_amount'] ?? '0.00',
                'fee_amount' => $data['fee_amount'] ?? '0.00',
                'discount_amount' => $data['discount_amount'] ?? '0.00',
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'paid_at' => now(),
            ],
            auth()->user(),
            $supplier,
            $account,
        );

        $this->assistantReview = null;
        $guided = $this->guideStep !== null;
        $this->finishGuide();

        Notification::make()
            ->success()
            ->title($guided ? 'Guia concluído. Despesa registrada.' : 'Despesa registrada')
            ->send();

        $this->form->fill([
            'paid_now' => false,
            'issue_date' => now()->toDateString(),
            'competence_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'method' => PaymentMethod::Pix->value,
            'interest_amount' => '0.00',
            'penalty_amount' => '0.00',
            'fee_amount' => '0.00',
            'discount_amount' => '0.00',
        ]);
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Despesa')
                    ->schema([
                        TextInput::make('description')
                            ->label('Descrição')
                            ->extraFieldWrapperAttributes(['id' => 'expense-description'])
                            ->required()
                            ->maxLength(255),
                        Select::make('expense_category_id')
                            ->label('Categoria')
                            ->extraFieldWrapperAttributes(['id' => 'expense-category'])
                            ->options(fn (): array => ExpenseCategory::query()
                                ->where('company_id', Filament::getTenant()?->getKey())
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->required()
                            ->native(false),
                        Select::make('supplier_id')
                            ->label('Fornecedor')
                            ->extraFieldWrapperAttributes(['id' => 'expense-supplier'])
                            ->options(fn (): array => Supplier::query()
                                ->where('company_id', Filament::getTenant()?->getKey())
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->native(false),
                        TextInput::make('total_amount')
                            ->label('Valor')
                            ->extraFieldWrapperAttributes(['id' => 'expense-amount'])
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01'),
                        DatePicker::make('competence_date')
                            ->label('Data de competência')
                            ->required()
                            ->native(false),
                        DatePicker::make('issue_date')
                            ->label('Data de emissão')
                            ->required()
                            ->native(false),
                        DatePicker::make('due_date')
                            ->label('Data de vencimento')
                            ->extraFieldWrapperAttributes(['id' => 'expense-due'])
                            ->required()
                            ->native(false),
                        Toggle::make('paid_now')
                            ->label('Despesa paga agora')
                            ->extraFieldWrapperAttributes(['id' => 'expense-paid'])
                            ->disabled(fn (): bool => ! CurrentCompanyAccess::allows(CompanyPermission::RegisterFinancialPayments))
                            ->live(),
                    ])
                    ->columns(2),
                Section::make('Pagamento')->id('expense-payment')
                    ->schema([
                        Select::make('financial_account_id')
                            ->label('Conta financeira')
                            ->options(fn (): array => FinancialAccount::query()
                                ->where('company_id', Filament::getTenant()?->getKey())
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->required(fn (Get $get): bool => (bool) $get('paid_now'))
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now'))
                            ->native(false),
                        Select::make('method')
                            ->label('Forma de pagamento')
                            ->options(PaymentMethod::options())
                            ->required(fn (Get $get): bool => (bool) $get('paid_now'))
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now'))
                            ->native(false),
                        TextInput::make('interest_amount')
                            ->label('Juros')
                            ->numeric()
                            ->default('0.00')
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                        TextInput::make('penalty_amount')
                            ->label('Multa')
                            ->numeric()
                            ->default('0.00')
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                        TextInput::make('fee_amount')
                            ->label('Tarifa')
                            ->numeric()
                            ->default('0.00')
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                        TextInput::make('discount_amount')
                            ->label('Desconto')
                            ->numeric()
                            ->default('0.00')
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                        TextInput::make('reference')
                            ->label('Referência')
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                    ])
                    ->columns(2)
                    ->visible(fn (Get $get): bool => (bool) $get('paid_now')),
                Textarea::make('notes')
                    ->label('Observação')
                    ->rows(3)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Registrar despesa')
                ->extraAttributes(['id' => 'guide-submit'])
                ->submit('save'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('register-expense-form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make($this->getFormActions()),
                    ]),
            ]);
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Finance;
    }
}
