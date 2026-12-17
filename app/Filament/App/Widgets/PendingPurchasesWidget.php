<?php

namespace App\Filament\App\Widgets;

use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Models\StockDocument;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;

class PendingPurchasesWidget extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.app.widgets.pending-purchases-widget';

    public static function canView(): bool
    {
        return static::canRegularize() && static::pending()->exists();
    }

    private static function canRegularize(): bool
    {
        return PurchaseResource::canViewAny() && RegisterExpensePage::canAccess();
    }

    private static function pending(): Builder
    {
        return StockDocument::query()->whereBelongsTo(Filament::getTenant())->purchasesWithoutPayable();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canRegularize(), 403);

        $summary = static::pending()->toBase()
            ->selectRaw('COUNT(*) AS quantity, SUM(ROUND(total_amount, 2)) AS total')->first();

        return [
            'count' => (int) $summary->quantity,
            'total' => 'R$ '.number_format((float) $summary->total, 2, ',', '.'),
            'url' => PurchaseResource::getUrl('index', ['filters' => ['withoutPayable' => ['isActive' => 1]]]),
        ];
    }
}
