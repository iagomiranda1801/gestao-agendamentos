<?php

namespace App\Filament\App\Resources\Clients\Pages;

use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\Clients\RelationManagers\ClientAttendancesRelationManager;
use App\Filament\App\Resources\Clients\RelationManagers\ClientUnconvertedAppointmentsRelationManager;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ViewClientHistory extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected static ?string $breadcrumb = 'Histórico';

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return parent::canAccess($parameters)
            && AppointmentResource::canViewAny()
            && (! $record instanceof Client || ClientResource::canView($record));
    }

    public static function makeHistoryAction(): Action
    {
        return Action::make('history')
            ->label('Histórico')
            ->icon(Heroicon::OutlinedClock)
            ->url(fn (Client $record): string => ClientResource::getUrl('history', ['record' => $record]))
            ->visible(fn (Client $record): bool => static::canAccess(['record' => $record]));
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);
    }

    public function getTitle(): string
    {
        return 'Histórico de '.$this->getRecord()->name;
    }

    protected function getAllRelationManagers(): array
    {
        return [
            ClientAttendancesRelationManager::class,
            ClientUnconvertedAppointmentsRelationManager::class,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getRelationManagersContentComponent()]);
    }
}
