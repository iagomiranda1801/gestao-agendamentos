<?php

namespace App\Filament\App\Resources\ClinicalEntries;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Filament\App\Concerns\RequiresCompanyModuleResource;
use App\Filament\App\Concerns\RequiresCompanyPermissionResource;
use App\Filament\App\Resources\ClinicalEntries\Pages\CreateClinicalEntry;
use App\Filament\App\Resources\ClinicalEntries\Pages\EditClinicalEntry;
use App\Filament\App\Resources\ClinicalEntries\Pages\ListClinicalEntries;
use App\Filament\App\Resources\ClinicalEntries\Pages\ViewClinicalEntry;
use App\Filament\App\Resources\ClinicalEntries\Schemas\ClinicalEntryForm;
use App\Models\DentalClinicalEntry;
use App\Services\Clinical\DentalClinicalEntryService;
use App\Support\CompanyDateTime;
use App\Support\CompanyTerminology;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ClinicalEntryResource extends Resource
{
    use RequiresCompanyModuleResource;
    use RequiresCompanyPermissionResource {
        RequiresCompanyPermissionResource::canViewAny insteadof RequiresCompanyModuleResource;
    }

    protected static ?string $model = DentalClinicalEntry::class;

    protected static ?string $slug = 'evolucoes-clinicas';

    protected static ?string $modelLabel = 'evolução clínica';

    protected static ?string $pluralModelLabel = 'evoluções clínicas';

    protected static ?string $navigationLabel = 'Evoluções clínicas';

    protected static string|UnitEnum|null $navigationGroup = 'Clínico';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewClinicalRecords;
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::ClinicalRecords;
    }

    public static function form(Schema $schema): Schema
    {
        return ClinicalEntryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('created_at')->label('Data do registro')
                ->dateTime('d/m/Y H:i', timezone: fn (): string => CompanyDateTime::timezone(Filament::getTenant()))
                ->placeholder('—')->sortable(),
            TextColumn::make('client.name')->label('Paciente')->searchable()->sortable(),
            TextColumn::make('professional.name')->label(CompanyTerminology::professional())->searchable(),
            TextColumn::make('procedure_performed')->label('Procedimento')->limit(50)->placeholder('—'),
            TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn (string $state): string => $state === 'finalized' ? 'Finalizada' : 'Rascunho'),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->recordActions([
                ViewAction::make()
                    ->label('Visualizar')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (DentalClinicalEntry $record): string => static::getUrl('view', ['record' => $record])),
                EditAction::make()
                    ->label('Editar')
                    ->url(fn (DentalClinicalEntry $record): string => static::getUrl('edit', ['record' => $record])),
                DeleteAction::make()
                    ->label('Excluir rascunho')
                    ->keyBindings([])
                    ->modalHeading('Excluir rascunho de evolução?')
                    ->modalDescription(fn (DentalClinicalEntry $record): string => $record->client->name.' · '
                        .CompanyDateTime::formatLocal($record->company, $record->occurred_at))
                    ->modalSubmitActionLabel('Excluir rascunho')
                    ->successNotificationTitle('Rascunho excluído')
                    // A confirmação já aberta pode chegar depois da finalização. O serviço revalida o registro sob bloqueio.
                    ->authorize(fn (DeleteAction $action, DentalClinicalEntry $record, ListClinicalEntries $livewire): bool => static::canDelete($record)
                        || ($action->getNestingIndex() !== null && $livewire->getOriginallyMountedActionIndex() !== null))
                    ->mountUsing(fn (DentalClinicalEntry $record) => Gate::authorize('delete', $record))
                    ->using(function (DentalClinicalEntry $record): bool {
                        try {
                            return app(DentalClinicalEntryService::class)->deleteDraft(Filament::getTenant(), $record, auth()->user());
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return false;
                        }
                    }),
            ])
            ->recordUrl(fn (DentalClinicalEntry $record): string => static::getUrl('view', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClinicalEntries::route('/'),
            'create' => CreateClinicalEntry::route('/create'),
            'view' => ViewClinicalEntry::route('/{record}'),
            'edit' => EditClinicalEntry::route('/{record}/edit'),
        ];
    }
}
