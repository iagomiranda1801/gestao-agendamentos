<?php

namespace App\Filament\App\Resources\TeamMembers;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Filament\App\Resources\TeamMembers\Pages\CreateTeamMember;
use App\Filament\App\Resources\TeamMembers\Pages\EditTeamMember;
use App\Filament\App\Resources\TeamMembers\Pages\ListTeamMembers;
use App\Models\AdminAuditLog;
use App\Models\Company;
use App\Models\Professional;
use App\Models\User;
use App\Services\Company\CompanyModuleService;
use App\Services\Company\CompanyPermissionService;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class TeamMemberResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'equipe';

    protected static ?string $modelLabel = 'membro da equipe';

    protected static ?string $pluralModelLabel = 'equipe';

    protected static ?string $navigationLabel = 'Usuários e acessos';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static bool $isScopedToTenant = false;

    public static function canViewAny(): bool
    {
        return static::allowsManagement();
    }

    public static function canCreate(): bool
    {
        return static::allowsManagement();
    }

    public static function canEdit(Model $record): bool
    {
        return static::allowsManagement() && static::getEloquentQuery()->whereKey($record)->exists();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return static::canEdit($record);
    }

    public static function getViewAnyAuthorizationResponse(): Response
    {
        return static::allowsManagement() ? Response::allow() : Response::deny();
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return static::allowsManagement() ? Response::allow() : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::canEdit($record) ? Response::allow() : Response::deny();
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::canView($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    protected static function allowsManagement(): bool
    {
        $company = Filament::getTenant();

        return $company instanceof Company && auth()->user() instanceof User
            && app(CompanyPermissionService::class)->allows(auth()->user(), $company, CompanyPermission::ManagePermissions);
    }

    public static function getEloquentQuery(): Builder
    {
        $company = Filament::getTenant();

        return parent::getEloquentQuery()->whereHas('companies', fn (Builder $query): Builder => $query->where('companies.id', $company?->getKey()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([Section::make('Acesso à empresa')->schema([
            TextInput::make('name')->label('Nome')->required()->maxLength(255),
            TextInput::make('email')->label('E-mail')->email()->required()->maxLength(255),
            TextInput::make('password')->label('Senha')->password()->required(fn (string $operation): bool => $operation === 'create')->dehydrated(fn (?string $state): bool => filled($state)),
            Select::make('role')->label('Perfil inicial')->options(fn (): array => CompanyRole::options(Filament::getTenant() instanceof Company ? Filament::getTenant() : null))->required()->live()
                ->afterStateUpdated(function (?string $state, Set $set): void {
                    $role = CompanyRole::tryFrom($state ?? '');
                    $set('agenda_scope', in_array($role, [CompanyRole::CompanyAdmin, CompanyRole::Manager, CompanyRole::Receptionist], true) ? 'all' : 'own');
                    $set('use_role_defaults', true);
                }),
            Toggle::make('membership_active')->label('Acesso ativo')->default(true),
            Toggle::make('use_role_defaults')->label('Aplicar permissões do perfil ao salvar')->default(true)->live()
                ->helperText('Colaborador: somente a própria agenda. Contador: consulta e exportação do financeiro.')
                ->afterStateUpdated(function (bool $state, Get $get, Set $set): void {
                    $role = CompanyRole::tryFrom((string) $get('role'));
                    $company = Filament::getTenant();
                    if (! $state && $role !== null && $company instanceof Company) {
                        $set('permissions', app(CompanyPermissionService::class)->profilePermissions($role, $company));
                    }
                }),
            Select::make('agenda_scope')->label('Quais agendas pode acessar?')->options(['own' => 'Somente a própria agenda', 'all' => 'Todas as agendas da empresa'])
                ->default('own')->required()->live()
                ->visible(fn (): bool => Filament::getTenant() instanceof Company && app(CompanyModuleService::class)->hasModule(Filament::getTenant(), CompanyModule::Scheduling)),
            Select::make('professional_id')->label('Profissional vinculado')->searchable()->preload()
                ->options(fn (): array => Professional::query()->where('company_id', Filament::getTenant()?->getKey())->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->helperText('Para ver a própria agenda, vincule um profissional ativo. Sem vínculo, a agenda ficará bloqueada.')
                ->visible(fn (Get $get): bool => $get('agenda_scope') === 'own' && ((Filament::getTenant() instanceof Company && app(CompanyModuleService::class)->hasModule(Filament::getTenant(), CompanyModule::Scheduling)) ?? false)),
            CheckboxList::make('permissions')->label('Permissões por módulo e ação')
                ->options(fn (): array => Filament::getTenant() instanceof Company ? CompanyPermission::availableOptions(Filament::getTenant()) : [])
                ->helperText('Agenda e Financeiro possuem ações separadas. Os demais módulos mantêm os controles atuais nesta etapa.')
                ->columns(2)->visible(fn (Get $get): bool => ! (bool) $get('use_role_defaults'))->columnSpanFull(),
        ])->columns(2),
            Section::make('Histórico de acessos')->visibleOn('edit')->schema([
                Placeholder::make('access_history')->label('Últimas alterações')->content(function (?User $record): string {
                    if ($record === null) {
                        return 'Nenhuma alteração registrada.';
                    }

                    return AdminAuditLog::query()->where('company_id', Filament::getTenant()?->getKey())
                        ->where('subject_type', $record->getMorphClass())->where('subject_id', $record->getKey())
                        ->whereIn('action', ['company_membership.attached', 'company_membership.updated'])
                        ->latest('occurred_at')->limit(5)->get()->map(function (AdminAuditLog $log): string {
                            $labels = CompanyPermission::options();
                            $before = $log->before['permissions'] ?? [];
                            $after = $log->after['permissions'] ?? [];
                            $added = array_map(fn (string $key): string => $labels[$key] ?? $key, array_diff($after, $before));
                            $removed = array_map(fn (string $key): string => $labels[$key] ?? $key, array_diff($before, $after));

                            return $log->occurred_at->timezone(Filament::getTenant()?->timezone ?? 'America/Sao_Paulo')->format('d/m/Y H:i').' · '.$log->actor_name
                                .' · Perfil: '.(CompanyRole::tryFrom($log->after['role'] ?? '')?->label(Filament::getTenant()) ?? '—').' · Ativo: '.(($log->after['is_active'] ?? false) ? 'Sim' : 'Não')
                                .' · Agenda: '.match ($log->after['agenda_scope'] ?? null) {
                                    'all' => 'Todas da empresa', 'own' => 'Somente a própria', default => 'Padrão do perfil'
                                }
                            .' · Adicionadas: '.(implode(', ', $added) ?: 'nenhuma').' · Removidas: '.(implode(', ', $removed) ?: 'nenhuma');
                        })->implode("\n\n") ?: 'Nenhuma alteração registrada.';
                }),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Nome')->searchable()->sortable(),
            TextColumn::make('email')->label('E-mail')->searchable(),
            TextColumn::make('membership_role')->label('Papel')->state(function (User $record): string {
                $company = Filament::getTenant();
                $role = $record->companies()->where('companies.id', $company?->getKey())->first()?->pivot?->role;
                $role = $role instanceof CompanyRole ? $role : CompanyRole::tryFrom((string) $role);

                return $role?->label() ?? '—';
            }),
            IconColumn::make('membership_active')->label('Acesso ativo')->boolean()->state(fn (User $record): bool => (bool) $record->companies()->where('companies.id', Filament::getTenant()?->getKey())->first()?->pivot?->is_active),
        ])->recordActions([EditAction::make()->label('Editar acesso')])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => ListTeamMembers::route('/'), 'create' => CreateTeamMember::route('/create'), 'edit' => EditTeamMember::route('/{record}/edit')];
    }
}
