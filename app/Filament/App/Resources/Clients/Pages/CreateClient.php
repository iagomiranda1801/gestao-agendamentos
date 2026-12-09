<?php

namespace App\Filament\App\Resources\Clients\Pages;

use App\Filament\App\Concerns\FillsFromOperationsAssistant;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Pages\CreateRecord;
use App\Models\Company;
use App\Services\Client\ClientService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class CreateClient extends CreateRecord
{
    use FillsFromOperationsAssistant;

    protected static string $resource = ClientResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return app(ClientService::class)->create($company, $data);
    }

    protected function getRedirectUrl(): string
    {
        $company = Filament::getTenant();
        $resource = static::getResource();

        if (
            $company instanceof Company
            && $company->usesClinicalChart()
            && $resource::hasPage('view')
            && $resource::canView($this->getRecord())
        ) {
            return $this->getResourceUrl('view', $this->getRedirectUrlParameters());
        }

        if ($resource::hasPage('edit') && $resource::canEdit($this->getRecord())) {
            return $this->getResourceUrl('edit', $this->getRedirectUrlParameters());
        }

        return $this->getResourceUrl(parameters: $this->getRedirectUrlParameters());
    }
}
