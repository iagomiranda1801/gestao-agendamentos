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
                TextEntry::make('created_at')->label('Data do registro')->dateTime('d/m/Y H:i', timezone: $timezone)->placeholder('—'),
                TextEntry::make('occurred_at')->label('Data do atendimento')->dateTime('d/m/Y H:i', timezone: $timezone),
                TextEntry::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'finalized' ? 'Finalizada' : 'Rascunho'),
                TextEntry::make('finalized_at')->label('Finalizada em')->dateTime('d/m/Y H:i', timezone: $timezone)->placeholder('—'),
            ])->columns(3),
            Section::make('Registro clínico')->schema([
                self::clinicalText('chief_complaint', 'Queixa / relato'),
                self::clinicalText('clinical_assessment', 'Avaliação clínica'),
                self::clinicalText('procedure_performed', 'Procedimento / conduta'),
                TextEntry::make('teeth')->label('Dentes envolvidos')->placeholder('—')->visible($dental),
                self::clinicalText('materials_medications', 'Materiais e medicamentos'),
                self::clinicalText('anesthetic', 'Anestésico e quantidade')->visible($dental),
                self::clinicalText('complications', 'Intercorrências'),
                self::clinicalText('guidance', 'Orientações fornecidas'),
                self::clinicalText('next_steps', 'Conduta e próximos passos'),
                TextEntry::make('recommended_return_at')->label('Retorno recomendado')->date('d/m/Y')->placeholder('—'),
            ])->columns(2),
            Section::make('Adendos')->schema([
                RepeatableEntry::make('addenda')->label('')->placeholder('Nenhum adendo registrado')->schema([
                    self::clinicalText('reason', 'Justificativa'),
                    self::clinicalText('content', 'Conteúdo'),
                    TextEntry::make('author.name')->label('Autor'),
                    TextEntry::make('recorded_at')->label('Registrado em')->dateTime('d/m/Y H:i', timezone: $timezone),
                ])->columns(2),
            ]),
        ]);
    }

    private static function clinicalText(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)->label($label)->placeholder('—')
            ->extraAttributes(['style' => 'white-space: pre-wrap; overflow-wrap: anywhere;']);
    }
}
