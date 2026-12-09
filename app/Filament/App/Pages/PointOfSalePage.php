<?php

namespace App\Filament\App\Pages;

use App\DataTransferObjects\Financial\PaymentData;
use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\PaymentMethod;
use App\Enums\SaleItemType;
use App\Enums\SaleOrigin;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Support\PointOfSaleCart;
use App\Filament\App\Support\QuickCreateFields;
use App\Filament\Concerns\NotifiesValidationErrors;
use App\Models\Client;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Services\Company\CompanyModuleService;
use App\Services\Sales\SaleService;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use UnitEnum;

class PointOfSalePage extends Page
{
    use NotifiesValidationErrors;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;
    use WithPagination;

    private const SALE_GUIDE = 'venda-pdv';

    protected static ?string $slug = 'pdv';

    protected static ?string $navigationLabel = 'PDV';

    protected static ?string $title = 'PDV';

    protected static string|UnitEnum|null $navigationGroup = 'Vendas';

    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected string $view = 'filament.app.pages.point-of-sale';

    public ?array $data = [];

    public string $search = '';

    #[Locked]
    public string $catalogTab = 'products';

    #[Locked]
    public bool $paymentOpen = false;

    #[Locked]
    public string $saleReference;

    #[Locked]
    public bool $saleGuideActive = false;

    #[Locked]
    public ?int $guidedSaleId = null;

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::SellAtPos;
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Sales;
    }

    public static function canAccess(): bool
    {
        return static::tenantHasRequiredModule() && CurrentCompanyAccess::allows(CompanyPermission::SellAtPos);
    }

    public static function canGuideSale(): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company
            && static::canAccess()
            && app(CompanyModuleService::class)->hasModule($company, CompanyModule::AiAssistant);
    }

    public static function saleGuideUrl(): string
    {
        return static::getUrl(['guia' => self::SALE_GUIDE]);
    }

    public function mount(): void
    {
        $this->company();
        $this->fillDefaultForm();
        $this->saleGuideActive = request()->query('guia') === self::SALE_GUIDE && static::canGuideSale();
    }

    public function hydrate(): void
    {
        $this->company();
        if ($this->saleGuideActive && ! static::canGuideSale()) {
            $this->closeSaleGuide();
        }
    }

    public function startSaleGuide(): void
    {
        abort_unless(static::canGuideSale(), 403);

        $this->saleGuideActive = true;
        $this->guidedSaleId = null;
    }

    public function closeSaleGuide(): void
    {
        $this->saleGuideActive = false;
        $this->guidedSaleId = null;
        $this->dispatch('pos-guide-closed');
    }

    #[Computed]
    public function saleGuideStep(): ?string
    {
        if (! $this->saleGuideActive) {
            return null;
        }
        if ($this->guidedSaleId !== null) {
            return 'complete';
        }
        if ($this->cart['rows'] === []) {
            return 'items';
        }
        if (! $this->paymentOpen) {
            return 'review';
        }

        $payments = $this->data['payments'] ?? [];
        if (! is_array($payments) || $payments === []) {
            return 'payment';
        }
        foreach ($payments as $payment) {
            if (! is_array($payment)
                || bccomp(PointOfSaleCart::decimal($payment['amount'] ?? null, 2), '0', 2) <= 0
                || ! is_string($payment['method'] ?? null)
                || PaymentMethod::tryFrom($payment['method']) === null
                || ! filled($payment['financial_account_id'] ?? null)
                || ! filled($payment['paid_at'] ?? null)) {
                return 'payment';
            }
        }

        return 'confirm';
    }

    public function updatedSearch(): void
    {
        $this->resetValidation('search');
        $this->resetPage('catalogPage');
    }

    public function selectCatalog(string $tab): void
    {
        if (! in_array($tab, ['products', 'services'], true)) {
            return;
        }

        $this->catalogTab = $tab;
        $this->search = '';
        $this->updatedSearch();
    }

    #[Computed]
    public function catalog(): Paginator
    {
        $company = $this->company();
        $search = trim(mb_substr($this->search, 0, 120));
        $products = $this->catalogTab === 'products';
        $query = $products ? $this->products($company) : $this->services($company);

        if ($search !== '') {
            $query->whereAny($products ? ['name', 'sku', 'barcode'] : ['name'], 'like', "%{$search}%");
            if ($products) {
                $query->orderByRaw('CASE WHEN barcode = ? OR sku = ? THEN 0 ELSE 1 END', [$search, $search]);
            }
        }

        return $query->orderBy('name')->orderBy('id')->simplePaginate(24, pageName: 'catalogPage');
    }

    public function scanProduct(string $code): void
    {
        $company = $this->company();
        $this->search = trim(mb_substr($code, 0, 120));
        $this->updatedSearch();

        if ($this->catalogTab !== 'products' || $this->search === '') {
            return;
        }

        $matches = $this->products($company)->whereAny(['barcode', 'sku'], '=', $this->search)->limit(2)->get();
        if ($matches->count() === 1 && $this->appendProduct($matches->first(), 'search')) {
            $this->search = '';
            $this->dispatch('pos-focus-search');
        }
    }

    public function addProduct(int $id): void
    {
        $product = $this->products($this->company())->find($id);
        if ($product === null) {
            $this->addError('cart', 'Este produto não está disponível para venda.');

            return;
        }

        $this->appendProduct($product, 'cart');
    }

    private function appendProduct(Product $product, string $errorField): bool
    {
        if ($product->tracks_stock && bccomp($product->getCurrentStockQuantity(), '0', 4) <= 0) {
            $this->addError($errorField, 'Este produto está sem estoque.');

            return false;
        }

        $this->addCatalogLine(SaleItemType::Product, $product->getKey(), (string) $product->sale_price);

        return true;
    }

    public function addService(int $id): void
    {
        $service = $this->services($this->company())->find($id);
        if ($service === null) {
            $this->addError('cart', 'Este serviço não está disponível para venda.');

            return;
        }

        $this->addCatalogLine(SaleItemType::Service, $service->getKey(), (string) $service->price);
    }

    private function addCatalogLine(SaleItemType $type, int $id, string $price): void
    {
        $field = $type->value.'_id';

        foreach ($this->data['items'] ?? [] as $key => $item) {
            if (($item['item_type'] ?? null) === $type->value
                && (string) ($item[$field] ?? '') === (string) $id
                && bccomp(PointOfSaleCart::decimal($item['unit_price'] ?? null, 2), $price, 2) === 0
                && bccomp(PointOfSaleCart::decimal($item['discount_amount'] ?? null, 2), '0', 2) === 0) {
                $this->changeQuantity((string) $key, 1);

                return;
            }
        }

        $this->appendLine(['item_type' => $type->value, $field => $id, 'unit_price' => $price]);
    }

    private function appendLine(array $item): void
    {
        $this->resetValidation(['cart', 'items']);
        $this->data['items'][(string) Str::uuid()] = $item + ['quantity' => '1', 'discount_amount' => '0.00'];
    }

    public function changeQuantity(string $key, int $step): void
    {
        if (! in_array($step, [-1, 1], true) || ! isset($this->data['items'][$key])) {
            return;
        }

        $quantity = bcadd(PointOfSaleCart::decimal($this->data['items'][$key]['quantity'] ?? '1', 4), (string) $step, 4);
        if (bccomp($quantity, '0', 4) > 0) {
            $this->data['items'][$key]['quantity'] = rtrim(rtrim($quantity, '0'), '.');
            $this->resetValidation("items.{$key}.quantity");
        }
    }

    public function removeItem(string $key): void
    {
        unset($this->data['items'][$key]);
        $this->resetValidation();
    }

    public function updatedData(mixed $value, ?string $key = null): void
    {
        if ($key !== null && str_starts_with($key, 'items.')) {
            $this->resetValidation($key);
        }
    }

    #[Computed]
    public function cart(): array
    {
        $items = $this->data['items'] ?? [];

        return PointOfSaleCart::summarize(
            $this->company(),
            is_array($items) ? $items : [],
            $this->data['discount_amount'] ?? '0',
            CurrentCompanyAccess::allows(CompanyPermission::ApplySaleDiscount),
        );
    }

    public function addCustomItemAction(): Action
    {
        return Action::make('addCustomItem')
            ->label('Adicionar item avulso')
            ->icon(Heroicon::OutlinedPlus)
            ->color('gray')
            ->outlined()
            ->modalSubmitActionLabel('Adicionar ao carrinho')
            ->schema([
                TextInput::make('name')->label('Descrição')->required()->maxLength(255),
                TextInput::make('quantity')->label('Quantidade')->numeric()->minValue(0.0001)->step(0.0001)
                    ->rule('decimal:0,4')->default('1')->required(),
                TextInput::make('unit_price')->label('Preço unitário')->numeric()->prefix('R$')->minValue(0)
                    ->step(0.01)->rule('decimal:0,2')->required(),
            ])
            ->action(function (array $data): void {
                $this->company();
                $this->appendLine($data + ['item_type' => SaleItemType::Custom->value]);
            });
    }

    public function createCatalogProductAction(): Action
    {
        return Action::make('createCatalogProduct')
            ->label('Cadastrar produto')
            ->color('gray')
            ->link()
            ->schema(QuickCreateFields::productForm())
            ->action(function (array $data): void {
                $this->company();
                $this->addProduct(QuickCreateFields::createProduct($data));
            });
    }

    public function createCatalogServiceAction(): Action
    {
        return Action::make('createCatalogService')
            ->label('Cadastrar serviço')
            ->color('gray')
            ->link()
            ->schema(QuickCreateFields::serviceForm())
            ->action(function (array $data): void {
                $this->company();
                $this->addService(QuickCreateFields::createService($data));
            });
    }

    public function openPayment(): void
    {
        $this->resetValidation();
        $this->validatedItems();
        $this->paymentOpen = true;
        $this->dispatch('pos-focus-payment');
    }

    public function returnToCatalog(): void
    {
        $this->paymentOpen = false;
        $this->dispatch('pos-focus-search');
    }

    public function save(): void
    {
        $company = $this->company();
        $this->hasNotifiedValidationError = false;
        $this->paymentOpen = true;

        $sale = $this->completedSale($company);

        if ($sale === null) {
            $rowKeys = [];
            try {
                $items = $this->validatedItems();
                $state = $this->form->getState();
                $payments = collect($this->paymentForm->getState()['payments'] ?? [])
                    ->filter(fn (array $payment): bool => filled($payment['amount'] ?? null))
                    ->map(fn (array $payment): PaymentData => new PaymentData(
                        amount: (string) $payment['amount'],
                        feeAmount: (string) ($payment['fee_amount'] ?? '0.00'),
                        method: PaymentMethod::from($payment['method']),
                        paidAt: Carbon::parse($payment['paid_at'] ?? now()),
                        financialAccountId: (int) $payment['financial_account_id'],
                        notes: $payment['notes'] ?? null,
                    ))
                    ->values()
                    ->all();

                $rowKeys = array_keys($items);
                $sale = app(SaleService::class)->complete($company, auth()->user(), [
                    'client_id' => $state['client_id'] ?? null,
                    'origin' => SaleOrigin::Pos->value,
                    'reference_key' => $this->saleReference,
                    'sold_at' => $state['sold_at'] ?? now(),
                    'discount_amount' => $state['discount_amount'] ?? '0.00',
                    'notes' => $state['notes'] ?? null,
                    'items' => array_values($items),
                    'payments' => $payments,
                ]);
            } catch (ValidationException|UniqueConstraintViolationException $exception) {
                $sale = $this->completedSale($company);
                if ($sale === null) {
                    if ($exception instanceof ValidationException) {
                        $exception = $this->mapSaleErrors($exception, $rowKeys);
                        $this->notifyValidationException($exception);
                    }

                    throw $exception;
                }
            }
        }

        Notification::make()
            ->success()
            ->title("Venda #{$sale->getKey()} finalizada")
            ->send();

        if ($this->saleGuideActive) {
            $this->guidedSaleId = (int) $sale->getKey();
        }

        $this->fillDefaultForm();
        $this->paymentOpen = false;
        $this->selectCatalog('products');
        $this->dispatch('pos-focus-search');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            QuickCreateFields::applyClientCreate(
                Select::make('client_id')
                    ->label('Cliente (opcional)')
                    ->placeholder('Venda sem cliente identificado')
                    ->options(fn (): array => Client::query()->whereBelongsTo($this->company())
                        ->active()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->native(false),
            ),
            Section::make('Detalhes da venda')
                ->schema([
                    DateTimePicker::make('sold_at')->label('Data da venda')->default(now())->required()->native(false),
                    TextInput::make('discount_amount')
                        ->visible(fn (): bool => CurrentCompanyAccess::allows(CompanyPermission::ApplySaleDiscount))
                        ->label('Desconto geral')
                        ->numeric()->prefix('R$')->step(0.01)->minValue(0)->default('0.00')->live(onBlur: true),
                    ViewField::make('notes')->label('Observações')->rule('string')
                        ->view('filament.app.pages.partials.point-of-sale-notes'),
                ])
                ->compact()
                ->collapsible()
                ->collapsed(),
        ]);
    }

    public function paymentForm(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Repeater::make('payments')
                ->label('Pagamentos')
                ->schema([
                    TextInput::make('amount')->label('Valor')->numeric()->prefix('R$')->step(0.01)->minValue(0.01)->required()
                        ->live(onBlur: true, condition: fn (): bool => $this->saleGuideActive)
                        ->extraFieldWrapperAttributes(['data-pos-guide-target' => 'payment']),
                    TextInput::make('fee_amount')->label('Taxa')->numeric()->prefix('R$')->step(0.01)->minValue(0)->default('0.00'),
                    Select::make('method')->label('Forma')->options(PaymentMethod::options())
                        ->default(PaymentMethod::Pix->value)->required()->native(false)
                        ->live(condition: fn (): bool => $this->saleGuideActive)
                        ->extraFieldWrapperAttributes(['data-pos-guide-target' => 'payment']),
                    Select::make('financial_account_id')->label('Conta')
                        ->options(fn (): array => FinancialAccount::query()->whereBelongsTo($this->company())
                            ->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()->required()->native(false)
                        ->live(condition: fn (): bool => $this->saleGuideActive)
                        ->extraFieldWrapperAttributes(['data-pos-guide-target' => 'payment']),
                    DateTimePicker::make('paid_at')->label('Pago em')->default(now())->required()->native(false)
                        ->live(condition: fn (): bool => $this->saleGuideActive),
                    Textarea::make('notes')->label('Obs.')->rows(2),
                ])
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
                ->defaultItems(1)
                ->addActionLabel('Adicionar pagamento')
                ->columnSpanFull(),
        ]);
    }

    protected function fillDefaultForm(): void
    {
        $this->saleReference = 'pos:'.Str::uuid();
        $this->form->fill([
            'sold_at' => now(),
            'discount_amount' => '0.00',
            'items' => [],
        ]);
        $this->paymentForm->fill([
            ...$this->data,
            'payments' => [[
                'amount' => null,
                'fee_amount' => '0.00',
                'method' => PaymentMethod::Pix->value,
                'paid_at' => now(),
            ]],
        ]);
        $this->resetValidation();
    }

    private function validatedItems(): array
    {
        return PointOfSaleCart::validatedItems(
            $this->data['items'] ?? [],
            CurrentCompanyAccess::allows(CompanyPermission::ApplySaleDiscount),
        );
    }

    private function mapSaleErrors(ValidationException $exception, array $rowKeys): ValidationException
    {
        if ($rowKeys === []) {
            return $exception;
        }

        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $key = preg_replace_callback('/^items\.(\d+)\./', function (array $match) use ($rowKeys): string {
                return 'items.'.($rowKeys[(int) $match[1]] ?? $match[1]).'.';
            }, $field);
            $errors[$key] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    private function completedSale(Company $company): ?Sale
    {
        return Sale::query()->whereBelongsTo($company)
            ->where('sold_by', auth()->id())
            ->where('reference_key', $this->saleReference)
            ->first();
    }

    private function products(Company $company): Builder
    {
        return Product::query()->whereBelongsTo($company)->active()->sellable()->with(['inventoryBalance', 'measurementUnit']);
    }

    private function services(Company $company): Builder
    {
        return Service::query()->whereBelongsTo($company)->active()->sellable();
    }

    private function company(): Company
    {
        abort_unless(static::canAccess(), 403);

        return Filament::getTenant();
    }
}
