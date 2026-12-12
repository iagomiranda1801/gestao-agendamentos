<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Support\UsageGuide;
use App\Models\UsageGuideProgress;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Computed;

class UsageGuidesPage extends Page
{
    protected static ?string $slug = 'guias-de-uso';

    protected static ?string $title = 'Guias de Uso';

    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected string $view = 'filament.app.pages.usage-guides';

    public string $search = '';

    public static function canAccess(): bool
    {
        if (! UsageGuide::enabled()) {
            return false;
        }

        foreach (UsageGuide::cases() as $guide) {
            if ($guide->allowed()) {
                return true;
            }
        }

        return false;
    }

    #[Computed]
    public function progress(): array
    {
        abort_unless(static::canAccess(), 403);

        return UsageGuideProgress::query()
            ->where('company_id', Filament::getTenant()->getKey())
            ->where('user_id', auth()->id())
            ->pluck('completed_at', 'guide')->all();
    }
}
