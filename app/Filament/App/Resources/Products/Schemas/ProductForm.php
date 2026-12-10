<?php

namespace App\Filament\App\Resources\Products\Schemas;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\ProductType;
use App\Filament\App\Resources\OnlineMenus\Schemas\OnlineMenuFields;
use App\Models\Company;
use App\Models\MeasurementUnit;
use App\Models\Product;
use App\Services\Company\CompanyModuleService;
use App\Support\CurrentCompanyAccess;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identificação')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('sku')
                            ->label('SKU')
                            ->maxLength(255),
                        TextInput::make('barcode')
                            ->label('Código de barras')
                            ->maxLength(255),
                        Select::make('type')
                            ->label('Tipo')
                            ->options(ProductType::options())
                            ->helperText(fn (?string $state): string => ProductType::tryFrom((string) $state)?->description() ?? '')
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if ($state !== ProductType::Sale->value) {
                                    $set('sale_price', '0.00');
                                }
                            })
                            ->native(false),
                        Select::make('measurement_unit_id')
                            ->label('Unidade de medida')
                            ->options(fn (): array => MeasurementUnit::query()
                                ->active()
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (MeasurementUnit $unit): array => [
                                    $unit->getKey() => "{$unit->name} ({$unit->symbol})",
                                ])
                                ->all())
                            ->searchable()
                            ->required()
                            ->native(false),
                        Textarea::make('description')
                            ->label('Descrição')
                            ->rows(3)
                            ->columnSpanFull(),
                        FileUpload::make('image_path')
                            ->label('Foto')
                            ->helperText('Opcional. JPEG, PNG ou WebP até 2 MB.')
                            ->disk('public')
                            ->directory(function (): string {
                                $company = Filament::getTenant();

                                return Product::publicImageDirectory(
                                    $company instanceof Company ? (int) $company->getKey() : 0,
                                );
                            })
                            ->visibility('public')
                            ->image()
                            ->imageEditor()
                            ->imagePreviewHeight('160')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(2048)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Custos e controle')
                    ->schema([
                        TextInput::make('reference_unit_cost')
                            ->label('Custo unitário de referência')
                            ->numeric()
                            ->prefix('R$')
                            ->step(0.01)
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->visible(fn (): bool => CurrentCompanyAccess::allows(CompanyPermission::ViewProductCosts)),
                        TextInput::make('sale_price')
                            ->label('Preço de venda')
                            ->numeric()
                            ->prefix('R$')
                            ->step(0.01)
                            ->minValue(0)
                            ->default(0)
                            ->required(fn (Get $get): bool => $get('type') === ProductType::Sale->value)
                            ->visible(fn (Get $get): bool => $get('type') === ProductType::Sale->value),
                        TextInput::make('minimum_stock')
                            ->label('Estoque mínimo')
                            ->numeric()
                            ->step(0.01)
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        Toggle::make('tracks_stock')
                            ->label('Controlar estoque')
                            ->default(true),
                        Toggle::make('is_active')
                            ->label('Produto ativo')
                            ->default(true),
                        Toggle::make('available_for_beauty_ai')
                            ->label('Mostrar no atendimento por IA')
                            ->helperText('A IA do Beleza poderá informar o nome, a descrição, o preço e a disponibilidade deste produto no WhatsApp enquanto ele estiver ativo.')
                            ->default(false)
                            ->visible(fn (Get $get): bool => Filament::getTenant()?->isSalon() === true
                                && $get('type') === ProductType::Sale->value),
                    ])
                    ->columns(2),
                Section::make('Cardápio online')
                    ->description('Itens marcados aparecem no link público de pedidos.')
                    ->visible(fn (): bool => self::tenantHasOrdersModule())
                    ->schema([
                        Toggle::make('available_for_online_order')
                            ->label('Disponível no cardápio online')
                            ->default(false),
                        OnlineMenuFields::categorySelect()
                            ->label('Categoria no cardápio'),
                        TextInput::make('prep_time_minutes')
                            ->label('Tempo de preparo (min)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(240),
                        OnlineMenuFields::variantsRepeater(),
                    ])
                    ->columns(2),
                Section::make('Informações adicionais')
                    ->schema([
                        Textarea::make('notes')
                            ->label('Observações')
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    protected static function tenantHasOrdersModule(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company
            && app(CompanyModuleService::class)->hasModule($tenant, CompanyModule::Orders);
    }
}
