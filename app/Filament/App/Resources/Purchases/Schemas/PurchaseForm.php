<?php

namespace App\Filament\App\Resources\Purchases\Schemas;

use App\Filament\App\Resources\Concerns\InteractsWithStockProductSelect;
use App\Filament\App\Resources\Concerns\StockDocumentItemPreview;
use App\Models\Company;
use App\Models\StockDocument;
use App\Models\Supplier;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
            Section::make('Detalhes opcionais')
                ->schema($details)->columns(2)->collapsible()
                ->collapsed(fn (?StockDocument $record): bool => blank($record?->document_number)
                    && blank($record?->external_reference) && blank($record?->notes)),
        ]);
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
