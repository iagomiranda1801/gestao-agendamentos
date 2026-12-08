<?php

namespace App\Filament\App\Resources\Concerns;

use App\Models\Product;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;

class InteractsWithStockProductSelect
{
    /**
     * @return Builder<Product>
     */
    public static function availableProducts(): Builder
    {
        return self::companyProducts()->active()->tracksStock();
    }

    /**
     * @param  Builder<Product>  $query
     * @return array<int, string>
     */
    protected static function options(Builder $query): array
    {
        return $query
            ->with('measurementUnit')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Product $product): array => [
                $product->getKey() => self::optionLabel($product),
            ])
            ->all();
    }

    public static function makeProductSelect(): Select
    {
        return Select::make('product_id')
            ->label('Produto')
            ->options(fn (): array => self::options(self::availableProducts()->limit(50)))
            ->getSearchResultsUsing(function (string $search): array {
                $search = trim($search);

                return self::options(self::availableProducts()
                    ->whereAny(['name', 'sku', 'barcode'], 'like', "%{$search}%")
                    ->orderByRaw('case when sku = ? or barcode = ? then 0 else 1 end', [$search, $search])
                    ->limit(50));
            })
            ->getOptionLabelUsing(function (mixed $value, string $operation): ?string {
                if (! is_int($value) && ! is_string($value)) {
                    return null;
                }

                $query = $operation === 'create' ? self::availableProducts() : self::companyProducts();
                $product = $query->with('measurementUnit')->find($value);

                return $product ? self::optionLabel($product) : null;
            })
            ->searchable()
            ->required()
            ->native(false)
            ->placeholder('Selecione um produto')
            ->searchPrompt('Buscar por nome, SKU ou código de barras')
            ->wrapOptionLabels()
            ->disableOptionsWhenSelectedInSiblingRepeaterItems();
    }

    /** @return Builder<Product> */
    protected static function companyProducts(): Builder
    {
        return Product::query()->where('company_id', Filament::getTenant()?->getKey());
    }

    protected static function optionLabel(Product $product): string
    {
        $label = "{$product->name} — {$product->measurementUnit->symbol}";

        return implode(' · ', array_filter([$label, $product->sku, $product->barcode], filled(...)));
    }
}
