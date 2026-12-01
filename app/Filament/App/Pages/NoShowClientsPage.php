<?php

namespace App\Filament\App\Pages;

use App\Enums\AppointmentStatus;
use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Resources\Appointments\AppointmentResource;
use App\Models\Appointment;
use App\Models\Company;
use App\Services\Company\CompanyPermissionService;
use App\Support\CompanyDateTime;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class NoShowClientsPage extends Page implements HasTable
{
    use InteractsWithTable;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'clientes-que-nao-compareceram';

    protected static ?string $navigationLabel = 'Faltas de clientes';

    protected static ?string $title = 'Clientes que não compareceram';

    protected static string|UnitEnum|null $navigationGroup = 'Relatórios';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewAppointments;
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Scheduling;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function company(): Company
    {
        $company = Filament::getTenant();
        abort_unless($company instanceof Company, 403);

        return $company;
    }

    protected function reportQuery(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return app(CompanyPermissionService::class)->scopeAgenda(
            Appointment::query()->where('company_id', $this->company()->getKey()),
            auth()->user(),
            $this->company(),
        )->where('status', AppointmentStatus::NoShow)
            ->where('start_at', '<=', now())
            ->with(['client', 'professional']);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.app.partials.no-show-clients-summary')
                ->viewData(['summary' => $this->summary()]),
            EmbeddedTable::make(),
        ]);
    }

    /** @return array{absences: int, clients: int} */
    public function summary(): array
    {
        $query = $this->getFilteredTableQuery();

        return [
            'absences' => (clone $query)->count(),
            'clients' => (clone $query)->distinct()->count('client_id'),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->reportQuery())
            ->columns([
                TextColumn::make('client_name_snapshot')
                    ->label('Cliente')
                    ->state(fn (Appointment $record): string => $record->client?->name ?? $record->client_name_snapshot ?? 'Cliente removido')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('client_name_snapshot', 'like', "%{$search}%")
                        ->orWhereHas('client', fn (Builder $clients): Builder => $clients->where('name', 'like', "%{$search}%"))))
                    ->wrap(),
                TextColumn::make('client_phone_snapshot')
                    ->label('Telefone')
                    ->state(fn (Appointment $record): ?string => $record->client?->phone ?? $record->client_phone_snapshot)
                    ->visible(fn (): bool => CurrentCompanyAccess::allows(CompanyPermission::ViewClientContacts)),
                TextColumn::make('start_at')
                    ->label('Data e hora agendada')
                    ->formatStateUsing(fn ($state, Appointment $record): string => CompanyDateTime::formatLocal($this->company(), $record->start_at))
                    ->sortable(),
                TextColumn::make('service_name_snapshot')
                    ->label('Serviço')
                    ->placeholder('A definir no atendimento')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('professional.name')->label('Profissional')->placeholder('—'),
            ])
            ->filters([
                Filter::make('period')
                    ->label('Data do agendamento')
                    ->schema([
                        DatePicker::make('from')->label('De')
                            ->default(fn (): string => CompanyDateTime::nowLocal($this->company())->startOfMonth()->toDateString()),
                        DatePicker::make('until')->label('Até')
                            ->default(fn (): string => CompanyDateTime::nowLocal($this->company())->toDateString()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (filled($data['from'] ?? null)) {
                            $query->where('start_at', '>=', CompanyDateTime::parseLocal($this->company(), $data['from'], '00:00:00')->utc());
                        }

                        if (filled($data['until'] ?? null)) {
                            $query->where('start_at', '<', CompanyDateTime::parseLocal($this->company(), $data['until'], '00:00:00')->addDay()->utc());
                        }

                        return $query;
                    })
                    ->indicateUsing(fn (array $data): array => array_filter([
                        filled($data['from'] ?? null) ? 'De: '.date('d/m/Y', strtotime($data['from'])) : null,
                        filled($data['until'] ?? null) ? 'Até: '.date('d/m/Y', strtotime($data['until'])) : null,
                    ])),
                SelectFilter::make('professional_id')
                    ->label('Profissional')
                    ->relationship('professional', 'name', fn (Builder $query): Builder => $query
                        ->where('company_id', $this->company()->getKey())
                        ->whereIn('id', $this->reportQuery()->select('professional_id'))),
                SelectFilter::make('service_id')
                    ->label('Serviço')
                    ->relationship('service', 'name', fn (Builder $query): Builder => $query->where('company_id', $this->company()->getKey())),
            ])
            ->deferFilters(false)
            ->defaultSort('start_at', 'desc')
            ->recordActions([
                Action::make('appointment')->label('Ver agendamento')->icon(Heroicon::OutlinedEye)
                    ->url(fn (Appointment $record): string => AppointmentResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('Nenhuma falta encontrada')
            ->emptyStateDescription('Não há agendamentos marcados como não compareceu nos filtros selecionados.')
            ->paginated([10, 25, 50, 100]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label('Exportar CSV')->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => CurrentCompanyAccess::allows(CompanyPermission::ExportClients))
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    public function exportCsv(): StreamedResponse
    {
        abort_unless(static::canAccess() && CurrentCompanyAccess::allows(CompanyPermission::ExportClients), 403);

        $company = $this->company();
        $query = $this->getFilteredSortedTableQuery();
        $showContacts = CurrentCompanyAccess::allows(CompanyPermission::ViewClientContacts);

        return response()->streamDownload(function () use ($company, $query, $showContacts): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $headers = ['Cliente'];
            if ($showContacts) {
                $headers[] = 'Telefone';
            }
            fputcsv($out, [...$headers, 'Data e hora agendada', 'Serviço', 'Profissional', 'Status'], ';', escape: '');

            foreach ($query->lazy(500) as $appointment) {
                $row = [$appointment->client?->name ?? $appointment->client_name_snapshot ?? 'Cliente removido'];
                if ($showContacts) {
                    $row[] = $appointment->client?->phone ?? $appointment->client_phone_snapshot;
                }
                fputcsv($out, [...$row,
                    CompanyDateTime::formatLocal($company, $appointment->start_at),
                    $appointment->service_name_snapshot,
                    $appointment->professional?->name,
                    AppointmentStatus::NoShow->label(),
                ], ';', escape: '');
            }

            fclose($out);
        }, 'faltas-clientes-'.CompanyDateTime::nowLocal($company)->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
