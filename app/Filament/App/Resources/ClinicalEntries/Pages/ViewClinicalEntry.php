<?php

namespace App\Filament\App\Resources\ClinicalEntries\Pages;

use App\Enums\CompanyPermission;
use App\Filament\App\Resources\ClinicalEntries\ClinicalEntryResource;
use App\Models\Company;
use App\Services\Clinical\ClinicalAuditService;
use App\Services\Clinical\ClinicalAuthorizationService;
use App\Services\Clinical\DentalClinicalEntryService;
use App\Support\CompanyDateTime;
use App\Support\CompanyTerminology;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class ViewClinicalEntry extends ViewRecord
{
    protected static string $resource = ClinicalEntryResource::class;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        /** @var Company $company */
        $company = Filament::getTenant();
        app(ClinicalAuthorizationService::class)->authorize(
            auth()->user(), $company, CompanyPermission::ViewClinicalRecords, $this->getRecord()->client,
        );
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->loadAddenda();
        /** @var Company $company */
        $company = Filament::getTenant();
        app(ClinicalAuditService::class)->record($company, $this->record->client, auth()->user(), 'clinical_entry.viewed', $this->record);
    }

    protected function loadAddenda(): void
    {
        $this->record->load(['addenda' => fn ($query) => $query->with('author')->orderBy('recorded_at')->orderBy('id')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('addendum')
                ->label('Adicionar adendo')
                ->visible(fn (): bool => Gate::allows('addAddendum', $this->record))
                ->schema([
                    Textarea::make('reason')->label('Justificativa')->required(),
                    Textarea::make('content')->label('Conteúdo do adendo')->required(),
                ])
                ->action(function (array $data): void {
                    Gate::authorize('addAddendum', $this->record);
                    /** @var Company $company */
                    $company = Filament::getTenant();
                    app(DentalClinicalEntryService::class)->addAddendum(
                        $company, $this->record, auth()->user(), $data['reason'], $data['content'],
                    );
                    $this->loadAddenda();
                    Notification::make()->success()->title('Adendo registrado')->send();
                }),
            Action::make('list')->label('Voltar para evoluções')->url(static::getResource()::getUrl('index')),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        $timezone = CompanyDateTime::timezone(Filament::getTenant());
        $dental = Filament::getTenant()->isDentalClinic();

        return $schema->components([
            Section::make('Identificação')->schema([
                TextEntry::make('client.name')->label('Paciente'),
                TextEntry::make('professional.name')->label(CompanyTerminology::professional()),
                TextEntry::make('author.name')->label('Autor'),
                TextEntry::make('occurred_at')->label('Data e hora')->dateTime('d/m/Y H:i', timezone: $timezone),
                TextEntry::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'finalized' ? 'Finalizada' : 'Rascunho'),
                TextEntry::make('finalized_at')->label('Finalizada em')->dateTime('d/m/Y H:i', timezone: $timezone)->placeholder('—'),
            ])->columns(3),
            Section::make('Registro clínico')->schema([
                TextEntry::make('chief_complaint')->label('Queixa / relato')->placeholder('—'),
                TextEntry::make('clinical_assessment')->label('Avaliação clínica')->placeholder('—'),
                TextEntry::make('procedure_performed')->label('Procedimento / conduta')->placeholder('—'),
                TextEntry::make('teeth')->label('Dentes envolvidos')->placeholder('—')->visible($dental),
                TextEntry::make('materials_medications')->label('Materiais e medicamentos')->placeholder('—'),
                TextEntry::make('anesthetic')->label('Anestésico e quantidade')->placeholder('—')->visible($dental),
                TextEntry::make('complications')->label('Intercorrências')->placeholder('—'),
                TextEntry::make('guidance')->label('Orientações fornecidas')->placeholder('—'),
                TextEntry::make('next_steps')->label('Conduta e próximos passos')->placeholder('—'),
                TextEntry::make('recommended_return_at')->label('Retorno recomendado')->date('d/m/Y')->placeholder('—'),
            ])->columns(2),
            Section::make('Adendos')->schema([
                RepeatableEntry::make('addenda')->label('')->placeholder('Nenhum adendo registrado')->schema([
                    TextEntry::make('reason')->label('Justificativa'),
                    TextEntry::make('content')->label('Conteúdo'),
                    TextEntry::make('author.name')->label('Autor'),
                    TextEntry::make('recorded_at')->label('Registrado em')->dateTime('d/m/Y H:i', timezone: $timezone),
                ])->columns(2),
            ]),
        ]);
    }
}
