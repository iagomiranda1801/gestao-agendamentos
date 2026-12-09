<?php

namespace App\Filament\App\Support;

use App\Enums\SaleItemType;
use App\Models\Company;
use App\Models\Product;
use App\Models\Service;
use App\Support\DecimalMoney;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PointOfSaleCart
{
    public static function validatedItems(mixed $items, bool $canDiscount): array
    {
        $items = is_array($items) ? $items : [];
        foreach ($items as &$item) {
            if (! is_array($item)) {
                continue;
            }

            $item = [
                'item_type' => $item['item_type'] ?? SaleItemType::Product->value,
                'product_id' => $item['product_id'] ?? null,
                'service_id' => $item['service_id'] ?? null,
                'name' => $item['name'] ?? null,
                'quantity' => self::normalizeDecimal($item['quantity'] ?? '1'),
                'unit_price' => self::normalizeDecimal($item['unit_price'] ?? '0'),
                'discount_amount' => $canDiscount ? self::normalizeDecimal($item['discount_amount'] ?? '0') : '0',
            ];
        }
        unset($item);

        return Validator::make(['items' => $items], [
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['array'],
            'items.*.item_type' => ['required', Rule::enum(SaleItemType::class)->only([
                SaleItemType::Product, SaleItemType::Service, SaleItemType::Custom,
            ])],
            'items.*.product_id' => ['nullable', 'required_if:items.*.item_type,product', 'integer'],
            'items.*.service_id' => ['nullable', 'required_if:items.*.item_type,service', 'integer'],
            'items.*.name' => ['nullable', 'required_if:items.*.item_type,custom', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001', 'regex:'.self::decimalPattern(4)],
            'items.*.unit_price' => ['required', 'numeric', 'regex:'.self::decimalPattern(2)],
            'items.*.discount_amount' => ['required', 'numeric', 'regex:'.self::decimalPattern(2)],
        ], [
            'items.required' => 'Adicione ao menos um item à venda.',
        ], [
            'items.*.product_id' => 'produto',
            'items.*.service_id' => 'serviço',
            'items.*.name' => 'descrição',
            'items.*.quantity' => 'quantidade',
            'items.*.unit_price' => 'preço unitário',
            'items.*.discount_amount' => 'desconto do item',
        ])->validate()['items'];
    }

    /** @return array{rows: array, subtotal: string, discount: string, total: string} */
    public static function summarize(Company $company, array $items, mixed $discount, bool $canDiscount): array
    {
        $products = self::records($company, $items, SaleItemType::Product);
        $services = self::records($company, $items, SaleItemType::Service);
        $cartQuantities = [];
        $rows = [];
        $subtotal = '0.00';

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $type = $item['item_type'] ?? SaleItemType::Product->value;
            $quantity = self::decimal($item['quantity'] ?? '1', 4);
            $price = self::decimal($item['unit_price'] ?? '0', 2);
            $lineDiscount = $canDiscount ? self::decimal($item['discount_amount'] ?? '0', 2) : '0';
            $record = match ($type) {
                SaleItemType::Product->value => $products->get(self::recordId($item, SaleItemType::Product)),
                SaleItemType::Service->value => $services->get(self::recordId($item, SaleItemType::Service)),
                default => null,
            };
            if ($record instanceof Product && $record->tracks_stock) {
                $id = $record->getKey();
                $cartQuantities[$id] = bcadd($cartQuantities[$id] ?? '0', $quantity, 4);
            }
            if (bccomp($price, '0', 2) === 0) {
                $price = (string) ($record?->sale_price ?? $record?->price ?? $price);
            }

            $lineTotal = DecimalMoney::lineTotal($quantity, $price, $lineDiscount);
            $subtotal = bcadd($subtotal, $lineTotal, 2);
            $isCustom = $type === SaleItemType::Custom->value;
            $rows[$key] = [
                'name' => $record?->name ?? ($isCustom && is_string($item['name'] ?? null) ? $item['name'] : 'Item indisponível'),
                'image' => $record?->imageUrl(),
                'product' => $record instanceof Product ? $record : null,
                'unit' => $type === SaleItemType::Service->value ? 'serviço' : ($record?->measurementUnit?->symbol ?? 'un'),
                'custom' => $isCustom,
                'price' => $price,
                'total' => $lineTotal,
                'can_decrement' => bccomp($quantity, '1', 4) > 0,
                'alert' => $record !== null || $isCustom ? null : 'Este item não está disponível para venda.',
            ];
        }

        foreach ($rows as &$row) {
            $product = $row['product'];
            if ($product?->tracks_stock && bccomp($cartQuantities[$product->getKey()], $product->getCurrentStockQuantity(), 4) > 0) {
                $available = self::formatQuantity($product->getCurrentStockQuantity());
                $unit = $product->measurementUnit?->symbol ?? 'un';
                $row['alert'] = "Saldo insuficiente. Disponível: {$available} {$unit}.";
            }
        }
        unset($row);

        $discount = $canDiscount ? self::decimal($discount, 2) : '0.00';

        return [
            'rows' => $rows,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => DecimalMoney::round(bcsub($subtotal, $discount, 4)),
        ];
    }

    /** @return Collection<int, Product|Service> */
    private static function records(Company $company, array $items, SaleItemType $type): Collection
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && ($item['item_type'] ?? SaleItemType::Product->value) === $type->value) {
                $id = self::recordId($item, $type);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return collect();
        }

        $query = $type === SaleItemType::Product
            ? Product::query()->with(['measurementUnit', 'inventoryBalance'])
            : Service::query();

        return $query->whereBelongsTo($company)->active()->sellable()->whereKey($ids)->get()->keyBy('id');
    }

    private static function recordId(array $item, SaleItemType $type): ?int
    {
        $id = $item[$type->value.'_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    public static function decimal(mixed $value, int $scale): string
    {
        $value = self::normalizeDecimal($value);

        return is_string($value) && preg_match(self::decimalPattern($scale), $value) ? $value : '0';
    }

    private static function normalizeDecimal(mixed $value): mixed
    {
        return is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : $value;
    }

    private static function decimalPattern(int $scale): string
    {
        return '/^[0-9]{1,10}(?:\.[0-9]{1,'.$scale.'})?$/D';
    }

    public static function formatMoney(string $amount): string
    {
        return 'R$ '.number_format((float) $amount, 2, ',', '.');
    }

    public static function formatQuantity(string $quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 4, ',', '.'), '0'), ',');
    }
}
