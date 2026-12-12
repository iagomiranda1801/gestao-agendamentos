<?php

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Filament\App\Pages\ImportNfePage;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Support\UsageGuide;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListPurchases extends ListRecords
{
    protected static string $resource = PurchaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importNfe')
                ->label('Importar XML da NF-e')
                ->icon(Heroicon::OutlinedDocumentArrowUp)
                ->color('gray')
                ->url(fn (): string => ImportNfePage::getUrl())
                ->visible(fn (): bool => ImportNfePage::canAccess()),
            Action::make('guide')
                ->label('Me guie na tela')
                ->color('gray')
                ->icon(Heroicon::OutlinedAcademicCap)
                ->visible(fn (): bool => UsageGuide::Purchase->allowed())
                ->url(fn (): string => UsageGuide::Purchase->url()),
            CreateAction::make(),
        ];
    }
}
