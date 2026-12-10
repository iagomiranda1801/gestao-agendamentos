<?php

namespace App\Filament\App\Resources\WhatsAppCampaigns\Pages;

use App\Filament\App\Resources\WhatsAppCampaigns\WhatsAppCampaignResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListWhatsAppCampaigns extends ListRecords
{
    protected static string $resource = WhatsAppCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova campanha'),
            Action::make('campaignGuide')
                ->label('Aprender a criar campanha')
                ->icon(Heroicon::OutlinedAcademicCap)
                ->color('gray')
                ->visible(fn (): bool => CreateWhatsAppCampaign::canGuideCampaign())
                ->url(fn (): string => CreateWhatsAppCampaign::campaignGuideUrl()),
        ];
    }
}
