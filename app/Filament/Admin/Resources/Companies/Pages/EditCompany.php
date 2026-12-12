<?php

namespace App\Filament\Admin\Resources\Companies\Pages;

use App\Enums\CompanyModule;
use App\Enums\SubscriptionStatus;
use App\Filament\Admin\Resources\Companies\CompanyResource;
use App\Filament\Admin\Resources\PlatformInvoices\PlatformInvoiceActions;
use App\Models\Company;
use App\Services\Company\CompanyModuleService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCompany extends EditRecord
{
    protected static string $resource = CompanyResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Company $company */
        $company = $this->getRecord();

        return [
            PlatformInvoiceActions::issue($company),
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (($data['subscription_status'] ?? null) === SubscriptionStatus::Active->value) {
            $data['trial_ends_at'] = null;
        }

        if ($data['clear_audio_key'] ?? false) {
            $data['audio_api_key'] = null;
        }
        unset($data['clear_audio_key']);
        if (! in_array(CompanyModule::AudioTranscription->value, $data['enabled_modules'] ?? [], true)) {
            $data['audio_key_source'] = 'company';
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $this->data['audio_api_key'] = null;
        $this->data['clear_audio_key'] = false;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $company = parent::handleRecordUpdate($record, $data);

        if (isset($data['enabled_modules'])) {
            app(CompanyModuleService::class)->syncModules($company, $data['enabled_modules']);
        }

        return $company->refresh();
    }
}
