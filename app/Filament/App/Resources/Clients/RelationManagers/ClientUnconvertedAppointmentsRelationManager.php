<?php

namespace App\Filament\App\Resources\Clients\RelationManagers;

use App\Enums\AppointmentStatus;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Clients\Pages\ViewClientHistory;
use App\Models\Appointment;
use App\Services\Company\CompanyPermissionService;
use App\Support\CompanyDateTime;
use App\Support\CompanyTerminology;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientUnconvertedAppointmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'appointments';

    protected static ?string $relatedResource = AppointmentResource::class;

    protected static ?string $title = 'Agendamentos sem atendimento';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): Builder {
                abort_unless(ViewClientHistory::canAccess(['record' => $this->getOwnerRecord()]), 403);

                return app(CompanyPermissionService::class)->scopeAgenda($query, auth()->user(), Filament::getTenant())
                    ->whereDoesntHave('attendance')
                    ->where(fn (Builder $query): Builder => $query
                        ->where('end_at', '<=', CompanyDateTime::nowUtc())
                        ->orWhereIn('status', [AppointmentStatus::Cancelled, AppointmentStatus::NoShow]));
            })
            ->columns([
                TextColumn::make('start_at')
                    ->label('Agendado para')
                    ->dateTime('d/m/Y H:i', timezone: fn (): string => CompanyDateTime::timezone(Filament::getTenant()))
                    ->sortable(),
                TextColumn::make('service_name_snapshot')->label('Serviço')->placeholder('A definir')->searchable()->wrap(),
                TextColumn::make('professional.name')->label(CompanyTerminology::professional())->placeholder('—')->wrap(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (AppointmentStatus $state): string => $state->label())
                    ->color(fn (AppointmentStatus $state): string => match ($state) {
                        AppointmentStatus::Cancelled => 'gray',
                        AppointmentStatus::NoShow => 'danger',
                        default => 'warning',
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Ver agendamento')
                    ->url(fn (Appointment $record): string => AppointmentResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('start_at', 'desc')
            ->emptyStateHeading('Nenhum agendamento sem atendimento no histórico');
    }
}
