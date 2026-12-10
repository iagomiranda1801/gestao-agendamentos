<?php

namespace App\Filament\App\Resources\Clients;

use App\Enums\CompanyPermission;
use App\Filament\App\Concerns\RequiresCompanyPermissionResource;
use App\Filament\App\Resources\Clients\Pages\CreateClient;
use App\Filament\App\Resources\Clients\Pages\EditClient;
use App\Filament\App\Resources\Clients\Pages\ListClients;
use App\Filament\App\Resources\Clients\Pages\ViewClientHistory;
use App\Filament\App\Resources\Clients\Pages\ViewPatientRecord;
use App\Filament\App\Resources\Clients\RelationManagers\TattooRequestsRelationManager;
use App\Filament\App\Resources\Clients\Schemas\ClientForm;
use App\Filament\App\Resources\Clients\Tables\ClientsTable;
use App\Filament\App\Support\WorkspaceNavigation;
use App\Models\Client;
use App\Support\CompanyTerminology;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class ClientResource extends Resource
{
    use RequiresCompanyPermissionResource;

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ViewClients;
    }

    protected static ?string $model = Client::class;

    protected static ?string $slug = 'clientes';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $modelLabel = 'cliente';

    protected static ?string $pluralModelLabel = 'clientes';

    protected static ?string $navigationLabel = 'Clientes';

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 1;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    public static function form(Schema $schema): Schema
    {
        return ClientForm::configure($schema);
    }

    public static function getModelLabel(): string
    {
        return CompanyTerminology::client(capitalized: false);
    }

    public static function getPluralModelLabel(): string
    {
        return CompanyTerminology::client(plural: true, capitalized: false);
    }

    public static function getNavigationLabel(): string
    {
        return CompanyTerminology::client(plural: true);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return WorkspaceNavigation::usesCompactMenu(Filament::getCurrentPanel()?->getId()) ? null : parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return WorkspaceNavigation::usesCompactMenu(Filament::getCurrentPanel()?->getId()) ? 0 : parent::getNavigationSort();
    }

    public static function table(Table $table): Table
    {
        return ClientsTable::configure($table);
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'phone', 'phone_normalized', 'email'];
    }

    public static function getRelations(): array
    {
        return [TattooRequestsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'view' => ViewPatientRecord::route('/{record}'),
            'edit' => EditClient::route('/{record}/edit'),
            'history' => ViewClientHistory::route('/{record}/historico'),
        ];
    }
}
