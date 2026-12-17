<?php

namespace App\Filament\App\Resources\Purchases\Schemas;

use App\Enums\CompanyPermission;
use App\Enums\PaymentMethod;
use App\Filament\App\Resources\Concerns\InteractsWithStockProductSelect;
use App\Filament\App\Resources\Concerns\StockDocumentItemPreview;
use App\Filament\App\Resources\Purchases\Pages\CreatePurchase;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\Payable;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Support\CompanyDateTime;
use App\Support\CurrentCompanyAccess;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;

class PurchaseForm
{
    public static function configure(Schema $schema): Schema
    {
        $date = DateTimePicker::make('occurred_at')
            ->label('Data da compra')
            ->timezone(fn (): string => CompanyDateTime::timezone(Filament::getTenant()))
            ->extraFieldWrapperAttributes(['id' => 'purchase-date'])
            ->required()
            ->default(now())
            ->native(false);
        $supplier = Select::make('supplier_id')
            ->label('Fornecedor')
            ->extraFieldWrapperAttributes(['id' => 'purchase-supplier'])
            ->options(fn (): array => self::getSupplierOptions())
            ->searchable()
            ->native(false);
        $details = [
            TextInput::make('document_number')->label('Número do documento')->maxLength(255),
            TextInput::make('external_reference')->label('Referência externa')->maxLength(255),
            Textarea::make('notes')->label('Observações')->rows(3)->columnSpanFull(),
        ];

        return $schema->columns(1)->components([
            Section::make('Dados da compra')->schema([$supplier, $date])->columns(2),
            Section::make('Produtos')->id('purchase-items')->schema([
                self::items(),
                Text::make(fn (Get $get, ?StockDocument $record): string => $record && ! $record->isDraft()
                    ? 'Total da compra · '.StockDocumentItemPreview::money((string) $record->total_amount)
                    : self::estimatedTotal($get('items') ?? []))
                    ->weight(FontWeight::SemiBold)
                    ->extraAttributes(['role' => 'status', 'id' => 'purchase-total']),
            ]),
            self::payment(),
            Section::make('Detalhes opcionais')
                ->schema($details)->columns(2)->collapsible()
                ->collapsed(fn (?StockDocument $record): bool => blank($record?->document_number)
                    && blank($record?->external_reference) && blank($record?->notes)),
        ]);
    }

    private static function payment(): Section
    {
        return Section::make('Pagamento da compra')
            ->visible(fn ($livewire): bool => $livewire instanceof CreatePurchase && $livewire->canPostWithPayment())
            ->description('Ao lançar, os produtos entram no estoque e a despesa fica vinculada à compra. O rascunho guarda apenas os dados da compra.')
            ->statePath('payment')
            ->columns(3)
            ->schema(self::paymentFields());
    }

    public static function paymentFields(?StockDocument $purchase = null): array
    {
        $paid = fn (Get $get): bool => $get('mode') === 'paid';
        $split = fn (Get $get): bool => $get('mode') === 'installments';
        $accounts = fn () => FinancialAccount::query()
            ->where('company_id', Filament::getTenant()->getKey())->where('is_active', true);

        $canLink = $purchase && CurrentCompanyAccess::allows(CompanyPermission::ViewFinancial)
            && CurrentCompanyAccess::allows(CompanyPermission::EditPayables);
        $date = fn () => $purchase
            ? CompanyDateTime::utcToLocal(Filament::getTenant(), $purchase->occurred_at)
            : CompanyDateTime::nowLocal(Filament::getTenant());

        $fields = [
            ToggleButtons::make('mode')->label('Como será o pagamento?')->required($purchase !== null)
                ->options(fn (): array => [
                    ...(CurrentCompanyAccess::allows(CompanyPermission::RegisterFinancialPayments) ? ['paid' => 'Já paguei'] : []),
                    'deferred' => 'Vou pagar depois',
                    'installments' => 'Parcelado',
                    ...($canLink ? ['link' => 'Vincular a uma despesa existente'] : []),
                ])->inline()->live()->columnSpanFull(),
            Select::make('method')->label('Forma de pagamento')->options(PaymentMethod::options())
                ->default(PaymentMethod::Pix->value)->native(false)->visible($paid)->required($purchase !== null),
            Select::make('account_id')->label('Conta financeira')->native(false)->visible($paid)->required($purchase !== null)
                ->options(fn () => $accounts()->orderBy('name')->pluck('name', 'id'))
                ->default(fn () => CurrentCompanyAccess::allows(CompanyPermission::RegisterFinancialPayments)
                    ? $accounts()->where('is_default_expense_account', true)->value('id') : null),
            DatePicker::make('paid_at')->label('Data do pagamento')->visible($paid)->required($purchase !== null)
                ->helperText($purchase ? 'Será registrada uma saída na conta selecionada. Confira a data em que o pagamento foi feito.' : null)
                ->default(fn () => $date()->toDateString()),
            DatePicker::make('due_date')->required($purchase !== null)
                ->label(fn (Get $get): string => $split($get) ? 'Primeiro vencimento' : 'Vencimento')
                ->visible(fn (Get $get): bool => in_array($get('mode'), ['deferred', 'installments'], true))
                ->default(fn () => $date()->addDays(30)->toDateString()),
            TextInput::make('count')->label('Número de parcelas')->integer()->default(2)->visible($split)->required($purchase !== null),
            TextInput::make('interval')->label('Intervalo em dias')->integer()->default(30)->visible($split)->required($purchase !== null),
        ];

        if ($canLink) {
            $fields[] = Select::make('payable_id')->label('Despesa existente')
                ->visible(fn (Get $get): bool => $get('mode') === 'link')
                ->required()->searchable()->native(false)->columnSpanFull()
                ->placeholder('Selecione uma despesa do mesmo valor')
                ->noOptionsMessage('Nenhuma despesa manual com valor e fornecedor compatíveis.')
                ->helperText('A despesa manual será reclassificada como compra de estoque. As datas, parcelas e pagamentos serão mantidos.')
                ->options(fn (): array => Payable::query()->linkableToPurchase($purchase)
                    ->with('supplier')->latest('competence_date')->get()
                    ->mapWithKeys(fn (Payable $bill): array => [$bill->id => sprintf(
                        '#%s · %s · %s · %s · %s', $bill->id, $bill->competence_date->format('d/m/Y'),
                        $bill->description.($bill->supplier ? ' · '.$bill->supplier->name : ''),
                        StockDocumentItemPreview::money($bill->total_amount), $bill->status->label(),
                    )])->all());
        }

        return $fields;
    }

    protected static function items(): Repeater
    {
        return Repeater::make('items')
            ->label('Produtos')
            ->hiddenLabel()
            ->defaultItems(1)
            ->minItems(1)
            ->addActionLabel('Adicionar produto')
            ->addActionAlignment(Alignment::Start)
            ->reorderable(false)
            ->columnSpanFull()
            ->columns(['default' => 2, 'lg' => 12])
            ->schema([
                InteractsWithStockProductSelect::makeProductSelect()->columnSpan(['default' => 2, 'lg' => 8]),
                TextInput::make('quantity')
                    ->label('Quantidade')
                    ->numeric()
                    ->step(0.0001)
                    ->minValue(0.0001)
                    ->rule('decimal:0,4')
                    ->required()
                    ->live(onBlur: true)
                    ->columnSpan(['default' => 1, 'lg' => 2]),
                TextInput::make('unit_cost')
                    ->label('Custo unitário')
                    ->numeric()
                    ->prefix('R$')
                    ->step(0.000001)
                    ->minValue(0)
                    ->rule('decimal:0,6')
                    ->required()
                    ->live(onBlur: true)
                    ->columnSpan(['default' => 1, 'lg' => 2]),
                Text::make(function (Get $get): ?string {
                    $subtotal = StockDocumentItemPreview::subtotal($get('quantity'), $get('unit_cost'));

                    return $subtotal === null ? null : 'Subtotal · '.StockDocumentItemPreview::money($subtotal);
                })->visible(fn (Get $get): bool => filled($get('product_id'))
                    && filled($get('quantity')) && filled($get('unit_cost')))
                    ->columnSpanFull(),
            ]);
    }

    /** @param array<array<string, mixed>> $items */
    protected static function estimatedTotal(array $items): string
    {
        $total = '0';

        foreach ($items as $item) {
            if (blank($item['product_id'] ?? null)) {
                continue;
            }

            $subtotal = StockDocumentItemPreview::subtotal($item['quantity'] ?? null, $item['unit_cost'] ?? null);
            $total = bcadd($total, $subtotal ?? '0', 6);
        }

        return 'Total estimado · '.StockDocumentItemPreview::money($total);
    }

    /**
     * @return array<int, string>
     */
    protected static function getSupplierOptions(): array
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return Supplier::query()
            ->where('company_id', $company->getKey())
            ->active()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
