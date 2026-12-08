<?php

namespace App\Filament\App\Resources\Concerns;

use App\Services\Stock\StockCostCalculator;

class StockDocumentItemPreview
{
    public static function decimal(mixed $value, int $scale): ?string
    {
        if (! is_numeric($value) || ! preg_match('/^[+\-]?\d*\.?(\d*)$/D', (string) $value, $matches) || strlen($matches[1]) > $scale) {
            return null;
        }

        return bccomp((string) $value, '0', $scale) >= 0 ? (string) $value : null;
    }

    public static function subtotal(mixed $quantity, mixed $unitCost): ?string
    {
        $quantity = self::decimal($quantity, 4);
        $unitCost = self::decimal($unitCost, 6);

        if ($quantity === null || $unitCost === null || bccomp($quantity, '0', 4) <= 0) {
            return null;
        }

        return app(StockCostCalculator::class)->calculateLineTotal($quantity, $unitCost);
    }

    public static function money(string $amount): string
    {
        return 'R$ '.number_format((float) $amount, 2, ',', '.');
    }
}
