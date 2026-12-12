<?php

namespace App\Filament\App\Resources\ExpenseCategories\Pages;

use App\Filament\App\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Filament\App\Support\UsageGuide;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListExpenseCategories extends ListRecords
{
    protected static string $resource = ExpenseCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('guide')
                ->label('Me guie na tela')
                ->color('gray')
                ->icon(Heroicon::OutlinedAcademicCap)
                ->visible(fn (): bool => UsageGuide::ExpenseCategory->allowed())
                ->url(fn (): string => UsageGuide::ExpenseCategory->url()),
            CreateAction::make(),
        ];
    }
}
