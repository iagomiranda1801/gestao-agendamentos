<?php

namespace App\Filament\App\Resources\ClinicalEntries\Pages;

use App\Filament\App\Resources\ClinicalEntries\ClinicalEntryResource;
use App\Filament\App\Resources\Pages\EditRecord;
use App\Models\Company;
use App\Services\Clinical\ClinicalAuditService;
use App\Services\Clinical\DentalClinicalEntryService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditClinicalEntry extends EditRecord
{
    protected static string $resource = ClinicalEntryResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        /** @var Company $company */
        $company = Filament::getTenant();
        app(ClinicalAuditService::class)->record($company, $this->record->client, auth()->user(), 'clinical_entry.viewed', $this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('finalize')
                ->label('Finalizar evolução')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => Gate::allows('update', $this->record) && Gate::allows('finalize', $this->record))
                ->action(function (): void {
                    Gate::authorize('update', $this->record);
                    Gate::authorize('finalize', $this->record);

                    /** @var Company $company */
                    $company = Filament::getTenant();

                    try {
                        $data = $this->form->getState(shouldCallHooksBefore: false);
                        $this->record = app(DentalClinicalEntryService::class)->updateAndFinalize($company, $this->record, auth()->user(), $data);
                    } catch (ValidationException $exception) {
                        foreach ($exception->errors() as $field => $messages) {
                            $this->addError(str_starts_with($field, 'data.') ? $field : "data.{$field}", $messages[0]);
                        }
                        $this->notifyValidationException($exception);

                        return;
                    }

                    Notification::make()->success()->title('Evolução finalizada')->send();
                    $resource = static::getResource();
                    $url = $resource::canView($this->record)
                        ? $resource::getUrl('view', ['record' => $this->record])
                        : Filament::getCurrentPanel()->getRedirectUrl($company);

                    if ($url !== null) {
                        $this->redirect($url);
                    }
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Company $company */ $company = Filament::getTenant();

        return app(DentalClinicalEntryService::class)->updateDraft($company, $record, auth()->user(), $data);
    }
}
