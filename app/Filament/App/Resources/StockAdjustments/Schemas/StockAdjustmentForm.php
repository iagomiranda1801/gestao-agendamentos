<?php

namespace App\Filament\App\Resources\StockAdjustments\Schemas;

use App\Enums\StockDocumentType;
use App\Filament\App\Resources\Concerns\InteractsWithStockProductSelect;
use App\Filament\App\Resources\Concerns\StockDocumentItemPreview;
use App\Models\StockDocument;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Support\Arr;

class StockAdjustmentForm
{
    public static function configure(Schema $schema): Schema
    {
        $type = Select::make('type')
            ->label('Tipo de ajuste')
            ->options(StockDocumentType::adjustmentOptions())
            ->required()
            ->native(false)
            ->live()
            ->disabledOn('edit');

        $type->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
            $unusedFields = self::isInventoryCountType($state) ? ['quantity'] : ['counted_quantity'];

            if (! self::showsUnitCost($state)) {
                $unusedFields[] = 'unit_cost';
            }

            $set('items', array_map(
                fn (array $item): array => Arr::except($item, $unusedFields),
                $get('items') ?? [],
            ));
        });

        return $schema->columns(1)->components([
            Section::make('Dados do ajuste')
                ->schema([
                    $type,
                    DateTimePicker::make('occurred_at')
                        ->label('Data do ajuste')
                        ->required()
                        ->default(now())
                        ->native(false),
                    Textarea::make('notes')
                        ->label(fn (Get $get): string => self::typeRequiresJustification($get('type')) ? 'Justificativa do ajuste' : 'Observações')
                        ->rows(2)
                        ->required(fn (Get $get): bool => self::typeRequiresJustification($get('type')))
                        ->visible(fn (Get $get): bool => filled($get('type')))
                        ->columnSpanFull(),
                ])->columns(2),
            Section::make('Produtos')
                ->visible(fn (Get $get): bool => filled($get('type')))
                ->schema([self::items()]),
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
                    ->visible(fn (Get $get): bool => ! self::isInventoryCountType($get('../../type')))
                    ->columnSpan(fn (Get $get): array => self::showsUnitCost($get('../../type'))
                        ? ['default' => 1, 'lg' => 2]
                        : ['default' => 2, 'lg' => 4]),
                TextInput::make('counted_quantity')
                    ->label('Quantidade contada')
                    ->numeric()
                    ->step(0.0001)
                    ->minValue(0)
                    ->rule('decimal:0,4')
                    ->required()
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => self::isInventoryCountType($get('../../type')))
                    ->columnSpan(['default' => 2, 'lg' => 4]),
                TextInput::make('unit_cost')
                    ->label('Custo unitário')
                    ->numeric()
                    ->prefix('R$')
                    ->step(0.000001)
                    ->minValue(0)
                    ->rule('decimal:0,6')
                    ->required()
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => self::showsUnitCost($get('../../type')))
                    ->columnSpan(['default' => 1, 'lg' => 2]),
                Text::make(fn (Get $get): ?string => self::balancePreview($get))
                    ->visible(fn (Get $get, ?StockDocument $record): bool => ($record?->isDraft() ?? true) && filled($get('product_id')))
                    ->extraAttributes(['role' => 'status'])
                    ->columnSpanFull(),
                Text::make(function (Get $get): ?string {
                    $subtotal = StockDocumentItemPreview::subtotal($get('quantity'), $get('unit_cost'));

                    return $subtotal === null ? null : 'Subtotal · '.StockDocumentItemPreview::money($subtotal);
                })->visible(fn (Get $get, ?StockDocument $record): bool => $record && ! $record->isDraft() && self::showsUnitCost($get('../../type')))
                    ->columnSpanFull(),
            ]);
    }

    protected static function balancePreview(Get $get): ?string
    {
        $productId = $get('product_id');
        if (! is_int($productId) && ! is_string($productId)) {
            return null;
        }

        $product = InteractsWithStockProductSelect::availableProducts()
            ->with(['measurementUnit', 'inventoryBalance'])
            ->find($productId);
        if (! $product) {
            return null;
        }

        $current = $product->getCurrentStockQuantity();
        $unit = $product->measurementUnit->symbol;
        $type = StockDocumentType::tryFrom((string) $get('../../type'));
        $parts = ['Saldo atual '.self::formatQuantity($current).' '.$unit];

        if ($type === StockDocumentType::InventoryCount) {
            $counted = StockDocumentItemPreview::decimal($get('counted_quantity'), 4);
            if ($counted !== null) {
                $difference = bcsub($counted, $current, 4);
                $sign = bccomp($difference, '0', 4) > 0 ? '+' : '';
                $parts[] = 'Saldo previsto após lançamento '.self::formatQuantity($counted).' '.$unit;
                $parts[] = 'Diferença '.$sign.self::formatQuantity($difference).' '.$unit;
            }

            return implode(' · ', $parts);
        }

        $quantity = StockDocumentItemPreview::decimal($get('quantity'), 4);
        if ($quantity === null || bccomp($quantity, '0', 4) <= 0 || $type === null) {
            return $parts[0];
        }

        $predicted = match ($type) {
            StockDocumentType::OpeningBalance => $quantity,
            StockDocumentType::ManualEntry => bcadd($current, $quantity, 4),
            StockDocumentType::ManualExit, StockDocumentType::Loss => bcsub($current, $quantity, 4),
            default => null,
        };

        if ($predicted === null) {
            return $parts[0];
        }

        if ($type === StockDocumentType::OpeningBalance && bccomp($current, '0', 4) !== 0) {
            return $parts[0].' · O saldo inicial exige estoque zerado';
        }

        if (bccomp($predicted, '0', 4) < 0) {
            return $parts[0].' · Saldo insuficiente para lançar';
        }

        $parts[] = 'Saldo previsto após lançamento '.self::formatQuantity($predicted).' '.$unit;
        if (self::showsUnitCost($type->value)) {
            $subtotal = StockDocumentItemPreview::subtotal($quantity, $get('unit_cost'));
            if ($subtotal !== null) {
                $parts[] = 'Subtotal '.StockDocumentItemPreview::money($subtotal);
            }
        }

        return implode(' · ', $parts);
    }

    protected static function formatQuantity(string $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 4, ',', '.'), '0'), ',');
    }

    protected static function isInventoryCountType(mixed $type): bool
    {
        return $type === StockDocumentType::InventoryCount->value;
    }

    protected static function showsUnitCost(mixed $type): bool
    {
        return in_array($type, [
            StockDocumentType::OpeningBalance->value,
            StockDocumentType::ManualEntry->value,
        ], true);
    }

    protected static function typeRequiresJustification(mixed $type): bool
    {
        if (! is_string($type)) {
            return false;
        }

        $documentType = StockDocumentType::tryFrom($type);

        return $documentType?->requiresJustification() ?? false;
    }
}
