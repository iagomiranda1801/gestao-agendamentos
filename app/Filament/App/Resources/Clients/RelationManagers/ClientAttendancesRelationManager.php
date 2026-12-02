<?php

namespace App\Filament\App\Resources\Clients\RelationManagers;

use App\Filament\App\Resources\Attendances\AttendanceResource;
use App\Filament\App\Resources\Clients\Pages\ViewClientHistory;
use App\Models\Attendance;
use App\Services\Company\CompanyPermissionService;
use App\Support\CompanyDateTime;
use App\Support\CompanyTerminology;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientAttendancesRelationManager extends RelationManager
{
    protected static string $relationship = 'attendances';

    protected static ?string $relatedResource = AttendanceResource::class;

    protected static ?string $title = 'Atendimentos';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): Builder {
                abort_unless(ViewClientHistory::canAccess(['record' => $this->getOwnerRecord()]), 403);

                return app(CompanyPermissionService::class)->scopeAgenda($query, auth()->user(), Filament::getTenant());
            })
            ->columns([
                TextColumn::make('completed_at')
                    ->label('Concluído em')
                    ->dateTime('d/m/Y H:i', timezone: fn (): string => CompanyDateTime::timezone(Filament::getTenant()))
                    ->sortable(),
                TextColumn::make('service_name_snapshot')->label('Serviço')->searchable()->wrap(),
                TextColumn::make('professional_name_snapshot')->label(CompanyTerminology::professional())->wrap(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Ver atendimento')
                    ->url(fn (Attendance $record): string => AttendanceResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('completed_at', 'desc')
            ->emptyStateHeading('Nenhum atendimento registrado');
    }
}
