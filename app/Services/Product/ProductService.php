<?php

namespace App\Services\Product;

use App\Enums\ProductType;
use App\Models\Company;
use App\Models\MeasurementUnit;
use App\Models\MenuCategory;
use App\Models\Product;
use App\Services\Orders\MenuCategoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(
        protected MenuCategoryService $menuCategories,
        protected ProductVariantService $variants,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Company $company, array $data): Product
    {
        return DB::transaction(function () use ($company, $data): Product {
            [$payload, $variants] = $this->extractVariants($data);
            $payload = $this->preparePayload($company, $payload) + [
                'is_sellable' => false,
                'sale_price' => 0,
            ];
            $this->applyMenuCategory($company, $payload);
            $this->applyDefaultSalePriceFromVariants($payload, $variants);

            $this->validateBusinessRules($company, $payload);

            $product = new Product($payload);
            $product->company()->associate($company);
            $product->save();

            if ($variants !== null) {
                $this->variants->sync($product, $variants);
            }

            return $product->refresh()->load(['menuCategory', 'variants']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Company $company, Product $product, array $data): Product
    {
        return DB::transaction(function () use ($company, $product, $data): Product {
            $this->ensureBelongsToCompany($company, $product);

            [$payload, $variants] = $this->extractVariants($data);
            $payload = $this->preparePayload($company, $payload);
            $this->applyMenuCategory($company, $payload);
            $this->applyDefaultSalePriceFromVariants($payload, $variants);

            $this->validateBusinessRules($company, $payload, $product);

            $product->fill($payload);
            $product->save();

            if ($variants !== null) {
                $this->variants->sync($product, $variants);
            }

            return $product->refresh()->load(['menuCategory', 'variants']);
        });
    }

    public function changeStatus(Company $company, Product $product, bool $isActive): Product
    {
        $this->ensureBelongsToCompany($company, $product);

        $product->update(['is_active' => $isActive]);

        return $product->refresh();
    }

    public function ensureBelongsToCompany(Company $company, Product $product): void
    {
        if ((int) $product->company_id !== (int) $company->getKey()) {
            abort(404);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null}
     */
    protected function extractVariants(array $data): array
    {
        $variants = null;

        if (array_key_exists('variants', $data)) {
            $variants = is_array($data['variants']) ? array_values($data['variants']) : [];
        }

        unset($data['variants']);

        return [$data, $variants];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function applyMenuCategory(Company $company, array &$payload): void
    {
        if (array_key_exists('menu_category_id', $payload) && filled($payload['menu_category_id'])) {
            $category = MenuCategory::query()
                ->where('company_id', $company->getKey())
                ->whereKey((int) $payload['menu_category_id'])
                ->first();

            if ($category === null) {
                throw ValidationException::withMessages([
                    'menu_category_id' => 'Selecione uma categoria válida.',
                ]);
            }

            $payload['menu_category_id'] = (int) $category->getKey();
            $payload['online_order_category'] = $category->name;

            return;
        }

        if (array_key_exists('menu_category_id', $payload) && blank($payload['menu_category_id'])) {
            $payload['menu_category_id'] = null;

            if (! array_key_exists('online_order_category', $payload) || blank($payload['online_order_category'])) {
                $payload['online_order_category'] = null;
            }
        }

        if (array_key_exists('online_order_category', $payload) && filled($payload['online_order_category'])) {
            $category = $this->menuCategories->findOrCreate($company, (string) $payload['online_order_category']);
            $payload['menu_category_id'] = (int) $category->getKey();
            $payload['online_order_category'] = $category->name;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>|null  $variants
     */
    protected function applyDefaultSalePriceFromVariants(array &$payload, ?array $variants): void
    {
        if ($variants === null || $variants === []) {
            return;
        }

        $current = (string) ($payload['sale_price'] ?? '0');

        if (bccomp($current, '0', 2) > 0) {
            return;
        }

        $default = collect($variants)->firstWhere('is_default', true) ?? $variants[0];
        $price = $default['price'] ?? null;

        if ($price !== null && $price !== '' && bccomp((string) $price, '0', 2) > 0) {
            $payload['sale_price'] = $price;
        }
    }

    protected function preparePayload(Company $company, array $data): array
    {
        unset($data['company_id']);

        if (isset($data['type'])) {
            $data['is_sellable'] = $data['type'] === ProductType::Sale->value || $data['type'] === ProductType::Sale;
            if (! $data['is_sellable']) {
                $data['available_for_beauty_ai'] = false;
            }
        }
        if (! $company->isSalon()) {
            unset($data['available_for_beauty_ai']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function validateBusinessRules(Company $company, array $payload, ?Product $ignore = null): void
    {
        $this->assertNameIsUniqueInCompany($company, $payload['name'] ?? '', $ignore);
        $this->assertSkuIsUniqueInCompany($company, $payload['sku'] ?? null, $ignore);
        $this->assertBarcodeIsUniqueInCompany($company, $payload['barcode'] ?? null, $ignore);
        $this->assertNonNegativeDecimal($payload['reference_unit_cost'] ?? 0, 'reference_unit_cost', 'O custo unitário de referência não pode ser negativo.');
        $this->assertNonNegativeDecimal($payload['sale_price'] ?? 0, 'sale_price', 'O preço de venda não pode ser negativo.');
        $this->assertSalePriceIsValidForSellableProduct($payload['type'] ?? null, $payload['sale_price'] ?? 0);
        $this->assertNonNegativeDecimal($payload['minimum_stock'] ?? 0, 'minimum_stock', 'O estoque mínimo não pode ser negativo.');
        $this->assertMeasurementUnitIsActive($payload['measurement_unit_id'] ?? null);
    }

    protected function assertBarcodeIsUniqueInCompany(Company $company, ?string $barcode, ?Product $ignore = null): void
    {
        if (blank($barcode)) {
            return;
        }

        $exists = Product::query()
            ->where('company_id', $company->getKey())
            ->where('barcode', $barcode)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'barcode' => 'Já existe um produto com este código de barras nesta empresa.',
            ]);
        }
    }

    protected function assertNameIsUniqueInCompany(Company $company, string $name, ?Product $ignore = null): void
    {
        $exists = Product::query()
            ->where('company_id', $company->getKey())
            ->where('name', $name)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'Já existe um produto com este nome nesta empresa.',
            ]);
        }
    }

    protected function assertSkuIsUniqueInCompany(Company $company, ?string $sku, ?Product $ignore = null): void
    {
        if (blank($sku)) {
            return;
        }

        $exists = Product::query()
            ->where('company_id', $company->getKey())
            ->where('sku', $sku)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'sku' => 'Já existe um produto com este SKU nesta empresa.',
            ]);
        }
    }

    protected function assertMeasurementUnitIsActive(?int $measurementUnitId): void
    {
        if (! $measurementUnitId) {
            return;
        }

        $unit = MeasurementUnit::query()->find($measurementUnitId);

        if (! $unit || ! $unit->is_active) {
            throw ValidationException::withMessages([
                'measurement_unit_id' => 'Selecione uma unidade de medida ativa.',
            ]);
        }
    }

    protected function assertNonNegativeDecimal(mixed $value, string $field, string $message): void
    {
        if (bccomp((string) $value, '0', 6) < 0) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    protected function assertSalePriceIsValidForSellableProduct(mixed $type, mixed $salePrice): void
    {
        if ($type !== ProductType::Sale->value && $type !== ProductType::Sale) {
            return;
        }

        if (bccomp((string) $salePrice, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'sale_price' => 'Informe um preço de venda maior que zero para produtos vendidos no PDV.',
            ]);
        }
    }
}
