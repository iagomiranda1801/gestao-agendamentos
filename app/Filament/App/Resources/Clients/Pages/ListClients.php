<?php

namespace App\Filament\App\Resources\Clients\Pages;

use App\Filament\App\Resources\Clients\ClientResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListClients extends ListRecords
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('clientGuide')
                ->label('Aprender a cadastrar')
                ->icon(Heroicon::OutlinedAcademicCap)
                ->color('gray')
                ->visible(fn (): bool => CreateClient::canGuideClient())
                ->url(fn (): string => CreateClient::clientGuideUrl()),
        ];
    }
}
