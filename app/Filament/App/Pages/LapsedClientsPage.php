<?php

namespace App\Filament\App\Pages;

use App\Enums\ClientRetentionBand;
use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\WhatsAppAutomationType;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Models\Client;
use App\Models\Company;
use App\Services\Clients\ClientRetentionRow;
use App\Services\Clients\ClientRetentionService;
use App\Services\WhatsApp\Automations\WhatsAppAutomationService;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class LapsedClientsPage extends Page implements HasTable
{
    use InteractsWithTable;
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'clientes-sumidos';

    protected static ?string $navigationLabel = 'Clientes sumidos';

    protected static ?string $title = 'Clientes pra reconquistar';

    protected static string|UnitEnum|null $navigationGroup = 'Relatórios';

    protected static ?int $navigationSort = 0;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserMinus;

    /** @var array<int, ClientRetentionRow>|null */
    protected ?array $rowsById = null;

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewLapsedClients;
    }

    public static function canAccess(): bool
    {
        return static::tenantHasRequiredModule()
            && (CurrentCompanyAccess::allows(CompanyPermission::ViewLapsedClients)
                || CurrentCompanyAccess::allows(CompanyPermission::ViewClients));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Scheduling;
    }

    protected function company(): Company
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        return $company;
    }

    protected function service(): ClientRetentionService
    {
        return app(ClientRetentionService::class);
    }

    /**
     * @return array<int, ClientRetentionRow>
     */
    protected function rows(): array
    {
        return $this->rowsById ??= $this->service()->lapsed($this->company())
            ->keyBy(fn (ClientRetentionRow $row): int => $row->clientId)
            ->all();
    }

    public function rowFor(Client $client): ?ClientRetentionRow
    {
        return $this->rows()[$client->getKey()] ?? null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            ViewComponent::make('filament.app.partials.client-retention-summary')
                ->viewData([
                    'summary' => $this->service()->summary($this->company()),
                    'minDays' => $this->service()->minDays($this->company()),
                    'linkBase' => static::getUrl(),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->tableQuery())
            ->columns([
                TextColumn::make('name')
                    ->label('Cliente')
                    ->searchable()
                    ->weight('medium')
                    ->description(fn (Client $record): ?string => $record->phone),
                TextColumn::make('last_service')
                    ->label('Último serviço')
                    ->state(fn (Client $record): string => $this->rowFor($record)?->lastService ?? '—')
                    ->wrap(),
                TextColumn::make('days_since')
                    ->label('Última visita')
                    ->state(fn (Client $record): string => ($row = $this->rowFor($record))
                        ? 'há '.$row->daysSince.' dias'
                        : '—')
                    ->description(fn (Client $record): ?string => ($row = $this->rowFor($record))
                        ? Carbon::parse($row->lastVisitAt)->timezone(config('app.timezone'))->format('d/m/Y')
                        : null),
                TextColumn::make('rhythm')
                    ->label('Ritmo')
                    ->state(fn (Client $record): string => ($row = $this->rowFor($record))
                        ? 'a cada '.$row->rhythmDays.' dias'
                        : '—')
                    ->description(fn (Client $record): ?string => ($row = $this->rowFor($record))
                        ? $row->visits.' visita(s)'
                        : null),
                TextColumn::make('total_spent')
                    ->label('Total gasto')
                    ->state(fn (Client $record): float => $this->rowFor($record)?->totalSpent ?? 0)
                    ->money('BRL', locale: 'pt_BR'),
                TextColumn::make('band')
                    ->label('Faixa')
                    ->badge()
                    ->state(fn (Client $record): string => $this->rowFor($record)?->band->label() ?? '—')
                    ->color(fn (Client $record): string => $this->rowFor($record)?->band->color() ?? 'gray'),
            ])
            ->filters([
                SelectFilter::make('band')
                    ->label('Faixa')
                    ->options(ClientRetentionBand::options())
                    ->default(fn (): ?string => ClientRetentionBand::tryFrom((string) request()->query('faixa'))?->value)
                    ->query(function (Builder $query, array $data): Builder {
                        $band = ClientRetentionBand::tryFrom((string) ($data['value'] ?? ''));

                        if ($band === null) {
                            return $query;
                        }

                        return $query->whereIn('clients.id', $this->service()->lapsedClientIds($this->company(), $band) ?: [0]);
                    }),
            ])
            ->recordActions([
                Action::make('whatsapp')
                    ->label('WhatsApp')
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->color('success')
                    ->url(fn (Client $record): ?string => ($row = $this->rowFor($record))
                        ? $this->service()->whatsappUrl($row, $this->company())
                        : null, shouldOpenInNewTab: true)
                    ->visible(fn (Client $record): bool => filled($record->phone_normalized ?: $record->phone)),
            ])
            ->toolbarActions([
                BulkAction::make('sendWinBack')
                    ->label('Enviar reconquista no WhatsApp')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->requiresConfirmation()
                    ->modalHeading('Enviar reconquista')
                    ->modalDescription('Usa a mensagem da automação de Reconquista. Só recebe quem aceitou marketing no WhatsApp, respeitando o horário permitido, o intervalo entre envios e o limite diário.')
                    ->action(fn (EloquentCollection $records) => $this->sendWinBack($records))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->recordUrl(fn (Client $record): string => ClientResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading('Nenhum cliente sumido')
            ->emptyStateDescription('Todo mundo está dentro do ritmo de visitas. 🎉')
            ->paginated([10, 25, 50, 100]);
    }

    protected function tableQuery(): Builder
    {
        $ids = array_keys($this->rows());
        $query = Client::query()->where('clients.company_id', $this->company()->getKey());

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->whereIn('clients.id', $ids);

        $cases = collect($ids)
            ->map(fn (int $id, int $position): string => 'WHEN '.(int) $id.' THEN '.(int) $position)
            ->implode(' ');

        return $query->orderByRaw("CASE clients.id {$cases} ELSE ".count($ids).' END');
    }

    protected function sendWinBack(EloquentCollection $records): void
    {
        $company = $this->company();
        $automations = app(WhatsAppAutomationService::class);

        if (! $automations->getOrCreate($company, WhatsAppAutomationType::WinBack)->is_enabled) {
            Notification::make()
                ->title('Ative a Reconquista nas Automações WhatsApp')
                ->body('O envio em massa usa a mensagem e as regras da automação "Reconquista".')
                ->warning()
                ->send();

            return;
        }

        $queued = 0;

        foreach ($records as $client) {
            if ($client instanceof Client && (int) $client->company_id === (int) $company->getKey() && $automations->sendWinBack($client)) {
                $queued++;
            }
        }

        $skipped = $records->count() - $queued;

        Notification::make()
            ->title($queued.' mensagem(ns) de reconquista na fila')
            ->body($skipped > 0 ? $skipped.' ignorado(s): sem aceite de marketing, já receberam recentemente, fora do horário ou limite atingido.' : null)
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Exportar CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
            Action::make('settings')
                ->label('Ritmo mínimo')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('gray')
                ->visible(fn (): bool => SchedulingSettingsPage::canAccess())
                ->fillForm(fn (): array => ['min_days' => $this->service()->minDays($this->company())])
                ->schema([
                    TextInput::make('min_days')
                        ->label('Mínimo de dias para considerar sumido')
                        ->helperText('Mesmo quem vem toda semana só entra na lista depois desse prazo.')
                        ->numeric()
                        ->minValue(7)
                        ->maxValue(365)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $this->service()->setMinDays($this->company(), (int) $data['min_days']);
                    $this->rowsById = null;

                    Notification::make()->title('Ritmo mínimo atualizado')->success()->send();
                }),
            Action::make('refresh')
                ->label('Atualizar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(function (): void {
                    $this->service()->forget($this->company());
                    $this->rowsById = null;
                }),
        ];
    }

    public function exportCsv(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);

        $company = $this->company();
        $rows = $this->service()->lapsed($company);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Cliente', 'Telefone', 'Último serviço', 'Última visita', 'Dias sem vir', 'Ritmo (dias)', 'Visitas', 'Total gasto', 'Ticket médio', 'Valor mensal em risco', 'Faixa', 'Aceita marketing'], ';');

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->name,
                    $row->phone,
                    $row->lastService,
                    Carbon::parse($row->lastVisitAt)->timezone(config('app.timezone'))->format('d/m/Y'),
                    $row->daysSince,
                    $row->rhythmDays,
                    $row->visits,
                    number_format($row->totalSpent, 2, ',', ''),
                    number_format($row->averageTicket, 2, ',', ''),
                    number_format($row->monthlyValue, 2, ',', ''),
                    $row->band->label(),
                    $row->marketingOptIn ? 'Sim' : 'Não',
                ], ';');
            }

            fclose($out);
        }, 'clientes-sumidos-'.($company->slug ?: 'empresa').'-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
